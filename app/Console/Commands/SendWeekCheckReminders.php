<?php

namespace App\Console\Commands;

use App\Http\Controllers\WeekAvailabilityController;
use App\Models\TrainingPlan;
use App\Models\User;
use App\Models\WeekFeeling;
use App\Services\Admin\AdminPushService;
use App\Services\Coach\CoachVoice;
use App\Services\WebPushService;
use Illuminate\Console\Command;

/**
 * Der Anstoß zur Wochenabfrage.
 *
 * Die Abfrage selbst gibt es seit dem Umbau der Verfügbarkeit: Sonntag und
 * Montag fragt das Dashboard, ob die kommende Woche zum Raster im Profil
 * passt. Nur sah sie niemand, der nicht ohnehin das Dashboard öffnete — und
 * wer am Sonntagabend im Urlaub sitzt, tut genau das nicht. Die Karte wartete
 * auf einen Besuch, der zu spät kam: Montag früh steht der Plan schon.
 *
 * Deshalb Sonntagabend eine Benachrichtigung, und nur an die, bei denen sie
 * etwas ändern kann.
 */
class SendWeekCheckReminders extends Command
{
    protected $signature   = 'push:week-check {--at= : Stunde zum Testen (15 oder 18)}';
    protected $description = 'Erinnert sonntags an die Wochenabfrage — aber nur, wenn sie noch aussteht.';

    /**
     * Sonntag 15:00 und 18:00 (Jan, 02.01.2027):
     *   · mit Vorschau um 15 Uhr „Wie war deine Woche?“, um 18 Uhr eine zweite
     *     Erinnerung nur, wenn weder bewertet noch bestätigt — Telegram vor
     *     Push (AdminPushService::notify);
     *   · ohne Vorschau wie bisher um 18 Uhr, nur Push.
     */
    public function handle(WebPushService $webPush, AdminPushService $notify): int
    {
        $hour = (int) ($this->option('at') ?? now()->hour);

        $users = User::where(fn ($q) => $q->where('push_notifications_enabled', true)->whereHas('pushSubscriptions'))
            ->orWhere(fn ($q) => $q->where('preview_enabled', true)->whereNotNull('telegram_chat_id'))
            ->with(['runnerProfile', 'coach'])
            ->get();

        $sent = 0;

        foreach ($users as $user) {
            // isDue prüft Wochentag und ob die Woche schon bestätigt wurde.
            // Damit sagt der Command dasselbe wie die Karte im Dashboard —
            // eine Benachrichtigung, die auf eine bereits erledigte Abfrage
            // zeigt, wäre schlimmer als keine.
            if (! WeekAvailabilityController::isDue($user->runnerProfile, $user->seesPreview())) {
                continue;
            }

            // Ohne aktiven Plan führt die Abfrage ins Leere: das Eintragen
            // von Abweichungen antwortet dann mit 422.
            if (! TrainingPlan::where('user_id', $user->id)->where('is_active', true)->exists()) {
                continue;
            }

            if ($user->seesPreview()) {
                if ($hour < WeekAvailabilityController::PREVIEW_SUNDAY_HOUR) {
                    continue;
                }
                if ($hour < 18) {
                    $notify->notify($user, 'Wie war deine Woche?', 'Sag kurz, wie es lief, und prüf deine Zeiten für die nächste Woche.', '/dashboard');
                    $sent++;
                    continue;
                }
                if (WeekFeeling::answerFor($user->id, WeekFeeling::ratedWeek()) !== null) {
                    continue;
                }
                $notify->notify($user, 'Noch kurz: Wie war deine Woche?', 'Um 19 Uhr plant Zone3 deine nächste Woche.', '/dashboard');
                $sent++;
                continue;
            }

            if ($hour < 18 || ! $user->push_notifications_enabled) {
                continue;
            }

            [$title, $body] = explode('|', CoachVoice::line(
                $user->coach,
                'push_week',
                'Passt deine Woche? 📅|Bestätige deine Zeiten für die kommende Woche — oder trage Abweichungen ein.',
                ['coach' => $user->coach?->name ?? 'Dein Coach'],
            ), 2);

            $webPush->sendToUser($user, $title, $body, '/dashboard');
            $sent++;
        }

        $this->info("Wochenabfrage: {$sent} von {$users->count()} erinnert.");

        return self::SUCCESS;
    }
}
