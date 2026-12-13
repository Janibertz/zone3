<?php

namespace App\Console\Commands;

use App\Services\Friends\CrewChat;
use Illuminate\Console\Command;

/**
 * Crew-Chat: wer ungelesene Nachrichten hat, bekommt Bescheid
 * ({@see CrewChat::notifyDue()}), über Telegram, sonst Push. Höchstens eine
 * Mitteilung je Crew und Stunde, nie für stummgeschaltete Crews.
 */
class NotifyCrewChat extends Command
{
    protected $signature = 'friends:crew-chat-notify';

    protected $description = 'Meldet ungelesene Nachrichten im Crew-Chat';

    public function handle(CrewChat $chat): int
    {
        $this->info($chat->notifyDue() . ' Mitteilung(en) verschickt.');

        return self::SUCCESS;
    }
}
