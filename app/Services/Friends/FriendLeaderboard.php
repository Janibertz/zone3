<?php

namespace App\Services\Friends;

use App\Models\Activity;
use App\Models\BestEffort;
use App\Models\FriendSetting;
use App\Models\TrainingSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Bestenlisten unter Freunden (Paket A, Jan 09.12.2026).
 *
 * Die Hauptliste ist **Plantreue**: wer seinen eigenen Plan am treuesten
 * läuft. Tempo zählt dort nicht, also steht ein Einsteiger neben einem
 * 3-Stunden-Marathonläufer. Daneben Bewegung (Trainingszeit im Monat) und
 * Bestzeiten. Jede Liste gilt für den laufenden Monat und beginnt am Ersten
 * neu; Bestzeiten sind die besten Zeiten überhaupt.
 *
 * In den Listen steht nur, wer mitmacht (`in_leaderboard`, Vorgabe an).
 */
class FriendLeaderboard
{
    /** So viele Planeinheiten braucht es im Monat für einen Rang. */
    public const MIN_PLANNED = 3;

    /** „Neu dabei“: der erste Plan ist höchstens so viele Tage alt. */
    public const NEW_DAYS = 30;

    public const DISTANCES = ['5k' => '5 km', '10k' => '10 km', 'half' => 'Halbmarathon'];

    private const ILLNESS = '/krank|verletz|erk(ä|ae)lt|grippe|fieber|\bop\b|operation|corona|covid|infekt/iu';

    public function __construct(private Friends $friends) {}

    /**
     * @return array{month: string, joined: bool, adherence: list<array>, movement: list<array>, bests: array<string, list<array>>}
     */
    public function for(User $viewer): array
    {
        $people = $this->participants($viewer);
        $today  = CarbonImmutable::today();

        return [
            'month'     => $today->locale('de')->isoFormat('MMMM'),
            'joined'    => $people->contains('id', $viewer->id),
            'adherence' => $this->adherence($people, $viewer, $today),
            'movement'  => $this->movement($people, $viewer, $today),
            'bests'     => $this->bests($people, $viewer),
        ];
    }

    /** Der Athlet und seine Freunde, soweit sie mitmachen. */
    private function participants(User $viewer): Collection
    {
        $ids = $this->friends->ids($viewer)->push($viewer->id);
        $out = FriendSetting::whereIn('user_id', $ids)->where('in_leaderboard', false)->pluck('user_id');

        return User::with('runnerProfile')->whereIn('id', $ids->diff($out))->get();
    }

    /**
     * Plantreue: erledigte von den Planeinheiten des Monats bis heute.
     *
     * Nicht gezählt: Ruhetage, ungeplante Zusatzeinheiten, was in einer
     * Trainingspause oder wegen Krankheit ausfiel, und die noch offene
     * Einheit von heute. Verpasst und bewusst ausgelassen zählen als nicht
     * gelaufen.
     *
     * @return list<array<string, mixed>>
     */
    private function adherence(Collection $people, User $viewer, CarbonImmutable $today): array
    {
        $sessions = TrainingSession::whereIn('user_id', $people->pluck('id'))
            ->where('type', '!=', 'rest')
            ->where('was_unplanned', false)
            ->whereIn('status', ['completed', 'skipped', TrainingSession::STATUS_MISSED])
            ->whereDate('planned_date', '>=', $today->startOfMonth()->toDateString())
            ->whereDate('planned_date', '<=', $today->toDateString())
            ->get(['id', 'user_id', 'planned_date', 'status', 'skip_reason'])
            ->groupBy('user_id');

        $rows = $people->map(function (User $u) use ($sessions, $viewer) {
            $pause   = $u->runnerProfile?->pauseSpan();
            $counted = ($sessions->get($u->id) ?? collect())->reject(fn (TrainingSession $s) => $s->status === 'skipped' && (
                ($pause && $s->planned_date->betweenIncluded($pause['from'], $pause['until']))
                || ($s->skip_reason && preg_match(self::ILLNESS, $s->skip_reason))
            ));
            $done  = $counted->where('status', 'completed')->count();
            $total = $counted->count();

            return $this->row($u, $viewer) + [
                'done'   => $done,
                'total'  => $total,
                'pct'    => $total >= self::MIN_PLANNED ? (int) round($done / $total * 100) : null,
                'new'    => $u->first_plan_at !== null && CarbonImmutable::parse($u->first_plan_at)->gt(now()->subDays(self::NEW_DAYS)),
            ];
        });

        return $this->ranked(
            $rows->sortBy([['pct', 'desc'], ['done', 'desc'], ['name', 'asc']])->values(),
            fn ($r) => $r['pct'],
        );
    }

    /**
     * Bewegung: Trainingszeit im Monat, jede Sportart, ohne Alltag.
     *
     * @return list<array<string, mixed>>
     */
    private function movement(Collection $people, User $viewer, CarbonImmutable $today): array
    {
        $seconds = Activity::whereIn('user_id', $people->pluck('id'))
            ->where('start_date', '>=', $today->startOfMonth())
            ->get(['id', 'user_id', 'type', 'distance', 'moving_time', 'elapsed_time'])
            ->reject(fn (Activity $a) => $a->isEveryday())
            ->groupBy('user_id')
            ->map(fn ($list) => ['seconds' => (int) $list->sum(fn (Activity $a) => $a->moving_time ?: $a->elapsed_time), 'count' => $list->count()]);

        $rows = $people->map(fn (User $u) => $this->row($u, $viewer) + [
            'seconds' => $seconds[$u->id]['seconds'] ?? 0,
            'count'   => $seconds[$u->id]['count'] ?? 0,
        ]);

        return $this->ranked(
            $rows->sortBy([['seconds', 'desc'], ['name', 'asc']])->values(),
            fn ($r) => $r['seconds'] > 0 ? $r['seconds'] : null,
        );
    }

    /**
     * Bestzeiten je Distanz. Nur von Freunden, die ihre Zahlen zeigen.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function bests(Collection $people, User $viewer): array
    {
        $hidden = FriendSetting::whereIn('user_id', $people->pluck('id'))->where('show_numbers', false)->pluck('user_id')
            ->reject(fn ($id) => (int) $id === $viewer->id);
        $shown  = $people->reject(fn (User $u) => $hidden->contains($u->id));

        $efforts = BestEffort::whereIn('user_id', $shown->pluck('id'))
            ->whereIn('distance_key', array_keys(self::DISTANCES))
            ->orderBy('elapsed_time')
            ->get(['user_id', 'distance_key', 'elapsed_time', 'achieved_at'])
            ->groupBy('distance_key');

        $out = [];
        foreach (array_keys(self::DISTANCES) as $key) {
            $best = ($efforts->get($key) ?? collect())->unique('user_id')->keyBy('user_id');
            $rows = $shown->filter(fn (User $u) => $best->has($u->id))->map(fn (User $u) => $this->row($u, $viewer) + [
                'seconds' => (int) $best[$u->id]->elapsed_time,
                'on'      => $best[$u->id]->achieved_at ? CarbonImmutable::parse($best[$u->id]->achieved_at)->toDateString() : null,
            ]);
            $out[$key] = $this->ranked($rows->sortBy([['seconds', 'asc'], ['name', 'asc']])->values(), fn ($r) => -$r['seconds']);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function row(User $u, User $viewer): array
    {
        return Friends::person($u) + ['me' => $u->id === $viewer->id];
    }

    /**
     * Ränge vergeben: gleicher Wert, gleicher Rang; ohne Wert kein Rang.
     *
     * @return list<array<string, mixed>>
     */
    private function ranked(Collection $rows, callable $value): array
    {
        $rank = 0;
        $last = null;

        return $rows->values()->map(function ($row, $i) use (&$rank, &$last, $value) {
            $v = $value($row);
            if ($v === null) {
                return $row + ['rank' => null];
            }
            if ($v !== $last) {
                $rank = $i + 1;
                $last = $v;
            }

            return $row + ['rank' => $rank];
        })->all();
    }
}
