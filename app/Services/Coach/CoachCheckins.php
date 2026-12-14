<?php

namespace App\Services\Coach;

use App\Models\Activity;
use App\Models\CoachCheckin;
use App\Models\CoachMessage;
use App\Models\Event;
use App\Models\SessionRecommendation;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\AI\CoachingTextService;
use App\Services\PaceFormat;
use App\Services\PeriodizationService;
use App\Services\Plan\RaceRecovery;
use App\Services\RacePredictionService;
use App\Services\ReturnToRunService;
use App\Services\Run\SessionStructure;
use App\Services\Wellbeing\HarderProposal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Stufe 5: der Coach meldet sich von selbst (Jans Antworten vom 14.12.2026).
 *
 * Drei Anlässe, und WANN sich der Coach meldet, entscheidet nur dieser Code:
 *
 * - **quiet**: drei Tage ohne Training, obwohl der Plan etwas vorsah
 *   (mindestens zwei verpasste Einheiten). Der Coach fragt, ob alles okay ist.
 * - **race**: zwei Tage vor einem Rennen der Plan für den Renntag.
 * - **missed_hard**: eine harte Einheit ist verpasst. Der Coach schlägt vor,
 *   sie statt eines lockeren Laufs später in derselben Woche nachzuholen —
 *   als Vorschlag mit Annehmen/Ablehnen, nur wenn der Tag dafür passt
 *   (dieselben Abstandsregeln wie beim härteren Vorschlag).
 *
 * Den Text schreibt das Modell in der Stimme des Coaches. Der Coach ändert
 * dabei nie etwas: quiet und race fragen nur, missed_hard ist ein Vorschlag.
 *
 * Grenzen: höchstens eine Nachricht am Tag und drei in sieben Tagen, nur von
 * 8 bis 21 Uhr (der Zeitplan läuft 9–20 Uhr), nie in einer Trainingspause,
 * nur mit Schalter „Coach meldet sich“ (Ich → Einstellungen → Mitteilungen)
 * und nur, wenn der Athlet über Telegram oder Push erreichbar ist.
 * Reihenfolge, wenn mehrere anstehen: Rennen, verpasste harte Einheit, Stille.
 */
class CoachCheckins
{
    public const PER_DAY  = 1;
    public const PER_WEEK = 3;

    public const FIRST_HOUR = 8;
    public const LAST_HOUR  = 20;

    /** So viele Tage ohne Training, bevor der Coach fragt. */
    public const QUIET_DAYS = 3;

    /** So viele verpasste Einheiten in diesen Tagen braucht es („trotz Plan“). */
    public const QUIET_MIN_MISSED = 2;

    /** Zwei Tage vorher; einen Tag vorher nur als Nachzügler. */
    public const RACE_DAYS_BEFORE = 2;

    /** Eine verpasste harte Einheit von höchstens so vielen Tagen zurück. */
    public const MISSED_LOOKBACK_DAYS = 2;

    public function __construct(
        private readonly HarderProposal $harder,
        private readonly ReturnToRunService $returnToRun,
        private readonly RaceRecovery $recovery,
        private readonly PeriodizationService $periods,
        private readonly RacePredictionService $predictions,
        private readonly SessionWriter $writer,
        private readonly CoachingTextService $text,
    ) {}

    /** Konten, die überhaupt in Frage kommen (für den Zeitplan). */
    public static function eligibleUsers()
    {
        return User::query()
            ->whereNull('waitlisted_at')
            ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
            ->whereNotNull('onboarding_completed_at')
            ->whereNotNull('ai_coach_consent_at')
            ->where('notify_coach_checkins', true)
            ->whereHas('runnerProfile');
    }

    /** Darf sich der Coach jetzt bei diesem Athleten melden? Grund, wenn nicht. */
    public function blockedBecause(User $user, ?CarbonImmutable $now = null): ?string
    {
        $now = $now ?? CarbonImmutable::now();

        return match (true) {
            ! $user->notify_coach_checkins                                => 'switched_off',
            ! $user->ai_coach_consent_at                                  => 'no_consent',
            $now->hour < self::FIRST_HOUR || $now->hour > self::LAST_HOUR => 'quiet_hours',
            (bool) $user->runnerProfile?->isPausedOn($now->toDateString()) => 'paused',
            ! $this->reachable($user)                                     => 'unreachable',
            $this->sentSince($user, $now->startOfDay()) >= self::PER_DAY  => 'day_limit',
            $this->sentSince($user, $now->subDays(7)) >= self::PER_WEEK   => 'week_limit',
            default                                                       => null,
        };
    }

    /**
     * Der Anlass, der jetzt dran ist, oder null. Ohne Nebenwirkung.
     *
     * @return array{kind: string, ref: string, facts: array, proposal?: array}|null
     */
    public function next(User $user, ?CarbonImmutable $now = null): ?array
    {
        $now   = $now ?? CarbonImmutable::now();
        $today = $now->startOfDay();

        foreach ([$this->race($user, $today), $this->missedHard($user, $today), $this->quiet($user, $now)] as $candidate) {
            if ($candidate && ! $this->done($user, $candidate['kind'], $candidate['ref'])) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Melden, wenn etwas ansteht und nichts dagegen spricht.
     *
     * @return CoachCheckin|null  die gesendete Zeile
     */
    public function runFor(User $user, ?CarbonImmutable $now = null): ?CoachCheckin
    {
        $now = $now ?? CarbonImmutable::now();
        if ($this->blockedBecause($user, $now) !== null) {
            return null;
        }

        $candidate = $this->next($user, $now);

        return $candidate ? $this->send($user, $candidate) : null;
    }

    /**
     * Schreibt den Text und schickt ihn ab, ohne die Grenzen noch einmal zu
     * prüfen (das tut {@see runFor()}; die Evals rufen es direkt).
     *
     * @param  array{kind: string, ref: string, facts: array, proposal?: array}  $candidate
     */
    public function send(User $user, array $candidate): ?CoachCheckin
    {
        $row = CoachCheckin::firstOrCreate(
            ['user_id' => $user->id, 'kind' => $candidate['kind'], 'ref' => $candidate['ref']],
            ['status' => CoachCheckin::STATUS_PENDING],
        );
        $row->increment('attempts');

        $text = $this->text
            ->withCoach($user->coach?->personality_prompt)
            ->forUser($user->id)
            ->generateCheckin($candidate['kind'], $candidate['facts'], $this->recentCoachTexts($user));

        if (! $text) {
            $row->update(['status' => $row->attempts >= CoachCheckin::MAX_ATTEMPTS ? CoachCheckin::STATUS_FAILED : CoachCheckin::STATUS_PENDING]);
            Log::warning('Coach meldet sich: kein Text', ['user_id' => $user->id, 'kind' => $candidate['kind'], 'attempts' => $row->attempts]);

            return null;
        }

        // Ohne Transaktion: der Beobachter der Nachricht schickt sofort an
        // Telegram, und eine zurückgerollte Zeile hätte dann trotzdem geklingelt.
        $actions = null;
        $rec     = null;
        if ($proposal = $candidate['proposal'] ?? null) {
            $rec     = $this->createProposal($user, $proposal);
            if (! $rec) {
                // Der Tag passt nicht mehr: ohne Vorschlag ergäbe der Text keinen Sinn.
                $row->update(['status' => CoachCheckin::STATUS_FAILED]);

                return null;
            }
            $actions = [$this->proposalAction($rec)];
        }

        $message = CoachMessage::create([
            'user_id' => $user->id,
            'role'    => 'assistant',
            'content' => $text,
            'actions' => $actions,
        ]);

        $row->update([
            'status'            => CoachCheckin::STATUS_SENT,
            'coach_message_id'  => $message->id,
            'recommendation_id' => $rec?->id,
            'sent_at'           => now(),
        ]);

        Log::info('Coach meldet sich', ['user_id' => $user->id, 'kind' => $candidate['kind']]);

        return $row->fresh();
    }

    // ── Anlässe ─────────────────────────────────────────────────────────

    /** Zwei Tage vor einem Rennen (einen Tag vorher, falls es gestern nicht ging). */
    public function race(User $user, CarbonImmutable $today): ?array
    {
        $event = Event::races()
            ->where('user_id', $user->id)
            ->whereDate('event_date', '>=', $today->addDay()->toDateString())
            ->whereDate('event_date', '<=', $today->addDays(self::RACE_DAYS_BEFORE)->toDateString())
            ->orderBy('event_date')
            ->first();
        if (! $event) {
            return null;
        }

        $raceDay = CarbonImmutable::parse($event->event_date)->startOfDay();
        $days    = (int) $today->diffInDays($raceDay);

        $target = $event->target_minutes
            ? ['time' => RacePredictionService::clock((int) round($event->target_minutes * 60)), 'pace' => $event->target_pace_seconds ? PaceFormat::target($event->target_pace_seconds) : null]
            : null;
        $form = $this->predictions->forVdot($user->runnerProfile?->vdot(), $event->race_distance, $event->race_km);

        $before = TrainingSession::currentFor($user)
            ->whereNotIn('status', TrainingSession::DROPPED)
            ->whereDate('planned_date', '>=', $today->toDateString())
            ->whereDate('planned_date', '<', $raceDay->toDateString())
            ->orderBy('planned_date')->orderBy('sort_order')
            ->get()
            ->map(fn (TrainingSession $s) => $this->relativeDay($s->planned_date, $today) . ': ' . $s->titleWithDayPart()
                . ($s->type === 'rest' ? '' : $this->amount($s)) . ($s->status === 'completed' ? ' (erledigt)' : ''))
            ->values()->all();

        return [
            'kind'  => CoachCheckin::KIND_RACE,
            'ref'   => (string) $event->id,
            'facts' => [
                'name'      => $this->firstName($user),
                'race'      => $event->name,
                'distance'  => $event->distance_label,
                'day'       => $this->writer->dayLabel($raceDay->toDateString()),
                'days'      => $days,
                'target'    => $target,
                'form'      => $form ? ['time' => $form['time'] ?? null, 'pace' => $form['pace'] ?? null] : null,
                'before'    => $before,
                'priority'  => $event->priority,
            ],
        ];
    }

    /**
     * Eine harte Einheit der letzten Tage ist verpasst, und später in derselben
     * Woche steht ein lockerer Lauf, an dessen Tag sie passt.
     */
    public function missedHard(User $user, CarbonImmutable $today): ?array
    {
        $profile = $user->runnerProfile;
        // Im norwegischen Modell ist die Woche um die Doppel-Schwelle gebaut —
        // dort schiebt der Coach keine harte Einheit hin und her.
        if (! $profile || $profile->trainingModelOn($today) === 'norwegian') {
            return null;
        }

        $from = $today->subDays(self::MISSED_LOOKBACK_DAYS);
        // Nachholen nur in derselben Woche: der Montag rechnet nichts vom Sonntag nach.
        if ($from->lt($today->startOfWeek())) {
            $from = $today->startOfWeek();
        }
        $missed = TrainingSession::currentFor($user)
            ->where('status', TrainingSession::STATUS_MISSED)
            ->whereIn('type', ['tempo_run', 'interval'])
            ->whereNull('sport_type')
            ->whereNull('workout_id')
            ->whereNotNull('workout_variant')
            ->whereDate('planned_date', '>=', $from->toDateString())
            ->whereDate('planned_date', '<', $today->toDateString())
            ->orderByDesc('planned_date')
            ->get()
            ->first(fn (TrainingSession $s) => ! $s->isFixedAppointment());
        if (! $missed) {
            return null;
        }

        if ($this->harder->blockedUntil($user, $today)
            || $this->returnToRun->gentleFor($user)
            || $this->harder->raceSoon($user, $today)) {
            return null;
        }

        $target = TrainingSession::currentFor($user)
            ->where('status', 'planned')
            ->where('type', 'easy_run')
            ->whereNull('sport_type')
            ->whereNull('pinned_at')
            ->where('duration_min', '>=', HarderProposal::MIN_MINUTES)
            ->whereDate('planned_date', '>=', $today->toDateString())
            ->whereDate('planned_date', '<=', $today->endOfWeek()->toDateString())
            ->orderBy('planned_date')
            ->get()
            ->first(fn (TrainingSession $s) => $this->fitsHardOn($user, $s));
        if (! $target) {
            return null;
        }

        return [
            'kind'     => CoachCheckin::KIND_MISSED_HARD,
            'ref'      => (string) $missed->id,
            'facts'    => [
                'name'   => $this->firstName($user),
                'missed' => $this->writer->dayLabel($missed->planned_date->toDateString()) . ': ' . $missed->titleWithDayPart(),
                'on'     => $this->writer->dayLabel($target->planned_date->toDateString()),
                'today'  => $target->planned_date->isSameDay($today),
                'easy'   => $target->titleWithDayPart() . $this->amount($target),
            ],
            'proposal' => ['missed' => $missed, 'target' => $target],
        ];
    }

    /** Drei Tage ohne Training, obwohl mindestens zwei Einheiten anstanden. */
    public function quiet(User $user, CarbonImmutable $now): ?array
    {
        $today = $now->startOfDay();
        $from  = $today->subDays(self::QUIET_DAYS);

        $missed = TrainingSession::currentFor($user)
            ->where('status', TrainingSession::STATUS_MISSED)
            ->where('type', '!=', 'rest')
            ->whereDate('planned_date', '>=', $from->toDateString())
            ->whereDate('planned_date', '<', $today->toDateString())
            ->orderBy('planned_date')->orderBy('sort_order')
            ->get();
        if ($missed->count() < self::QUIET_MIN_MISSED) {
            return null;
        }

        // Trainiert (auch heute schon) oder eine Einheit abgehakt: nichts zu fragen.
        if ($this->lastTraining($user, $from)) {
            return null;
        }

        // Krank, verletzt oder bewusst ausgelassen mit Grund: der Athlet hat
        // es Zone3 schon gesagt.
        $ill = $this->returnToRun->illness($user);
        if ($ill && $ill['until']->gte($from)) {
            return null;
        }
        if (TrainingSession::where('user_id', $user->id)->where('status', 'skipped')
            ->whereDate('planned_date', '>=', $from->toDateString())
            ->whereDate('planned_date', '<=', $today->toDateString())->exists()) {
            return null;
        }
        if ($this->recovery->on($user, $today)) {
            return null;
        }
        $profile = $user->runnerProfile;
        for ($d = $from; $d->lt($today); $d = $d->addDay()) {
            if ($profile?->isPausedOn($d->toDateString())) {
                return null;
            }
        }

        // Einmal je Stille: der Bezug ist der letzte Trainingstag davor.
        $last = $this->lastTraining($user, null);
        $next = TrainingSession::currentFor($user)
            ->where('status', 'planned')
            ->where('type', '!=', 'rest')
            ->whereDate('planned_date', '>=', $today->toDateString())
            ->orderBy('planned_date')->orderBy('sort_order')
            ->first();

        return [
            'kind'  => CoachCheckin::KIND_QUIET,
            'ref'   => $last ? $last->toDateString() : 'never',
            'facts' => [
                'name'   => $this->firstName($user),
                'missed' => $missed->map(fn (TrainingSession $s) => $this->writer->dayLabel($s->planned_date->toDateString()) . ': ' . $s->titleWithDayPart())->all(),
                'last'   => $last ? $this->writer->dayLabel($last->toDateString()) : null,
                'next'   => $next ? $this->writer->dayLabel($next->planned_date->toDateString()) . ': ' . $next->titleWithDayPart() : null,
            ],
        ];
    }

    // ── intern ──────────────────────────────────────────────────────────

    /** Wie beim härteren Vorschlag: kein harter Tag daneben, kein langer Lauf daneben, keine Phase, die es verbietet. */
    private function fitsHardOn(User $user, TrainingSession $s): bool
    {
        $day = CarbonImmutable::parse($s->planned_date)->startOfDay();

        if ($s->isIntroRun() || $s->isFixedAppointment()) {
            return false;
        }
        if (SessionRecommendation::where('training_session_id', $s->id)->where('status', SessionRecommendation::STATUS_PENDING)->exists()) {
            return false;
        }
        if ($this->harder->hardAround($user, $day) || $this->recovery->on($user, $day) || $this->harder->raceSoon($user, $day)) {
            return false;
        }
        $longNear = TrainingSession::where('user_id', $user->id)
            ->where('type', 'long_run')
            ->whereNotIn('status', TrainingSession::DROPPED)
            ->whereDate('planned_date', '>=', $day->subDay()->toDateString())
            ->whereDate('planned_date', '<=', $day->addDay()->toDateString())
            ->exists();
        if ($longNear) {
            return false;
        }
        $event = $s->trainingPlan?->event;
        $phase = $event ? ($this->periods->phaseOn($event, $day)['key'] ?? null) : null;

        return ! in_array($phase, ['taper', 'race_week', 'past'], true);
    }

    /** Der lockere Lauf wird die verpasste Einheit — derselbe Baustein, die Dauer des lockeren Tages. */
    private function createProposal(User $user, array $proposal): ?SessionRecommendation
    {
        /** @var TrainingSession $missed */
        $missed = $proposal['missed'];
        /** @var TrainingSession $target */
        $target = $proposal['target']->fresh();
        if (! $target || ! SessionRecommendation::stillApplies($target)) {
            return null;
        }

        $fields = SessionRecommendation::FIELDS;
        $before = collect($fields)->mapWithKeys(fn ($f) => [$f => $target->{$f}])->all();
        $after  = [
            'type'            => $missed->type,
            'title'           => $missed->title,
            'description'     => $missed->description,
            'intensity'       => $missed->intensity ?: $this->writer->intensityFor($missed->type),
            'workout_variant' => $missed->workout_variant,
            'duration_min'    => (int) $target->duration_min,
        ];

        // Die Zahlen, die nach dem Annehmen gelten, aus dem Katalog.
        $draft = $target->replicate();
        $draft->planned_date = $target->planned_date;
        $draft->fill($after);
        $draft->steps = null;
        if (app(SessionStructure::class)->apply($draft, $missed->workout_variant)) {
            foreach (['duration_min', 'distance_km', 'pace_target', 'zone', 'workout_variant'] as $f) {
                $after[$f] = $draft->{$f};
            }
        }

        SessionRecommendation::where('training_session_id', $target->id)
            ->where('status', SessionRecommendation::STATUS_PENDING)
            ->update(['status' => SessionRecommendation::STATUS_EXPIRED, 'responded_at' => now()]);

        return SessionRecommendation::create([
            'user_id'             => $user->id,
            'training_session_id' => $target->id,
            'source'              => SessionRecommendation::SOURCE_COACH,
            'reason'              => 'Die Einheit vom ' . $this->writer->dayLabel($missed->planned_date->toDateString()) . ' nachholen, statt des lockeren Laufs. Lehnst du ab, bleibt die Woche, wie sie ist.',
            'before'              => $before,
            'after'               => $after,
        ]);
    }

    /** Dieselbe Form wie ein Vorschlag aus dem Chat ({@see CoachTools}). */
    private function proposalAction(SessionRecommendation $rec): array
    {
        $date = $rec->session->planned_date->toDateString();
        $when = $this->writer->dayLabel($date);

        return [
            'type'              => 'proposal',
            'label'             => "Vorschlag ({$when}): {$rec->after['title']}",
            'recommendation_id' => $rec->id,
            'date'              => $date,
            'when'              => $when,
            'before'            => $rec->before,
            'after'             => $rec->after,
            'reason'            => $rec->reason,
        ];
    }

    /** Der letzte Tag mit Training (Aktivität ohne Alltag oder abgehakte Einheit), ab `$since`. */
    private function lastTraining(User $user, ?CarbonImmutable $since): ?CarbonImmutable
    {
        $activity = Activity::where('user_id', $user->id)
            ->when($since, fn ($q) => $q->where('start_date', '>=', $since))
            ->orderByDesc('start_date')
            ->limit(50)
            ->get(['id', 'type', 'distance', 'moving_time', 'elapsed_time', 'start_date'])
            ->first(fn (Activity $a) => ! $a->isEveryday());

        $session = TrainingSession::where('user_id', $user->id)
            ->where('status', 'completed')
            ->where('type', '!=', 'rest')
            ->when($since, fn ($q) => $q->whereDate('planned_date', '>=', $since->toDateString()))
            ->orderByDesc('planned_date')
            ->value('planned_date');

        $days = array_filter([
            $activity ? CarbonImmutable::parse($activity->start_date)->startOfDay() : null,
            $session ? CarbonImmutable::parse($session)->startOfDay() : null,
        ]);

        return $days ? max($days) : null;
    }

    /** „heute“ und „morgen“ ausgeschrieben — sonst schreibt das Modell am Montag „Montag läufst du …“. */
    private function relativeDay($date, CarbonImmutable $today): string
    {
        $day   = CarbonImmutable::parse($date)->startOfDay();
        $label = $this->writer->dayLabel($day->toDateString());

        return match ((int) $today->diffInDays($day)) {
            0 => "heute ({$label})",
            1 => "morgen ({$label})",
            default => $label,
        };
    }

    private function amount(TrainingSession $s): string
    {
        if ($s->distance_km > 0) {
            return ' · ' . rtrim(rtrim(number_format((float) $s->distance_km, 1, ',', ''), '0'), ',') . ' km';
        }

        return $s->duration_min ? ' · ' . (int) $s->duration_min . ' min' : '';
    }

    private function done(User $user, string $kind, string $ref): bool
    {
        $row = CoachCheckin::where(['user_id' => $user->id, 'kind' => $kind, 'ref' => $ref])->first();

        return $row && ($row->status !== CoachCheckin::STATUS_PENDING || $row->attempts >= CoachCheckin::MAX_ATTEMPTS);
    }

    private function sentSince(User $user, CarbonImmutable $since): int
    {
        return CoachCheckin::where('user_id', $user->id)
            ->where('status', CoachCheckin::STATUS_SENT)
            ->where('sent_at', '>=', $since)
            ->count();
    }

    /** Telegram oder Push — sonst stünde die Nachricht ungelesen im Chat. */
    private function reachable(User $user): bool
    {
        return $user->hasTelegram()
            || ($user->push_notifications_enabled && $user->pushSubscriptions()->exists());
    }

    private function firstName(User $user): string
    {
        return Str::before(trim((string) $user->name), ' ') ?: 'du';
    }

    /** @return list<string> */
    private function recentCoachTexts(User $user): array
    {
        return CoachMessage::where('user_id', $user->id)->where('role', 'assistant')
            ->latest('id')->limit(5)->pluck('content')->map(fn ($c) => (string) $c)->all();
    }
}
