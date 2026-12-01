<?php

namespace App\Services\Coach;

use App\Models\RunnerProfile;
use App\Models\SettingProposal;
use App\Models\User;
use App\Services\TelegramClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Einstellungsvorschläge aus Mustern (Stufe 4, Jans Go 01.12.2026).
 *
 * - Höchstens einer je Woche; ein offener verfällt nach sieben Tagen.
 * - Auf Heute und in Telegram, mit Annehmen/Ablehnen. Nichts ändert sich
 *   ohne Zustimmung.
 * - Angenommen gilt ab dem nächsten Montag (sonntags angenommen: ab dem
 *   Montag danach, die neue Woche steht dann schon): `apply()` läuft
 *   Sonntag 18:50 vor `plan:write-week`, damit die Woche nach dem neuen
 *   Raster entsteht, und nachts als Netz.
 * - Ein abgelehnter Vorschlag kommt zwölf Wochen nicht wieder.
 *
 * Bisher gibt es eine Art: einen Wochentag aus dem Wochenraster nehmen, an
 * dem das Training auffällig oft ausfällt ({@see CoachPatterns::skipDays()}).
 */
class SettingProposals
{
    public const EVERY_DAYS      = 7;
    public const REJECTED_WEEKS  = 12;
    /** So viele Trainingstage bleiben mindestens im Raster. */
    public const MIN_DAYS_LEFT   = 4;

    public function __construct(private readonly CoachPatterns $patterns) {}

    /** Wöchentlich: offene alte verfallen lassen, dann ggf. einen neuen anlegen. */
    public function proposeFor(User $user, ?CarbonImmutable $today = null): ?SettingProposal
    {
        $today = $today ?? CarbonImmutable::today();

        SettingProposal::where('user_id', $user->id)->where('status', SettingProposal::STATUS_PENDING)
            ->where('created_at', '<', $today->subDays(self::EVERY_DAYS)->endOfDay())
            ->update(['status' => SettingProposal::STATUS_EXPIRED]);

        if (SettingProposal::where('user_id', $user->id)
            ->where(fn ($q) => $q->where('status', SettingProposal::STATUS_PENDING)
                ->orWhere('created_at', '>', $today->subDays(self::EVERY_DAYS - 1)->startOfDay()))
            ->exists()) {
            return null;
        }

        $grid = $user->runnerProfile?->weekly_availability;
        if (! is_array($grid) || $grid === []) {
            return null;
        }
        $available = collect(CoachPatterns::DAY_KEYS)->filter(fn ($k) => (bool) ($grid[$k]['available'] ?? false));
        if ($available->count() <= self::MIN_DAYS_LEFT) {
            return null;
        }

        foreach ($this->patterns->skipDays($user, $today) as $d) {
            $day = $grid[$d['key']] ?? null;
            // Nur ein Tag, der im Raster steht, und nie der feste Termin —
            // der Laufclub wird an seiner Stelle abgesagt, nicht im Raster.
            if (! ($day['available'] ?? false) || ! empty($day['fixed'])) {
                continue;
            }
            if ($this->rejectedRecently($user, SettingProposal::KIND_DROP_WEEKDAY, $d['key'], $today)) {
                continue;
            }

            $proposal = SettingProposal::create([
                'user_id'  => $user->id,
                'kind'     => SettingProposal::KIND_DROP_WEEKDAY,
                'payload'  => ['day' => $d['key']],
                'question' => "{$d['day']} aus deiner Trainingswoche nehmen?",
                'reason'   => "{$d['day']}s ist in den letzten " . CoachPatterns::SKIP_WEEKS . " Wochen {$d['missed']} von {$d['total']} Einheiten ausgefallen. Ohne den Tag verteile ich die Woche auf die anderen Tage — ab dem nächsten Montag.",
            ]);
            $this->sendTelegram($proposal);

            return $proposal;
        }

        return null;
    }

    public function accept(SettingProposal $proposal, ?CarbonImmutable $today = null): bool
    {
        if (! $proposal->isOpen()) {
            return false;
        }
        $today = $today ?? CarbonImmutable::today();
        $proposal->update([
            'status'       => SettingProposal::STATUS_ACCEPTED,
            'responded_at' => now(),
            // Sonntags steht die neue Woche um 19 Uhr schon (`plan:write-week`):
            // dann gilt es ab dem Montag danach.
            'applies_from' => $today->addDay()->next(CarbonImmutable::MONDAY)->toDateString(),
        ]);

        return true;
    }

    public function reject(SettingProposal $proposal): bool
    {
        if (! $proposal->isOpen()) {
            return false;
        }
        $proposal->update(['status' => SettingProposal::STATUS_REJECTED, 'responded_at' => now()]);

        return true;
    }

    /**
     * Angenommene Vorschläge umsetzen, deren Montag bis morgen erreicht ist.
     * Läuft Sonntag 18:50 (vor `plan:write-week`) und nachts als Netz.
     */
    public function apply(?CarbonImmutable $today = null): int
    {
        $today    = $today ?? CarbonImmutable::today();
        $tomorrow = $today->addDay();
        $count    = 0;

        SettingProposal::with('user.runnerProfile', 'user.activeTrainingPlan')
            ->where('status', SettingProposal::STATUS_ACCEPTED)
            ->whereNull('applied_at')
            ->whereDate('applies_from', '<=', $tomorrow->toDateString())
            ->get()
            ->each(function (SettingProposal $p) use ($today, &$count) {
                if ($p->kind === SettingProposal::KIND_DROP_WEEKDAY) {
                    $this->dropWeekday($p, $today);
                }
                $p->update(['applied_at' => now()]);
                $count++;
            });

        return $count;
    }

    /** Für Heute: der offene Vorschlag des Athleten. */
    public static function open(User $user): ?array
    {
        $p = SettingProposal::where('user_id', $user->id)->where('status', SettingProposal::STATUS_PENDING)->latest('id')->first();

        return $p ? ['id' => $p->id, 'question' => $p->question, 'reason' => $p->reason] : null;
    }

    // ── intern ──────────────────────────────────────────────────────────

    private function dropWeekday(SettingProposal $p, CarbonImmutable $today): void
    {
        $key     = (string) ($p->payload['day'] ?? '');
        $profile = $p->user?->runnerProfile;
        $grid    = $profile?->weekly_availability;
        if (! $profile || ! is_array($grid) || ! isset($grid[$key])) {
            return;
        }

        $old              = $grid[$key];
        $grid[$key]['available'] = false;
        $profile->update(['weekly_availability' => $grid]);

        // Läuft das am Sonntag für morgen und ist heute genau der Tag, bleibt
        // heute, wie er war — „ab Montag“ heißt nicht „ab jetzt“.
        $plan = $p->user->activeTrainingPlan;
        if ($plan && $p->applies_from?->gt($today) && strtolower($today->englishDayOfWeek) === $key) {
            $overrides = $plan->availability_overrides ?? [];
            $overrides[$today->toDateString()] ??= [
                'available'    => true,
                'duration_min' => (int) ($old['duration_min'] ?? 0),
            ];
            $plan->update(['availability_overrides' => $overrides]);
        }

        Log::info('Einstellungsvorschlag umgesetzt', ['user_id' => $p->user_id, 'kind' => $p->kind, 'day' => $key]);
    }

    private function rejectedRecently(User $user, string $kind, string $day, CarbonImmutable $today): bool
    {
        return SettingProposal::where('user_id', $user->id)
            ->where('kind', $kind)
            ->where('status', SettingProposal::STATUS_REJECTED)
            ->where('responded_at', '>', $today->subWeeks(self::REJECTED_WEEKS))
            ->get()
            ->contains(fn ($p) => ($p->payload['day'] ?? null) === $day);
    }

    private function sendTelegram(SettingProposal $p): void
    {
        $user = $p->user;
        if (! $user?->hasTelegram()) {
            return;
        }
        try {
            app(TelegramClient::class)->sendMessage((int) $user->telegram_chat_id, "**{$p->question}**\n{$p->reason}", [[
                ['text' => 'Annehmen', 'callback_data' => "sp:accept:{$p->id}"],
                ['text' => 'Ablehnen', 'callback_data' => "sp:reject:{$p->id}"],
            ]]);
        } catch (\Throwable $e) {
            Log::warning('Einstellungsvorschlag nicht an Telegram', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }
    }
}
