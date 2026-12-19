<?php

namespace App\Http\Controllers;

use App\Jobs\CoachReplyJob;
use App\Models\CoachMessage;
use App\Services\AI\CoachChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CoachChatController extends Controller
{
    public function __construct(protected CoachChatService $chat) {}

    /** Wie viele Nachrichten der Chat beim Oeffnen zeigt. */
    private const HISTORY_LIMIT = 50;

    public function messages(Request $request): JsonResponse
    {
        // Erst die neuesten holen, dann fuer die Anzeige umdrehen.
        //
        // Vorher stand hier orderBy('created_at') aufsteigend mit demselben
        // Limit — das liefert die AELTESTEN fuenfzig. Wer laenger dabei ist,
        // sah beim Oeffnen deshalb immer denselben Verlauf von vor Monaten,
        // waehrend alles Neue zwar gespeichert, aber nie angezeigt wurde.
        $messages = CoachMessage::where('user_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::HISTORY_LIMIT)
            ->get(['role', 'content', 'kind', 'actions', 'created_at'])
            ->reverse()
            ->values();

        $messages = self::withProposalStatus($messages->map(fn ($m) => [
            'role'       => $m->role,
            // Aus Telegram gesprochen: die Abschrift, mit Mikrofon davor.
            'content'    => $m->kind === CoachMessage::KIND_VOICE ? '🎤 ' . $m->content : $m->content,
            'actions'    => $m->actions ?? [],
            'created_at' => $m->created_at,
        ])->all());

        return response()->json([
            'messages' => $messages,
            // Der Kopf führt zur Seite „Was der Coach sich merkt“. Bleibt true,
            // damit eine noch offene Seite mit altem JS den Eintrag zeigt.
            'memory'   => true,
        ]);
    }

    /**
     * Ein Vorschlag des Coaches steht im Verlauf mit seinem heutigen Stand —
     * angenommen, abgelehnt oder noch offen. Sonst böte der Chat nach dem
     * Neuladen Knöpfe für etwas an, das längst entschieden ist.
     */
    private static function withProposalStatus(array $messages): array
    {
        $ids = collect($messages)->flatMap(fn ($m) => collect($m['actions'] ?? [])
            ->where('type', 'proposal')->pluck('recommendation_id'))->filter()->unique();
        $changeIds = collect($messages)->flatMap(fn ($m) => collect($m['actions'] ?? [])
            ->where('type', 'plan_change')->pluck('change_id'))->filter()->unique();

        $memoryIds = collect($messages)->flatMap(fn ($m) => collect($m['actions'] ?? [])
            ->where('type', 'memory')->pluck('memory_id'))->filter()->unique();

        if ($ids->isEmpty() && $changeIds->isEmpty() && $memoryIds->isEmpty()) {
            return $messages;
        }

        // Ob ein gemerkter Eintrag noch steht — sonst kein „Vergessen“ mehr.
        $memories = \App\Models\MemoryEntry::whereIn('id', $memoryIds)->whereNull('replaced_by')->pluck('id')->flip();

        $status = \App\Models\SessionRecommendation::whereIn('id', $ids)->pluck('status', 'id');
        // Ob sich eine Änderung noch zurücknehmen lässt — der Knopf steht nur dann.
        $changes = \App\Models\CoachChange::whereIn('id', $changeIds)->get()->keyBy('id');

        return array_map(function ($m) use ($status, $changes, $memories) {
            $m['actions'] = array_map(function ($a) use ($status, $changes, $memories) {
                if (($a['type'] ?? null) === 'proposal') {
                    $a['status'] = $status[$a['recommendation_id'] ?? 0] ?? \App\Models\SessionRecommendation::STATUS_EXPIRED;
                }
                if (($a['type'] ?? null) === 'plan_change' && ($c = $changes[$a['change_id'] ?? 0] ?? null)) {
                    $a['undone']   = (bool) $c->undone_at;
                    $a['undoable'] = ! $c->undoBlocker();
                }
                if (($a['type'] ?? null) === 'memory' && ! empty($a['memory_id'])) {
                    $a['forgotten'] = ! isset($memories[$a['memory_id']]);
                }

                return $a;
            }, $m['actions'] ?? []);

            return $m;
        }, $messages);
    }

    /**
     * Eine Änderung des Coaches zurücknehmen (Knopf „Rückgängig“ im Chat).
     */
    public function undoChange(Request $request, \App\Models\CoachChange $change): JsonResponse
    {
        abort_unless($change->user_id === $request->user()->id, 404);

        if ($blocker = $change->undoBlocker()) {
            return response()->json(['ok' => false, 'message' => $blocker], 422);
        }
        $change->undo();

        return response()->json(['ok' => true, 'message' => 'Zurückgenommen — der Plan steht wieder wie vorher.']);
    }

    /**
     * Den Gespraechsverlauf loeschen.
     *
     * Bewusst getrennt vom Gemerkten: der Verlauf ist die Unterhaltung, die
     * Notizen sind das, was der Coach ueber den Athleten gelernt hat. Wer
     * aufraeumen will, meint fast immer nur das Erste.
     */
    public function destroyMessages(Request $request): JsonResponse
    {
        $deleted = CoachMessage::where('user_id', $request->user()->id)->delete();

        return response()->json(['success' => true, 'deleted' => $deleted]);
    }

    /** Das Gemerkte loeschen — der Coach vergisst, was er ueber dich weiss. */
    public function destroyNotes(Request $request): JsonResponse
    {
        \App\Services\Coach\CoachMemory::forgetAll($request->user());

        return response()->json(['success' => true]);
    }

    /**
     * Eine Nachricht an den Coach. Die Antwort entsteht in der Queue
     * ({@see CoachReplyJob}); der Chat fragt mit {@see reply()} nach.
     *
     * Vorher lief der ganze Modellaufruf samt Werkzeugen hier im Request —
     * bei einem einzigen Web-Prozess stand solange die ganze Seite.
     */
    public function send(Request $request): JsonResponse
    {
        $request->validate(['message' => 'required|string|max:2000']);

        $user = $request->user();

        $this->chat->forUser($user->id);
        if ($this->chat->isRateLimited()) {
            return response()->json(['error' => 'rate_limited', 'message' => 'Tageslimit erreicht.'], 429);
        }

        $question = CoachMessage::create([
            'user_id' => $user->id,
            'role'    => 'user',
            'content' => trim($request->message),
            'channel' => CoachMessage::CHANNEL_WEB,
        ]);

        CoachReplyJob::dispatch($question->id);

        return response()->json(['pending' => true, 'message_id' => $question->id], 202);
    }

    /** Ist die Antwort auf diese Nachricht schon da? */
    public function reply(Request $request, CoachMessage $message): JsonResponse
    {
        abort_unless($message->user_id === $request->user()->id, 403);

        $reply = CoachMessage::where('reply_to_id', $message->id)->first();

        if (! $reply) {
            return response()->json(['pending' => true]);
        }

        return response()->json([
            'pending'       => false,
            'response'      => $reply->content,
            'actions_taken' => self::withProposalStatus([['actions' => $reply->actions ?? []]])[0]['actions'],
            'timestamp'     => $reply->created_at?->toIso8601String(),
        ]);
    }
}
