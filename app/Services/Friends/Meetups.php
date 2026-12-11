<?php

namespace App\Services\Friends;

use App\Models\Activity;
use App\Models\FriendSetting;
use App\Models\Meetup;
use App\Models\MeetupGuest;
use App\Models\MeetupParticipant;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Admin\AdminPushService;
use App\Services\Coach\SessionWriter;
use App\Services\PaceFormat;
use App\Services\Run\SessionStructure;
use App\Services\Vdot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Freunde, Paket B (Jan, 09.12.2026): zusammen laufen. Ein Treffpunkt ist
 * Ort plus Zeit plus Einheit; Freunde sagen zu, vielleicht oder ab.
 *
 * Die eine Stelle für alles, was ein Treffpunkt tut: anlegen, einladen,
 * antworten (mit Eintrag im eigenen Plan), absagen, erinnern, „Ich bin da“,
 * das gemeinsame Tempo, der offene Lauf per Link und „zusammen gelaufen“.
 *
 * Was hier nie hinausgeht: Tagesform, Werte der Uhr, Puls. Vom Tempo zeigt
 * ein Treffpunkt nur den gemeinsamen Bereich, nie den eines Einzelnen. Die
 * einzige Ausnahme ist die Vorschau vor dem Senden ({@see preview()}), und
 * die gibt es nur für Freunde, die ihre Zahlen ohnehin zeigen.
 */
class Meetups
{
    /** So lange vor dem Start kommt die Erinnerung. */
    public const REMIND_MINUTES = 60;

    /** „Ich bin da“ geht von so vielen Minuten vor bis so viele nach dem Start. */
    public const ARRIVE_BEFORE = 30;
    public const ARRIVE_AFTER  = 60;

    /** Zusammen gelaufen: der Lauf beginnt höchstens so viele Minuten neben der Treffzeit. */
    public const TOGETHER_MINUTES = 45;

    /** Für diese Typen gibt es ein gemeinsames lockeres Tempo. */
    public const EASY_TYPES = ['easy_run', 'long_run'];

    /** Was die Zusage am Lauf des Gastes überschreibt und eine Absage zurückholt. */
    private const SNAPSHOT = [
        'type', 'sport_type', 'title', 'day_part', 'description', 'distance_km', 'duration_min', 'pace_target',
        'zone', 'intensity', 'steps', 'workout_variant', 'workout_id', 'pinned_at',
    ];

    public function __construct(
        private Friends $friends,
        private FriendVisibility $visibility,
        private AdminPushService $messages,
        private SessionStructure $structure,
        private SessionWriter $writer,
    ) {}

    // ── Anlegen und einladen ────────────────────────────────────────────

    /**
     * @param  array{session_id?: ?int, title?: ?string, type?: ?string, duration_min?: ?int, starts_at: string,
     *               place_name: string, lat?: ?float, lng?: ?float, friends?: list<int>, is_open?: bool}  $data
     */
    public function create(User $host, array $data): Meetup
    {
        $session = isset($data['session_id'])
            ? TrainingSession::currentFor($host)->where('status', 'planned')->where('type', '!=', 'rest')->find($data['session_id'])
            : null;
        $startsAt = CarbonImmutable::parse($data['starts_at']);

        $meetup = DB::transaction(function () use ($host, $data, $session, $startsAt) {
            $type   = $session?->type ?? (in_array($data['type'] ?? null, self::types(), true) ? $data['type'] : 'easy_run');
            $meetup = Meetup::create([
                'host_id'             => $host->id,
                'training_session_id' => $session?->id,
                'title'               => Str::limit(trim((string) ($session?->title ?? $data['title'] ?? '')) ?: $this->writer->sessionTitleFor($type), Meetup::TITLE_MAX, ''),
                'type'                => $type,
                'sport_type'          => $session?->sport_type,
                'workout_variant'     => $session?->workout_variant,
                'duration_min'        => $session?->duration_min ?: (($data['duration_min'] ?? null) ?: null),
                'starts_at'           => $startsAt,
                'place_name'          => Str::limit(trim($data['place_name']), Meetup::PLACE_MAX, ''),
                'lat'                 => isset($data['lat'], $data['lng']) ? round((float) $data['lat'], 5) : null,
                'lng'                 => isset($data['lat'], $data['lng']) ? round((float) $data['lng'], 5) : null,
                'is_open'             => (bool) ($data['is_open'] ?? false),
                'open_token'          => ! empty($data['is_open']) ? $this->freshToken() : null,
            ]);

            MeetupParticipant::create(['meetup_id' => $meetup->id, 'user_id' => $host->id, 'role' => 'host', 'answer' => 'yes']);

            return $meetup;
        });

        $this->invite($meetup, $host, $data['friends'] ?? []);

        return $meetup;
    }

    /**
     * Freunde einladen. Nur wer mit dem Gastgeber befreundet ist; wer schon
     * auf der Liste steht, bekommt keine zweite Nachricht.
     *
     * @param  list<int>  $friendIds
     * @return int  neu eingeladen
     */
    public function invite(Meetup $meetup, User $host, array $friendIds): int
    {
        $allowed = $this->friends->ids($host);
        $already = $meetup->participants()->pluck('user_id');
        $ids     = collect($friendIds)->map(fn ($id) => (int) $id)->unique()
            ->filter(fn ($id) => $allowed->contains($id) && ! $already->contains($id))
            ->take(max(0, Meetup::MAX_INVITED - $already->count() + 1));

        foreach (User::whereIn('id', $ids)->get() as $friend) {
            MeetupParticipant::create(['meetup_id' => $meetup->id, 'user_id' => $friend->id, 'role' => 'guest', 'answer' => 'invited']);
            $this->tell($friend, Friends::first($host) . ' lädt dich ein', "{$meetup->title} · " . self::when($meetup) . " · {$meetup->place_name}", $meetup);
        }

        return $ids->count();
    }

    /** Die Typen, die ein Treffpunkt ohne eigene Planeinheit haben kann. */
    public static function types(): array
    {
        return ['easy_run', 'long_run', 'tempo_run', 'interval', 'progressive_run'];
    }

    // ── Wer darf was ────────────────────────────────────────────────────

    public function participant(Meetup $meetup, User $user): ?MeetupParticipant
    {
        return $meetup->participants()->where('user_id', $user->id)->first();
    }

    /** Sehen darf den Treffpunkt, wer auf der Liste steht. Der offene Lauf hat seinen eigenen Weg. */
    public function canSee(Meetup $meetup, User $user): bool
    {
        return $meetup->host_id === $user->id || $this->participant($meetup, $user) !== null;
    }

    public function byToken(string $token): ?Meetup
    {
        return strlen($token) >= 20 ? Meetup::where('open_token', $token)->where('is_open', true)->first() : null;
    }

    // ── Antworten ───────────────────────────────────────────────────────

    /**
     * Zusagen, vielleicht oder absagen. Mit der Zusage kann der Lauf in den
     * eigenen Plan: `instead` schreibt den geplanten Lauf des Tages um (mit
     * den eigenen Tempi, gepinnt), `extra` legt ihn zusätzlich an. Wer
     * später absagt, bekommt seinen alten Lauf zurück bzw. die zusätzliche
     * Einheit wieder weg, solange sie noch offen ist.
     *
     * @param  bool  $viaLink  über den Link des offenen Laufs (ohne Einladung)
     */
    public function answer(Meetup $meetup, User $user, string $answer, ?string $how = null, bool $viaLink = false): ?MeetupParticipant
    {
        if (! in_array($answer, MeetupParticipant::ANSWERS, true) || $meetup->isCancelled() || $meetup->isOver()) {
            return null;
        }

        $row = $this->participant($meetup, $user);
        if (! $row) {
            if (! ($viaLink && $meetup->is_open) || $this->friends->isBlocked($user, $meetup->host)) {
                return null;
            }
            $row = MeetupParticipant::create(['meetup_id' => $meetup->id, 'user_id' => $user->id, 'role' => 'guest', 'answer' => 'invited', 'invited' => false]);
        }
        if ($row->isHost()) {
            return $row;
        }

        $was = $row->answer;

        DB::transaction(function () use ($meetup, $user, $row, $answer, $how) {
            $this->leavePlan($row);
            if ($answer === 'yes' && in_array($how, ['instead', 'extra'], true)) {
                $this->enterPlan($meetup, $user, $row, $how);
            }
            $row->answer = $answer;
            $row->save();
        });

        if ($was !== $answer && $meetup->host) {
            $word = ['yes' => 'ist dabei', 'maybe' => 'kommt vielleicht', 'no' => 'kann nicht'][$answer];
            $this->tell($meetup->host, Friends::first($user) . " {$word}", "{$meetup->title} · " . self::when($meetup), $meetup);
        }

        return $row;
    }

    /**
     * Was am Tag des Treffpunkts im Plan des Gastes steht und wie der Lauf
     * hineinpasst. Nur für ihn selbst.
     *
     * @return array{can: bool, instead: ?array{id: int, title: string}, line: string}
     */
    public function fit(Meetup $meetup, User $user): array
    {
        if (! $this->writer->isRun($meetup->type) || $meetup->sport_type !== null) {
            return ['can' => false, 'instead' => null, 'line' => ''];
        }

        $day = self::dayName($meetup);
        $run = $this->replaceable($meetup, $user);

        if ($run) {
            return [
                'can'     => true,
                'instead' => ['id' => $run->id, 'title' => $run->titleWithDayPart()],
                'line'    => "Am {$day} steht bei dir „{$run->titleWithDayPart()}“. Der gemeinsame Lauf kann ihn ersetzen.",
            ];
        }

        $paused = (bool) $user->runnerProfile?->isPausedOn($meetup->starts_at);
        $other  = TrainingSession::currentFor($user)->runsOnly()->whereIn('status', ['planned', 'completed'])
            ->whereDate('planned_date', $meetup->starts_at->toDateString())->exists();

        return [
            'can'     => ! $paused,
            'instead' => null,
            'line'    => match (true) {
                $paused => "Am {$day} bist du in einer Trainingspause.",
                $other  => "Am {$day} steht bei dir schon ein Lauf, der bleibt. Der gemeinsame Lauf käme dazu.",
                default => "Am {$day} steht bei dir kein Lauf. Der gemeinsame Lauf käme dazu.",
            },
        ];
    }

    /** Der geplante Lauf des Tages, den die Zusage ersetzen darf: kein Rennen, kein fester Termin. */
    private function replaceable(Meetup $meetup, User $user): ?TrainingSession
    {
        return TrainingSession::currentFor($user)->runsOnly()
            ->where('status', 'planned')->where('type', '!=', 'race_prep')
            ->whereDate('planned_date', $meetup->starts_at->toDateString())
            ->orderBy('sort_order')->orderBy('id')->get()
            ->first(fn (TrainingSession $s) => ! $s->isFixedAppointment());
    }

    private function enterPlan(Meetup $meetup, User $user, MeetupParticipant $row, string $how): void
    {
        if (! $this->fit($meetup, $user)['can']) {
            return;
        }

        $date    = $meetup->starts_at->toDateString();
        $session = $how === 'instead' ? $this->replaceable($meetup, $user) : null;
        $before  = null;

        if ($session) {
            $before = collect(self::SNAPSHOT)->mapWithKeys(fn ($k) => [$k => $session->getRawOriginal($k)])->all();
        } else {
            $how     = 'extra';
            $session = new TrainingSession([
                'user_id'          => $user->id,
                'training_plan_id' => null,
                'event_id'         => null,
                'planned_date'     => $date,
                'status'           => 'planned',
                'sort_order'       => (int) TrainingSession::where('user_id', $user->id)->whereDate('planned_date', $date)->max('sort_order') + 1,
            ]);
        }

        $session->setRelation('user', $user);
        $session->fill([
            'type'            => $meetup->type,
            'sport_type'      => null,
            'title'           => $meetup->title,
            'description'     => 'Gemeinsam mit ' . Friends::first($meetup->host) . ' am Treffpunkt ' . $meetup->place_name . '.',
            'duration_min'    => $meetup->duration_min ?: ($session->duration_min ?: 45),
            'distance_km'     => null,
            'pace_target'     => null,
            'workout_variant' => $meetup->workout_variant,
            'workout_id'      => null,
            'intensity'       => $this->writer->intensityFor($meetup->type),
            'steps'           => null,
            'pinned_at'       => now(),
        ]);
        // Der Ablauf mit den eigenen Tempi, nicht denen des Gastgebers.
        $this->structure->apply($session, $meetup->workout_variant);
        $session->save();

        $row->joined_session_id = $session->id;
        $row->joined_as         = $how;
        $row->before            = $before;
    }

    /** Die Zusage aus dem Plan nehmen: alter Lauf zurück bzw. zusätzliche Einheit weg. Nur, solange sie offen ist. */
    private function leavePlan(MeetupParticipant $row): void
    {
        $session = $row->joined_session_id ? TrainingSession::find($row->joined_session_id) : null;

        if ($session && $session->status === 'planned') {
            if ($row->joined_as === 'instead' && is_array($row->before)) {
                // Roh zurückschreiben, aber mit Beobachtern speichern: die Uhr
                // bekommt den alten Lauf wieder.
                $session->setRawAttributes(array_merge($session->getAttributes(), $row->before));
                $session->save();
            } elseif ($row->joined_as === 'extra') {
                $session->delete();
            }
        }

        $row->joined_session_id = null;
        $row->joined_as         = null;
        $row->before            = null;
    }

    // ── Absagen, ändern, melden ─────────────────────────────────────────

    /** Der Gastgeber sagt ab: alle, die nicht abgesagt hatten, bekommen Bescheid und ihren Plan zurück. */
    public function cancel(Meetup $meetup): void
    {
        if ($meetup->isCancelled()) {
            return;
        }

        $rows = $meetup->participants()->with('user')->where('role', 'guest')->get();

        DB::transaction(function () use ($meetup, $rows) {
            foreach ($rows as $row) {
                $this->leavePlan($row);
                $row->save();
            }
            $meetup->update(['cancelled_at' => now()]);
        });

        if (! $meetup->isOver()) {
            foreach ($rows->where('answer', '!=', 'no') as $row) {
                if ($row->user) {
                    $this->tell($row->user, 'Lauf abgesagt', Friends::first($meetup->host) . " hat „{$meetup->title}“ am " . self::when($meetup) . ' abgesagt.', $meetup);
                }
            }
        }
    }

    /** Als offenen Lauf teilen oder den Link wieder schließen. Ein neuer Schalter gibt einen neuen Link. */
    public function setOpen(Meetup $meetup, bool $open): void
    {
        $meetup->update(['is_open' => $open, 'open_token' => $open ? ($meetup->open_token ?: $this->freshToken()) : null]);
    }

    public function openUrl(Meetup $meetup): ?string
    {
        return $meetup->is_open && $meetup->open_token ? route('open-run.show', $meetup->open_token) : null;
    }

    public function report(Meetup $meetup, ?User $by): void
    {
        if ($meetup->reported_at) {
            return;
        }
        $meetup->update(['reported_at' => now(), 'reported_by' => $by?->id]);

        foreach (User::where('is_admin', true)->get() as $admin) {
            $this->say($admin, 'Offener Lauf gemeldet', "„{$meetup->title}“ · {$meetup->place_name}", '/admin/postfach');
        }
    }

    /** Trennen sich zwei, fallen ihre gemeinsamen kommenden Treffpunkte weg. */
    public function forget(User $a, User $b): void
    {
        foreach ([[$a, $b], [$b, $a]] as [$host, $guest]) {
            $rows = MeetupParticipant::where('user_id', $guest->id)
                ->whereHas('meetup', fn ($q) => $q->where('host_id', $host->id)->where('starts_at', '>', now()))
                ->get();
            foreach ($rows as $row) {
                $this->leavePlan($row);
                $row->delete();
            }
        }
    }

    // ── Gäste ohne Konto (offener Lauf) ─────────────────────────────────

    /**
     * Über den Link zusagen, ohne Konto: nur ein Vorname (Jan, 09.12.2026:
     * „jeder kann mitlaufen“). Der Schlüssel bleibt im Browser des Gastes.
     */
    public function addGuest(Meetup $meetup, string $name): ?MeetupGuest
    {
        $name = Str::limit(trim(preg_replace('/[^\p{L}\p{M} .\'-]+/u', '', strip_tags($name)) ?? ''), Meetup::GUEST_NAME_MAX, '');

        if ($name === '' || ! $meetup->is_open || $meetup->isCancelled() || $meetup->isOver()
            || $meetup->guests()->count() >= Meetup::MAX_GUESTS) {
            return null;
        }

        $guest = $meetup->guests()->create(['name' => $name, 'key' => Str::random(32)]);
        if ($meetup->host) {
            $this->tell($meetup->host, "{$name} ist dabei", "{$meetup->title} · " . self::when($meetup) . ' · über den offenen Link', $meetup);
        }

        return $guest;
    }

    public function guestByKey(Meetup $meetup, ?string $key): ?MeetupGuest
    {
        return $key ? $meetup->guests()->where('key', $key)->first() : null;
    }

    public function removeGuest(Meetup $meetup, int $guestId): void
    {
        $meetup->guests()->whereKey($guestId)->delete();
    }

    // ── Tempo ───────────────────────────────────────────────────────────

    /**
     * Der lockere Bereich eines Athleten in Sekunden je km, [schnell, langsam].
     * Null ohne VDOT.
     *
     * @return array{0: int, 1: int}|null
     */
    public function easyRange(User $user, string $type = 'easy_run'): ?array
    {
        $vdot = $user->runnerProfile?->vdotInfo()['value'] ?? null;
        if (! $vdot) {
            return null;
        }
        $band = $type === 'long_run' ? Vdot::LONG : Vdot::EASY;

        return [(int) round(Vdot::paceAt((float) $vdot, $band[0])), (int) round(Vdot::paceAt((float) $vdot, $band[1]))];
    }

    /**
     * Das gemeinsame lockere Tempo aller, die laufen: der Bereich, in dem
     * jeder locker bleibt. Überlappen die Bereiche nicht, gilt der lockere
     * Bereich des Langsamsten — niemand soll für den anderen zu schnell laufen.
     *
     * @param  Collection<int, User>  $runners
     * @return array{label: string, overlap: bool}|null
     */
    public function common(Collection $runners, string $type): ?array
    {
        if (! in_array($type, self::EASY_TYPES, true) || $runners->count() < 2) {
            return null;
        }
        $ranges = $runners->map(fn (User $u) => $this->easyRange($u, $type))->filter()->values();
        if ($ranges->count() < 2) {
            return null;
        }

        $fast = $ranges->max(fn ($r) => $r[0]);
        $slow = $ranges->min(fn ($r) => $r[1]);

        if ($fast > $slow) {
            $slowest = $ranges->sortByDesc(fn ($r) => $r[0])->first();

            return ['label' => PaceFormat::fromSeconds($slowest[0]) . '–' . PaceFormat::fromSeconds($slowest[1]), 'overlap' => false];
        }

        return ['label' => PaceFormat::fromSeconds($fast) . '–' . PaceFormat::fromSeconds($slow), 'overlap' => true];
    }

    /** Wer läuft: Gastgeber und alle mit Zusage. */
    private function runners(Meetup $meetup): Collection
    {
        return $meetup->participants->where('answer', 'yes')->map->user->filter()->values();
    }

    /**
     * Die Vorschau im Blatt „Zusammen laufen“, bevor die Einladung rausgeht:
     * passt ihr zusammen? Je Freund nur, wenn er dem Gastgeber seine Zahlen
     * zeigt; wie der Lauf in seinen Plan passt nur, wenn er ihm den Plan an
     * dem Tag zeigt. Sonst steht dort nichts über ihn.
     *
     * @param  list<int>  $friendIds
     * @return array{mine: ?array, friends: list<array>, common: ?array, line: ?string}
     */
    public function preview(User $host, string $type, CarbonImmutable $day, array $friendIds): array
    {
        $easy   = in_array($type, self::EASY_TYPES, true);
        $mine   = $easy ? $this->easyRange($host, $type) : null;
        $shown  = collect();
        $rows   = [];
        $fits   = [];
        $ids    = $this->friends->ids($host)->intersect(collect($friendIds)->map(fn ($id) => (int) $id));

        foreach (User::whereIn('id', $ids)->with('runnerProfile')->orderBy('name')->get() as $friend) {
            $range = $easy && $this->friends->settings($friend)->show_numbers ? $this->easyRange($friend, $type) : null;
            if ($range) {
                $shown->push($friend);
                $rows[] = ['id' => $friend->id, 'first' => Friends::first($friend), 'range' => $range, 'label' => PaceFormat::fromSeconds($range[0]) . '–' . PaceFormat::fromSeconds($range[1])];
            }
            if ($this->visibility->showsPlanOn($friend, $host, $day)) {
                $run = TrainingSession::currentFor($friend)->runsOnly()->where('status', 'planned')->where('type', '!=', 'race_prep')
                    ->whereDate('planned_date', $day->toDateString())->orderBy('sort_order')->first();
                $fits[] = $run
                    ? 'Für ' . Friends::first($friend) . ' kann der Lauf „' . $run->titleWithDayPart() . '“ ersetzen.'
                    : 'Bei ' . Friends::first($friend) . ' steht an dem Tag kein Lauf, er käme dazu.';
            }
        }

        $common = $mine && $shown->isNotEmpty() ? $this->common($shown->prepend($host), $type) : null;

        return [
            'mine'    => $mine ? ['range' => $mine, 'label' => PaceFormat::fromSeconds($mine[0]) . '–' . PaceFormat::fromSeconds($mine[1])] : null,
            'friends' => $rows,
            'common'  => $common,
            'line'    => trim(($common
                ? ($common['overlap'] ? "Gemeinsam zwischen {$common['label']} /km." : "Eure lockeren Bereiche überlappen nicht. Locker für alle ist {$common['label']} /km.")
                : '') . ' ' . implode(' ', $fits)) ?: null,
        ];
    }

    // ── Anzeigen ────────────────────────────────────────────────────────

    /**
     * Der Treffpunkt für die Seite. Namen sind Vornamen; vom Tempo steht
     * nur der gemeinsame Bereich da.
     *
     * @return array<string, mixed>
     */
    public function present(Meetup $meetup, ?User $viewer, bool $public = false): array
    {
        $meetup->loadMissing(['host', 'participants.user.runnerProfile', 'guests']);
        $mine   = $viewer ? $meetup->participants->firstWhere('user_id', $viewer->id) : null;
        $isHost = $viewer && $meetup->host_id === $viewer->id;
        $common = $this->common($this->runners($meetup), $meetup->type);
        $now    = CarbonImmutable::now();

        $people = $meetup->participants
            ->filter(fn (MeetupParticipant $p) => $p->user && ($p->invited || $p->answer !== 'invited'))
            ->sortBy(fn (MeetupParticipant $p) => [$p->isHost() ? 0 : 1, ['yes' => 0, 'maybe' => 1, 'invited' => 2, 'no' => 3][$p->answer] ?? 4, $p->user->name])
            ->values();

        $data = [
            'id'         => $meetup->id,
            'title'      => $meetup->title,
            'type'       => $meetup->type,
            'sport_type' => $meetup->sport_type,
            'duration'   => $meetup->duration_min,
            'starts_at'  => $meetup->starts_at->toIso8601String(),
            'date'       => $meetup->starts_at->toDateString(),
            'when'       => self::when($meetup),
            'place'      => $meetup->place_name,
            'point'      => $meetup->lat !== null && $meetup->lng !== null ? ['lat' => $meetup->lat, 'lng' => $meetup->lng] : null,
            'host'       => ['id' => $public ? null : $meetup->host_id, 'first' => $meetup->host ? Friends::first($meetup->host) : 'Jemand', 'initials' => $public || ! $meetup->host ? null : Friends::initials($meetup->host), 'avatar' => $public ? null : $meetup->host?->avatar],
            'cancelled'  => $meetup->isCancelled(),
            'over'       => $meetup->isOver(),
            'pace'       => $common ? $common['label'] : null,
            'counts'     => [
                'yes'   => $people->where('answer', 'yes')->count() + $meetup->guests->count(),
                'maybe' => $people->where('answer', 'maybe')->count(),
            ],
            'is_open'    => $meetup->is_open,
            'mine'       => $mine ? ['answer' => $mine->answer, 'role' => $mine->role, 'arrived' => $mine->arrived_at !== null, 'joined_as' => $mine->joined_as] : null,
            'is_host'    => $isHost,
        ];

        if ($public) {
            return $data;
        }

        $friendIds = $viewer ? $this->friends->ids($viewer) : collect();

        return $data + [
            // Bei einem offenen Lauf kennt nicht jeder jeden: Vornamen für alle,
            // der Weg zum Profil nur zu den eigenen Freunden.
            'people'     => $people->map(fn (MeetupParticipant $p) => [
                'id'      => $p->user_id,
                'first'   => Friends::first($p->user),
                'initials' => Friends::initials($p->user),
                'avatar'  => $p->user->avatar,
                'role'    => $p->role,
                'answer'  => $p->answer,
                'arrived' => $p->arrived_at !== null,
                'me'      => $viewer && $p->user_id === $viewer->id,
                'friend'  => $friendIds->contains($p->user_id),
            ])->all(),
            // Gäste ohne Konto: nur der Vorname, den sie eingetragen haben.
            'guests'     => $meetup->guests->map(fn (MeetupGuest $g) => ['id' => $g->id, 'name' => $g->name])->all(),
            'open_url'   => $isHost ? $this->openUrl($meetup) : null,
            'fit'        => $viewer && ! $isHost && ! $meetup->isCancelled() && ! $meetup->isOver() ? $this->fit($meetup, $viewer) : null,
            'can_arrive' => $mine && in_array($mine->answer, ['yes', 'maybe'], true) && ! $meetup->isCancelled()
                && $now->between($meetup->starts_at->subMinutes(self::ARRIVE_BEFORE), $meetup->starts_at->addMinutes(self::ARRIVE_AFTER)),
            'invitable'  => $isHost && ! $meetup->isCancelled() && ! $meetup->isOver()
                ? User::whereIn('id', $friendIds->diff($meetup->participants->pluck('user_id')))->orderBy('name')->get()->map(fn (User $u) => Friends::person($u))->all()
                : [],
        ];
    }

    /**
     * Kommende Treffpunkte des Athleten (Gastgeber oder eingeladen, nicht
     * abgesagt) für Heute und die Freunde-Seite. Nächster zuerst.
     *
     * @return list<array<string, mixed>>
     */
    public function upcoming(User $user, int $limit = 5): array
    {
        return Meetup::with(['host', 'participants.user.runnerProfile'])
            ->whereNull('cancelled_at')
            ->where('starts_at', '>', now()->subHours(3))
            ->whereHas('participants', fn ($q) => $q->where('user_id', $user->id)->where('answer', '!=', 'no'))
            ->orderBy('starts_at')->limit($limit)->get()
            ->map(fn (Meetup $m) => $this->card($m, $user))->all();
    }

    /** Die kurze Karte eines Treffpunkts. */
    public function card(Meetup $meetup, User $viewer): array
    {
        $mine  = $meetup->participants->firstWhere('user_id', $viewer->id);
        // Wer außer dem Gastgeber (der steht schon da) und einem selbst kommt.
        $names = $meetup->participants->where('answer', 'yes')->where('user_id', '!=', $viewer->id)->where('user_id', '!=', $meetup->host_id)
            ->map(fn (MeetupParticipant $p) => $p->user ? Friends::first($p->user) : null)->filter()->values();

        return [
            'id'      => $meetup->id,
            'title'   => $meetup->title,
            'type'    => $meetup->type,
            'when'    => self::when($meetup),
            'date'    => $meetup->starts_at->toDateString(),
            'place'   => $meetup->place_name,
            'host'    => ['id' => $meetup->host_id, 'first' => $meetup->host ? Friends::first($meetup->host) : 'Jemand', 'initials' => $meetup->host ? Friends::initials($meetup->host) : null, 'avatar' => $meetup->host?->avatar],
            'is_host' => $meetup->host_id === $viewer->id,
            'answer'  => $mine?->answer,
            'with'    => $names->isEmpty() ? null : FriendFeed::names($names),
            'href'    => route('friends.meetups.show', $meetup->id),
        ];
    }

    /** Einladungen, auf die der Athlet noch nicht geantwortet hat. */
    public function openInvitations(User $user): int
    {
        return MeetupParticipant::where('user_id', $user->id)->where('answer', 'invited')->where('invited', true)
            ->whereHas('meetup', fn ($q) => $q->whereNull('cancelled_at')->where('starts_at', '>', now()))
            ->count();
    }

    /**
     * Der Treffpunkt, der an einer geplanten Einheit hängt (als Gastgeber
     * oder durch die Zusage), für die Details der Einheit.
     */
    public function forSession(TrainingSession $session): ?array
    {
        $meetup = Meetup::whereNull('cancelled_at')->where('starts_at', '>', now()->subHours(3))
            ->where(fn ($q) => $q->where('training_session_id', $session->id)
                ->orWhereHas('participants', fn ($p) => $p->where('joined_session_id', $session->id)))
            ->orderBy('starts_at')->first();

        return $meetup ? ['id' => $meetup->id, 'when' => self::when($meetup), 'place' => $meetup->place_name, 'href' => route('friends.meetups.show', $meetup->id)] : null;
    }

    /**
     * „Meine Orte“: wo der Athlet schon einmal einen Treffpunkt gesetzt hat.
     *
     * @return list<array{name: string, lat: ?float, lng: ?float}>
     */
    public function places(User $user): array
    {
        return Meetup::where('host_id', $user->id)->orderByDesc('id')->limit(40)->get(['place_name', 'lat', 'lng'])
            ->unique(fn (Meetup $m) => Str::lower($m->place_name))->take(6)
            ->map(fn (Meetup $m) => ['name' => $m->place_name, 'lat' => $m->lat, 'lng' => $m->lng])->values()->all();
    }

    /**
     * Wo die Karte beim Setzen des Punkts aufgeht: am Start des letzten
     * eigenen Laufs mit Strecke. Nur für den Athleten selbst.
     *
     * @return array{lat: float, lng: float}|null
     */
    public function mapCenter(User $user): ?array
    {
        $line = Activity::where('user_id', $user->id)->whereNotNull('polyline')->latest('start_date')->limit(5)->get(['id', 'polyline'])
            ->map(fn (Activity $a) => is_array($a->polyline) ? ($a->polyline[0] ?? null) : null)
            ->first(fn ($p) => is_array($p) && count($p) >= 2 && is_numeric($p[0]) && is_numeric($p[1]));

        return $line ? ['lat' => round((float) $line[0], 3), 'lng' => round((float) $line[1], 3)] : null;
    }

    // ── Am Tag ──────────────────────────────────────────────────────────

    /**
     * Erinnerung eine Stunde vorher an alle, die zugesagt oder „vielleicht“
     * gesagt haben. Einmal je Treffpunkt.
     *
     * @return int  erinnerte Treffpunkte
     */
    public function remind(): int
    {
        $due = Meetup::with(['host', 'participants.user'])
            ->whereNull('cancelled_at')->whereNull('reminded_at')
            ->where('starts_at', '>', now())
            ->where('starts_at', '<=', now()->addMinutes(self::REMIND_MINUTES))
            ->get();

        foreach ($due as $meetup) {
            $meetup->update(['reminded_at' => now()]);
            foreach ($meetup->participants->whereIn('answer', ['yes', 'maybe']) as $row) {
                if ($row->user) {
                    $this->tell($row->user, 'Gleich: ' . $meetup->title, $meetup->starts_at->format('H:i') . " Uhr · {$meetup->place_name}", $meetup);
                }
            }
        }

        return $due->count();
    }

    /**
     * Gäste ohne Konto stehen nur bis zum Lauf auf der Liste: einen Tag
     * danach sind ihre Vornamen gelöscht (so steht es auf der Seite und in
     * /privacy).
     */
    public function pruneGuests(): int
    {
        return MeetupGuest::whereIn('meetup_id', Meetup::where('starts_at', '<', now()->subDay())->select('id'))->delete();
    }

    /** „Ich bin da“: sagt es den anderen, die kommen. Einmal. */
    public function arrive(Meetup $meetup, User $user): bool
    {
        $row = $this->participant($meetup, $user);
        $now = CarbonImmutable::now();

        if (! $row || $row->answer === 'no' || $row->arrived_at || $meetup->isCancelled()
            || ! $now->between($meetup->starts_at->subMinutes(self::ARRIVE_BEFORE), $meetup->starts_at->addMinutes(self::ARRIVE_AFTER))) {
            return false;
        }

        $row->update(['arrived_at' => $now, 'answer' => 'yes']);

        foreach ($meetup->participants()->with('user')->where('answer', 'yes')->where('user_id', '!=', $user->id)->get() as $other) {
            if ($other->user) {
                $this->tell($other->user, Friends::first($user) . ' ist da', "{$meetup->place_name} · {$meetup->title}", $meetup);
            }
        }

        return true;
    }

    /**
     * Mit wem eine erledigte Einheit zusammen gelaufen wurde: Zusage zum
     * Treffpunkt und ein Start in dessen Zeitfenster, bei beiden. Namen nur
     * von Freunden des Betrachters, die anderen als Zahl.
     *
     * @return array{line: string, place: string}|null
     */
    public function together(TrainingSession $session, User $viewer): ?array
    {
        $start = $session->activity?->start_date;
        if (! $start || $session->status !== 'completed') {
            return null;
        }

        $from = CarbonImmutable::parse($start)->subMinutes(self::TOGETHER_MINUTES);
        $to   = CarbonImmutable::parse($start)->addMinutes(self::TOGETHER_MINUTES);

        $meetup = Meetup::with('participants.user')->whereNull('cancelled_at')
            ->whereBetween('starts_at', [$from, $to])
            ->whereHas('participants', fn ($q) => $q->where('user_id', $session->user_id)->where('answer', 'yes'))
            ->orderBy('starts_at')->first();
        if (! $meetup) {
            return null;
        }

        $others = $meetup->participants->where('answer', 'yes')->where('user_id', '!=', $session->user_id)
            ->filter(fn (MeetupParticipant $p) => $p->user && $this->ranAt($p->user_id, $meetup))
            ->values();
        if ($others->isEmpty()) {
            return null;
        }

        $known  = $viewer->id === $session->user_id ? $others->pluck('user_id') : $this->friends->ids($viewer)->push($viewer->id);
        $names  = $others->filter(fn ($p) => $known->contains($p->user_id))
            ->map(fn ($p) => $p->user_id === $viewer->id ? 'dir' : Friends::first($p->user))->values();
        $hidden = $others->count() - $names->count();

        $line = match (true) {
            $names->isEmpty() => $hidden === 1 ? 'Zusammen gelaufen' : "Zusammen gelaufen mit {$hidden} anderen",
            $hidden === 0     => 'Zusammen mit ' . FriendFeed::names($names),
            default           => 'Zusammen mit ' . $names->implode(', ') . ' und ' . ($hidden === 1 ? 'einem weiteren' : "{$hidden} weiteren"),
        };

        return ['line' => $line, 'place' => $meetup->place_name];
    }

    private function ranAt(int $userId, Meetup $meetup): bool
    {
        return Activity::where('user_id', $userId)
            ->whereIn('type', Activity::RUN_TYPES)
            ->whereBetween('start_date', [
                $meetup->starts_at->copy()->subMinutes(self::TOGETHER_MINUTES),
                $meetup->starts_at->copy()->addMinutes(self::TOGETHER_MINUTES),
            ])->exists();
    }

    // ── Hilfen ──────────────────────────────────────────────────────────

    /** „Do, 11. Dez · 18:30“ */
    public static function when(Meetup $meetup): string
    {
        $at = $meetup->starts_at->locale('de');

        return rtrim($at->isoFormat('dd'), '.') . ', ' . $at->isoFormat('D.') . ' ' . rtrim($at->isoFormat('MMM'), '.') . ' · ' . $at->format('H:i');
    }

    private static function dayName(Meetup $meetup): string
    {
        return $meetup->starts_at->locale('de')->isoFormat('dddd');
    }

    private function freshToken(): string
    {
        return Str::random(32);
    }

    private function tell(User $to, string $title, string $body, Meetup $meetup): void
    {
        $this->say($to, $title, $body, '/freunde/treffen/' . $meetup->id);
    }

    private function say(User $to, string $title, string $body, string $url): void
    {
        try {
            $this->messages->notify($to, $title, $body, $url);
        } catch (Throwable $e) {
            Log::warning('Treffpunkt: Nachricht nicht zugestellt', ['user_id' => $to->id, 'error' => $e->getMessage()]);
        }
    }
}
