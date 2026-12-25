<?php

namespace App\Services\Coach;

use App\Models\Activity;
use App\Models\CoachChange;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\SessionRecommendation;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\PaceFormat;
use App\Services\Run\SessionStructure;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Die Werkzeuge des neuen Coaches (Stufe 2, 22.11.2026): fünf zum Lesen,
 * fünf zum Schreiben. Geschrieben wird am Plan nur über `plan_change`
 * ({@see PlanChange}) — mit IDs, Prüfung und Rückgängig.
 *
 * Eine Instanz gilt für eine Nachricht: sie merkt sich, ob schon
 * festgeschrieben wurde (höchstens ein Paket je Nachricht) und ob die
 * Nachricht Fremdtext trägt (dann nur Vorschläge).
 */
class CoachTools
{
    public bool $foreign = false;
    /** Ob in dieser Nachricht schon ein Paket angewendet wurde. */
    public bool $applied = false;
    /** Die Nachricht des Athleten — für die Prüfung „heute gemeint, anderer Tag getroffen“. */
    public string $question = '';
    private bool $todayWarned = false;
    /** Für das Gedächtnis: aus welcher Nachricht und über welchen Weg. */
    public ?int $messageId = null;
    public string $source = 'chat';

    public function __construct(private PlanChange $planChange, private SessionWriter $writer) {}

    public function definitions(): array
    {
        $fn = fn (string $name, string $description, array $properties, array $required = []) => ['type' => 'function', 'function' => [
            'name'        => $name,
            'description' => $description,
            'parameters'  => ['type' => 'object', 'properties' => (object) $properties] + ($required ? ['required' => $required] : []),
        ]];
        $date = ['type' => 'string', 'description' => 'YYYY-MM-DD'];

        $step = ['type' => 'object', 'properties' => [
            'op'           => ['type' => 'string', 'enum' => PlanChange::OPS, 'description' => 'set = Einheit setzen oder ersetzen (mit session_id genau diese; ohne: die Einheit dieser Sportart am Tag, sonst neu). add = zusätzlich an den Tag (z. B. Rad neben dem Lauf). move = session_id auf to_date. remove = session_id streichen. cancel = festen Termin ohne ID (appointment in get_plan, z. B. Laufclub vor dem Planstart) an date absagen.'],
            'session_id'   => ['type' => 'integer', 'description' => 'ID der Einheit aus dem Kontext oder get_plan'],
            'date'         => $date + ['description' => 'Tag für set/add ohne session_id. Standard heute.'],
            'to_date'      => $date + ['description' => 'Zieltag für move'],
            'sport'        => ['type' => 'string', 'enum' => PlanChange::SPORTS, 'description' => 'run = Laufen, bike = Rad/Zwift/ROUVY, swim = Schwimmen, strength/core/mobility, rest = Ruhetag (set). Mit session_id und anderem sport wird die Einheit umgewandelt (Lauf → Rad).'],
            'type'         => ['type' => 'string', 'enum' => array_values(array_diff(\App\Services\TrainingPlanValidator::RUN_TYPES, ['race_prep'])), 'description' => 'Lauftyp (nur sport run)'],
            'workout_id'   => ['type' => 'integer', 'description' => 'Ein gespeichertes Workout aus get_workouts einplanen (set mit session_id = statt dieser Einheit, add = zusätzlich). Bringt Ablauf, Titel und Zahlen mit — dann kein workout, blocks oder sport.'],
            'workout'      => ['type' => 'string', 'enum' => SessionWriter::workoutEnum(), 'description' => 'Baustein für den Ablauf eines Laufs (' . SessionWriter::workoutHint() . '). Abschnitte, Paces und Distanz baut das System.'],
            'bike_template' => ['type' => 'string', 'description' => 'Rad: Schlüssel einer Vorlage aus dem Rad-Katalog (bike_templates in get_workouts mit sport bike), z. B. wenn der Athlet eine bestimmte Radeinheit wie Sweet Spot oder Over-Under will. Bringt Ablauf und Dauer mit; dann kein bike_workout und keine duration_min.'],
            'bike_workout' => ['type' => 'string', 'enum' => ['easy', 'vo2', 'threshold'], 'description' => 'Rad: easy = locker, vo2 = 4-min-Intervalle, threshold = 10-min-Blöcke. Ohne: aus dem Lauf abgeleitet bzw. locker.'],
            'duration_min' => ['type' => 'integer'],
            'distance_km'  => ['type' => 'number', 'description' => 'Nur Laufen'],
            'distance_m'   => ['type' => 'integer', 'description' => 'Nur Schwimmen: Strecke in Metern, wenn der Athlet eine nennt (1000 m = 1000). Die Dauer schätzt das System aus der Schwimm-Pace des Athleten.'],
            'title'        => ['type' => 'string'],
            'description'  => ['type' => 'string', 'description' => 'Zweck und Gefühl in 1–2 Sätzen, ohne Zahlen'],
            'easy_pace'    => ['type' => 'string', 'description' => 'Nur wenn der Athlet ein Tempo für locker nennt, z. B. "6:00-6:30"'],
            'hard_pace'    => ['type' => 'string', 'description' => 'Nur wenn der Athlet ein Tempo für die harten Abschnitte nennt'],
            'open_warmup'  => ['type' => 'boolean', 'description' => 'Einlaufen endet per Lap-/Rundentaste'],
            'open_cooldown'=> ['type' => 'boolean', 'description' => 'Auslaufen endet per Lap-/Rundentaste'],
            'part'         => ['type' => 'string', 'enum' => ['am', 'pm'], 'description' => 'Nur Doppel-Schwelle: morgens/abends'],
            'exercises'    => SessionWriter::exercisesParam(),
            'blocks'       => CoachBlocks::param(),
            'reason'       => ['type' => 'string', 'description' => 'Kurz, warum (Ruhetag, Vorschlag)'],
        ], 'required' => ['op']];

        return [
            $fn('get_plan', 'Einheiten mit ID, Status, Sport, Typ und Ablauf in einem Zeitraum (höchstens 28 Tage). An vergangenen Tagen stehen auch ausgelassene Einheiten (status skipped, note „ausgelassen“ mit Grund). Dazu feste Termine ohne ID (kind appointment, absagen mit cancel) und der heutige Tagesvorschlag (kind suggestion).', ['from' => $date, 'to' => $date], ['from', 'to']),
            $fn('get_session', 'Eine Einheit mit allen Abschnitten, Beschreibung und der erledigten Aktivität.', ['id' => ['type' => 'integer']], ['id']),
            $fn('get_activities', 'Aufgezeichnete Aktivitäten im Zeitraum (höchstens 30). sport: run, bike, swim, strength oder all.', ['from' => $date, 'to' => $date, 'sport' => ['type' => 'string', 'enum' => ['all', 'run', 'bike', 'swim', 'strength']]], ['from', 'to']),
            $fn('get_health', 'Werte der Uhr (HRV, Ruhepuls, Schlaf …) und Tagesform der letzten Tage gegen die eigene Grundlinie.', ['days' => ['type' => 'integer', 'description' => '1 bis 14']]),
            $fn('get_races', 'Rennen und offene Ziele mit ID, Datum, Zielzeit und Priorität.', []),
            $fn('get_workouts', 'Gespeicherte Workouts, die du einplanen kannst: die eigenen des Athleten (own) und geteilte anderer, die für den Coach freigegeben sind. Mit ID, Sport, Ablauf und Dauer. Einplanen mit plan_change und workout_id. Mit sport bike oder all dazu bike_templates: der Rad-Katalog (Schlüssel, Name, Gruppe, Dauer, IF), einplanen mit plan_change, sport bike und bike_template.', [
                'sport' => ['type' => 'string', 'enum' => ['all', 'run', 'bike', 'swim', 'strength']],
            ]),
            $fn('plan_change', 'Die EINZIGE Art, den Plan zu ändern: ein Paket von Schritten. mode=apply, wenn der Athlet die Änderung verlangt hat; mode=propose für deine eigene Idee zu einer Einheit (der Athlet entscheidet per Knopf); mode=dry_run zum Ausprobieren ohne Wirkung. Ein Paket je Nachricht — alles in einen Aufruf. Die Antwort sagt, was danach steht, oder warum abgelehnt wurde (dann ist nichts geändert).', [
                'mode'  => ['type' => 'string', 'enum' => PlanChange::MODES],
                'steps' => ['type' => 'array', 'items' => $step, 'maxItems' => PlanChange::MAX_STEPS],
            ], ['mode', 'steps']),
            $fn('set_pause', 'Mehrtägige Trainingspause (Krankheit, Verletzung, OP, Urlaub) bis einschließlich until festlegen — until ist der LETZTE Pausentag (\"bis Donnerstag\" = das Datum des Donnerstags aus KALENDER, nicht der Tag danach). Überspringt die geplanten Einheiten bis dahin. until weglassen beendet eine laufende Pause.', [
                'until'  => $date,
                'reason' => ['type' => 'string'],
            ]),
            $fn('update_race_target', 'Zielzeit eines Rennens ändern.', [
                'event_id' => ['type' => 'integer'],
                'hours'    => ['type' => 'integer'],
                'minutes'  => ['type' => 'integer'],
            ], ['event_id', 'hours', 'minutes']),
            $fn('remember', 'Etwas merken, das der Athlet über sich sagt und das keinen festen Platz in Zone3 hat. Ein Satz in seinen Worten, höchstens 200 Zeichen, eine Sache je Eintrag (zwei Vorlieben = zwei Aufrufe). kind: vorliebe, beschwerde (gilt 14 Tage), lebensumstand, motivation, voruebergehend (bis until, sonst 7 Tage). replaces = ID eines Eintrags aus GEDÄCHTNIS, den dieser ablöst. Die Antwort nennt den gespeicherten Satz.', [
                'kind'     => ['type' => 'string', 'enum' => \App\Models\MemoryEntry::WRITABLE_KINDS],
                'text'     => ['type' => 'string'],
                'until'    => $date + ['description' => 'Letzter Tag (nur voruebergehend/beschwerde, wenn der Athlet einen nennt)'],
                'replaces' => ['type' => 'integer', 'description' => 'ID [M…] des abgelösten Eintrags'],
            ], ['kind', 'text']),
            $fn('forget', 'Einen Eintrag aus dem Gedächtnis löschen („vergiss das mit …“, Beschwerde vorbei). id = die Zahl aus [M…].', ['id' => ['type' => 'integer']], ['id']),
            $fn('save_workout', 'Eine Laufeinheit als eigenes Workout des Athleten speichern (Ich → Workouts), damit er sie wieder einplanen kann. NUR wenn der Athlet ausdrücklich darum bittet („speicher das als Workout“), nie von dir aus. Die Einheit selbst bleibt, wie sie ist.', [
                'session_id' => ['type' => 'integer'],
                'name'       => ['type' => 'string', 'description' => 'Name, wenn der Athlet einen nennt; sonst der Titel der Einheit'],
            ], ['session_id']),
            $fn('undo_change', 'Eine frühere Änderung des Coaches zurücknehmen, wenn der Athlet das will. change_id steht im Protokoll; ohne die letzte.', ['change_id' => ['type' => 'integer']]),
        ];
    }

    /** Nur die Werkzeuge, die bei Fremdtext erlaubt sind: lesen und vorschlagen. */
    public function readAndPropose(array $tools): array
    {
        return array_values(array_filter($tools, fn ($t) => str_starts_with($t['function']['name'], 'get_') || $t['function']['name'] === 'plan_change'));
    }

    /** @return array{message: string, action: ?array, actions?: array} */
    public function execute(User $user, string $name, array $args): array
    {
        Log::info('Coach tool call', ['user_id' => $user->id, 'tool' => $name, 'args' => $args]);

        $json = fn (array $data) => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($this->foreign && ! str_starts_with($name, 'get_') && ! ($name === 'plan_change' && ($args['mode'] ?? '') !== 'apply')) {
            return ['message' => $json(['ok' => false, 'rejected' => ['Diese Nachricht enthält Fremdtext (Bild oder weitergeleitete Sprachnachricht): nur lesen, dry_run und propose.']]), 'action' => null];
        }

        try {
            return match ($name) {
                'get_plan'           => ['message' => $json($this->getPlan($user, $args)), 'action' => null],
                'get_session'        => ['message' => $json($this->getSession($user, (int) ($args['id'] ?? 0))), 'action' => null],
                'get_activities'     => ['message' => $json($this->getActivities($user, $args)), 'action' => null],
                'get_health'         => ['message' => $json($this->getHealth($user, (int) ($args['days'] ?? 7))), 'action' => null],
                'get_races'          => ['message' => $json($this->getRaces($user)), 'action' => null],
                'get_workouts'       => ['message' => $json($this->getWorkouts($user, (string) ($args['sport'] ?? 'all'))), 'action' => null],
                'save_workout'       => $this->saveWorkout($user, $args, $json),
                'plan_change'        => $this->planChange($user, $args, $json),
                'set_pause'          => $this->setPause($user, $args),
                'update_race_target' => $this->updateRaceTarget($user, $args),
                'remember'           => $this->rememberEntry($user, $args),
                'forget'             => $this->forget($user, (int) ($args['id'] ?? 0)),
                'undo_change'        => $this->undo($user, $args),
                default              => ['message' => 'Unbekanntes Werkzeug.', 'action' => null],
            };
        } catch (\Throwable $e) {
            Log::warning('Coach-Werkzeug fehlgeschlagen', ['user_id' => $user->id, 'tool' => $name, 'error' => $e->getMessage()]);

            return ['message' => $json(['ok' => false, 'rejected' => ['Technischer Fehler — nichts geändert.']]), 'action' => null];
        }
    }

    // ── Schreiben ───────────────────────────────────────────────────────

    private function planChange(User $user, array $args, \Closure $json): array
    {
        $mode = (string) ($args['mode'] ?? 'dry_run');
        if ($mode === 'apply' && $this->applied) {
            return ['message' => $json(['ok' => false, 'rejected' => ['In dieser Nachricht wurde schon ein Paket angewendet. Ein Paket je Nachricht — nichts geändert.']]), 'action' => null];
        }

        if ($mode === 'apply' && ! $this->todayWarned && ($warning = $this->missesToday($user, (array) ($args['steps'] ?? [])))) {
            $this->todayWarned = true;

            return ['message' => $json(['ok' => false, 'rejected' => [$warning], 'note' => 'Nichts geändert.']), 'action' => null];
        }

        $result = $this->planChange->run($user, (array) ($args['steps'] ?? []), $mode);

        if (! $result['ok']) {
            return ['message' => $json($result), 'action' => null];
        }

        if ($mode === 'propose') {
            return $this->createProposal($user, $result['proposal'], $json);
        }

        if ($mode === 'dry_run') {
            $result['note'] = 'Nur Probe — nichts geändert. Passt es, dasselbe mit mode=apply (oder propose).';

            return ['message' => $json($result), 'action' => null];
        }

        $this->applied = true;
        $lines = $result['lines'] ?? [];
        $actions = [];
        foreach ($lines as $i => $line) {
            $actions[] = array_filter([
                'type'      => 'plan_change',
                'label'     => $line,
                'change_id' => $result['change_id'],
                'undo'      => $i === count($lines) - 1 ? true : null,
                'reload'    => true,
            ], fn ($v) => $v !== null);
        }
        $result['note'] = 'Angewendet. Die Zeilen in lines zeigt das System dem Athleten selbst unter deiner Antwort — wiederhole sie nicht wörtlich und sag nichts zu, was dort nicht steht. Rückgängig geht per Knopf.';

        return ['message' => $json($result), 'action' => $actions[0] ?? null, 'actions' => $actions];
    }

    /**
     * Spricht der Athlet von heute, und das Paket berührt keinen Tag von
     * heute? Gemeldet am 24.11.2026: „heute nicht zum Laufclub“ strich den
     * Laufclub am 01.12. Einmal je Nachricht zurück ans Modell; schickt es
     * dasselbe noch einmal, gilt es.
     */
    private function missesToday(User $user, array $steps): ?string
    {
        $m = mb_strtolower($this->question);
        if (! preg_match('/\bheute\b/u', $m)
            || preg_match('/\b(morgen|übermorgen|montag|dienstag|mittwoch|donnerstag|freitag|samstag|sonntag|nächste[nrs]?|wochenende|\d{1,2}\.\d{1,2}\.?)\b/u', $m)) {
            return null;
        }

        $today = today()->toDateString();
        $dates = [];
        foreach ($steps as $step) {
            $step = PlanChange::normalize(is_array($step) ? $step : []);
            if (! empty($step['session_id'])) {
                $s = TrainingSession::where('user_id', $user->id)->find((int) $step['session_id']);
                if ($s) $dates[] = $s->planned_date->toDateString();
            }
            foreach (['date', 'to_date'] as $key) {
                if (! empty($step[$key])) $dates[] = substr((string) $step[$key], 0, 10);
            }
            if (empty($step['session_id']) && empty($step['date']) && in_array($step['op'] ?? null, ['set', 'add', 'cancel'], true)) {
                $dates[] = $today;
            }
        }
        if (! $dates || in_array($today, $dates, true)) {
            return null;
        }

        return 'Der Athlet spricht von heute (' . $today . '), dein Paket betrifft aber ' . implode(', ', array_unique($dates)) . '. '
            . 'Meint er den Termin von heute, nimm die Einheit von heute oder — steht er ohne ID da — cancel mit date ' . $today . '. Ist wirklich der andere Tag gemeint, schick dasselbe Paket noch einmal.';
    }

    /** Wie {@see \App\Services\AI\CoachChatService::proposeSessionChange()}, über die ID. */
    private function createProposal(User $user, array $proposal, \Closure $json): array
    {
        if (! empty($proposal['open'])) {
            return $this->createOpenProposal($user, $proposal, $json);
        }

        /** @var TrainingSession $session */
        $session = $proposal['session'];
        $args    = $proposal['args'];
        $fields  = SessionRecommendation::FIELDS;
        $before  = collect($fields)->mapWithKeys(fn ($f) => [$f => $session->{$f}])->all();

        $draft = $session->replicate();
        $draft->planned_date = $session->planned_date;
        if (isset($args['blocks'])) {
            // Eigener Ablauf als Vorschlag: dieselben Blöcke baut accept() neu.
            $built = app(CoachBlocks::class)->build($args['blocks'], $user->runnerProfile);
            if (is_string($built)) {
                return ['message' => $json(['ok' => false, 'mode' => 'propose', 'rejected' => [$built]])];
            }
            CoachBlocks::applyTo($draft, $built, $args['title'] ?? null, $args['description'] ?? null, $args['type'] ?? null);
        } else {
            $this->writer->applySessionFields($draft, $args, $user);
        }
        $after = collect($fields)->mapWithKeys(fn ($f) => [$f => $draft->{$f}])->all();
        if (isset($args['blocks'])) {
            $after['blocks'] = $args['blocks'];
        } elseif ($draft->workout_variant === null && is_array($draft->steps) && $draft->steps && $this->writer->isRun($draft->type)) {
            // Ein eigener Ablauf, den der Vorschlag nicht anfasst, bleibt beim Annehmen.
            $after['own_steps'] = $draft->steps;
        }
        if (! empty($draft->exercises)) $after['exercises'] = $draft->exercises;
        if ($p = SessionStructure::normalizePace($args['easy_pace'] ?? null)) $after['easy_pace'] = $p;
        if ($p = SessionStructure::normalizePace($args['hard_pace'] ?? null)) $after['hard_pace'] = $p;
        $open = SessionStructure::openEnds($draft->steps);
        if ($open['warmup'] || $open['cooldown']) {
            $after['open_warmup']   = $open['warmup'];
            $after['open_cooldown'] = $open['cooldown'];
        }

        SessionRecommendation::where('training_session_id', $session->id)
            ->where('status', SessionRecommendation::STATUS_PENDING)
            ->update(['status' => SessionRecommendation::STATUS_EXPIRED, 'responded_at' => now()]);

        $reason = trim($proposal['reason']) ?: null;
        $rec = SessionRecommendation::create([
            'user_id'             => $user->id,
            'training_session_id' => $session->id,
            'source'              => SessionRecommendation::SOURCE_COACH,
            'reason'              => $reason,
            'before'              => $before,
            'after'               => $after,
        ]);

        $date = $session->planned_date->toDateString();
        $when = $this->writer->dayLabel($date);

        return [
            'message' => $json(['ok' => true, 'mode' => 'propose', 'recommendation_id' => $rec->id, 'note' => 'Vorschlag angelegt, der Plan bleibt unverändert, bis der Athlet annimmt. Sag ihm, dass es ein Vorschlag ist.']),
            'action'  => [
                'type'              => 'proposal',
                'label'             => "Vorschlag ({$when}): {$after['title']}",
                'recommendation_id' => $rec->id,
                'date'              => $date,
                'when'              => $when,
                'before'            => $before,
                'after'             => $after,
                'reason'            => $reason,
            ],
        ];
    }

    /**
     * Ein Vorschlag für eine neue Einheit oder einen Sportwechsel (Vorschau,
     * Jan am 25.12.2026): er hängt an keinem Trainingstag-Eintrag, sondern am
     * Datum, und trägt den Schritt, den das Annehmen anwendet.
     */
    private function createOpenProposal(User $user, array $proposal, \Closure $json): array
    {
        $date = $proposal['date'];

        SessionRecommendation::where('user_id', $user->id)
            ->whereNull('training_session_id')
            ->whereDate('planned_date', $date)
            ->where('status', SessionRecommendation::STATUS_PENDING)
            ->update(['status' => SessionRecommendation::STATUS_EXPIRED, 'responded_at' => now()]);

        $reason = trim($proposal['reason']) ?: null;
        $after  = $proposal['after'] + ['extra' => (bool) $proposal['extra'], 'plan_steps' => $proposal['steps']];
        $rec = SessionRecommendation::create([
            'user_id'      => $user->id,
            'planned_date' => $date,
            'source'       => SessionRecommendation::SOURCE_COACH,
            'reason'       => $reason,
            'before'       => $proposal['before'] ?? [],
            'after'        => $after,
        ]);

        $when = $this->writer->dayLabel($date);

        return [
            'message' => $json(['ok' => true, 'mode' => 'propose', 'recommendation_id' => $rec->id, 'note' => 'Vorschlag angelegt, der Athlet sieht ihn als Karte mit Annehmen und Ablehnen. Der Plan bleibt unverändert, bis er annimmt. Sag ihm kurz, dass es ein Vorschlag ist, und frag NICHT zusätzlich „Soll ich das eintragen?“.']),
            'action'  => [
                'type'              => 'proposal',
                'label'             => "Vorschlag ({$when}): {$after['title']}",
                'recommendation_id' => $rec->id,
                'date'              => $date,
                'when'              => $when,
                'before'            => $proposal['before'],
                // Der Schritt selbst gehört nicht in den Chat.
                'after'             => array_diff_key($after, ['plan_steps' => 1, 'steps' => 1]),
                'extra'             => (bool) $proposal['extra'],
                'reason'            => $reason,
            ],
        ];
    }

    private function setPause(User $user, array $args): array
    {
        $profile = $user->runnerProfile ?? RunnerProfile::firstOrCreate(['user_id' => $user->id]);

        if (empty($args['until'])) {
            if (! $profile->isPausedOn()) {
                return ['message' => 'Es läuft keine Pause.', 'action' => null];
            }
            $profile->endPause();
            $this->writer->invalidateCoachCaches($user);

            return ['message' => 'Pause beendet.', 'action' => ['type' => 'training_resumed', 'label' => 'Pause beendet', 'reload' => true]];
        }

        try {
            $until = CarbonImmutable::parse($args['until'])->toDateString();
        } catch (\Throwable) {
            return ['message' => 'Ungültiges Datum.', 'action' => null];
        }
        if ($until < today()->toDateString()) {
            return ['message' => 'Das Enddatum liegt in der Vergangenheit.', 'action' => null];
        }

        $reason = mb_substr(trim((string) ($args['reason'] ?? '')), 0, 160) ?: null;
        $profile->startPause($until, $reason);
        $count = TrainingSession::where('user_id', $user->id)
            ->whereDate('planned_date', '>=', today()->toDateString())
            ->whereDate('planned_date', '<=', $until)
            ->where('status', 'planned')
            ->update(['status' => 'skipped']);
        $this->writer->invalidateCoachCaches($user);

        return [
            'message' => 'Pause bis einschließlich ' . $this->writer->dayLabel($until) . " ({$until}) gespeichert, {$count} Einheiten übersprungen. Nenne dem Athleten genau diesen Tag; war ein anderer gemeint, set_pause gleich mit dem richtigen Datum wiederholen.",
            'action'  => ['type' => 'training_paused', 'label' => 'Pause bis einschließlich ' . $this->writer->dayLabel($until) . ($reason ? " ({$reason})" : ''), 'reload' => true],
        ];
    }

    private function updateRaceTarget(User $user, array $args): array
    {
        $event = Event::where('id', (int) ($args['event_id'] ?? 0))->where('user_id', $user->id)->first();
        if (! $event) {
            return ['message' => 'Rennen nicht gefunden — mit get_races nachsehen.', 'action' => null];
        }
        $event->target_time_hours   = max(0, (int) ($args['hours'] ?? 0));
        $event->target_time_minutes = max(0, min(59, (int) ($args['minutes'] ?? 0)));
        $event->save();
        $this->writer->invalidateCoachCaches($user);
        $formatted = $event->target_time_formatted ?? 'aktualisiert';

        return ['message' => "Zielzeit gespeichert: {$formatted}.", 'action' => ['type' => 'event_updated', 'label' => "Zielzeit {$event->name}: {$formatted}", 'reload' => true]];
    }

    /**
     * Stufe 3: ein Eintrag mit Art. Was einen festen Platz hat (Pause,
     * Zielzeit, eine Einheit), lehnt das Werkzeug ab und nennt den richtigen
     * Weg — eine Notiz wirkt nicht auf den Plan (Weisheitszahn-OP).
     */
    private function rememberEntry(User $user, array $args): array
    {
        $text = trim((string) ($args['text'] ?? $args['fact'] ?? ''));
        $kind = (string) ($args['kind'] ?? 'vorliebe');

        if ($misplaced = self::misplaced($text)) {
            return ['message' => "Nicht gemerkt: {$misplaced}", 'action' => null];
        }

        $result = CoachMemory::remember(
            $user,
            in_array($kind, \App\Models\MemoryEntry::WRITABLE_KINDS, true) ? $kind : 'vorliebe',
            $text,
            $this->source,
            isset($args['until']) ? (string) $args['until'] : null,
            ! empty($args['replaces']) ? (int) $args['replaces'] : null,
            $this->messageId,
        );

        if (! $result['ok']) {
            return ['message' => 'Nicht gemerkt: ' . $result['error'], 'action' => null];
        }

        $entry = $result['entry'];
        $until = $entry->valid_until ? ' (gilt bis ' . $this->writer->dayLabel($entry->valid_until->toDateString()) . ')' : '';
        $what  = $result['refreshed'] ? 'Stand schon im Gedächtnis, aufgefrischt' : ($result['replaced'] ? "Gemerkt, ersetzt [M{$result['replaced']->id}]" : 'Gemerkt');

        return [
            'message' => "{$what}: [M{$entry->id}] {$entry->label()}{$until}: „{$entry->text}“. Bestätige dem Athleten genau diesen Satz.",
            'action'  => ['type' => 'memory', 'memory_id' => $entry->id, 'label' => 'Gemerkt: ' . $entry->text],
        ];
    }

    private function forget(User $user, int $id): array
    {
        $entry = CoachMemory::forget($user, $id);
        if (! $entry) {
            return ['message' => "Eintrag {$id} gibt es nicht — IDs stehen im GEDÄCHTNIS. Nichts gelöscht.", 'action' => null];
        }

        return ['message' => "Gelöscht: [M{$id}] „{$entry->text}“.", 'action' => ['type' => 'memory_forgotten', 'label' => 'Vergessen: ' . $entry->text]];
    }

    /** Hat der Satz einen festen Platz? Dann der Hinweis auf das richtige Werkzeug. */
    public static function misplaced(string $text): ?string
    {
        $t = mb_strtolower($text);
        if (preg_match('/\b(krank|erkältet|grippe|corona|covid|op\b|operation|operiert|pausier|laufpause|trainingspause)/u', $t)) {
            return 'Krankheit, OP oder Pause gehört in set_pause (bis zum letzten Pausentag), nicht ins Gedächtnis.';
        }
        if (preg_match('/\bzielzeit\b/u', $t)) {
            return 'Eine Zielzeit gehört zum Rennen: update_race_target.';
        }

        return null;
    }

    private function undo(User $user, array $args): array
    {
        $change = CoachChange::where('user_id', $user->id)
            ->when(! empty($args['change_id']), fn ($q) => $q->whereKey((int) $args['change_id']))
            ->whereNull('undone_at')
            ->latest('id')
            ->first();

        if (! $change) {
            return ['message' => 'Keine offene Änderung zum Zurücknehmen gefunden.', 'action' => null];
        }
        if ($blocker = $change->undoBlocker()) {
            return ['message' => $blocker, 'action' => null];
        }
        $change->undo();

        return ['message' => 'Zurückgenommen: ' . implode('; ', $change->lines ?? []), 'action' => ['type' => 'plan_undone', 'label' => 'Rückgängig: ' . implode('; ', $change->lines ?? []), 'reload' => true]];
    }

    // ── Lesen ───────────────────────────────────────────────────────────

    private function range(array $args, int $maxDays): array
    {
        try {
            $from = CarbonImmutable::parse($args['from'] ?? today())->startOfDay();
            $to   = CarbonImmutable::parse($args['to'] ?? $from)->startOfDay();
        } catch (\Throwable) {
            $from = $to = CarbonImmutable::today();
        }
        if ($to < $from) [$from, $to] = [$to, $from];
        if ($from->diffInDays($to) > $maxDays) $to = $from->addDays($maxDays);

        return [$from, $to];
    }

    private function getPlan(User $user, array $args): array
    {
        [$from, $to] = $this->range($args, 28);

        $sessions = TrainingSession::with('activity')
            ->where('user_id', $user->id)
            ->whereDate('planned_date', '>=', $from->toDateString())
            ->whereDate('planned_date', '<=', $to->toDateString())
            ->orderBy('planned_date')->orderBy('sort_order')->orderBy('id')
            ->get();

        // Ab heute nur, was gilt (aktiver Plan oder ohne Plan, wie Heute und
        // Kalender) und nichts Ausgelassenes: das gehört nicht mehr zur
        // Woche. Davor ist es Verlauf, auch aus einem früheren Plan — und
        // dort steht eine ausgelassene Einheit als „ausgelassen“ (Jan,
        // 05.12.2026: der Coach fand „für letzte Woche keine hinterlegten
        // Einheiten“, obwohl der Athlet zwei ausgelassen hatte).
        $current  = TrainingSession::currentFor($user)->whereDate('planned_date', '>=', today()->toDateString())->pluck('id')->flip();
        $sessions = $sessions->filter(fn ($s) => $s->planned_date->lt(today())
            || ($s->status !== 'skipped' && $current->has($s->id)))->values();

        $pause = $user->runnerProfile?->pauseSpan();

        $pending = SessionRecommendation::where('user_id', $user->id)->where('status', SessionRecommendation::STATUS_PENDING)->pluck('training_session_id')->all();

        // Feste Termine, die noch kein Plan trägt (vor dem Planstart oder
        // ohne Plan) — sonst fand der Coach nur den nächsten gespeicherten
        // Laufclub (24.11.2026).
        $extra = collect(\App\Services\Plan\FixedAppointment::unplanned($user, $from, $to))->map(fn ($f) => [
            'kind'    => 'appointment',
            'date'    => $f['planned_date'],
            'weekday' => $this->writer->dayLabel($f['planned_date']),
            'type'    => $f['type'],
            'label'   => $f['title'],
            'note'    => 'Fester Termin aus dem Wochenraster, keine ID. Absagen: plan_change op cancel mit date.',
        ]);

        // Der Tagesvorschlag, den „Heute“ zeigt, wenn heute nichts steht.
        // Der gespeicherte liegt an einer Stelle (`TrainingToday`) — sie
        // liefert nichts, wenn der Athlet den Tag bewusst geleert hat.
        $today = today()->toDateString();
        if ($from->toDateString() <= $today && $today <= $to->toDateString()
            && ! $sessions->contains(fn ($s) => $s->planned_date->toDateString() === $today)
            && ! $extra->contains('date', $today)) {
            $rec = app(\App\Services\Plan\TrainingToday::class)->storedSuggestion($user);
            if ($rec) {
                $extra->push([
                    'kind'    => 'suggestion',
                    'date'    => $today,
                    'weekday' => $this->writer->dayLabel($today),
                    'type'    => $rec['type'],
                    'label'   => trim(($rec['title'] ?? '') . (! empty($rec['duration_min']) ? " {$rec['duration_min']} min" : '')),
                    'note'    => 'Tagesvorschlag auf „Heute“, keine ID. Ersetzen: set/add mit date heute; Ruhe: set sport rest.',
                ]);
            }
        }

        return [
            'from'     => $from->toDateString(),
            'to'       => $to->toDateString(),
            'without_id' => $extra->values()->all() ?: null,
            'sessions' => $sessions->map(fn ($s) => array_filter([
                'id'       => $s->id,
                'date'     => $s->planned_date->toDateString(),
                'weekday'  => $this->writer->dayLabel($s->planned_date->toDateString()),
                'status'   => $s->status,
                'note'     => $s->status === 'skipped' ? $this->skippedNote($s, $pause) : null,
                'sport'    => $this->planChange->sportOf($s),
                'type'     => $s->type,
                'label'    => $this->planChange->label($s),
                'pinned'   => $s->pinned_at ? true : null,
                'proposal_open' => in_array($s->id, $pending, true) ? true : null,
                'steps'    => trim(preg_replace('/\s*Bestätige dem Athleten.*$/u', '', $this->writer->stepsLine($s))) ?: null,
            ]))->values()->all(),
        ];
    }

    /**
     * Was der Coach über eine ausgelassene Einheit eines vergangenen Tages
     * liest: das Wort, das der Athlet in der App sieht, und der Grund, wenn
     * es einen gibt (selbst eingetragen oder die Trainingspause).
     */
    private function skippedNote(TrainingSession $s, ?array $pause): string
    {
        $reason = trim((string) $s->skip_reason);
        if ($reason === '' && $pause && $s->planned_date->betweenIncluded($pause['from'], $pause['until'])) {
            $reason = 'Trainingspause' . ($pause['reason'] ? ': ' . $pause['reason'] : '');
        }

        return 'ausgelassen' . ($reason !== '' ? " (Grund: {$reason})" : '');
    }

    /**
     * Was der Coach einplanen darf (Jan, 16.12.2026): eigene Workouts und
     * geteilte, die ein Admin für den Coach freigegeben hat.
     */
    private function getWorkouts(User $user, string $sport): array
    {
        $resolver = app(\App\Services\WorkoutPaceResolver::class);
        $rows = \App\Models\Workout::forCoach($user->id)
            ->orderByRaw('user_id = ? desc', [$user->id])
            ->orderByDesc('last_used_at')->orderBy('name')
            ->limit(40)->get()
            ->filter(fn ($w) => $sport === 'all' || $sport === '' || match ($sport) {
                'strength' => $w->isStrength(),
                default    => PlanChange::sportOfWorkout($w) === $sport,
            })
            ->map(function (\App\Models\Workout $w) use ($user, $resolver) {
                $kind = PlanChange::sportOfWorkout($w);
                $structure = null;
                if ($kind === 'run') {
                    $steps = $resolver->resolve($w, $user->runnerProfile)['steps'] ?? [];
                    $structure = $steps ? CoachBlocks::summary($steps) : null;
                }

                return array_filter([
                    'id'           => $w->id,
                    'name'         => $w->name,
                    'sport'        => $kind,
                    'type'         => $w->type,
                    'own'          => $w->user_id === $user->id ? true : null,
                    'structure'    => $structure,
                    'duration_min' => $w->estimated_duration_min,
                    'distance_km'  => $kind === 'run' ? $w->estimated_distance_km : null,
                    'description'  => $w->description ? mb_substr($w->description, 0, 160) : null,
                ], fn ($v) => $v !== null && $v !== '');
            })->values()->all();

        $templates = null;
        if (in_array($sport, ['all', '', 'bike'], true)) {
            $templates = array_map(fn (array $t) => [
                'key' => $t['key'], 'name' => $t['name'], 'group' => $t['group'],
                'duration_min' => $t['duration_min'], 'if' => $t['if'],
            ], app(\App\Services\Workouts\WorkoutTemplates::class)->cyclingFor($user->runnerProfile));
        }

        return array_filter(['workouts' => $rows, 'bike_templates' => $templates, 'note' => $rows ? null : 'Keine gespeicherten Workouts. Der Athlet legt sie unter Ich → Workouts an, oder du speicherst eine Einheit mit save_workout, wenn er das will.'], fn ($v) => $v !== null);
    }

    private function saveWorkout(User $user, array $args, \Closure $json): array
    {
        $session = TrainingSession::where('user_id', $user->id)->find((int) ($args['session_id'] ?? 0));
        if (! $session) {
            return ['message' => $json(['ok' => false, 'rejected' => ['Einheit gibt es nicht. Mit get_plan nachsehen.']]), 'action' => null];
        }
        if ($why = \App\Services\Workouts\WorkoutFromSession::refusal($session)) {
            return ['message' => $json(['ok' => false, 'rejected' => [$why]]), 'action' => null];
        }

        $workout = app(\App\Services\Workouts\WorkoutFromSession::class)->save($session, $user, $args['name'] ?? null);

        return [
            'message' => $json(['ok' => true, 'workout_id' => $workout->id, 'name' => $workout->name, 'note' => 'Gespeichert unter Ich → Workouts. Die Einheit bleibt, wie sie ist. Das System zeigt dem Athleten eine Zeile dazu.']),
            'action'  => ['type' => 'workout_saved', 'workout_id' => $workout->id, 'label' => "Als Workout gespeichert: {$workout->name}"],
        ];
    }

    private function getSession(User $user, int $id): array
    {
        $s = TrainingSession::with('activity')->where('user_id', $user->id)->find($id);
        if (! $s) {
            return ['ok' => false, 'error' => "Einheit {$id} gibt es nicht."];
        }

        $out = [
            'id'          => $s->id,
            'date'        => $s->planned_date->toDateString(),
            'status'      => $s->status,
            'sport'       => $this->planChange->sportOf($s),
            'type'        => $s->type,
            'title'       => $s->titleWithDayPart(),
            'description' => $s->description,
            'duration_min'=> $s->duration_min,
            'distance_km' => $this->planChange->sportOf($s) === 'run' ? $s->distance_km : null,
            'pace_target' => $s->pace_target,
            'steps'       => $s->steps,
            'exercises'   => collect($s->exercises ?? [])->map(fn ($e) => trim(($e['name'] ?? $e['key'] ?? '') . ' ' . ($e['sets'] ?? '') . '×' . ($e['reps'] ?? '')))->all() ?: null,
            'review'      => $s->coach_review ? mb_substr($s->coach_review, 0, 400) : null,
            'rating'      => $s->rating ?? null,
            'notes'       => $s->notes ?? null,
        ];
        if ($s->activity && ! $s->activity->isStravaOnly()) {
            $out['activity'] = $this->activityRow($s->activity);
        } elseif ($s->activity) {
            $out['activity'] = 'aufgezeichnet (Zahlen nicht verfügbar)';
        }

        return array_filter($out, fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    private function getActivities(User $user, array $args): array
    {
        [$from, $to] = $this->range($args, 90);
        $types = match ($args['sport'] ?? 'all') {
            'run'      => Activity::RUN_TYPES,
            'bike'     => ['Ride', 'VirtualRide', 'EBikeRide', 'MountainBikeRide', 'GravelRide'],
            'swim'     => ['Swim'],
            'strength' => ['WeightTraining', 'Workout', 'Crossfit'],
            default    => null,
        };

        $rows = $user->activities()->withoutStravaOnly()
            ->whereBetween('start_date', [$from->startOfDay(), $to->endOfDay()])
            ->when($types, fn ($q) => $q->whereIn('type', $types))
            ->orderByDesc('start_date')
            ->limit(30)
            ->get(Activity::SUMMARY_COLUMNS);

        return ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'activities' => $rows->map(fn ($a) => $this->activityRow($a))->all()];
    }

    private function activityRow(Activity $a): array
    {
        return array_filter([
            'date'  => $a->start_date?->format('Y-m-d H:i'),
            'name'  => $a->name,
            'type'  => $a->type,
            'km'    => $a->distance ? round($a->distance / 1000, 2) : null,
            'min'   => $a->moving_time ? (int) round($a->moving_time / 60) : null,
            'pace'  => $a->average_speed > 0 && $a->isRun() ? PaceFormat::fromSpeed((float) $a->average_speed) . ' min/km' : null,
            'hr'    => $a->average_heartrate ? (int) $a->average_heartrate : null,
            'watts' => $a->weighted_average_watts ?: ($a->average_watts ?: null),
            'elev'  => $a->total_elevation_gain ? (int) $a->total_elevation_gain : null,
        ], fn ($v) => $v !== null);
    }

    private function getHealth(User $user, int $days): array
    {
        $days = max(1, min(14, $days));
        $out = ['days' => []];
        $summary = app(\App\Services\GarminHealthSummary::class);

        for ($i = 0; $i < $days; $i++) {
            $day = CarbonImmutable::today()->subDays($i);
            $row = ['date' => $day->toDateString()];
            if ($user->receivesHealthMetrics()) {
                $h = $summary->forDay($user->id, $day);
                if ($h['has_data']) {
                    $row['watch'] = $h['lines'];
                    if ($h['flags']) $row['flags'] = $h['flags'];
                }
            }
            if ($w = $user->wellbeingEntries()->whereDate('date', $day->toDateString())->first()) {
                $row['tagesform'] = "Energie {$w->energy_level}/10, Schlaf {$w->sleep_quality}/10, Stimmung {$w->mood}/10" . ($w->is_sick ? ', krank' : '') . ($w->notes ? ", Notiz: {$w->notes}" : '');
            }
            $out['days'][] = $row;
        }

        if ($user->receivesHealthMetrics() && ($r = app(\App\Services\Readiness\ReadinessService::class)->forDay($user, CarbonImmutable::today()))) {
            $out['readiness_today'] = \App\Services\Readiness\ReadinessService::promptLine($r);
        }

        return $out;
    }

    private function getRaces(User $user): array
    {
        $events = $user->events()->where('event_date', '>=', today()->subDays(14))->orderBy('event_date')->limit(8)->get();

        return ['races' => $events->map(fn ($e) => array_filter([
            'id'       => $e->id,
            'name'     => $e->name,
            'date'     => $e->event_date->toDateString(),
            'distance' => $e->distance_label,
            'target'   => $e->target_time_formatted,
            'priority' => $e->priority,
            'open_goal'=> $e->goal_type === 'open' ? ($e->open_focus ?? true) : null,
        ]))->values()->all()];
    }
}
