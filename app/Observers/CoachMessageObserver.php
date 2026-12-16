<?php

namespace App\Observers;

use App\Models\CoachMessage;
use App\Models\SessionRecommendation;
use App\Services\TelegramClient;
use App\Services\WebPushService;
use Illuminate\Support\Facades\Log;

/**
 * Eine Benachrichtigung fuer jede Nachricht des Coaches.
 *
 * Vorher verschickte nur das Session-Review einen Push, und zwar aus dem
 * Job heraus. Alles andere, was der Coach von sich aus schreibt, kam
 * lautlos an — man sah es erst, wenn man den Chat zufaellig oeffnete.
 *
 * Hier statt an den einzelnen Aufrufstellen, damit keine kuenftige Quelle
 * es vergisst.
 */
class CoachMessageObserver
{
    public function created(CoachMessage $message): void
    {
        // Nachrichten des Athleten an sich selbst zu melden waere unsinnig.
        if ($message->role !== 'assistant') {
            return;
        }

        $user = $message->user;
        if (! $user) {
            return;
        }

        // Wer Telegram verbunden hat, bekommt den Coach dort — und dann
        // keinen Web-Push obendrauf, sonst klingelt das Telefon zweimal.
        // Antworten auf eine Frage aus dem Web-Chat bleiben im Web: dort
        // wartet der Athlet gerade auf sie.
        if ($user->hasTelegram() && $message->channel !== CoachMessage::CHANNEL_WEB) {
            app(TelegramClient::class)->sendMessage((int) $user->telegram_chat_id, self::withReceipt($message), self::reviewButtons($message) ?? self::undoButtons($message));

            // Eigene Vorschläge des Coaches folgen der Antwort, mit Knöpfen.
            foreach ($message->actions ?? [] as $action) {
                if (($action['type'] ?? null) === 'proposal' && ($rec = SessionRecommendation::find($action['recommendation_id'] ?? 0))) {
                    SessionRecommendationObserver::send($rec);
                }
            }

            return;
        }

        if (! $user->push_notifications_enabled) {
            return;
        }

        try {
            app(WebPushService::class)->sendToUser(
                $user,
                ($user->coach?->name ?? 'Dein Coach') . ' 💬',
                mb_strimwidth(strip_tags($message->content), 0, 140, '…'),
                '/dashboard?coach=1',
            );
        } catch (\Throwable $e) {
            // Eine fehlgeschlagene Benachrichtigung darf die Nachricht selbst
            // nicht verhindern — sie steht bereits im Verlauf.
            Log::warning('Coach-Push fehlgeschlagen', [
                'message_id' => $message->id,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    /**
     * Was plan_change angewendet hat, steht unter der Antwort — aus der
     * Datenbank, nicht vom Modell (Stufe 2, 22.11.2026). Im Web-Chat zeigt
     * der Chat dieselben Zeilen als Systemzeilen.
     */
    public static function withReceipt(CoachMessage $message): string
    {
        $lines = collect($message->actions ?? [])
            ->filter(fn ($a) => in_array($a['type'] ?? null, ['plan_change', 'plan_undone', 'training_paused', 'training_resumed', 'event_updated', 'memory', 'memory_forgotten', 'workout_saved'], true))
            ->pluck('label')->filter();

        return $lines->isEmpty()
            ? $message->content
            : rtrim($message->content) . "\n\n" . $lines->map(fn ($l) => '✓ ' . $l)->implode("\n");
    }

    /**
     * „↩︎ Rückgängig“ unter einer Änderung (`cu:<Paket>`) und „Vergessen“
     * unter jedem neuen Eintrag im Gedächtnis (`cmf:<Eintrag>`, Stufe 3).
     */
    public static function undoButtons(CoachMessage $message): ?array
    {
        $actions = collect($message->actions ?? []);
        $row = [];

        if ($id = $actions->firstWhere('type', 'plan_change')['change_id'] ?? null) {
            $row[] = ['text' => '↩︎ Rückgängig', 'callback_data' => "cu:{$id}"];
        }
        foreach ($actions->where('type', 'memory')->pluck('memory_id')->filter()->take(2) as $memoryId) {
            $row[] = ['text' => 'Vergessen', 'callback_data' => "cmf:{$memoryId}"];
        }

        return $row ? [$row] : null;
    }

    /**
     * Die Antworten auf die Rückfrage nach einer Einheit als Knöpfe
     * (`rv:<Einheit>:<Nummer>`). Vorher kamen sie in Telegram gar nicht an —
     * die Frage stand da, antworten konnte man nur durch Tippen.
     *
     * @return array<int, array<int, array{text: string, callback_data: string}>>|null
     */
    public static function reviewButtons(CoachMessage $message): ?array
    {
        foreach ($message->actions ?? [] as $action) {
            if (($action['type'] ?? null) !== CoachMessage::ACTION_REVIEW_QUESTION) {
                continue;
            }

            $session = \App\Models\TrainingSession::find($action['session_id'] ?? 0);
            $options = $session?->review_options ?? [];
            if (! $options || $session->review_feedback) {
                return null;
            }

            $row = [];
            foreach (array_values($options) as $i => $option) {
                $row[] = ['text' => mb_substr((string) $option, 0, 40), 'callback_data' => "rv:{$session->id}:{$i}"];
            }

            // Mehr als zwei Antworten passen auf dem Telefon nicht nebeneinander.
            return array_chunk($row, 2);
        }

        return null;
    }
}
