<?php

namespace App\Console\Commands;

use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Admin\AdminPushService;
use App\Services\Triathlon\TriathlonWorkouts;
use Illuminate\Console\Command;

/**
 * Triathlon T1 (Jan, 20.12.2026): der FTP-Test steht in Woche 1, „wer ihn
 * nicht macht, bekommt eine Erinnerung“. Fällt der Test aus (verpasst oder
 * ausgelassen) und ist noch keine FTP eingetragen, kommt einmal eine
 * Nachricht, Telegram vor Push. Danach höchstens alle 14 Tage wieder,
 * solange die FTP fehlt und kein neuer Test geplant ist.
 */
class RemindFtpTest extends Command
{
    protected $signature = 'triathlon:ftp-reminders';

    protected $description = 'Erinnert Triathleten an einen ausgefallenen FTP-Test';

    public const AGAIN_AFTER_DAYS = 14;

    public function handle(AdminPushService $push): int
    {
        $today = now()->startOfDay();

        $userIds = TrainingSession::where('workout_variant', TriathlonWorkouts::FTP_TEST)
            ->whereIn('status', ['missed', 'skipped'])
            ->whereDate('planned_date', '>=', $today->copy()->subDays(21)->toDateString())
            ->pluck('user_id')->unique();

        $sent = 0;
        foreach (User::whereIn('id', $userIds)->with('runnerProfile')->get() as $user) {
            $profile = $user->runnerProfile;
            if (! $profile || $profile->ftp || ! $user->hasTriathlon()) {
                continue;
            }
            if ($profile->tri_ftp_reminded_on && $profile->tri_ftp_reminded_on->gt($today->copy()->subDays(self::AGAIN_AFTER_DAYS))) {
                continue;
            }
            $planned = TrainingSession::currentFor($user)
                ->where('workout_variant', TriathlonWorkouts::FTP_TEST)
                ->where('status', 'planned')
                ->whereDate('planned_date', '>=', $today->toDateString())
                ->exists();
            if ($planned) {
                continue;
            }

            $channel = $push->notify($user, 'Dein FTP-Test fehlt noch',
                '20 Minuten auf der Rolle, dann stimmen deine Watt auf dem Rad. Bis dahin fährst du '
                    . (TriathlonWorkouts::bikeLthr($profile) ? 'nach Puls.' : 'nach Gefühl.'),
                route('more.triathlon', [], false));

            if ($channel) {
                $profile->forceFill(['tri_ftp_reminded_on' => $today->toDateString()])->save();
                $sent++;
            }
        }

        $this->info("FTP-Erinnerungen: {$sent}");

        return self::SUCCESS;
    }
}
