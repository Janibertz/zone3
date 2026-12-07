<?php

namespace App\Services\Coach;

use App\Models\AppSetting;
use App\Models\MemoryEntry;
use App\Models\RunnerProfile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Das Gedächtnis des Coaches (Stufe 3, Jans Go 30.11.2026).
 *
 * Einzelne Einträge mit Art und Ablauf statt eines Textfelds. Die Art
 * bestimmt, wie lange ein Eintrag gilt: Beschwerde 14 Tage (danach fragt der
 * Coach einmal nach), Vorübergehend bis zum genannten Tag (sonst 7 Tage),
 * alles andere bis gelöscht. Gelöscht wird hart (Gesundheitsangaben,
 * Art. 9 DSGVO); abgelöste und abgelaufene Einträge bleiben 30 Tage für
 * Rückgängig und Nachprüfung, dann räumt {@see prune()} sie weg.
 *
 * Das Gedächtnis ändert, was der Coach sagt — nie von selbst den Plan.
 *
 * Notausgang: `app_settings.coach_memory = notes` (oder OPENAI_COACH_MEMORY)
 * liest wieder das alte Textfeld. Darum schreibt jeder neue Eintrag
 * zusätzlich eine Zeile in `runner_profiles.coach_notes`.
 */
class CoachMemory
{
    public const MAX_ACTIVE      = 40;
    public const MAX_LENGTH      = 200;
    public const COMPLAINT_DAYS  = 14;
    public const TEMPORARY_DAYS  = 7;
    public const KEEP_DAYS       = 30;
    /** Ab dieser Ähnlichkeit (gleiche Art) frischt ein Eintrag den alten auf. */
    public const DUPLICATE_PCT   = 85;

    /** Reihenfolge im Kontext und in den Prompts: was gerade drückt, zuerst. */
    private const ORDER = ['beschwerde', 'voruebergehend', 'vorliebe', 'lebensumstand', 'motivation', 'alt'];

    public static function enabled(): bool
    {
        $v = AppSetting::get('coach_memory') ?: config('services.openai.coach_memory', 'v3');

        return $v !== 'notes';
    }

    /**
     * Einen Eintrag anlegen, einen Doppelten auffrischen oder einen alten ablösen.
     *
     * @return array{ok: bool, entry?: MemoryEntry, refreshed?: bool, replaced?: ?MemoryEntry, error?: string}
     */
    public static function remember(
        User $user,
        string $kind,
        string $text,
        string $source,
        ?string $until = null,
        ?int $replaces = null,
        ?int $messageId = null,
    ): array {
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        if ($text === '') {
            return ['ok' => false, 'error' => 'Kein Text.'];
        }
        if (mb_strlen($text) > self::MAX_LENGTH) {
            return ['ok' => false, 'error' => 'Zu lang: ein Satz, höchstens ' . self::MAX_LENGTH . ' Zeichen.'];
        }
        if (! in_array($kind, MemoryEntry::KINDS, true)) {
            return ['ok' => false, 'error' => 'Unbekannte Art. Erlaubt: ' . implode(', ', MemoryEntry::WRITABLE_KINDS) . '.'];
        }
        if (! in_array($source, MemoryEntry::SOURCES, true)) {
            $source = 'chat';
        }

        $validUntil = self::validUntil($kind, $until);
        if ($validUntil === false) {
            return ['ok' => false, 'error' => 'Das Datum liegt in der Vergangenheit — ein Eintrag gilt ab heute.'];
        }

        $old = null;
        if ($replaces) {
            $old = MemoryEntry::where('user_id', $user->id)->whereKey($replaces)->whereNull('replaced_by')->first();
            if (! $old) {
                return ['ok' => false, 'error' => "Eintrag {$replaces} gibt es nicht (mehr) — IDs stehen im GEDÄCHTNIS."];
            }
        }

        // Doppelt? Gleiche Art und fast gleicher Text frischt den alten auf.
        if (! $old && ($twin = self::twin($user, $kind, $text))) {
            $twin->update(['text' => $text, 'valid_until' => $validUntil, 'coach_message_id' => $messageId ?? $twin->coach_message_id]);
            $twin->touch();

            return ['ok' => true, 'entry' => $twin, 'refreshed' => true, 'replaced' => null];
        }

        if (! $old && self::active($user)->count() >= self::MAX_ACTIVE) {
            return ['ok' => false, 'error' => 'Das Gedächtnis ist voll (' . self::MAX_ACTIVE . ' Einträge). Löse einen alten Eintrag ab (replaces) oder lösche einen (forget).'];
        }

        $entry = MemoryEntry::create([
            'user_id'          => $user->id,
            'kind'             => $kind,
            'text'             => $text,
            'source'           => $source,
            'coach_message_id' => $messageId,
            'valid_until'      => $validUntil,
        ]);
        $old?->update(['replaced_by' => $entry->id]);

        self::appendNote($user, $text);

        return ['ok' => true, 'entry' => $entry, 'refreshed' => false, 'replaced' => $old];
    }

    /**
     * Für die Stellen, die früher `rememberNote()` aufriefen (Interview,
     * Antwort nach einer Einheit, v1-Werkzeug): schreibt immer ins Textfeld
     * und mit v3 zusätzlich einen Eintrag. Ein zu langer Text wird gekürzt —
     * hier schreibt kein Modell, das man um einen kürzeren Satz bitten könnte.
     */
    public static function note(User|int $user, string $text, string $kind, string $source, ?string $until = null): void
    {
        $user = $user instanceof User ? $user : User::find($user);
        if (! $user || trim($text) === '') {
            return;
        }

        if (! self::enabled()) {
            self::appendNote($user, $text);

            return;
        }

        $text = trim(preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) > self::MAX_LENGTH) {
            $text = rtrim(mb_substr($text, 0, self::MAX_LENGTH - 1)) . '…';
        }

        $result = self::remember($user, $kind, $text, $source, $until);
        if (! $result['ok']) {
            // Voll: der älteste aktive Eintrag derselben Quelle macht Platz.
            $oldest = self::active($user)->where('source', $source)->orderBy('updated_at')->first();
            if ($oldest) {
                self::remember($user, $kind, $text, $source, $until, $oldest->id);
            } else {
                self::appendNote($user, $text);
            }
        }
    }

    /** Einen Eintrag vom Athleten ändern (Seite unter Mehr). */
    public static function edit(MemoryEntry $entry, string $kind, string $text, ?string $until): array
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        if ($text === '' || mb_strlen($text) > self::MAX_LENGTH) {
            return ['ok' => false, 'error' => 'Ein Satz, höchstens ' . self::MAX_LENGTH . ' Zeichen.'];
        }
        $validUntil = self::validUntil($kind, $until, $entry);
        if ($validUntil === false) {
            return ['ok' => false, 'error' => 'Das Datum liegt in der Vergangenheit.'];
        }
        $before = $entry->text;
        $entry->update(['kind' => $kind, 'text' => $text, 'valid_until' => $validUntil]);
        if ($before !== $text && $entry->user) {
            self::dropNotes($entry->user, [$before]);
            self::appendNote($entry->user, $text);
        }

        return ['ok' => true, 'entry' => $entry];
    }

    public static function forget(User $user, int $id): ?MemoryEntry
    {
        $entry = MemoryEntry::where('user_id', $user->id)->whereKey($id)->first();
        if (! $entry) {
            return null;
        }
        // Ein abgelöster Vorgänger zeigt auf diesen Eintrag — er geht mit, sonst
        // käme beim Aufräumen ein Satz zurück, den der Athlet gerade gelöscht hat.
        $gone = MemoryEntry::where('user_id', $user->id)->where('replaced_by', $entry->id)->pluck('text')->push($entry->text);
        MemoryEntry::where('user_id', $user->id)->where('replaced_by', $entry->id)->delete();
        $entry->delete();
        self::dropNotes($user, $gone->all());

        return $entry;
    }

    /**
     * Stufe 4: der Coach räumt auf (doppelt oder veraltet). Nicht hart
     * gelöscht wie bei „Vergessen“, sondern abgelöst ($keep) oder
     * abgelaufen — so bleibt er 30 Tage zum Nachsehen, dann räumt
     * {@see prune()} ihn weg.
     */
    public static function retire(User $user, MemoryEntry $entry, ?int $keep = null): void
    {
        if ($keep && $keep !== $entry->id && self::active($user)->whereKey($keep)->exists()) {
            $entry->update(['replaced_by' => $keep, 'cleaned_up_at' => now()]);
        } else {
            $entry->update(['valid_until' => CarbonImmutable::yesterday()->toDateString(), 'cleaned_up_at' => now()]);
        }
        self::dropNotes($user, [$entry->text]);
    }

    /** „Alles vergessen“: Einträge und das alte Textfeld. */
    public static function forgetAll(User $user): int
    {
        $count = MemoryEntry::where('user_id', $user->id)->delete();
        $user->runnerProfile?->update(['coach_notes' => null]);

        return $count;
    }

    public static function active(User $user)
    {
        return MemoryEntry::where('user_id', $user->id)->active();
    }

    /** @return Collection<int, MemoryEntry> aktive Einträge, nach Art geordnet, je Art neueste zuerst */
    public static function ordered(User $user): Collection
    {
        return self::active($user)->orderByDesc('updated_at')->orderByDesc('id')->get()
            ->sortBy(fn ($e) => array_search($e->kind, self::ORDER, true))->values();
    }

    /** Beschwerden, die gestern abgelaufen sind: einen Tag lang „nachfragen“. */
    public static function followUps(User $user): Collection
    {
        return MemoryEntry::where('user_id', $user->id)
            ->where('kind', 'beschwerde')
            ->whereNull('replaced_by')
            ->whereDate('valid_until', CarbonImmutable::yesterday())
            ->get();
    }

    /**
     * Der Block GEDÄCHTNIS für den Coach-Chat: mit ID, Art und Datum.
     * Leer, wenn es nichts gibt.
     */
    public static function contextBlock(User $user): string
    {
        $lines = self::ordered($user)->map(function (MemoryEntry $e) {
            $since = $e->updated_at?->format('d.m.');
            $until = $e->valid_until ? ', gilt bis ' . $e->valid_until->format('d.m.') : '';

            return "- [M{$e->id}] {$e->label()} (seit {$since}{$until}): {$e->text}";
        });

        foreach (self::followUps($user) as $e) {
            $lines->push("- [M{$e->id}] Beschwerde ABGELAUFEN (seit {$e->created_at?->format('d.m.')}): {$e->text} — heute einmal nachfragen, ob das noch so ist; je nach Antwort mit remember (replaces) verlängern oder mit forget löschen.");
        }

        if ($lines->isEmpty()) {
            return '';
        }

        return "GEDÄCHTNIS (was dir der Athlet gesagt hat; [M…] = ID für remember/forget. Die Daten schlagen das Gedächtnis: passt ein Eintrag nicht zu dem, was er zuletzt gelaufen ist, frag nach statt zu schonen):\n"
            . $lines->implode("\n");
    }

    /**
     * Die Einträge für Plan, Nachricht nach Einheiten und Tagesvorschlag:
     * nur aktive, höchstens $max, Beschwerden zuerst, ohne IDs.
     *
     * @return string[]
     */
    public static function promptLines(User|int|null $user, int $max = 10): array
    {
        $user = $user instanceof User ? $user : ($user ? User::find($user) : null);
        if (! $user) {
            return [];
        }

        return self::ordered($user)->take($max)->map(function (MemoryEntry $e) {
            $since = $e->updated_at?->format('d.m.');

            return "- {$e->label()} (seit {$since}): {$e->text}";
        })->all();
    }

    /**
     * Was Plan, Review und Tagesvorschlag als „Was der Athlet gesagt hat“
     * lesen: mit v3 die aktiven Einträge, sonst das alte Textfeld.
     */
    public static function forPrompts(User|int|null $user, int $max = 10): string
    {
        if (! self::enabled()) {
            $user = $user instanceof User ? $user : ($user ? User::find($user) : null);

            return trim((string) $user?->runnerProfile?->coach_notes);
        }

        return implode("\n", self::promptLines($user, $max));
    }

    /** Nächtlich: abgelöste und abgelaufene Einträge nach 30 Tagen hart löschen. */
    public static function prune(): int
    {
        $cutoff = CarbonImmutable::today()->subDays(self::KEEP_DAYS);

        return MemoryEntry::where(fn ($q) => $q
                ->where(fn ($r) => $r->whereNotNull('replaced_by')->where('updated_at', '<', $cutoff))
                ->orWhere(fn ($r) => $r->whereNotNull('valid_until')->whereDate('valid_until', '<', $cutoff)))
            ->delete();
    }

    /** Anzahl je Art und Datum des letzten Eintrags — für Admin und Diagnose, ohne Texte. */
    public static function counts(User $user): array
    {
        $active = self::active($user)->get(['kind', 'updated_at']);

        return [
            'active'  => $active->count(),
            'by_kind' => $active->countBy('kind')->all(),
            'last_at' => optional($active->max('updated_at'))->toDateString(),
        ];
    }

    // ── intern ──────────────────────────────────────────────────────────

    /** @return string|null|false Datum, null = bis gelöscht, false = Vergangenheit */
    private static function validUntil(string $kind, ?string $until, ?MemoryEntry $existing = null): string|null|false
    {
        $date = null;
        if ($until !== null && trim($until) !== '') {
            try {
                $date = CarbonImmutable::parse($until)->startOfDay();
            } catch (\Throwable) {
                $date = null;
            }
            if ($date && $date->lt(CarbonImmutable::today())) {
                return false;
            }
        }

        return match ($kind) {
            'beschwerde'     => ($date ?? CarbonImmutable::today()->addDays(self::COMPLAINT_DAYS))->toDateString(),
            'voruebergehend' => ($date ?? CarbonImmutable::today()->addDays(self::TEMPORARY_DAYS))->toDateString(),
            default          => $date?->toDateString(),
        };
    }

    private static function twin(User $user, string $kind, string $text): ?MemoryEntry
    {
        $norm = self::normalize($text);

        return self::active($user)->where('kind', $kind)->get()->first(function (MemoryEntry $e) use ($norm) {
            $other = self::normalize($e->text);
            if ($other === $norm) {
                return true;
            }
            similar_text($other, $norm, $pct);

            return $pct >= self::DUPLICATE_PCT;
        });
    }

    private static function normalize(string $text): string
    {
        return trim(preg_replace('/[^\p{L}\p{N} ]+/u', '', mb_strtolower($text)));
    }

    /**
     * Gelöscht ist gelöscht: die Zeile im alten Textfeld (das v3 mitschreibt,
     * damit der Notausgang nichts verliert) geht mit — sonst käme der Satz
     * nach einem Umschalten auf `notes` zurück.
     *
     * @param  list<string>  $texts
     */
    private static function dropNotes(User $user, array $texts): void
    {
        $profile = RunnerProfile::where('user_id', $user->id)->first();
        if (! $profile || ! $profile->coach_notes) {
            return;
        }
        $texts = array_filter(array_map(fn ($t) => self::normalize((string) $t), $texts));
        $lines = preg_split('/\R/', (string) $profile->coach_notes, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $keep  = array_filter($lines, function ($line) use ($texts) {
            $body = self::normalize((string) preg_replace('/^-\s*\[[^\]]*\]\s*/', '', $line));

            return ! in_array($body, $texts, true);
        });
        if (count($keep) !== count($lines)) {
            $profile->update(['coach_notes' => $keep ? implode("\n", $keep) : null]);
        }
    }

    private static function appendNote(User $user, string $text): void
    {
        RunnerProfile::firstOrCreate(['user_id' => $user->id])->rememberNote($text);
    }
}
