<?php

namespace App\Console\Commands;

use App\Mail\MonthlyReviewMail;
use App\Models\User;
use App\Services\WebPushService;
use App\Services\WrappedService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class SendMonthlyReview extends Command
{
    protected $signature   = 'review:monthly {--month= : Force a specific month as YYYY-MM (defaults to last month)}';
    protected $description = 'Send the previous month\'s training review to users via push + email (combined opt-in).';

    public function handle(WrappedService $wrapped, WebPushService $webPush): int
    {
        // Default to the month that just finished (run on the 1st via scheduler).
        $target = $this->option('month')
            ? \Carbon\Carbon::createFromFormat('!Y-m', $this->option('month'))->startOfMonth()
            : now()->subMonthNoOverflow()->startOfMonth();
        $year  = (int) $target->year;
        $month = (int) $target->month;

        $users = User::where('notify_monthly_review', true)
            ->with(['pushSubscriptions'])
            ->get();

        $sent = 0;
        $failed = 0;
        foreach ($users as $user) {
            // Ein Athlet, bei dem etwas schiefgeht, hält die anderen nicht auf
            // (01.01.2027: der erste Fehler brach den ganzen Versand ab).
            try {
                if ($this->sendTo($user, $wrapped, $webPush, $year, $month)) {
                    $sent++;
                }
            } catch (\Throwable $e) {
                $failed++;
                report($e);
                $this->warn("Rückblick an User #{$user->id} fehlgeschlagen: {$e->getMessage()}");
            }
        }

        $this->info("Fertig. {$sent} Rückblicke für {$target->format('Y-m')} versendet.");
        \Illuminate\Support\Facades\Log::info('Monatsrückblick versendet', ['month' => $target->format('Y-m'), 'sent' => $sent, 'failed' => $failed]);

        return ($sent === 0 && $failed > 0) ? self::FAILURE : self::SUCCESS;
    }

    /** Push und Mail an einen Athleten. false = kein Training in dem Monat. */
    private function sendTo(User $user, WrappedService $wrapped, WebPushService $webPush, int $year, int $month): bool
    {
        $stats = $wrapped->generate($user, 'month', $year, $month);
        if (empty($stats['has_data'])) {
            return false;
        }

        // Der Rückblick zählt seit dem 18.12.2026 alle Sportarten: Einheiten, nicht Läufe.
        $path        = '/rueckblick?' . http_build_query(['jahr' => $year, 'monat' => $month]);
        $reviewUrl   = url($path);
        $settingsUrl = route('profile.edit');
        $firstName   = explode(' ', trim($user->name))[0] ?: 'du';

        if ($user->push_notifications_enabled && $user->pushSubscriptions->isNotEmpty()) {
            $webPush->sendToUser(
                $user,
                "Dein Rückblick: {$stats['period_label']}",
                self::summary($stats['totals']) . '. Tipp hier für deinen Monatsrückblick.',
                $path,
            );
        }

        try {
            Mail::to($user->email)->send(new MonthlyReviewMail(
                $stats, $stats['period_label'], $firstName, $reviewUrl, $settingsUrl,
            ));
        } catch (\Throwable $e) {
            report($e);
            $this->warn("Email an User #{$user->id} fehlgeschlagen: {$e->getMessage()}");
        }

        $this->line("Rückblick {$stats['period_label']} an User #{$user->id} gesendet.");
        return true;
    }

    /** „50 km · 3 Einheiten“, ohne Strecke nur die Einheiten. */
    public static function summary(array $totals): string
    {
        $n        = (int) ($totals['sessions'] ?? 0);
        $sessions = $n . ' ' . ($n === 1 ? 'Einheit' : 'Einheiten');
        $km       = (int) ($totals['km'] ?? 0);

        return $km > 0 ? number_format($km, 0, ',', '.') . ' km · ' . $sessions : $sessions;
    }
}
