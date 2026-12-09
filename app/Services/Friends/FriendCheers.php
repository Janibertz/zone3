<?php

namespace App\Services\Friends;

use App\Models\Cheer;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Admin\AdminPushService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Anfeuern: vorher statt nachher (Paket A, Jan 09.12.2026).
 *
 * Ein Freund feuert für einen Tag an, an dem er eine geplante Einheit sieht.
 * Die Nachricht kommt **am Morgen der Einheit** an (`friends:deliver-cheers`),
 * für heute sofort, und steht dann auf Heute im Aufmacher. Höchstens einmal
 * je Freund und Tag; ein zweites Mal ändert nur den Satz.
 */
class FriendCheers
{
    public function __construct(
        private Friends $friends,
        private FriendVisibility $visibility,
        private AdminPushService $messages,
    ) {}

    /** Die geplante Einheit, die `$from` bei `$to` an dem Tag anfeuern darf, oder null. */
    public function target(User $from, User $to, CarbonImmutable $day): ?TrainingSession
    {
        if ($day->lt(CarbonImmutable::today())
            || ! $this->friends->areFriends($from, $to)
            || ! $this->visibility->showsPlanOn($to, $from, $day)) {
            return null;
        }

        return TrainingSession::currentFor($to)
            ->where('status', 'planned')
            ->where('type', '!=', 'rest')
            ->whereDate('planned_date', $day->toDateString())
            ->orderBy('sort_order')->orderBy('id')
            ->first();
    }

    public function cheer(User $from, User $to, CarbonImmutable $day, ?string $message): ?Cheer
    {
        $session = $this->target($from, $to, $day);
        if (! $session) {
            return null;
        }

        $cheer = Cheer::whereDate('for_date', $day->toDateString())
            ->where('from_user_id', $from->id)->where('to_user_id', $to->id)->first()
            ?? new Cheer(['from_user_id' => $from->id, 'to_user_id' => $to->id, 'for_date' => $day->toDateString()]);

        $cheer->fill([
            'session_title' => $session->titleWithDayPart(),
            'message'       => filled($message) ? Str::limit(trim($message), Cheer::MAX, '') : $cheer->message,
        ])->save();

        if ($day->isToday() && ! $cheer->delivered_at) {
            $this->deliver($to, collect([$cheer]));
        }

        return $cheer;
    }

    /**
     * Die Zusagen für heute zustellen: eine Nachricht je Athlet. Steht an
     * dem Tag nichts mehr an, kommt keine Nachricht.
     *
     * @return int zugestellte Nachrichten
     */
    public function deliverToday(): int
    {
        $today = CarbonImmutable::today();
        $sent  = 0;

        Cheer::with(['from:id,name', 'to'])
            ->whereNull('delivered_at')
            ->whereDate('for_date', $today->toDateString())
            ->orderBy('id')
            ->get()
            ->groupBy('to_user_id')
            ->each(function ($cheers) use (&$sent, $today) {
                $to = $cheers->first()->to;
                $stillOn = $to && $to->hasFriends() && TrainingSession::currentFor($to)
                    ->where('status', 'planned')->where('type', '!=', 'rest')
                    ->whereDate('planned_date', $today->toDateString())->exists();

                if ($stillOn) {
                    $sent += $this->deliver($to, $cheers) ? 1 : 0;
                } else {
                    Cheer::whereIn('id', $cheers->pluck('id'))->update(['delivered_at' => now()]);
                }
            });

        return $sent;
    }

    private function deliver(User $to, $cheers): bool
    {
        $cheers = $cheers->filter(fn (Cheer $c) => $c->from && $this->friends->areFriends($to, $c->from));
        Cheer::whereIn('id', $cheers->pluck('id'))->update(['delivered_at' => now()]);
        if ($cheers->isEmpty()) {
            return false;
        }

        $names = $cheers->map(fn (Cheer $c) => Friends::first($c->from));
        $quote = $cheers->first(fn (Cheer $c) => filled($c->message));
        $title = FriendFeed::names($names) . ($names->unique()->count() === 1 ? ' feuert dich an' : ' feuern dich an');
        $body  = $quote
            ? "„{$quote->message}“" . ($names->unique()->count() > 1 ? ' (' . Friends::first($quote->from) . ')' : '')
            : 'Heute: ' . ($cheers->first()->session_title ?: 'deine Einheit') . '.';

        return $this->messages->notify($to, $title, $body, '/dashboard') !== null;
    }
}
