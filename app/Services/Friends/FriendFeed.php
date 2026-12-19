<?php

namespace App\Services\Friends;

use App\Models\Cheer;
use App\Models\FriendSetting;
use App\Models\SessionComment;
use App\Models\SessionReaction;
use App\Models\TrainingSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Was Freunde voneinander sehen: die Timeline erledigter Einheiten, die
 * kommenden Einheiten (zum Anfeuern) und die Woche eines Freundes.
 *
 * Es gibt keine eigene Feed-Tabelle: die Timeline wird aus den Einheiten
 * gelesen, sonst stünden zwei Wahrheiten über denselben Lauf nebeneinander.
 * Was sichtbar ist, entscheidet {@see FriendVisibility}.
 */
class FriendFeed
{
    /** So weit reicht die Timeline zurück. */
    public const DAYS_BACK = 30;

    /** So weit reichen „kommende Einheiten“ voraus, auch bei ganzem Plan. */
    public const DAYS_AHEAD = 7;

    public function __construct(private Friends $friends, private FriendVisibility $visibility) {}

    /**
     * Erledigte Einheiten der Freunde und die eigenen, neueste zuerst.
     * Eigene, die nicht geteilt sind, stehen mit `shared = false` dabei —
     * nur der Athlet selbst sieht sie, und kann sie wieder teilen.
     *
     * @return list<array<string, mixed>>
     */
    public function timeline(User $viewer, int $limit = 40, ?Collection $only = null): array
    {
        $ids      = $only ?? $this->friends->ids($viewer)->push($viewer->id);
        $settings = $this->settingsFor($ids);

        $sessions = TrainingSession::query()
            ->with(['activity', 'user:id,name,avatar'])
            ->withCount('friendComments')
            ->whereIn('user_id', $ids)
            ->where('status', 'completed')
            ->where('type', '!=', 'rest')
            ->whereDate('planned_date', '>=', CarbonImmutable::today()->subDays(self::DAYS_BACK)->toDateString())
            ->orderByDesc('planned_date')
            ->orderByDesc('id')
            ->limit($limit * 4)
            ->get()
            ->filter(fn (TrainingSession $s) => $s->user_id === $viewer->id
                ? $this->visibility->shareable($s)
                : $this->visibility->shares($s, $settings[$s->user_id]))
            ->sortByDesc(fn (TrainingSession $s) => $this->at($s)->getTimestamp())
            ->take($limit)
            ->values();

        $reactions = SessionReaction::whereIn('training_session_id', $sessions->pluck('id'))->get()->groupBy('training_session_id');

        return $sessions
            ->map(fn (TrainingSession $s) => $this->card($s, $viewer, $settings[$s->user_id], $reactions->get($s->id) ?? collect()))
            ->all();
    }

    /**
     * Eine erledigte Einheit, wie ein Freund sie sieht.
     *
     * @return array<string, mixed>
     */
    public function card(TrainingSession $s, User $viewer, ?FriendSetting $owner = null, ?Collection $reactions = null): array
    {
        $owner     ??= $this->friends->settings($s->user_id);
        $reactions ??= $s->friendReactions()->get();
        $mine        = $s->user_id === $viewer->id;
        $activity    = $s->activity;

        $numbers = null;
        if ($mine || $owner->show_numbers) {
            $meters  = $activity?->distance ? (float) $activity->distance : ($s->distance_km ? (float) $s->distance_km * 1000 : null);
            $seconds = $activity ? (int) ($activity->moving_time ?: $activity->elapsed_time) : ($s->duration_min ? (int) $s->duration_min * 60 : null);
            $numbers = [
                'distance_m' => $meters ?: null,
                'seconds'    => $seconds ?: null,
                'pace_s'     => $s->isRun() && $meters >= 400 && $seconds ? (int) round($seconds / ($meters / 1000)) : null,
                'swim'       => in_array($s->sport_type, TrainingSession::SWIM_SPORTS, true),
            ];
        }

        $plannedKm = data_get($s->planned_snapshot, 'distance_km');

        return [
            'id'         => $s->id,
            'user'       => Friends::person($s->user),
            'mine'       => $mine,
            'shared'     => $this->visibility->shares($s, $owner),
            'date'       => $s->planned_date->toDateString(),
            'at'         => $this->at($s)->toIso8601String(),
            'type'       => $s->type,
            'label'      => self::label($s),
            'title'      => $s->title,
            'day_part'   => $s->dayPartLabel(),
            'unplanned'  => (bool) $s->was_unplanned,
            'numbers'    => $numbers,
            'planned_km' => $numbers && $plannedKm && $s->isRun() ? (float) $plannedKm : null,
            'feeling'    => $s->rating ? (int) $s->rating : null,
            'note'       => $s->friends_note,
            'reactions'  => [
                'total' => $reactions->count(),
                'kinds' => $reactions->countBy('kind')->sortDesc()->all(),
                'mine'  => $reactions->firstWhere('user_id', $viewer->id)?->kind,
            ],
            'comments'   => (int) ($s->friend_comments_count ?? $s->friendComments()->count()),
            // Paket B: über einen Treffpunkt zusammen gelaufen.
            'together'   => app(Meetups::class)->together($s, $viewer),
            'href'       => $mine && $s->activity_id ? route('activities.show', $s->activity_id) : null,
        ];
    }

    /**
     * Die Kommentare unter einer Einheit, älteste zuerst. Einen gemeldeten
     * Kommentar sieht der Meldende nicht mehr.
     *
     * @return list<array<string, mixed>>
     */
    public function comments(TrainingSession $s, User $viewer): array
    {
        return $s->friendComments()->with('user:id,name,avatar')->orderBy('id')->get()
            ->reject(fn (SessionComment $c) => $c->reported_by === $viewer->id)
            ->map(fn (SessionComment $c) => [
                'id'         => $c->id,
                'user'       => Friends::person($c->user),
                'body'       => $c->body,
                'at'         => $c->created_at->toIso8601String(),
                'mine'       => $c->user_id === $viewer->id,
                'can_delete' => $c->user_id === $viewer->id || $s->user_id === $viewer->id,
            ])->values()->all();
    }

    /**
     * Die nächste geplante Einheit jedes Freundes, der seinen Plan zeigt,
     * heute bis in sieben Tagen. Nächster Tag zuerst.
     *
     * @return list<array<string, mixed>>
     */
    public function upcoming(User $viewer): array
    {
        $today = CarbonImmutable::today();
        $cards = [];

        foreach ($this->friends->of($viewer) as $friend) {
            $next = $this->planned($friend, $viewer, $today, $today->addDays(self::DAYS_AHEAD))->first();
            if ($next) {
                $cards[] = $next;
            }
        }

        usort($cards, fn ($a, $b) => [$a['date'], $a['user']['first']] <=> [$b['date'], $b['user']['first']]);

        return $cards;
    }

    /**
     * Geplante Einheiten eines Freundes im Zeitraum, soweit er sie dem
     * Betrachter zeigt. Ohne Ruhetage, ohne Tempo.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function planned(User $owner, User $viewer, CarbonImmutable $from, CarbonImmutable $until): Collection
    {
        $window = $this->visibility->planWindow($owner, $viewer);
        if (! $window) {
            return collect();
        }
        $from  = $from->max($window['from']);
        $until = $window['until'] ? $until->min($window['until']) : $until;
        if ($from->gt($until)) {
            return collect();
        }

        $numbers = $this->friends->settings($owner)->show_numbers;
        $cheered = Cheer::where('from_user_id', $viewer->id)->where('to_user_id', $owner->id)
            ->whereDate('for_date', '>=', $from->toDateString())
            ->get()->keyBy(fn (Cheer $c) => $c->for_date->toDateString());
        $counts = Cheer::where('to_user_id', $owner->id)
            ->whereDate('for_date', '>=', $from->toDateString())
            ->get()->countBy(fn (Cheer $c) => $c->for_date->toDateString());

        return TrainingSession::currentFor($owner)
            ->where('status', 'planned')
            ->where('type', '!=', 'rest')
            ->whereDate('planned_date', '>=', $from->toDateString())
            ->whereDate('planned_date', '<=', $until->toDateString())
            ->orderBy('planned_date')->orderBy('sort_order')->orderBy('id')
            ->get()
            ->map(function (TrainingSession $s) use ($owner, $numbers, $cheered, $counts) {
                $date = $s->planned_date->toDateString();

                return [
                    'id'           => $s->id,
                    'user'         => Friends::person($owner),
                    'date'         => $date,
                    'type'         => $s->type,
                    'label'        => self::label($s),
                    'title'        => $s->title,
                    'day_part'     => $s->dayPartLabel(),
                    'duration_min' => $numbers && $s->duration_min ? (int) $s->duration_min : null,
                    'distance_km'  => $numbers && $s->distance_km && $s->isRun() ? (float) $s->distance_km : null,
                    'profile'      => self::profile($s),
                    'cheered'      => $cheered->has($date),
                    'cheer'        => $cheered->get($date)?->message,
                    'cheers'       => (int) ($counts[$date] ?? 0),
                ];
            });
    }

    /**
     * Die laufende Woche eines Freundes, Montag bis Sonntag: je Tag, was
     * der Betrachter sehen darf. Erledigtes nach den Regeln der Timeline,
     * Geplantes nur im freigegebenen Zeitraum.
     *
     * @return array{days: list<array<string, mixed>>, done: int, total: ?int}
     */
    public function week(User $owner, User $viewer): array
    {
        $today    = CarbonImmutable::today();
        $monday   = $today->startOfWeek();
        $sunday   = $monday->addDays(6);
        $settings = $this->friends->settings($owner);
        $plan     = $this->visibility->planWindow($owner, $viewer) !== null;

        $sessions = TrainingSession::currentFor($owner)->with('activity')
            ->whereDate('planned_date', '>=', $monday->toDateString())
            ->whereDate('planned_date', '<=', $sunday->toDateString())
            ->where('status', '!=', 'skipped')
            ->where('type', '!=', 'rest')
            ->orderBy('sort_order')->orderBy('id')
            ->get()
            ->groupBy(fn (TrainingSession $s) => $s->planned_date->toDateString());

        $days  = [];
        $done  = 0;
        $total = 0;
        for ($d = $monday; $d->lte($sunday); $d = $d->addDay()) {
            $date    = $d->toDateString();
            $visible = ($sessions->get($date) ?? collect())->filter(fn (TrainingSession $s) => $s->status === 'completed'
                ? $this->visibility->shares($s, $settings)
                : $plan && $this->visibility->showsPlanOn($owner, $viewer, $d));

            $lead   = $visible->first();
            $done  += $visible->where('status', 'completed')->count();
            $total += $visible->count();
            $days[] = [
                'date'  => $date,
                'today' => $d->equalTo($today),
                'type'  => $lead?->type,
                'label' => $lead ? self::short($lead) : null,
                'state' => match (true) {
                    ! $lead                        => 'empty',
                    $lead->status === 'completed'  => 'done',
                    $lead->status === 'missed'     => 'missed',
                    default                        => 'open',
                },
            ];
        }

        return ['days' => $days, 'done' => $done, 'total' => $plan ? $total : null];
    }

    /**
     * Wer mich heute anfeuert.
     *
     * @return array{people: list<array<string, mixed>>, line: string, quote: ?array{text: string, from: string}}|null
     */
    public function cheersToday(User $user): ?array
    {
        $cheers = Cheer::with('from:id,name,avatar')
            ->where('to_user_id', $user->id)
            ->whereDate('for_date', CarbonImmutable::today()->toDateString())
            ->orderBy('id')
            ->get()
            ->filter(fn (Cheer $c) => $c->from && $this->friends->areFriends($user, $c->from));

        if ($cheers->isEmpty()) {
            return null;
        }

        $names = $cheers->map(fn (Cheer $c) => Friends::first($c->from))->values();
        $quote = $cheers->first(fn (Cheer $c) => filled($c->message));

        return [
            'people' => $cheers->map(fn (Cheer $c) => Friends::person($c->from))->values()->all(),
            'line'   => self::names($names) . ($names->count() === 1 ? ' feuert dich an' : ' feuern dich an'),
            'quote'  => $quote ? ['text' => $quote->message, 'from' => Friends::first($quote->from)] : null,
        ];
    }

    /**
     * Der Block „Deine Freunde“ auf Heute: was Freunde zuletzt gemacht
     * haben und wen man als Nächstes anfeuern kann. Höchstens drei Karten.
     *
     * @return array<string, mixed>
     */
    public function today(User $user): array
    {
        $count = $this->friends->count($user);
        $done  = [];
        $next  = [];

        if ($count > 0) {
            $since = CarbonImmutable::today()->subDays(3)->toDateString();
            $done  = collect($this->timeline($user, 12))
                ->filter(fn ($c) => ! $c['mine'] && $c['date'] >= $since)
                ->take(2)->values()->all();
            $next  = collect($this->upcoming($user))
                ->reject(fn ($c) => $c['cheered'])
                ->take(3 - count($done) > 1 ? 2 : 1)->values()->all();
        }

        return [
            'count'  => $count,
            'unseen' => $this->unseen($user),
            'cheers' => $this->cheersToday($user),
            'meetups' => app(Meetups::class)->upcoming($user, 2),
            'crews'  => app(Crews::class)->today($user),
            'done'   => $done,
            'next'   => $next,
        ];
    }

    /**
     * Die Zahl am Freunde-Knopf: genau die Summe der Zeilen von {@see news()}
     * (Jan, 19.12.2026: „eine 2, und ich wusste nicht, wofür“). Sie zählt nur,
     * was eine Antwort von einem verlangt, keine Läufe der Freunde und keine
     * Reaktionen.
     */
    public function unseen(User $user): int
    {
        return (int) collect($this->news($user))->sum('count');
    }

    /**
     * „Neu für dich“ oben auf der Freunde-Seite: was die Zahl am Knopf zählt,
     * Zeile für Zeile, jede mit dem Weg dorthin, neueste zuerst.
     *
     * Bis zum nächsten Blick auf die Seite: Anfeuerungen und Kommentare an
     * die eigenen Einheiten. Bis man es erledigt hat: Einladungen zu Läufen
     * und Crews, Beitrittsanfragen an die eigene Crew, ungelesene Crew-Chats
     * (ohne stumme).
     *
     * @return list<array{kind:string, count:int, line:string, quote:?string, href:string, at:string, person:?array<string, mixed>}>
     */
    public function news(User $user): array
    {
        $since = $this->friends->settings($user)->seen_at ?? now()->subDays(7);
        $ids   = $this->friends->ids($user);
        $out   = [];

        // Anfeuern
        if ($ids->isNotEmpty()) {
            Cheer::with('from:id,name,avatar')->where('to_user_id', $user->id)->whereIn('from_user_id', $ids)
                ->where('created_at', '>', $since)->get()
                ->each(function (Cheer $c) use (&$out) {
                    if (! $c->from) {
                        return;
                    }
                    $day = CarbonImmutable::parse($c->for_date)->locale('de');
                    $when = $day->isToday() ? 'heute' : ($day->isTomorrow() ? 'morgen' : 'für ' . $day->isoFormat('dddd'));
                    $out[] = [
                        'kind'   => 'cheer',
                        'count'  => 1,
                        'line'   => Friends::first($c->from) . ' feuert dich ' . $when . ' an',
                        'quote'  => $c->message ?: null,
                        'href'   => route('friends.show', $c->from_user_id),
                        'at'     => $c->updated_at->toIso8601String(),
                        'person' => Friends::person($c->from),
                    ];
                });
        }

        // Kommentare an eigenen Einheiten, je Einheit eine Zeile
        $own = TrainingSession::where('user_id', $user->id)->where('status', 'completed')
            ->whereDate('planned_date', '>=', CarbonImmutable::today()->subDays(self::DAYS_BACK)->toDateString())
            ->pluck('id');
        if ($own->isNotEmpty()) {
            SessionComment::with(['user:id,name,avatar', 'session:id,type,sport_type,title'])
                ->whereIn('training_session_id', $own)->where('user_id', '!=', $user->id)
                ->where('created_at', '>', $since)
                ->where(fn ($q) => $q->whereNull('reported_by')->orWhere('reported_by', '!=', $user->id))
                ->orderBy('id')->get()
                ->filter(fn (SessionComment $c) => $c->user && $c->session)
                ->groupBy('training_session_id')
                ->each(function (Collection $comments) use (&$out) {
                    $last  = $comments->last();
                    $names = $comments->map(fn (SessionComment $c) => Friends::first($c->user));
                    $out[] = [
                        'kind'   => 'comment',
                        'count'  => $comments->count(),
                        'line'   => self::names($names) . ' ' . ($names->unique()->count() === 1 ? 'hat' : 'haben') . ' deine Einheit „' . self::label($last->session) . '“ kommentiert',
                        'quote'  => $last->body,
                        'href'   => route('friends.index', ['einheit' => $last->training_session_id]),
                        'at'     => $last->created_at->toIso8601String(),
                        'person' => Friends::person($last->user),
                    ];
                });
        }

        // Einladungen zu gemeinsamen Läufen
        \App\Models\MeetupParticipant::with('meetup.host:id,name,avatar')
            ->where('user_id', $user->id)->where('answer', 'invited')->where('invited', true)
            ->whereHas('meetup', fn ($q) => $q->whereNull('cancelled_at')->where('starts_at', '>', now()))
            ->get()
            ->each(function ($p) use (&$out) {
                $m = $p->meetup;
                $out[] = [
                    'kind'   => 'meetup',
                    'count'  => 1,
                    'line'   => ($m->host ? Friends::first($m->host) : 'Jemand') . ' lädt dich zum Laufen ein: ' . Meetups::when($m),
                    'quote'  => $m->place_name,
                    'href'   => route('friends.meetups.show', $m->id),
                    'at'     => $p->created_at->toIso8601String(),
                    'person' => $m->host ? Friends::person($m->host) : null,
                ];
            });

        // Crews: Einladungen, Anfragen an die eigene Crew, ungelesene Chats
        $chat = app(CrewChat::class);
        \App\Models\CrewMember::with(['crew.founder:id,name,avatar', 'inviter:id,name,avatar'])
            ->where('user_id', $user->id)->get()
            ->filter(fn ($m) => $m->crew)
            ->each(function ($m) use (&$out, $user, $chat) {
                $crew = $m->crew;
                if ($m->status === \App\Models\CrewMember::INVITED) {
                    $by = $m->inviter ?? $crew->founder;
                    $out[] = [
                        'kind'   => 'crew_invite',
                        'count'  => 1,
                        'line'   => ($by ? Friends::first($by) . ' lädt dich in die Crew „' : 'Einladung in die Crew „') . $crew->name . '“' . ($by ? ' ein' : ''),
                        'quote'  => null,
                        'href'   => route('friends.index', ['tab' => 'crew']),
                        'at'     => $m->updated_at->toIso8601String(),
                        'person' => $by ? Friends::person($by) : null,
                    ];

                    return;
                }
                if ($m->status !== \App\Models\CrewMember::ACTIVE) {
                    return;
                }
                if ($crew->isFounder($user)) {
                    $asks = \App\Models\CrewMember::with('user:id,name,avatar')->where('crew_id', $crew->id)
                        ->where('status', \App\Models\CrewMember::REQUESTED)->orderBy('id')->get()->filter(fn ($r) => $r->user);
                    if ($asks->isNotEmpty()) {
                        $names = $asks->map(fn ($r) => Friends::first($r->user));
                        $out[] = [
                            'kind'   => 'crew_request',
                            'count'  => $asks->count(),
                            'line'   => self::names($names) . ' ' . ($asks->count() === 1 ? 'möchte' : 'möchten') . ' in deine Crew „' . $crew->name . '“',
                            'quote'  => null,
                            'href'   => route('friends.crews.manage', $crew->id),
                            'at'     => $asks->last()->updated_at->toIso8601String(),
                            'person' => Friends::person($asks->last()->user),
                        ];
                    }
                }
                if (! $m->chat_muted && ($n = $chat->unread($crew, $user, $m)) > 0) {
                    $last = $chat->summary($crew, $user)['last'];
                    $out[] = [
                        'kind'   => 'crew_chat',
                        'count'  => $n,
                        'line'   => ($n === 1 ? 'Eine neue Nachricht' : "{$n} neue Nachrichten") . ' in „' . $crew->name . '“',
                        'quote'  => $last ? $last['author']['first'] . ': ' . $last['text'] : null,
                        'href'   => route('friends.crews.show', ['crew' => $crew->id, 'tab' => 'chat']),
                        'at'     => $last['at'] ?? now()->toIso8601String(),
                        'person' => null,
                    ];
                }
            });

        usort($out, fn ($a, $b) => strcmp($b['at'], $a['at']));

        return $out;
    }

    public function markSeen(User $user): void
    {
        $this->friends->settings($user)->update(['seen_at' => now()]);
    }

    /** „Lena“, „Lena und Tim“, „Lena, Tim und 2 weitere“. */
    public static function names(Collection $names): string
    {
        $names = $names->unique()->values();

        return match (true) {
            $names->count() <= 1 => (string) $names->first(),
            $names->count() === 2 => $names[0] . ' und ' . $names[1],
            $names->count() === 3 => "{$names[0]}, {$names[1]} und {$names[2]}",
            default => "{$names[0]}, {$names[1]} und " . ($names->count() - 2) . ' weitere',
        };
    }

    /** Typ im Klartext; bei Alternativtraining die Sportart. */
    public static function label(TrainingSession $s): string
    {
        if ($s->type === 'cross_training' || ($s->sport_type !== null && ! $s->isRun() && ! in_array($s->type, ['strength', 'core', 'mobility'], true))) {
            return $s->sportLabel();
        }

        return TrainingSession::TYPE_LABELS[$s->type] ?? 'Training';
    }

    /** Ein Wort für die Wochenleiste. */
    private static function short(TrainingSession $s): string
    {
        return match (true) {
            $s->type === 'cross_training'                       => $s->sportLabel(),
            $s->type === 'easy_run'                             => 'Locker',
            $s->type === 'long_run'                             => 'Lang',
            $s->type === 'tempo_run'                            => 'Tempo',
            $s->type === 'interval'                             => 'Intervall',
            $s->type === 'race_prep'                            => 'Rennen',
            in_array($s->type, ['strength', 'core'], true)      => 'Kraft',
            $s->type === 'mobility'                             => 'Mobil',
            default                                             => 'Lauf',
        };
    }

    /**
     * Der Ablauf für das Höhenprofil: Dauer, Strecke und Zone, nie ein Tempo.
     *
     * @return list<array<string, mixed>>|null
     */
    private static function profile(TrainingSession $s): ?array
    {
        if (! is_array($s->steps) || $s->steps === [] || ! $s->isRun()) {
            return null;
        }

        return collect($s->steps)->map(fn ($step) => array_filter([
            'type'         => $step['type'] ?? null,
            'duration_min' => $step['duration_min'] ?? null,
            'distance_m'   => $step['distance_m'] ?? null,
            'zone'         => $step['zone'] ?? null,
            'repetitions'  => $step['repetitions'] ?? null,
            'open'         => $step['open'] ?? null,
        ], fn ($v) => $v !== null))->values()->all();
    }

    /** Wann die Einheit stattfand: Start der Aktivität, sonst der Plantag. */
    private function at(TrainingSession $s): CarbonImmutable
    {
        return $s->activity?->start_date
            ? CarbonImmutable::parse($s->activity->start_date)
            : CarbonImmutable::parse($s->planned_date)->setTime(12, 0);
    }

    /** @return array<int, FriendSetting> */
    private function settingsFor(Collection $ids): array
    {
        $found = FriendSetting::whereIn('user_id', $ids)->get()->keyBy('user_id');

        return $ids->mapWithKeys(fn ($id) => [$id => $found->get($id) ?? new FriendSetting(['user_id' => $id])])->all();
    }
}
