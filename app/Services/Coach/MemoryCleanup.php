<?php

namespace App\Services\Coach;

use App\Models\MemoryEntry;
use App\Models\User;
use App\Services\AI\OpenAIClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Wöchentliches Aufräumen des Gedächtnisses (Stufe 4, Jan 01.12.2026:
 * „doppelte oder veraltete selber entfernen“). Das kleine Modell sieht die
 * aktiven Einträge und nennt, was weg kann; PHP prüft jede ID.
 *
 * Nie angefasst: „Übernommen“ (alt, nur der Athlet ändert es) und was der
 * Athlet selbst auf der Seite eingetragen hat. Höchstens fünf je Woche.
 * Entfernt heißt abgelöst oder abgelaufen, nicht gelöscht — 30 Tage lang
 * nachzusehen ({@see CoachMemory::retire()}).
 */
class MemoryCleanup
{
    public const MAX_REMOVALS = 5;

    public function __construct(private readonly OpenAIClient $ai) {}

    /** @return int wie viele Einträge entfernt wurden; null = nicht gelaufen */
    public function run(User $user, ?CarbonImmutable $today = null): ?int
    {
        $today   = $today ?? CarbonImmutable::today();
        $profile = $user->runnerProfile;
        if (! $profile || ! CoachMemory::enabled()) {
            return null;
        }

        $entries = CoachMemory::active($user)
            ->whereNotIn('source', ['alt', 'athlet'])
            ->where('kind', '!=', 'alt')
            ->orderBy('id')
            ->get();

        // Nichts Neues seit dem letzten Mal: kein Aufruf.
        $changed = $profile->memory_reviewed_at === null
            || $entries->contains(fn ($e) => $e->updated_at > $profile->memory_reviewed_at);
        if ($entries->count() < 2 || ! $changed) {
            return null;
        }

        $list = $entries->map(fn (MemoryEntry $e) => "[{$e->id}] {$e->label()} (seit {$e->updated_at?->format('d.m.Y')}"
            . ($e->valid_until ? ', gilt bis ' . $e->valid_until->format('d.m.Y') : '') . "): {$e->text}")->implode("\n");

        $prompt = <<<PROMPT
Heute ist der {$today->format('d.m.Y')}. Das ist dein Gedächtnis über einen Athleten, den du als Lauf-Coach betreust:

{$list}

Räum auf. Entferne nur:
- DOPPELT: ein Eintrag sagt dasselbe wie ein anderer. Behalte den neueren oder genaueren.
- VERALTET: ein neuerer Eintrag widerspricht ihm oder macht ihn hinfällig (z. B. „Knie schmerzt“ und später „Knie wieder gut“).
Im Zweifel behalten. Nichts umformulieren, nichts Neues.

Antworte nur mit JSON: {"remove": [{"id": 12, "keep": 15, "why": "doppelt"}]} — "keep" ist die ID des Eintrags, der bleibt (bei veraltet: der neuere, sonst null). Nichts zu tun: {"remove": []}
PROMPT;

        $raw = $this->ai->forUser($user->id)->chat('memory_cleanup', [
            ['role' => 'system', 'content' => 'Du antwortest ausschließlich mit gültigem JSON.'],
            ['role' => 'user', 'content' => $prompt],
        ], 0.2, 1500, 60, $this->ai->mini(), background: true);

        if ($raw === null) {
            return null; // Budget, Notbremse oder Fehler: nächste Woche wieder.
        }

        $data = json_decode(trim(preg_replace('/^```(?:json)?|```$/m', '', $raw)), true);
        $ids  = $entries->keyBy('id');
        $done = 0;
        $gone = [];
        foreach (array_slice((array) ($data['remove'] ?? []), 0, self::MAX_REMOVALS) as $r) {
            $entry = $ids[(int) ($r['id'] ?? 0)] ?? null;
            if (! $entry || isset($gone[$entry->id])) {
                continue;
            }
            $keep = isset($r['keep']) ? (int) $r['keep'] : null;
            CoachMemory::retire($user, $entry, $keep);
            $gone[$entry->id] = true;
            $done++;
        }

        $profile->update(['memory_reviewed_at' => now()]);
        Log::info('Gedächtnis aufgeräumt', ['user_id' => $user->id, 'removed' => $done, 'checked' => $entries->count()]);

        return $done;
    }
}
