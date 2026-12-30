<?php

namespace App\Services\Friends;

use App\Models\Crew;
use App\Models\CrewMember;
use App\Models\CrewMessage;
use App\Models\SessionShare;
use App\Models\SessionShareAnswer;
use App\Models\SessionShareTarget;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\Workout;
use App\Services\Admin\AdminPushService;
use App\Services\AI\SessionContentService;
use App\Services\Bike\BikeWorkoutResolver;
use App\Services\Run\PaceKeys;
use App\Services\Run\RunWorkouts;
use App\Services\Run\SessionStructure;
use App\Services\Run\WorkoutExecution;
use App\Services\Workouts\WorkoutPaceResolver;
use App\Services\Workouts\WorkoutSessions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Einheiten teilen (Jan, 14.12.2026, Konzept „Einheiten teilen“ und
 * Mockups abgenommen, „baue alles“). Die eine Stelle für:
 *
 * - **An Freunde und Crews:** eine Einheit geht als Karte in den Crew-Chat
 *   oder als Mitteilung an Freunde. Wer sie bekommt, kann „Ich komme“ sagen
 *   oder sie **übernehmen**: sie landet in seinem Plan, in **seinen** Tempi
 *   (jeder Abschnitt trägt `pace_key`), statt eines lockeren Laufs oder
 *   zusätzlich, und geht von dort auf die Uhr.
 * - **Link:** eine öffentliche Seite `/e/{token}` mit Vornamen und Ablauf,
 *   ohne Tempi; die Anmeldung zählt als Quelle `einheit`.
 * - **Herausforderung:** wer sie übernommen und gelaufen hat, steht mit
 *   seinem Umsetzungswert unter der Einheit.
 * - **Builder-Workouts** über denselben Link.
 *
 * Die Tempi des Absenders zeigt Zone3 nur, wenn er „Meine Tempi zeigen“
 * einschaltet (Jan: Vorgabe aus). Nie: Tagesform, Puls, Werte der Uhr,
 * Coach-Chat, Gedächtnis (wie {@see FriendVisibility}).
 */
class SessionShares
{
    /** So weit nach vorn sucht „Übernehmen“ einen Tag. */
    public const DAYS_AHEAD = 14;

    private const HARD = ['interval', 'tempo_run', 'race_prep', 'sub_threshold'];

    /** Fotos für die Link-Vorschau, dieselben wie auf Heute (`useMomentPhotos.js`). */
    private const PHOTOS = [
        'tempo_run' => 'bestzeit.jpg', 'sub_threshold' => 'bestzeit.jpg', 'interval' => 'intervall.jpg',
        'long_run' => 'lang.jpg', 'race_prep' => 'rennen.jpg', 'easy_run' => 'feld.jpg',
        'strength' => 'kraft.jpg', 'core' => 'kraft.jpg', 'mobility' => 'kraft.jpg',
        'bike' => 'rad.jpg', 'swim' => 'schwimmen.jpg',
    ];

    public function __construct(
        private Friends $friends,
        private Crews $crews,
        private AdminPushService $messages,
        private SessionStructure $structure,
        private RunWorkouts $catalog,
        private WorkoutSessions $workoutSessions,
    ) {}

    // ── Anlegen ─────────────────────────────────────────────────────────

    /** Kann diese Einheit geteilt werden? Ruhetage nicht. */
    public function shareable(TrainingSession $s): bool
    {
        return $s->type !== 'rest' && in_array($s->status, ['planned', 'completed', 'missed'], true);
    }

    /** Die eine geteilte Fassung einer Einheit je Absender und Art (Link bleibt derselbe). */
    public function forSession(User $user, TrainingSession $session, ?string $kind = null): SessionShare
    {
        $kind ??= $session->status === 'completed' ? SessionShare::DONE : SessionShare::PLAN;

        $share = SessionShare::firstOrNew([
            'user_id'             => $user->id,
            'training_session_id' => $session->id,
            'kind'                => $kind,
        ]);
        $share->token    ??= $this->token();
        $share->snapshot  = $this->snapshot($session);
        $share->save();

        return $share;
    }

    /** Ein Builder-Workout teilen (Idee G): derselbe Link, dieselbe Seite. */
    public function forWorkout(User $user, Workout $workout): SessionShare
    {
        $share = SessionShare::firstOrNew([
            'user_id'    => $user->id,
            'workout_id' => $workout->id,
            'kind'       => SessionShare::WORKOUT,
        ]);
        $share->token  ??= $this->token();
        $share->snapshot = $this->workoutSnapshot($workout, $user);
        $share->public   = true;
        $share->save();

        return $share;
    }

    /** Was eingefroren wird. Die Tempi stehen drin, gezeigt werden sie nur mit `show_paces`. */
    public function snapshot(TrainingSession $s): array
    {
        $snap = [
            'type'            => $s->type,
            'sport_type'      => $s->sport_type,
            'type_label'      => $s->sport_type ? $s->sportLabel() : (TrainingSession::TYPE_LABELS[$s->type] ?? $s->type),
            'title'           => $s->title,
            'description'     => $s->description,
            'workout_variant' => $s->workout_variant,
            'workout_id'      => $s->workout_id,
            'steps'           => is_array($s->steps) ? array_values($s->steps) : [],
            'exercises'       => is_array($s->exercises) ? array_values($s->exercises) : null,
            'duration_min'    => $s->duration_min,
            'distance_km'     => $s->distance_km !== null ? (float) $s->distance_km : null,
            'pace_target'     => $s->pace_target,
            'zone'            => $s->zone,
            'intensity'       => $s->intensity,
            'planned_date'    => $s->planned_date?->toDateString(),
            'day_part'        => $s->dayPartLabel(),
        ];

        if ($s->status === 'completed' && $s->activity) {
            $a = $s->activity;
            $snap['result'] = [
                'distance_km' => $a->distance ? round($a->distance / 1000, 2) : null,
                'moving_time' => $a->moving_time,
                'pace_sec'    => $a->distance && $a->moving_time ? (int) round($a->moving_time / ($a->distance / 1000)) : null,
                'score'       => $this->score($s),
            ];
        }

        return $snap;
    }

    private function workoutSnapshot(Workout $workout, User $user): array
    {
        $tmp = $this->workoutSessions->fill(new TrainingSession(['user_id' => $user->id, 'planned_date' => today()]), $workout, $user);

        return [
            'type'            => $tmp->type,
            'sport_type'      => $tmp->sport_type,
            'type_label'      => $tmp->sport_type ? $tmp->sportLabel() : (TrainingSession::TYPE_LABELS[$tmp->type] ?? $tmp->type),
            'title'           => $workout->name,
            'description'     => $workout->description,
            'workout_variant' => null,
            'workout_id'      => $workout->id,
            'steps'           => is_array($tmp->steps) ? array_values($tmp->steps) : [],
            'exercises'       => is_array($tmp->exercises) ? array_values($tmp->exercises) : null,
            'duration_min'    => $tmp->duration_min,
            'distance_km'     => $tmp->distance_km !== null ? (float) $tmp->distance_km : null,
            'pace_target'     => $tmp->pace_target,
            'zone'            => $tmp->zone,
            'intensity'       => $tmp->intensity,
            'planned_date'    => null,
            'day_part'        => null,
        ];
    }

    private function token(): string
    {
        do {
            $token = Str::lower(Str::random(10));
        } while (SessionShare::where('token', $token)->exists());

        return $token;
    }

    // ── Das Teilen-Blatt ────────────────────────────────────────────────

    /** Alles, was das Teilen-Blatt der Einheit braucht. */
    public function sheet(User $user, TrainingSession $session): array
    {
        $share = SessionShare::where('user_id', $user->id)->where('training_session_id', $session->id)
            ->where('kind', $session->status === 'completed' ? SessionShare::DONE : SessionShare::PLAN)->first();

        $friends = [];
        $crews   = [];
        if ($user->friends_enabled) {
            $friends = $this->friends->of($user)->map(fn (User $u) => Friends::person($u))->values()->all();
            $crews = Crew::whereIn('id', CrewMember::where('user_id', $user->id)->where('status', CrewMember::ACTIVE)->pluck('crew_id'))
                ->orderBy('name')->get()
                ->map(fn (Crew $c) => ['id' => $c->id, 'name' => $c->name, 'members' => $this->crews->activeCount($c)])
                ->values()->all();
        }

        return [
            'session'   => $this->card($this->snapshot($session), true),
            'status'    => $session->status,
            // Fürs Bild „Mit Details“ (Vorschau): die Aktivität der erledigten Einheit.
            'activity_id' => $session->status === 'completed' ? $session->activity_id : null,
            'friends'   => $friends,
            'crews'     => $crews,
            'can_meet'  => (bool) $user->friends_enabled && $session->status === 'planned' && $session->isRun()
                && $session->type !== 'race_prep' && $session->planned_date->gte(today()),
            'link'      => $share?->public ? $this->url($share) : null,
            'show_paces' => (bool) $share?->show_paces,
            'first'     => Friends::first($user),
            'countdown' => $this->countdown($user, $session),
        ];
    }

    /** „Noch 118 Tage bis Halbmarathon Hannover“ für das Story-Bild, nur vor einem echten Rennen. */
    private function countdown(User $user, TrainingSession $session): ?string
    {
        $event = $session->event_id ? \App\Models\Event::find($session->event_id) : null;
        $event ??= TrainingPlan::where('user_id', $user->id)->where('is_active', true)->first()?->event;
        if (! $event || $event->goal_type === 'open' || ! $event->event_date) {
            return null;
        }
        $days = (int) today()->diffInDays($event->event_date->copy()->startOfDay(), false);
        if ($days < 1) {
            return null;
        }

        return ($days === 1 ? 'Noch 1 Tag' : "Noch {$days} Tage") . ' bis ' . $event->name;
    }

    /** An Freunde und Crews schicken. Gibt die Zahl der Empfänger zurück. */
    public function send(User $sender, TrainingSession $session, array $friendIds, array $crewIds, ?string $note, bool $showPaces, bool $challenge, ?array $meet = null): int
    {
        $note = trim((string) $note) !== '' ? mb_substr(trim(preg_replace('/\s+/u', ' ', $note) ?? ''), 0, 280) : null;

        $friendIds = collect($friendIds)->map(fn ($id) => (int) $id)->intersect($this->friends->ids($sender))->unique();
        $crews = Crew::whereIn('id', collect($crewIds)->map(fn ($id) => (int) $id))
            ->get()->filter(fn (Crew $c) => $this->crews->isMember($c, $sender));

        if ($friendIds->isEmpty() && $crews->isEmpty()) {
            return 0;
        }

        $share = $this->forSession($sender, $session);
        // Mitlaufen nur für einen kommenden Lauf (wie das Blatt es anbietet).
        $offer = $meet !== null && $session->status === 'planned' && $session->isRun()
            && $session->type !== 'race_prep' && $session->planned_date->gte(today());
        $time  = $offer && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) ($meet['time'] ?? '')) ? $meet['time'] : null;
        $place = $offer ? (mb_substr(trim((string) ($meet['place'] ?? '')), 0, 80) ?: null) : null;
        $share->update([
            'show_paces' => $showPaces, 'challenge' => $challenge,
            'join_offered' => $offer, 'meet_time' => $time, 'meet_place' => $place,
        ]);

        $count = 0;
        DB::transaction(function () use ($share, $crews, $note, $sender, &$count) {
            foreach ($crews as $crew) {
                SessionShareTarget::create(['session_share_id' => $share->id, 'crew_id' => $crew->id, 'note' => $note]);
                CrewMessage::create([
                    'crew_id'          => $crew->id,
                    'kind'             => CrewMessage::TEXT,
                    'user_id'          => $sender->id,
                    'body'             => $note,
                    'session_share_id' => $share->id,
                ]);
                CrewMember::where('crew_id', $crew->id)->where('user_id', $sender->id)->update(['chat_read_at' => now()]);
                $count++;
            }
        });

        $first = Friends::first($sender);
        $line  = $this->dateLine($share->snapshot) . ($share->meet_time ? ' · ' . $share->meet_time : '') . ': ' . $share->snapshot['title'];
        foreach (User::whereIn('id', $friendIds)->get() as $friend) {
            SessionShareTarget::create(['session_share_id' => $share->id, 'user_id' => $friend->id, 'note' => $note]);
            $this->messages->notify($friend, "{$first} teilt eine Einheit", $note ? "{$line}\n„{$note}“" : $line, $this->path($share));
            $count++;
        }

        Log::info('Einheit geteilt', ['user_id' => $sender->id, 'session_id' => $session->id, 'share_id' => $share->id, 'targets' => $count]);

        return $count;
    }

    /** Den Link öffnen (oder schließen). */
    public function setPublic(User $user, TrainingSession $session, bool $open): ?string
    {
        $share = $this->forSession($user, $session);
        $share->update(['public' => $open]);

        return $open ? $this->url($share) : null;
    }

    public function url(SessionShare $share): string
    {
        return rtrim((string) config('app.url'), '/') . $this->path($share);
    }

    public function path(SessionShare $share): string
    {
        return '/e/' . $share->token;
    }

    /**
     * Was WhatsApp, Telegram und Signal vom Link zeigen (Mockup: „Tempolauf
     * von Jan · 55 min“). Nur Vorname, Art und Dauer, nie Tempi.
     */
    public function preview(SessionShare $share): array
    {
        $snap  = $share->snapshot;
        $first = $share->user ? Friends::first($share->user) : 'Jemand';
        $label = $snap['type_label'] ?? 'Einheit';
        $min   = ! empty($snap['duration_min']) ? ' · ' . (int) round($snap['duration_min']) . ' min' : '';
        $photo = self::PHOTOS[$snap['sport_type'] === 'Swim' ? 'swim' : (in_array($snap['sport_type'] ?? null, TrainingSession::BIKE_SPORTS, true) ? 'bike' : ($snap['type'] ?? ''))] ?? 'feld.jpg';

        return [
            'title'       => "{$label} von {$first}{$min}",
            'description' => $snap['title'] ?? 'Mit Zone3 laufen',
            'url'         => $this->url($share),
            'image'       => rtrim((string) config('app.url'), '/') . '/images/moments/' . $photo,
        ];
    }

    // ── Wer darf was ────────────────────────────────────────────────────

    /** Bekommen (Freund oder Crew) oder selbst geteilt. */
    public function isRecipient(SessionShare $share, ?User $viewer): bool
    {
        if (! $viewer) {
            return false;
        }
        if ($share->user_id === $viewer->id) {
            return true;
        }
        if ($this->friends->isBlocked($viewer, $share->user)) {
            return false;
        }

        return SessionShareTarget::where('session_share_id', $share->id)
            ->where(fn ($q) => $q->where('user_id', $viewer->id)
                ->orWhereIn('crew_id', CrewMember::where('user_id', $viewer->id)->where('status', CrewMember::ACTIVE)->pluck('crew_id')))
            ->exists();
    }

    public function canView(SessionShare $share, ?User $viewer): bool
    {
        return $share->public || $this->isRecipient($share, $viewer);
    }

    // ── Die Seite der geteilten Einheit ─────────────────────────────────

    /** Was `/e/{token}` zeigt. Ohne Anmeldung: Vorname, Ablauf ohne Tempi, Zahlen. */
    public function page(SessionShare $share, ?User $viewer): array
    {
        $owner  = $viewer && $share->user_id === $viewer->id;
        $paces  = $owner || ($share->show_paces && $this->isRecipient($share, $viewer));
        $snap   = $share->snapshot;
        $answer = $viewer ? SessionShareAnswer::where('session_share_id', $share->id)->where('user_id', $viewer->id)->first() : null;
        $taken  = $answer?->taken;

        return [
            'token'     => $share->token,
            'kind'      => $share->kind,
            'from'      => $share->user ? ['first' => Friends::first($share->user), 'initials' => Friends::initials($share->user), 'avatar' => $share->user->avatar] : ['first' => 'Jemand', 'initials' => '?', 'avatar' => null],
            'session'   => $this->card($snap, $paces),
            'mine'      => $this->viewerCard($snap, $viewer),
            'note'      => $viewer ? SessionShareTarget::where('session_share_id', $share->id)->whereNotNull('note')
                ->where(fn ($q) => $q->where('user_id', $viewer->id)->orWhereNotNull('crew_id'))->latest('id')->value('note') : null,
            'owner'     => $owner,
            'recipient' => $this->isRecipient($share, $viewer),
            'can_take'  => (bool) $viewer && ! $owner && $share->kind !== SessionShare::DONE,
            'can_join'  => (bool) $viewer && ! $owner && $share->kind === SessionShare::PLAN && $share->join_offered && $this->isRecipient($share, $viewer)
                && ($snap['planned_date'] ?? null) >= today()->toDateString(),
            'joining'   => (bool) $answer?->joining_at,
            'taken'     => $taken ? ['id' => $taken->id, 'date' => $taken->planned_date->toDateString(), 'label' => $taken->planned_date->locale('de')->isoFormat('dddd, D. MMMM')] : null,
            'challenge' => $share->challenge,
            'meet'      => $this->isRecipient($share, $viewer) ? $share->meet() : null,
            'people'    => $this->people($share, $viewer),
            'results'   => $share->challenge ? $this->results($share) : [],
            'logged_in' => (bool) $viewer,
            'signup'    => '/login?ref=einheit',
        ];
    }

    /**
     * Die Einheit für die Anzeige. Ohne `$paces` fällt jedes Tempo weg, die
     * Zone bleibt — eine Zone sagt jedem Läufer etwas, eine Pace nur dem,
     * dem sie gehört.
     */
    public function card(array $snap, bool $paces): array
    {
        $steps = array_map(function ($step) use ($paces) {
            if (! is_array($step)) {
                return $step;
            }
            // Pulsbereiche kommen aus dem Puls des Absenders: nie weitergeben.
            unset($step['pace_key'], $step['hr_low'], $step['hr_high']);
            if (! $paces) {
                unset($step['pace_target'], $step['watts'], $step['pace_100m']);
            }

            return $step;
        }, $snap['steps'] ?? []);

        return [
            'type'         => $snap['type'],
            'sport_type'   => $snap['sport_type'] ?? null,
            'type_label'   => $snap['type_label'] ?? null,
            'title'        => $snap['title'],
            'description'  => $snap['description'] ?? null,
            'steps'        => $steps,
            'exercises'    => $snap['exercises'] ?? null,
            'duration_min' => $snap['duration_min'] ?? null,
            'distance_km'  => $snap['distance_km'] ?? null,
            'pace_target'  => $paces ? ($snap['pace_target'] ?? null) : null,
            'zone'         => $snap['zone'] ?? null,
            'planned_date' => $snap['planned_date'] ?? null,
            'date_label'   => $this->dateLine($snap),
            'day_part'     => $snap['day_part'] ?? null,
            // Das gelaufene Tempo ist ein Tempo des Absenders: nur mit Freigabe.
            'result'       => isset($snap['result']) ? array_merge($snap['result'], $paces ? [] : ['pace_sec' => null]) : null,
            'paces'        => $paces,
        ];
    }

    /** Dieselbe Einheit in den Tempi des Betrachters — so käme sie bei ihm an. */
    private function viewerCard(array $snap, ?User $viewer): ?array
    {
        if (! $viewer || ! $viewer->runnerProfile) {
            return null;
        }
        $session = $this->build($viewer, $snap, new TrainingSession(['user_id' => $viewer->id, 'planned_date' => today(), 'status' => 'planned']));

        return $this->card(['planned_date' => null] + $session->only(['type', 'sport_type', 'title', 'description', 'exercises', 'duration_min', 'pace_target', 'zone'])
            + ['steps' => $session->steps ?? [], 'distance_km' => $session->distance_km !== null ? (float) $session->distance_km : null, 'type_label' => $snap['type_label'] ?? null], true);
    }

    private function dateLine(array $snap): ?string
    {
        if (empty($snap['planned_date'])) {
            return null;
        }
        $d = CarbonImmutable::parse($snap['planned_date'])->locale('de');

        return match (true) {
            $d->isToday()    => 'Heute',
            $d->isTomorrow() => 'Morgen',
            default          => $d->isoFormat('dd, D. MMM'),
        };
    }

    /** Wer kommt mit, wer hat übernommen: Vornamen, nur für Empfänger. */
    private function people(SessionShare $share, ?User $viewer): array
    {
        if (! $this->isRecipient($share, $viewer)) {
            return [];
        }
        $blocked = $viewer ? $this->blockedIds($viewer) : collect();

        return SessionShareAnswer::with('user')->where('session_share_id', $share->id)->get()
            ->filter(fn (SessionShareAnswer $a) => $a->user && ! $blocked->contains($a->user_id))
            ->map(fn (SessionShareAnswer $a) => [
                'first'    => $a->user_id === $viewer?->id ? 'Du' : Friends::first($a->user),
                'initials' => Friends::initials($a->user),
                'avatar'   => $a->user->avatar,
                'joining'  => (bool) $a->joining_at,
                'taken'    => (bool) $a->taken_session_id,
            ])->values()->all();
    }

    // ── Ich komme ───────────────────────────────────────────────────────

    public function join(SessionShare $share, User $user, bool $joining): bool
    {
        if (! $this->isRecipient($share, $user) || $share->user_id === $user->id || $share->kind !== SessionShare::PLAN || ! $share->join_offered) {
            return false;
        }
        $answer = SessionShareAnswer::firstOrNew(['session_share_id' => $share->id, 'user_id' => $user->id]);
        $was = (bool) $answer->joining_at;
        $answer->joining_at = $joining ? ($answer->joining_at ?? now()) : null;
        $answer->save();

        if ($joining && ! $was && $share->user) {
            $this->messages->notify($share->user, Friends::first($user) . ' kommt mit', $share->snapshot['title'] . ' · ' . $this->dateLine($share->snapshot), $this->path($share));
        }

        return true;
    }

    // ── Übernehmen ──────────────────────────────────────────────────────

    /**
     * Was an einem Tag steht und ersetzt werden darf. Ein Lauf ersetzt einen
     * Lauf oder Ruhetag, Rad und Schwimmen nur einen lockeren Lauf oder
     * Ruhetag, Kraft nur Kraft (dieselben Regeln wie beim Einplanen eines
     * Workouts). Nie ein Rennen.
     */
    public function day(User $user, array $snap, string $date): array
    {
        $items = TrainingSession::currentFor($user)
            ->whereDate('planned_date', $date)
            ->where('status', 'planned')
            ->orderBy('sort_order')->get()
            ->map(fn (TrainingSession $s) => [
                'id'          => $s->id,
                'title'       => $s->titleWithDayPart(),
                'type'        => $s->type,
                'type_label'  => TrainingSession::TYPE_LABELS[$s->type] ?? $s->type,
                'replaceable' => $this->mayReplace($snap, $s),
            ])->values();

        return [
            'sessions' => $items,
            'instead'  => $this->extra($snap) ? null : ($items->firstWhere('replaceable', true)['id'] ?? null),
        ];
    }

    private function extra(array $snap): bool
    {
        return in_array($snap['sport_type'] ?? null, [...TrainingSession::BIKE_SPORTS, 'Swim'], true);
    }

    private function mayReplace(array $snap, TrainingSession $s): bool
    {
        if ($s->status !== 'planned' || $s->type === 'race_prep') {
            return false;
        }
        $strength = in_array($snap['type'], Workout::STRENGTH_TYPES, true);

        return match (true) {
            $strength           => in_array($s->type, [...Workout::STRENGTH_TYPES, 'rest'], true),
            $this->extra($snap) => in_array($s->type, ['easy_run', 'rest'], true),
            default             => $s->isRun() || $s->type === 'rest',
        };
    }

    /**
     * Ein Tag, den {Coach} vorschlägt (Idee F), ohne Modell: in den nächsten
     * sieben Tagen ab morgen der erste lockere Lauf, den die Einheit ersetzen
     * darf und der nicht neben einer harten Einheit oder dem langen Lauf
     * liegt; für eine harte Einheit gilt das streng, für eine lockere reicht
     * jeder lockere Lauf. Sonst der erste Tag ohne Training.
     *
     * @return array{date: string, instead: ?int, label: string}|null
     */
    public function suggest(User $user, array $snap): ?array
    {
        $hard  = in_array($snap['type'], [...self::HARD, 'long_run'], true);
        $from  = CarbonImmutable::tomorrow();
        $until = $from->addDays(7);

        $byDay = TrainingSession::currentFor($user)
            ->whereBetween(DB::raw('DATE(planned_date)'), [$from->subDay()->toDateString(), $until->addDay()->toDateString()])
            ->where('status', '!=', 'skipped')
            ->get()->groupBy(fn (TrainingSession $s) => $s->planned_date->toDateString());

        $isHard = fn (?Collection $day) => $day?->contains(fn (TrainingSession $s) => in_array($s->type, [...self::HARD, 'long_run'], true)) ?? false;

        $empty = null;
        for ($d = $from; $d->lt($until); $d = $d->addDay()) {
            $day = $byDay->get($d->toDateString());
            if (! $day || $day->every(fn (TrainingSession $s) => $s->type === 'rest')) {
                $empty ??= $d;
                continue;
            }
            $easy = $day->first(fn (TrainingSession $s) => $s->type === 'easy_run' && $s->status === 'planned' && ! $s->pinned_at && $this->mayReplace($snap, $s));
            if (! $easy) {
                continue;
            }
            if ($hard && ($isHard($byDay->get($d->subDay()->toDateString())) || $isHard($byDay->get($d->addDay()->toDateString())))) {
                continue;
            }

            return ['date' => $d->toDateString(), 'instead' => $easy->id, 'label' => $d->locale('de')->isoFormat('dddd') . ' statt ' . $easy->titleWithDayPart()];
        }

        return $empty ? ['date' => $empty->toDateString(), 'instead' => null, 'label' => $empty->locale('de')->isoFormat('dddd'), 'free' => true] : null;
    }

    /** Die Einheit in den eigenen Plan legen. */
    public function take(User $user, SessionShare $share, string $date, ?int $insteadId): ?TrainingSession
    {
        $snap = $share->snapshot;
        $instead = null;
        if ($insteadId) {
            $instead = TrainingSession::currentFor($user)->whereKey($insteadId)->whereDate('planned_date', $date)->first();
            if (! $instead || ! $this->mayReplace($snap, $instead)) {
                return null;
            }
        }

        $session = DB::transaction(function () use ($user, $snap, $date, $instead) {
            $session = $instead ?? new TrainingSession([
                'user_id'          => $user->id,
                'training_plan_id' => null,
                'event_id'         => null,
                'planned_date'     => $date,
                'status'           => 'planned',
                'sort_order'       => (int) TrainingSession::where('user_id', $user->id)->whereDate('planned_date', $date)->max('sort_order') + 1,
            ]);
            $this->build($user, $snap, $session)->save();

            return $session;
        });

        $answer = SessionShareAnswer::firstOrNew(['session_share_id' => $share->id, 'user_id' => $user->id]);
        $answer->taken_session_id = $session->id;
        $answer->save();

        // Im Crew-Chat eine Zeile, in jeder Crew, in die sie ging und in der er ist.
        $mine = CrewMember::where('user_id', $user->id)->where('status', CrewMember::ACTIVE)->pluck('crew_id');
        SessionShareTarget::where('session_share_id', $share->id)->whereIn('crew_id', $mine)->pluck('crew_id')->unique()
            ->each(function ($crewId) use ($share, $user) {
                CrewMessage::firstOrCreate(
                    ['crew_id' => $crewId, 'event_key' => "took:{$share->id}:{$user->id}"],
                    ['kind' => CrewMessage::SYSTEM, 'event' => 'took', 'subject_id' => $user->id, 'session_share_id' => $share->id],
                );
            });

        if ($share->user && $share->user_id !== $user->id) {
            $this->messages->notify($share->user, Friends::first($user) . ' hat deine Einheit übernommen', $snap['title'], $this->path($share));
        }

        Log::info('Geteilte Einheit übernommen', ['user_id' => $user->id, 'share_id' => $share->id, 'session_id' => $session->id, 'statt' => $instead?->id]);

        return $session;
    }

    /**
     * Die Einheit für `$user` bauen, in seinen Tempi. Speichert nicht.
     *
     * - Aus einem Builder-Workout: über das Workout ({@see WorkoutSessions::fill()}),
     *   die Verbindung zum fremden Workout bleibt nicht.
     * - Laufen aus dem Katalog: jeder Abschnitt mit Schlüssel bekommt das
     *   eigene Tempo; ein Tempo ohne Schlüssel (Wunsch des Absenders,
     *   Renntempo) fällt weg, die Zone bleibt.
     * - Rad: Watt aus der eigenen FTP. Schwimmen: ohne das fremde Tempo.
     */
    public function build(User $user, array $snap, TrainingSession $session): TrainingSession
    {
        $workout = ! empty($snap['workout_id']) ? Workout::find($snap['workout_id']) : null;
        if ($workout) {
            $this->workoutSessions->fill($session, $workout, $user);
            if ($workout->user_id !== $user->id) {
                $session->workout_id = null;
            }
            $session->title = $snap['title'];

            return $session;
        }

        $session->fill([
            'type'            => $snap['type'],
            'sport_type'      => $snap['sport_type'] ?? null,
            'title'           => $snap['title'],
            'description'     => $snap['description'] ?? '',
            'workout_variant' => $snap['workout_variant'] ?? null,
            'workout_id'      => null,
            'steps'           => $snap['steps'] ?? [],
            'exercises'       => $snap['exercises'] ?? null,
            'duration_min'    => $snap['duration_min'] ?? null,
            'distance_km'     => $snap['distance_km'] ?? null,
            'pace_target'     => null,
            'zone'            => $snap['zone'] ?? null,
            'intensity'       => $snap['intensity'] ?? 'low',
            'pinned_at'       => now(),
        ]);
        $session->setRelation('user', $user);

        $steps = $session->steps ?? [];
        if (in_array($session->sport_type, TrainingSession::BIKE_SPORTS, true)) {
            $ftp = (int) ($user->runnerProfile?->ftp ?? 0);
            $steps = array_map(function ($step) use ($ftp) {
                if (is_array($step) && isset($step['power_low'])) {
                    unset($step['hr_low'], $step['hr_high']);
                    $step['watts'] = $ftp ? BikeWorkoutResolver::watts((int) round($step['power_low'] * 100), (int) round(($step['power_high'] ?? $step['power_low']) * 100), $ftp) : null;
                }

                return $step;
            }, $steps);
        } elseif ($session->sport_type === 'Swim') {
            $steps = array_map(function ($step) {
                if (is_array($step)) {
                    unset($step['pace_100m']);
                }

                return $step;
            }, $steps);
        } elseif ($session->sport_type === null && $steps !== []) {
            $paces = $this->structure->supports($session) ? $this->structure->paces($session) : [];
            $steps = array_map(function ($step) use ($paces) {
                if (! is_array($step) || empty($step['pace_target'])) {
                    return $step;
                }
                $pace = isset($step['pace_key']) && $paces !== [] ? PaceKeys::resolve($step['pace_key'], $paces) : null;
                if ($pace === null) {
                    unset($step['pace_target'], $step['pace_key']);

                    return $step;
                }
                $step['pace_target'] = $pace;
                $mid = PaceKeys::mid($pace);
                if (! empty($step['distance_m']) && $mid) {
                    $step['duration_min'] = round((float) $step['distance_m'] / 1000 * $mid / 60, 2);
                }

                return $step;
            }, $steps);
            $session->duration_min = (int) round($this->catalog->totalMinutes($steps)) ?: $session->duration_min;
            $session->distance_km  = SessionContentService::stepsTotalKm($steps) ?? $session->distance_km;
            $session->pace_target  = $this->catalog->headline($session->workout_variant, $steps)['pace_target'] ?? null;
        }
        $session->steps = array_values($steps);

        return $session;
    }

    // ── Herausforderung (Idee E) ────────────────────────────────────────

    /**
     * Wer die Einheit übernommen und gelaufen hat, mit Umsetzungswert.
     * Dazu der Absender selbst, wenn er sie gelaufen ist.
     *
     * @return list<array{first: string, initials: string, score: int}>
     */
    public function results(SessionShare $share): array
    {
        $rows = collect();
        if ($share->session && $share->user) {
            $rows->push([$share->user, $share->session]);
        }
        SessionShareAnswer::with(['user', 'taken.activity'])->where('session_share_id', $share->id)->whereNotNull('taken_session_id')->get()
            ->each(fn (SessionShareAnswer $a) => $a->user && $a->taken ? $rows->push([$a->user, $a->taken]) : null);

        return $rows->map(function ($pair) {
            [$u, $s] = $pair;
            $score = $this->score($s);

            return $score === null ? null : ['first' => Friends::first($u), 'initials' => Friends::initials($u), 'avatar' => $u->avatar, 'score' => $score];
        })->filter()->sortByDesc('score')->values()->all();
    }

    /** Der Umsetzungswert einer erledigten Einheit (Soll/Ist), sonst null. */
    public function score(TrainingSession $s): ?int
    {
        if ($s->status !== 'completed' || ! $s->activity || ! is_array($s->steps) || $s->steps === []) {
            return null;
        }
        try {
            $exec = app(WorkoutExecution::class)->compare($s->steps, $s->activity, $s->user?->runnerProfile?->pace_zones, $s->activity->stream?->data);
        } catch (\Throwable) {
            return null;
        }

        return isset($exec['score']) ? (int) $exec['score'] : null;
    }

    // ── Crew-Chat ───────────────────────────────────────────────────────

    /** Die Karte im Crew-Chat, so wie `$viewer` sie sieht. */
    public function chatCard(SessionShare $share, User $viewer): array
    {
        $answer = SessionShareAnswer::where('session_share_id', $share->id)->where('user_id', $viewer->id)->first();
        $people = $this->people($share, $viewer);

        return [
            'token'    => $share->token,
            'kind'     => $share->kind,
            'session'  => $this->card($share->snapshot, $share->user_id === $viewer->id || $share->show_paces),
            'mine'     => $share->user_id === $viewer->id,
            'joining'  => (bool) $answer?->joining_at,
            'taken'    => (bool) $answer?->taken_session_id,
            'coming'   => collect($people)->where('joining', true)->pluck('first')->values()->all(),
            'took'     => collect($people)->where('taken', true)->count(),
            'challenge' => $share->challenge,
            'meet'     => $share->meet(),
            'past'     => ($share->snapshot['planned_date'] ?? '9999') < today()->toDateString(),
        ];
    }

    private function blockedIds(User $viewer): Collection
    {
        return \App\Models\FriendBlock::where('user_id', $viewer->id)->pluck('blocked_id')
            ->merge(\App\Models\FriendBlock::where('blocked_id', $viewer->id)->pluck('user_id'))
            ->map(fn ($id) => (int) $id);
    }
}
