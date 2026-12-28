<?php

namespace App\Console\Commands;

use App\Services\Admin\AdminPushService;
use App\Services\Maintenance\Maintenance;
use Illuminate\Console\Command;

/**
 * Kündigt eine geplante Wartung einmal per Telegram an, sobald der Hinweis
 * auf Heute erscheint — nur, wenn der Admin es angehakt hat. Push bekommt
 * niemand (Jan: die Ankündigung auf Heute reicht).
 */
class AnnounceMaintenance extends Command
{
    protected $signature = 'maintenance:announce';

    protected $description = 'Kündigt eine geplante Wartung einmal per Telegram an';

    public function handle(Maintenance $m, AdminPushService $push): int
    {
        $start = $m->startsAt();
        if (! $m->isAnnounced() || ! $m->announcesOnTelegram() || ! $start || $m->announcedFor() === $start->toIso8601String()) {
            return self::SUCCESS;
        }

        $m->markAnnounced();
        $body = "Zone3 ist {$m->line()} kurz nicht erreichbar. Was du dann einträgst, bleibt auf deinem Handy und kommt danach von selbst an.";
        if ($text = $m->text()) {
            $body .= "\n\n{$text}";
        }
        $users = $push->audience('group', 'telegram');
        $push->send($users, 'Wartung angekündigt', $body, '/dashboard', 'group', 'Wartung · Telegram');
        $this->info("An {$users->count()} angekündigt.");

        return self::SUCCESS;
    }
}
