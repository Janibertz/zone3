<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Coach\CoachVoice;
use App\Services\WebPushService;
use Illuminate\Console\Command;

class SendWellbeingReminders extends Command
{
    protected $signature   = 'push:wellbeing-reminders';
    protected $description = 'Send push notifications to users who have not entered wellbeing today and whose reminder time matches now.';

    public function handle(WebPushService $webPush): void
    {
        $now   = now()->format('H:i');
        $today = now()->toDateString();

        // Ohne eingestellte Uhrzeit gilt dieselbe wie beim Telegram-Briefing
        // und im Profil (08:00) — vorher kam dann gar nichts. Wenige
        // Athleten: der Vergleich in PHP spart eine MySQL-eigene TIME_FORMAT-Abfrage.
        $users = User::where('push_notifications_enabled', true)
            ->whereDoesntHave('wellbeingEntries', fn ($q) => $q->whereDate('date', $today))
            // Wer Telegram verbunden hat, bekommt stattdessen das Briefing
            // (telegram:briefing) — zur selben Minute.
            ->whereNull('telegram_chat_id')
            ->with(['pushSubscriptions', 'coach'])
            ->get()
            ->filter(fn (User $u) => substr((string) ($u->wellbeing_reminder_time ?? SendTelegramBriefings::DEFAULT_TIME), 0, 5) === $now);

        foreach ($users as $user) {
            if ($user->pushSubscriptions->isEmpty()) continue;

            // Jeder Coach fragt in seinem Ton ({@see CoachVoice}), ohne
            // Coach die neutrale Fassung.
            [$title, $body] = explode('|', CoachVoice::line(
                $user->coach,
                'push_checkin',
                'Wie geht es dir heute? 💪|Trage jetzt deine Tagesform ein — dein Plan passt sich automatisch an.',
                ['coach' => $user->coach?->name ?? 'Dein Coach'],
            ), 2);

            $webPush->sendToUser($user, $title, $body, '/tagesform');

            $this->line("Sent wellbeing reminder to user #{$user->id}");
        }

        $this->info("Done. Processed {$users->count()} users.");
    }
}
