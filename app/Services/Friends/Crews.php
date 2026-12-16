<?php

namespace App\Services\Friends;

use App\Models\Crew;
use App\Models\CrewMember;
use App\Models\CrewWeek;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Admin\AdminPushService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Freunde, Paket C (Jan, 11.12.2026): die Crew.
 *
 * Eine Crew ist eine feste Gruppe aus Freunden mit Namen, 3 bis 12 Leute.
 * Ihr Wochenziel ist **gemeinsame Plantreue**: erledigte von allen
 * Planeinheiten der Mitglieder, Montag bis Sonntag. Tempo und Kilometer
 * zählen nicht. Zone3 schlägt das Ziel jede Woche vor, der Gründer kann es
 * bis Montagabend ändern.
 *
 * Diese Klasse ist die eine Stelle für Gründen, Einladen, Anfragen,
 * Entfernen, die Rechnung der Woche und alles, was die Seiten bekommen.
 *
 * Was die Crew voneinander sieht: Vorname, Bild und **wie viele**
 * Planeinheiten der Woche erledigt sind. Nie Tagesform, Puls, Tempo oder
 * den Grund einer Pause — wer pausiert oder keinen Plan hat, zählt in der
 * Woche einfach nicht mit. Die nächste Einheit eines Mitglieds (und
 * „Anfeuern“) sieht nur, wem das Mitglied als Freund seinen Plan zeigt
 * ({@see FriendVisibility}).
 */
class Crews
{
    public const MIN = 3;
    public const MAX = 12;

    public const TARGET_MIN     = 50;
    public const TARGET_MAX     = 100;
    public const TARGET_STEP    = 5;
    public const TARGET_DEFAULT = 80;

    /** Ein Vorschlag bleibt in diesem Rahmen: erreichbar, aber kein Selbstläufer. */
    private const SUGGEST_MIN = 60;
    private const SUGGEST_MAX = 95;

    /** So viele Wochen zurück liest der Vorschlag, und ab so vielen Einheiten gilt er. */
    private const SUGGEST_WEEKS   = 4;
    private const SUGGEST_MIN_SESSIONS = 6;

    /** So viele abgeschlossene Wochen zeigt die Crew-Seite. */
    public const HISTORY = 6;

    /** Am Sonntag ab dieser Stunde schließt eine entschiedene Woche. */
    public const CLOSE_HOUR = 20;

    public const NAME_MAX = 40;

    private const ILLNESS = '/krank|verletz|erk(ä|ae)lt|grippe|fieber|\bop\b|operation|corona|covid|infekt/iu';

    public function __construct(
        private Friends $friends,
        private FriendVisibility $visibility,
        private AdminPushService $messages,
    ) {}

    // ── Gründen, einladen, beitreten ────────────────────────────────────

    /**
     * Eine Crew gründen: der Gründer ist dabei, die gewählten Freunde
     * bekommen eine Einladung.
     *
     * @param  list<int>  $friendIds
     */
    public function create(User $founder, string $name, array $friendIds, int $target): ?Crew
    {
        $mine    = $this->friends->ids($founder);
        $invited = User::whereIn('id', collect($friendIds)->map(fn ($id) => (int) $id)->unique()->intersect($mine))->get()
            ->filter(fn (User $u) => $u->hasFriends());

        if ($invited->count() < self::MIN - 1 || $invited->count() > self::MAX - 1) {
            return null;
        }

        $crew = DB::transaction(function () use ($founder, $name, $invited, $target) {
            $crew = Crew::create(['founder_id' => $founder->id, 'name' => trim($name)]);
            CrewMember::create(['crew_id' => $crew->id, 'user_id' => $founder->id, 'status' => CrewMember::ACTIVE, 'joined_at' => now()]);
            foreach ($invited as $friend) {
                CrewMember::create(['crew_id' => $crew->id, 'user_id' => $friend->id, 'status' => CrewMember::INVITED, 'invited_by' => $founder->id]);
            }
            CrewWeek::create([
                'crew_id'       => $crew->id,
                'week_start'    => CarbonImmutable::today()->startOfWeek()->toDateString(),
                'suggested_pct' => $this->suggestFor(collect([$founder->id])),
                'target_pct'    => self::clampTarget($target),
            ]);

            return $crew;
        });

        foreach ($invited as $friend) {
            $this->tellInvited($crew, $founder, $friend);
        }

        return $crew;
    }

    /** Der Gründer lädt einen Freund ein. Hat der schon angefragt, ist er damit dabei. */
    public function invite(Crew $crew, User $founder, User $friend): bool
    {
        if (! $crew->isFounder($founder) || ! $friend->hasFriends() || ! $this->friends->areFriends($founder, $friend)) {
            return false;
        }
        $row = CrewMember::where('crew_id', $crew->id)->where('user_id', $friend->id)->first();
        if ($row?->status === CrewMember::REQUESTED) {
            return $this->approve($crew, $founder, $friend);
        }
        if ($row || $this->seats($crew) <= 0) {
            return false;
        }

        CrewMember::create(['crew_id' => $crew->id, 'user_id' => $friend->id, 'status' => CrewMember::INVITED, 'invited_by' => $founder->id]);
        $this->tellInvited($crew, $founder, $friend);

        return true;
    }

    /** Die Einladung annehmen. */
    public function accept(Crew $crew, User $user): bool
    {
        $row = $this->row($crew, $user, CrewMember::INVITED);
        if (! $row || $this->activeCount($crew) >= self::MAX) {
            return false;
        }
        $row->update(['status' => CrewMember::ACTIVE, 'joined_at' => now()]);
        app(CrewChat::class)->joined($crew, $user);

        if ($crew->founder && $crew->founder_id !== $user->id) {
            $this->say($crew->founder, $crew->name, Friends::first($user) . ' ist jetzt in deiner Crew.', $this->url($crew));
        }

        return true;
    }

    /** Die Einladung ablehnen oder (als Gründer) zurückziehen. */
    public function decline(Crew $crew, User $user): bool
    {
        return (bool) $this->row($crew, $user, CrewMember::INVITED)?->delete();
    }

    /**
     * Anfragen: geht bei Crews, in denen ein Freund Mitglied ist. Der
     * Gründer nimmt an oder lehnt ab.
     */
    public function request(Crew $crew, User $user): bool
    {
        if (! $this->mayRequest($crew, $user)) {
            return false;
        }
        CrewMember::create(['crew_id' => $crew->id, 'user_id' => $user->id, 'status' => CrewMember::REQUESTED]);

        if ($crew->founder) {
            $this->say($crew->founder, $crew->name, Friends::first($user) . ' möchte deiner Crew beitreten.', route('friends.crews.manage', $crew, false));
        }

        return true;
    }

    public function withdraw(Crew $crew, User $user): bool
    {
        return (bool) $this->row($crew, $user, CrewMember::REQUESTED)?->delete();
    }

    /** Der Gründer nimmt eine Anfrage an. */
    public function approve(Crew $crew, User $founder, User $user): bool
    {
        $row = $this->row($crew, $user, CrewMember::REQUESTED);
        if (! $crew->isFounder($founder) || ! $row || $this->activeCount($crew) >= self::MAX) {
            return false;
        }
        $row->update(['status' => CrewMember::ACTIVE, 'joined_at' => now()]);
        app(CrewChat::class)->joined($crew, $user);
        $this->say($user, $crew->name, 'Du bist jetzt in der Crew.', $this->url($crew));

        return true;
    }

    /** Der Gründer lehnt eine Anfrage ab. Ohne Nachricht. */
    public function reject(Crew $crew, User $founder, User $user): bool
    {
        return $crew->isFounder($founder) && (bool) $this->row($crew, $user, CrewMember::REQUESTED)?->delete();
    }

    /** Der Gründer entfernt ein Mitglied. Sich selbst nicht: dafür löst er die Crew auf. */
    public function remove(Crew $crew, User $founder, User $user): bool
    {
        if (! $crew->isFounder($founder) || $crew->isFounder($user)) {
            return false;
        }

        return $this->drop($crew, $user);
    }

    /** Ein Mitglied verlässt die Crew. */
    public function leave(Crew $crew, User $user): bool
    {
        if ($crew->isFounder($user)) {
            return false;
        }

        return $this->drop($crew, $user);
    }

    /**
     * Wer geht oder entfernt wird, nimmt seine Chat-Nachrichten mit: so
     * steht es in /privacy („dann sieht sie nichts mehr von dir“).
     */
    private function drop(Crew $crew, User $user): bool
    {
        $gone = (bool) CrewMember::where('crew_id', $crew->id)->where('user_id', $user->id)->delete();
        if ($gone) {
            \App\Models\CrewMessage::where('crew_id', $crew->id)
                ->where(fn ($q) => $q->where('user_id', $user->id)->orWhere('subject_id', $user->id))
                ->delete();
        }

        return $gone;
    }

    public function dissolve(Crew $crew, User $founder): bool
    {
        return $crew->isFounder($founder) && (bool) $crew->delete();
    }

    /**
     * Blockieren trennt auch hier: wer den Gründer blockiert, ist nicht mehr
     * in dessen Crew, und umgekehrt. Offene Einladungen und Anfragen
     * zwischen den beiden fallen weg.
     */
    public function forget(User $a, User $b): void
    {
        foreach ([[$a, $b], [$b, $a]] as [$founder, $other]) {
            foreach (Crew::where('founder_id', $founder->id)->get() as $crew) {
                $this->drop($crew, $other);
            }
        }
    }

    // ── Wochenziel ──────────────────────────────────────────────────────

    /** Die laufende Woche der Crew. Fehlt sie, entsteht sie mit Zone3s Vorschlag. */
    public function current(Crew $crew): CrewWeek
    {
        $monday = CarbonImmutable::today()->startOfWeek();
        $week   = CrewWeek::where('crew_id', $crew->id)->whereDate('week_start', $monday->toDateString())->first();
        if ($week) {
            return $week;
        }
        $pct = $this->suggestFor($this->activeIds($crew), $monday);

        return CrewWeek::create(['crew_id' => $crew->id, 'week_start' => $monday->toDateString(), 'suggested_pct' => $pct, 'target_pct' => $pct]);
    }

    /**
     * Der Gründer darf das Ziel bis Montagabend ändern (und am Tag der
     * Gründung). Danach steht es für die Woche.
     */
    public function canChangeTarget(Crew $crew, CrewWeek $week): bool
    {
        $until = CarbonImmutable::parse($week->week_start)->startOfDay()
            ->max(CarbonImmutable::parse($crew->created_at)->startOfDay());

        return $week->closed_at === null && CarbonImmutable::today()->lte($until);
    }

    public function setTarget(Crew $crew, User $founder, int $pct): bool
    {
        $week = $this->current($crew);
        if (! $crew->isFounder($founder) || ! $this->canChangeTarget($crew, $week)) {
            return false;
        }
        $week->update(['target_pct' => self::clampTarget($pct)]);

        return true;
    }

    public static function clampTarget(int $pct): int
    {
        $pct = (int) (round($pct / self::TARGET_STEP) * self::TARGET_STEP);

        return max(self::TARGET_MIN, min(self::TARGET_MAX, $pct));
    }

    /**
     * Zone3s Vorschlag: die Plantreue dieser Leute in den vier Wochen davor,
     * auf fünf gerundet. Ohne genug Einheiten 80 %.
     *
     * @param  Collection<int, int>  $userIds
     */
    public function suggestFor(Collection $userIds, ?CarbonImmutable $monday = null): int
    {
        $monday ??= CarbonImmutable::today()->startOfWeek();
        $tally   = $this->tally($userIds, $monday->subWeeks(self::SUGGEST_WEEKS), $monday->subDay());
        $done    = array_sum(array_column($tally, 'done'));
        $total   = array_sum(array_column($tally, 'total'));
        if ($total < self::SUGGEST_MIN_SESSIONS) {
            return self::TARGET_DEFAULT;
        }
        $pct = (int) (round($done / $total * 100 / self::TARGET_STEP) * self::TARGET_STEP);

        return max(self::SUGGEST_MIN, min(self::SUGGEST_MAX, $pct));
    }

    /**
     * Die Rechnung: je Athlet erledigte, alle und offene Planeinheiten im
     * Zeitraum. Dieselben Regeln wie die Plantreue der Bestenliste
     * ({@see FriendLeaderboard}): keine Ruhetage, keine ungeplanten
     * Zusatzeinheiten, und was in einer Trainingspause oder wegen Krankheit
     * ausfiel, zählt nicht. Verpasst und bewusst ausgelassen zählen als
     * nicht gelaufen. Offen ist nur, was gilt (aktiver Plan oder ohne Plan).
     *
     * @param  Collection<int, int>  $userIds
     * @return array<int, array{done:int,total:int,open:int,today:int}>
     */
    public function tally(Collection $userIds, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $ids = $userIds->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }
        $users  = User::with('runnerProfile')->whereIn('id', $ids)->get()->keyBy('id');
        $today  = CarbonImmutable::today()->toDateString();
        $window = fn ($q) => $q
            ->where('type', '!=', 'rest')
            ->where('was_unplanned', false)
            ->whereDate('planned_date', '>=', $from->toDateString())
            ->whereDate('planned_date', '<=', $until->toDateString());
        $columns = ['id', 'user_id', 'planned_date', 'status', 'skip_reason'];

        // Was gelaufen, ausgelassen oder verpasst ist, zählt aus jedem Plan
        // (Verlauf). Offen ist nur, was gilt: aktiver Plan oder ohne Plan.
        $sessions = $window(TrainingSession::whereIn('user_id', $ids))
            ->whereIn('status', ['completed', 'skipped', TrainingSession::STATUS_MISSED])
            ->get($columns);
        foreach ($ids as $id) {
            $sessions = $sessions->concat($window(TrainingSession::currentFor($id))->where('status', 'planned')->get($columns));
        }
        $sessions = $sessions->groupBy('user_id');

        $out = [];
        foreach ($ids as $id) {
            $pause   = $users->get($id)?->runnerProfile?->pauseSpan();
            $counted = ($sessions->get($id) ?? collect())->reject(fn (TrainingSession $s) => $s->status === 'skipped' && (
                ($pause && $s->planned_date->betweenIncluded($pause['from'], $pause['until']))
                || ($s->skip_reason && preg_match(self::ILLNESS, $s->skip_reason))
            ));
            $open = $counted->where('status', 'planned');

            $out[$id] = [
                'done'  => $counted->where('status', 'completed')->count(),
                'total' => $counted->count(),
                'open'  => $open->count(),
                'today' => $open->filter(fn (TrainingSession $s) => $s->planned_date->toDateString() === $today)->count(),
            ];
        }

        return $out;
    }

    /**
     * Der Stand einer Crew aus der Rechnung ihrer Mitglieder.
     *
     * @param  Collection<int, int>  $memberIds
     * @param  array<int, array{done:int,total:int,open:int,today:int}>  $tally
     * @return array{done:int,total:int,open:int,pct:?int,reached:bool,need:int,possible:bool}
     */
    public static function standing(Collection $memberIds, array $tally, int $target): array
    {
        $done = $total = $open = 0;
        foreach ($memberIds as $id) {
            $done  += $tally[$id]['done'] ?? 0;
            $total += $tally[$id]['total'] ?? 0;
            $open  += $tally[$id]['open'] ?? 0;
        }
        // Abgerundet: 89,6 % sind keine 90 %.
        $pct  = $total > 0 ? intdiv($done * 100, $total) : null;
        $need = $total > 0 ? max(0, (int) ceil($target * $total / 100) - $done) : 0;

        return [
            'done'     => $done,
            'total'    => $total,
            'open'     => $open,
            'pct'      => $pct,
            'reached'  => $total > 0 && $need === 0,
            // So viele der offenen Einheiten braucht es noch, und ob das noch geht.
            'need'     => $need,
            'possible' => $need <= $open,
        ];
    }

    // ── Sonntagabend ────────────────────────────────────────────────────

    /**
     * Wochen schließen und Bescheid sagen (`friends:crew-weeks`).
     *
     * Am Sonntagabend schließt eine Woche, sobald sie entschieden ist: Ziel
     * erreicht, nichts mehr offen oder nicht mehr zu schaffen. Hängt sie
     * noch an offenen Einheiten, schließt sie am Montagmorgen. Jedes aktive
     * Mitglied bekommt eine Nachricht, geschafft oder nicht.
     */
    public function closeDue(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $monday = $now->startOfWeek()->startOfDay();
        $closed = 0;

        foreach (Crew::all() as $crew) {
            $past = CrewWeek::where('crew_id', $crew->id)->whereNull('closed_at')
                ->whereDate('week_start', '<', $monday->toDateString())->orderBy('week_start')->get();
            foreach ($past as $week) {
                // Nur die Woche, die gerade endete, ist eine Nachricht wert.
                $this->close($crew, $week, notify: CarbonImmutable::parse($week->week_start)->isSameDay($monday->subWeek()), last: true);
                $closed++;
            }

            if ($now->isSunday() && $now->hour >= self::CLOSE_HOUR) {
                $week = $this->current($crew);
                if ($week->closed_at === null && $this->decided($crew, $week)) {
                    $this->close($crew, $week, notify: true);
                    $closed++;
                }
            }
        }

        return $closed;
    }

    private function decided(Crew $crew, CrewWeek $week): bool
    {
        $ids = $this->activeIds($crew);
        $s   = self::standing($ids, $this->weekTally($ids, $week), $week->target_pct);

        return $s['reached'] || $s['open'] === 0 || ! $s['possible'];
    }

    private function close(Crew $crew, CrewWeek $week, bool $notify, bool $last = false): void
    {
        $ids   = $this->activeIds($crew);
        $tally = $this->weekTally($ids, $week);
        $s     = self::standing($ids, $tally, $week->target_pct);

        // Zu wenige Mitglieder oder keine Planeinheit: die Woche zählt nicht.
        if ($ids->count() < self::MIN || $s['total'] === 0) {
            $week->update(['closed_at' => now()]);

            return;
        }

        $week->update([
            'done'         => $s['done'],
            'total'        => $s['total'],
            'pct'          => $s['pct'],
            'reached'      => $s['reached'],
            'complete_ids' => $ids->filter(fn ($id) => ($tally[$id]['total'] ?? 0) > 0 && $tally[$id]['done'] === $tally[$id]['total'])->values()->all(),
            'closed_at'    => now(),
        ]);

        // Im Chat der Crew steht das Ergebnis als Zeile von Zone3.
        app(CrewChat::class)->weekClosed($crew, CarbonImmutable::parse($week->week_start), (bool) $s['reached']);

        if (! $notify) {
            return;
        }
        $title = $s['reached'] ? "{$crew->name}: Ziel geschafft" : "{$crew->name}: {$s['pct']} % von {$week->target_pct} %";
        $when  = $last ? 'Letzte Woche' : 'Diese Woche';
        $body  = $s['reached']
            ? "{$s['pct']} % Plantreue, euer Ziel war {$week->target_pct} %. {$s['done']} von {$s['total']} Einheiten erledigt."
            : "{$when} hat es nicht gereicht: {$s['done']} von {$s['total']} Einheiten erledigt. Am Montag geht es neu los.";
        $url = route('friends.crews.week', [$crew, CarbonImmutable::parse($week->week_start)->toDateString()], false);

        foreach (User::whereIn('id', $ids)->get() as $member) {
            $this->say($member, $title, $body, $url);
        }
    }

    // ── Was die Seiten bekommen ─────────────────────────────────────────

    /**
     * Der Reiter „Crew“: Einladungen, die eigenen Crews, Crews der Freunde.
     *
     * @return array<string, mixed>
     */
    public function tab(User $user): array
    {
        $rows = CrewMember::with(['crew', 'inviter'])->where('user_id', $user->id)->get()->filter(fn (CrewMember $m) => $m->crew);

        $invitations = $rows->where('status', CrewMember::INVITED)->map(fn (CrewMember $m) => [
            'id'      => $m->crew_id,
            'name'    => $m->crew->name,
            'by'      => $m->inviter ? Friends::first($m->inviter) : null,
            'members' => $this->activeCount($m->crew),
        ])->values()->all();

        return [
            'invitations' => $invitations,
            // Crews mit Ungelesenem im Chat stehen oben (Jan, 16.12.2026), sonst nach Namen.
            'mine'        => collect($this->cards($rows->where('status', CrewMember::ACTIVE)->pluck('crew'), $user))
                ->sortBy(fn ($c) => $c['chat']['unread'] > 0 ? 0 : 1)->values()->all(),
            'others'      => $this->ofFriends($user, $rows),
            'can_create'  => $this->friends->count($user) >= self::MIN - 1,
            'min'         => self::MIN,
            'max'         => self::MAX,
        ];
    }

    /**
     * Die Zeilen auf Heute: höchstens zwei Crews, nur solche, deren Woche zählt.
     *
     * @return list<array<string, mixed>>
     */
    public function today(User $user): array
    {
        $crews = Crew::whereIn('id', CrewMember::where('user_id', $user->id)->where('status', CrewMember::ACTIVE)->select('crew_id'))->get();

        return collect($this->cards($crews, $user))
            // … oder in denen etwas Ungelesenes im Chat steht.
            ->filter(fn ($c) => $c['pct'] !== null || $c['chat']['unread'] > 0)
            // Was noch offen ist, steht vor dem, was schon geschafft ist.
            ->sortBy(fn ($c) => $c['reached'] ? 1 : 0)
            ->take(2)->values()->all();
    }

    /**
     * Karten für eine Liste von Crews, mit einer Rechnung für alle.
     *
     * @param  Collection<int, Crew>  $crews
     * @return list<array<string, mixed>>
     */
    public function cards(Collection $crews, User $viewer): array
    {
        if ($crews->isEmpty()) {
            return [];
        }
        $members = CrewMember::whereIn('crew_id', $crews->pluck('id'))->where('status', CrewMember::ACTIVE)->get()->groupBy('crew_id');
        $monday  = CarbonImmutable::today()->startOfWeek();
        $tally   = $this->tally($members->flatten()->pluck('user_id'), $monday, $monday->endOfWeek());

        return $crews->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->map(function (Crew $crew) use ($members, $tally, $viewer) {
            $ids  = ($members->get($crew->id) ?? collect())->pluck('user_id');
            $week = $this->current($crew);
            $s    = self::standing($ids, $tally, $week->target_pct);
            $counts = $ids->count() >= self::MIN;

            return [
                'id'       => $crew->id,
                'name'     => $crew->name,
                'members'  => $ids->count(),
                'founder'  => $crew->isFounder($viewer),
                // Unter drei Mitgliedern zählt das Wochenziel noch nicht.
                'waiting'  => max(0, self::MIN - $ids->count()),
                'target'   => $week->target_pct,
                'pct'      => $counts ? $s['pct'] : null,
                'done'     => $s['done'],
                'total'    => $s['total'],
                'open'     => $s['open'],
                'need'     => $s['need'],
                'possible' => $s['possible'],
                'reached'  => $counts && $s['reached'],
                'mine_today' => ($tally[$viewer->id]['today'] ?? 0) > 0,
                // Neueste Nachricht und Ungelesenes aus dem Chat der Crew.
                'chat'     => app(CrewChat::class)->summary($crew, $viewer),
            ];
        })->values()->all();
    }

    /**
     * Die Crew-Seite für ein Mitglied.
     *
     * @return array<string, mixed>
     */
    public function page(Crew $crew, User $viewer, FriendFeed $feed): array
    {
        $members = CrewMember::with('user')->where('crew_id', $crew->id)->where('status', CrewMember::ACTIVE)->get()
            ->filter(fn (CrewMember $m) => $m->user);
        $ids     = $members->pluck('user_id');
        $week    = $this->current($crew);
        $monday  = CarbonImmutable::parse($week->week_start);
        $tally   = $this->weekTally($ids, $week);
        $friends = $this->friends->ids($viewer);
        $today   = CarbonImmutable::today();

        $people = $members->map(function (CrewMember $m) use ($tally, $viewer, $friends, $crew, $feed, $today) {
            $u    = $m->user;
            $me   = $u->id === $viewer->id;
            // Die nächste Einheit nur, wenn das Mitglied mir als Freund seinen Plan zeigt.
            $next = ! $me && $friends->contains($u->id)
                ? $feed->planned($u, $viewer, $today, $today->addDay())->first()
                : null;

            return $this->person($u, $viewer, $friends) + [
                'founder' => $crew->isFounder($u),
                'done'    => $tally[$u->id]['done'] ?? 0,
                'total'   => $tally[$u->id]['total'] ?? 0,
                'open'    => $tally[$u->id]['open'] ?? 0,
                'next'    => $next,
            ];
        })
            ->sortBy([['me', 'desc'], fn ($a, $b) => ($b['open'] > 0) <=> ($a['open'] > 0), ['first', 'asc']])
            ->values()->all();

        $s      = self::standing($ids, $tally, $week->target_pct);
        $counts = $ids->count() >= self::MIN;

        return [
            'crew' => [
                'id'      => $crew->id,
                'name'    => $crew->name,
                'members' => $ids->count(),
                'founder' => $crew->isFounder($viewer),
                'waiting' => max(0, self::MIN - $ids->count()),
                'requests' => $crew->isFounder($viewer)
                    ? CrewMember::where('crew_id', $crew->id)->where('status', CrewMember::REQUESTED)->count()
                    : 0,
            ],
            'week' => [
                'from'     => $monday->toDateString(),
                'until'    => $monday->addDays(6)->toDateString(),
                'target'   => $week->target_pct,
                'pct'      => $counts ? $s['pct'] : null,
                'done'     => $s['done'],
                'total'    => $s['total'],
                'open'     => $s['open'],
                'need'     => $s['need'],
                'possible' => $s['possible'],
                'reached'  => $counts && $s['reached'],
            ],
            'people'  => $people,
            'history' => $this->history($crew),
            'chat'    => app(CrewChat::class)->summary($crew, $viewer),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function history(Crew $crew): array
    {
        return CrewWeek::where('crew_id', $crew->id)->whereNotNull('closed_at')->whereNotNull('pct')
            ->orderByDesc('week_start')->limit(self::HISTORY)->get()
            ->map(fn (CrewWeek $w) => [
                'from'    => $w->week_start->toDateString(),
                'until'   => CarbonImmutable::parse($w->week_start)->addDays(6)->toDateString(),
                'target'  => $w->target_pct,
                'pct'     => $w->pct,
                'reached' => (bool) $w->reached,
            ])->all();
    }

    /**
     * „Verwalten“, nur für den Gründer.
     *
     * @return array<string, mixed>
     */
    public function manage(Crew $crew, User $founder): array
    {
        $rows    = CrewMember::with('user')->where('crew_id', $crew->id)->orderBy('id')->get()->filter(fn (CrewMember $m) => $m->user);
        $friends = $this->friends->ids($founder);
        $active  = $rows->where('status', CrewMember::ACTIVE);
        $week    = $this->current($crew);
        $taken   = $rows->pluck('user_id');

        return [
            'crew'     => ['id' => $crew->id, 'name' => $crew->name],
            'requests' => $rows->where('status', CrewMember::REQUESTED)->map(function (CrewMember $m) use ($founder, $friends, $active) {
                // Über wen die Anfrage kommt: ein Freund des Anfragenden in der Crew.
                $theirs = $this->friends->ids($m->user);
                $via    = $active->first(fn (CrewMember $a) => $a->user_id !== $founder->id && $theirs->contains($a->user_id));

                return $this->person($m->user, $founder, $friends) + [
                    'via' => $theirs->contains($founder->id) ? null : ($via ? Friends::first($via->user) : null),
                ];
            })->values()->all(),
            'members'  => $active->map(fn (CrewMember $m) => $this->person($m->user, $founder, $friends) + ['founder' => $crew->isFounder($m->user)])
                ->sortByDesc('founder')->values()->all(),
            'invited'  => $rows->where('status', CrewMember::INVITED)->map(fn (CrewMember $m) => $this->person($m->user, $founder, $friends))->values()->all(),
            'target'   => [
                'pct'        => $week->target_pct,
                'suggested'  => $week->suggested_pct,
                'can_change' => $this->canChangeTarget($crew, $week),
                'min'        => self::TARGET_MIN,
                'max'        => self::TARGET_MAX,
                'step'       => self::TARGET_STEP,
            ],
            'seats'    => $this->seats($crew),
            'invitable' => User::whereIn('id', $friends->diff($taken))->orderBy('name')->get()
                ->filter(fn (User $u) => $u->hasFriends())
                ->map(fn (User $u) => Friends::person($u))->values()->all(),
            'max'      => self::MAX,
        ];
    }

    /**
     * „Crew gründen“: die Freunde zur Auswahl und der erste Vorschlag.
     *
     * @return array<string, mixed>
     */
    public function createOptions(User $founder): array
    {
        $friends = User::whereIn('id', $this->friends->ids($founder))->orderBy('name')->get()->filter(fn (User $u) => $u->hasFriends());
        $monday  = CarbonImmutable::today()->startOfWeek();
        // Wie viele Einheiten ein Freund diese Woche hat, steht nur da, wenn er mir seinen Plan zeigt.
        $shown   = $friends->filter(fn (User $u) => $this->visibility->planWindow($u, $founder) !== null);
        $tally   = $this->tally($shown->pluck('id'), $monday, $monday->endOfWeek());

        return [
            'friends' => $friends->map(fn (User $u) => Friends::person($u) + [
                'week' => $shown->contains('id', $u->id) ? ($tally[$u->id]['total'] ?? 0) : null,
            ])->values()->all(),
            'suggested' => $this->suggestFor(collect([$founder->id])),
            'target'    => ['min' => self::TARGET_MIN, 'max' => self::TARGET_MAX, 'step' => self::TARGET_STEP],
            'min'       => self::MIN,
            'max'       => self::MAX,
            'name_max'  => self::NAME_MAX,
        ];
    }

    /**
     * Eine abgeschlossene Woche als Vollbild (die Nachricht vom Sonntag führt hierher).
     *
     * @return array<string, mixed>|null
     */
    public function weekPage(Crew $crew, CarbonImmutable $monday): ?array
    {
        $week = CrewWeek::where('crew_id', $crew->id)->whereDate('week_start', $monday->toDateString())
            ->whereNotNull('closed_at')->whereNotNull('pct')->first();
        if (! $week) {
            return null;
        }
        $names = User::whereIn('id', $week->complete_ids ?? [])->orderBy('name')->get()->map(fn (User $u) => Friends::first($u))->all();

        // Was als Nächstes gilt: die Woche danach, mit Ziel und Einheiten im Plan.
        $next    = $monday->addWeek();
        $ids     = $this->activeIds($crew);
        $running = CrewWeek::where('crew_id', $crew->id)->whereDate('week_start', $next->toDateString())->first();
        $tally   = $this->tally($ids, $next, $next->endOfWeek());

        return [
            'crew' => ['id' => $crew->id, 'name' => $crew->name],
            'week' => [
                'from'     => $monday->toDateString(),
                'until'    => $monday->addDays(6)->toDateString(),
                'target'   => $week->target_pct,
                'pct'      => $week->pct,
                'done'     => $week->done,
                'total'    => $week->total,
                'reached'  => (bool) $week->reached,
                'complete' => $names,
            ],
            'next' => $next->lte(CarbonImmutable::today()->startOfWeek()->addWeek()) ? [
                'started' => $next->lte(CarbonImmutable::today()),
                'target'  => $running?->target_pct ?? $this->suggestFor($ids, $next),
                'set'     => $running !== null && $running->target_pct !== $running->suggested_pct,
                'total'   => array_sum(array_column($tally, 'total')),
            ] : null,
        ];
    }

    // ── Hilfen ──────────────────────────────────────────────────────────

    public function isMember(Crew $crew, User $user): bool
    {
        return $this->row($crew, $user, CrewMember::ACTIVE) !== null;
    }

    /** Darf `$user` bei dieser Crew anfragen? Ein Freund ist dabei, und niemand ist blockiert. */
    public function mayRequest(Crew $crew, User $user): bool
    {
        if (CrewMember::where('crew_id', $crew->id)->where('user_id', $user->id)->exists() || $this->activeCount($crew) >= self::MAX) {
            return false;
        }
        if (! $crew->founder || $this->friends->isBlocked($user, $crew->founder)) {
            return false;
        }

        return $this->activeIds($crew)->intersect($this->friends->ids($user))->isNotEmpty();
    }

    /** @return Collection<int, int> */
    public function activeIds(Crew $crew): Collection
    {
        return CrewMember::where('crew_id', $crew->id)->where('status', CrewMember::ACTIVE)->pluck('user_id');
    }

    public function activeCount(Crew $crew): int
    {
        return CrewMember::where('crew_id', $crew->id)->where('status', CrewMember::ACTIVE)->count();
    }

    /** Freie Plätze: Mitglieder und offene Einladungen zählen. */
    public function seats(Crew $crew): int
    {
        return self::MAX - CrewMember::where('crew_id', $crew->id)->whereIn('status', [CrewMember::ACTIVE, CrewMember::INVITED])->count();
    }

    /**
     * Crews, in denen ein Freund Mitglied ist und ich nicht: dort kann ich
     * anfragen. Zu sehen sind nur Name, Zahl der Mitglieder und welcher
     * Freund dabei ist.
     *
     * @return list<array<string, mixed>>
     */
    private function ofFriends(User $user, Collection $myRows): array
    {
        $friendIds = $this->friends->ids($user);
        if ($friendIds->isEmpty()) {
            return [];
        }
        $skip   = $myRows->whereIn('status', [CrewMember::ACTIVE, CrewMember::INVITED])->pluck('crew_id');
        $asked  = $myRows->where('status', CrewMember::REQUESTED)->pluck('crew_id');
        $theirs = CrewMember::with('user')->whereIn('user_id', $friendIds)->where('status', CrewMember::ACTIVE)
            ->whereNotIn('crew_id', $skip)->get()->filter(fn (CrewMember $m) => $m->user)->groupBy('crew_id');
        if ($theirs->isEmpty()) {
            return [];
        }
        $counts = CrewMember::whereIn('crew_id', $theirs->keys())->where('status', CrewMember::ACTIVE)
            ->selectRaw('crew_id, count(*) as n')->groupBy('crew_id')->pluck('n', 'crew_id');

        return Crew::with('founder')->whereIn('id', $theirs->keys())->orderBy('name')->get()
            ->filter(fn (Crew $c) => $c->founder && ! $this->friends->isBlocked($user, $c->founder))
            ->map(function (Crew $c) use ($theirs, $counts, $asked) {
                $inside = $theirs->get($c->id)->sortBy(fn (CrewMember $m) => $m->user->name)->values();

                return [
                    'id'        => $c->id,
                    'name'      => $c->name,
                    'friend'    => Friends::first($inside->first()->user),
                    'more'      => $inside->count() - 1,
                    'members'   => (int) ($counts[$c->id] ?? 0),
                    'requested' => $asked->contains($c->id),
                    'full'      => (int) ($counts[$c->id] ?? 0) >= self::MAX,
                ];
            })->values()->all();
    }

    /**
     * So steht ein Mitglied in der Crew: Freunde mit Namen und Weg zum
     * Profil, alle anderen nur mit Vornamen.
     *
     * @return array<string, mixed>
     */
    private function person(User $u, User $viewer, Collection $friendIds): array
    {
        $me     = $u->id === $viewer->id;
        $friend = $friendIds->contains($u->id);

        return [
            'id'       => $u->id,
            'name'     => $me || $friend ? $u->name : Friends::first($u),
            'first'    => Friends::first($u),
            'initials' => Friends::initials($u),
            'avatar'   => $u->avatar,
            'me'       => $me,
            'friend'   => $friend,
        ];
    }

    /** @return array<int, array{done:int,total:int,open:int,today:int}> */
    private function weekTally(Collection $ids, CrewWeek $week): array
    {
        $monday = CarbonImmutable::parse($week->week_start);

        return $this->tally($ids, $monday, $monday->addDays(6));
    }

    private function row(Crew $crew, User $user, string $status): ?CrewMember
    {
        return CrewMember::where('crew_id', $crew->id)->where('user_id', $user->id)->where('status', $status)->first();
    }

    private function url(Crew $crew): string
    {
        return route('friends.crews.show', $crew, false);
    }

    private function tellInvited(Crew $crew, User $founder, User $friend): void
    {
        $this->say($friend, 'Einladung in eine Crew', Friends::first($founder) . " lädt dich in die Crew „{$crew->name}“ ein.", route('friends.index', ['tab' => 'crew'], false));
    }

    private function say(User $to, string $title, string $body, string $url): void
    {
        try {
            $this->messages->notify($to, $title, $body, $url);
        } catch (Throwable $e) {
            Log::warning('Crew: Nachricht nicht zugestellt', ['user_id' => $to->id, 'error' => $e->getMessage()]);
        }
    }
}
