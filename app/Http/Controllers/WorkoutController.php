<?php

namespace App\Http\Controllers;

use App\Models\Workout;
use App\Services\WorkoutPaceResolver;
use App\Services\Workouts\WorkoutTemplates;
use App\Services\Workouts\WorkoutSessions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class WorkoutController extends Controller
{
    // ── Pages ─────────────────────────────────────────────────────────────────

    public function index()
    {
        $workouts = Workout::where('user_id', Auth::id())
            ->orderByDesc('updated_at')
            ->get()
            ->map(fn ($w) => $this->formatWorkout($w));

        $paceZones = Auth::user()->runnerProfile?->calculatePaceZones() ?? [];

        return Inertia::render('Workouts/Index', [
            'workouts'   => $workouts,
            'paceZones'  => $paceZones,
        ]);
    }

    public function list()
    {
        $workouts = Workout::where('user_id', Auth::id())
            ->orderByDesc('updated_at')
            ->get()
            ->map(fn ($w) => $this->formatWorkout($w));

        return response()->json(['workouts' => $workouts]);
    }

    public function create()
    {
        $paceZones = Auth::user()->runnerProfile?->calculatePaceZones() ?? [];

        return Inertia::render('Workouts/Builder', [
            'workout'   => null,
            'paceZones' => $paceZones,
            'tempo'     => app(WorkoutPaceResolver::class)->choices(Auth::user()->runnerProfile),
            // Wizard Schritt 2 „Womit starten?“: leer oder eine Vorlage zum Anpassen.
            'templates' => app(WorkoutTemplates::class)->forProfile(Auth::user()->runnerProfile),
            'blank'     => WorkoutTemplates::blank(),
        ]);
    }

    public function edit(Workout $workout)
    {
        abort_if($workout->user_id !== Auth::id(), 403);

        $paceZones = Auth::user()->runnerProfile?->calculatePaceZones() ?? [];

        return Inertia::render('Workouts/Builder', [
            'workout'   => $this->formatWorkout($workout),
            'paceZones' => $paceZones,
            'tempo'     => app(WorkoutPaceResolver::class)->choices(Auth::user()->runnerProfile),
        ]);
    }

    // ── CRUD API ──────────────────────────────────────────────────────────────

    public function store(Request $request)
    {
        $data = $this->validateWorkout($request);

        $blocks   = WorkoutPaceResolver::normalizeBlocks($data['blocks']);
        $distM    = Workout::computeDistanceM($blocks);
        $durSec   = Workout::computeDurationSec($blocks);

        $workout = Workout::create([
            'user_id'                => Auth::id(),
            'name'                   => $data['name'],
            'type'                   => $data['type'],
            'description'            => $data['description'] ?? null,
            'blocks'                 => $blocks,
            'tags'                   => $data['tags'] ?? [],
            'estimated_distance_km'  => $distM  > 0 ? round($distM / 1000, 2) : null,
            'estimated_duration_min' => $durSec > 0 ? (int) ceil($durSec / 60)  : null,
        ]);

        return response()->json(['workout' => $this->formatWorkout($workout)]);
    }

    public function update(Request $request, Workout $workout)
    {
        abort_if($workout->user_id !== Auth::id(), 403);

        $data   = $this->validateWorkout($request);
        $blocks = WorkoutPaceResolver::normalizeBlocks($data['blocks']);
        $distM  = Workout::computeDistanceM($blocks);
        $durSec = Workout::computeDurationSec($blocks);

        $workout->update([
            'name'                   => $data['name'],
            'type'                   => $data['type'],
            'description'            => $data['description'] ?? null,
            'blocks'                 => $blocks,
            'tags'                   => $data['tags'] ?? [],
            'estimated_distance_km'  => $distM  > 0 ? round($distM / 1000, 2) : null,
            'estimated_duration_min' => $durSec > 0 ? (int) ceil($durSec / 60)  : null,
        ]);

        // Eingeplante Einheiten aus diesem Workout: der Builder fragt, ob sie
        // mitziehen sollen (Jan, 08.12.2026: alle vorausgewählt, einzeln
        // abwählbar).
        $scheduled = app(WorkoutSessions::class)->scheduled($workout, $request->user())
            ->map(fn ($s) => WorkoutSessions::present($s))->values();

        return response()->json([
            'workout'   => $this->formatWorkout($workout->fresh()),
            'scheduled' => $scheduled,
        ]);
    }

    /** Die ausgewählten eingeplanten Einheiten mit dem geänderten Workout füllen. */
    public function refill(Request $request, Workout $workout, WorkoutSessions $sessions)
    {
        abort_if($workout->user_id !== Auth::id(), 403);

        $data = $request->validate([
            'sessions'   => ['present', 'array', 'max:100'],
            'sessions.*' => ['integer'],
        ]);

        $count = $sessions->refill($workout, $request->user(), $data['sessions']);

        Log::info('Eingeplante Einheiten an geändertes Workout angepasst', [
            'user_id' => Auth::id(), 'workout_id' => $workout->id, 'sessions' => $count,
        ]);

        return response()->json(['updated' => $count]);
    }

    /**
     * Was an einem Tag steht — für „statt oder zusätzlich“ beim Einplanen.
     * `instead` ist die Einheit, die der Builder vorschlägt zu ersetzen
     * (Jan, 08.12.2026: steht dort schon ein Lauf, ist „statt“ vorausgewählt).
     */
    public function day(Request $request)
    {
        $data = $request->validate(['date' => ['required', 'date', 'after_or_equal:today']]);
        $user = $request->user();

        $items = \App\Models\TrainingSession::currentFor($user)
            ->whereDate('planned_date', $data['date'])
            ->where('status', 'planned')
            ->orderBy('sort_order')
            ->get()
            ->map(fn ($s) => [
                'id'          => $s->id,
                'title'       => $s->titleWithDayPart(),
                'type'        => $s->type,
                'type_label'  => \App\Models\TrainingSession::TYPE_LABELS[$s->type] ?? $s->type,
                'replaceable' => self::replaceable($s),
                'run'         => $s->isRun() || $s->type === 'rest',
            ])
            ->values();

        $instead = $items->first(fn ($i) => $i['replaceable'] && $i['run']);

        return response()->json([
            'sessions' => $items,
            'instead'  => $instead['id'] ?? null,
        ]);
    }

    /**
     * Darf ein Workout diese Einheit ersetzen? Offen und kein Rennen. Ein
     * fester Termin (Laufclub) schon: das eigene Workout dort bleibt stehen
     * und geht auf die Uhr (Jan, 08.12.2026).
     */
    private static function replaceable(\App\Models\TrainingSession $s): bool
    {
        return $s->status === 'planned' && $s->type !== 'race_prep';
    }

    public function destroy(Workout $workout)
    {
        abort_if($workout->user_id !== Auth::id(), 403);
        $workout->delete();
        return response()->json(['success' => true]);
    }

    public function duplicate(Workout $workout)
    {
        abort_if($workout->user_id !== Auth::id(), 403);

        $copy = $workout->replicate();
        $copy->name      = $workout->name . ' (Kopie)';
        $copy->times_used = 0;
        $copy->last_used_at = null;
        $copy->save();

        return response()->json(['workout' => $this->formatWorkout($copy)]);
    }

    // ── Garmin ────────────────────────────────────────────────────────────────


    /**
     * Ein eigenes Workout freigeben oder die Freigabe zuruecknehmen.
     *
     * Nur der Ersteller. Ein Admin kann eine Freigabe zwar beenden, aber
     * ueber einen anderen Weg — und niemand kann ein fremdes Workout
     * aendern.
     */
    public function togglePublic(Request $request, Workout $workout)
    {
        abort_unless($workout->user_id === Auth::id(), 403);

        $makePublic = ! $workout->is_public;

        $workout->update([
            'is_public'    => $makePublic,
            'published_at' => $makePublic ? now() : null,
            // Eine erneute Freigabe loescht den Vermerk des Admins — sonst
            // stuende dort dauerhaft ein Grund, der nicht mehr gilt.
            'unpublished_reason' => null,
        ]);

        return response()->json(['workout' => $this->formatWorkout($workout->fresh())]);
    }

    /**
     * Die freigegebenen Workouts aller Athleten, gerechnet fuer DIESEN.
     *
     * Nach Lauftyp gruppiert — das ist die Frage, mit der ein Athlet hier
     * ankommt: „ich habe Bock auf Intervalle", nicht „ich suche Workout 47".
     */
    public function shared(Request $request, \App\Services\WorkoutPaceResolver $resolver)
    {
        $profile = $request->user()->runnerProfile;

        $user = $request->user();

        $present = function (Workout $w) use ($resolver, $profile, $user) {
            $resolved = $resolver->resolve($w, $profile);

            return [
                'id'           => $w->id,
                'name'         => $w->name,
                'description'  => $w->description,
                'type'         => $w->type,
                'tags'         => $w->tags ?? [],
                'author'       => $w->user_id === $user->id ? 'dir' : ($w->user?->name ?? 'Zone3'),
                'is_mine'      => $w->user_id === $user->id,
                'times_used'   => $w->times_used,
                'duration_min' => $resolved['duration_min'],
                'distance_km'  => $resolved['distance_km'],
                'pace_target'  => $resolved['pace_target'],
                'steps'        => $resolved['steps'],
            ];
        };

        // Geteilt: was andere freigegeben haben. Die eigenen stehen unter
        // „Meine Workouts“, freigegeben oder nicht (Jan, 08.12.2026).
        $shared = Workout::shared()
            ->where('user_id', '!=', $user->id)
            // Was der Athlet gemeldet hat, sieht er nicht mehr.
            ->whereDoesntHave('reports', fn ($q) => $q->where('user_id', $user->id))
            ->with('user:id,name')
            ->orderByDesc('times_used')
            ->orderBy('name')
            ->get()
            ->map($present)
            ->groupBy('type');

        $mine = Workout::where('user_id', $user->id)
            ->orderByDesc('last_used_at')
            ->orderByDesc('updated_at')
            ->get()
            ->map($present)
            ->groupBy('type');

        return response()->json([
            'workouts' => $shared,
            'mine'     => $mine,
            'types'    => \App\Models\TrainingSession::TYPE_LABELS,
            // Ohne Schwellenpace bleiben die Paces leer. Das gehoert gesagt,
            // statt „—" zu zeigen und den Athleten raten zu lassen.
            'has_paces' => (bool) ($profile?->threshold_speed),
        ]);
    }

    /**
     * Ein freigegebenes Workout auf eine geplante Einheit anwenden.
     *
     * Sie ersetzt die Einheit und bekommt `pinned_at` — der Athlet hat sie
     * ausgesucht, die naechste Neuberechnung darf sie nicht wegwerfen.
     */
    public function applyToSession(
        Request $request,
        \App\Models\TrainingSession $session,
        Workout $workout,
        \App\Services\WorkoutPaceResolver $resolver,
    ) {
        abort_unless($session->user_id === Auth::id(), 403);

        // Fremde Workouts nur, wenn sie freigegeben sind. Eigene immer.
        abort_unless($workout->is_public || $workout->user_id === Auth::id(), 403);

        if ($session->status !== 'planned') {
            return back()->with('error', 'Diese Einheit ist schon abgeschlossen.');
        }

        app(WorkoutSessions::class)->schedule($request->user(), $workout, $session->planned_date->toDateString(), $session);

        Log::info('Workout auf Einheit angewendet', [
            'user_id'    => Auth::id(),
            'session_id' => $session->id,
            'workout_id' => $workout->id,
            'author_id'  => $workout->user_id,
        ]);

        return back()->with('success', "„{$workout->name}\u{201C} steht jetzt f\u{00FC}r diesen Tag.");
    }

    /**
     * Ein Workout an einem Tag einplanen — als echte Einheit in Zone3.
     *
     * Zone3 ist die Wahrheit, die Uhr folgt (Entscheidung von Jan,
     * 28.10.2026). Vorher legte „Senden" das Workout nur bei Garmin an; in
     * Zone3 stand es nirgends, und verschieben oder loeschen erreichte die Uhr
     * nie. Jetzt entsteht eine Einheit, und der Garmin-Abgleich nimmt sie mit
     * wie jede andere.
     *
     * Sie kommt **zusaetzlich**, nicht statt des geplanten Laufs: wer an
     * einem Tag bewusst zweimal laeuft, wird nicht eingeschraenkt (Jan). Darum
     * haengt sie an keinem Plan und keinem Rennen — eine Neuberechnung loescht
     * nur Einheiten ihrer Plaene, und der Planer sieht den Tag nicht als
     * belegt. Ohne laufenden Plan geht es genauso.
     */
    public function schedule(Request $request, Workout $workout, WorkoutSessions $sessions)
    {
        abort_unless($workout->is_public || $workout->user_id === Auth::id(), 403);

        $data = $request->validate([
            'date'    => ['required', 'date', 'after_or_equal:today'],
            // Statt dieser Einheit; ohne kommt das Workout zusätzlich.
            'instead' => ['nullable', 'integer'],
        ]);

        $user    = $request->user();
        $instead = null;
        if (! empty($data['instead'])) {
            $instead = \App\Models\TrainingSession::currentFor($user)->whereKey($data['instead'])->first();
            if (! $instead || ! self::replaceable($instead) || $instead->planned_date->toDateString() !== \Carbon\Carbon::parse($data['date'])->toDateString()) {
                return response()->json(['message' => 'Diese Einheit lässt sich nicht ersetzen.'], 422);
            }
        }

        $session = $sessions->schedule($user, $workout, \Carbon\Carbon::parse($data['date'])->toDateString(), $instead);

        Log::info('Workout eingeplant', [
            'user_id' => $user->id, 'workout_id' => $workout->id, 'session_id' => $session->id, 'date' => $data['date'],
            'statt'   => $instead?->id,
        ]);

        return response()->json([
            'success'    => true,
            'session_id' => $session->id,
            'garmin'     => $user->syncsPlanToGarmin(),
        ]);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function validateWorkout(Request $request): array
    {
        return $request->validate([
            'name'        => 'required|string|max:120',
            'type'        => 'required|in:easy_run,tempo_run,interval,long_run',
            'description' => 'nullable|string|max:2000',
            'blocks'      => 'required|array|min:1',
            'tags'        => 'nullable|array',
            'tags.*'      => 'string|max:40',
        ]);
    }

    private function formatWorkout(Workout $w): array
    {
        return [
            'id'                     => $w->id,
            'name'                   => $w->name,
            'type'                   => $w->type,
            'description'            => $w->description,
            'blocks'                 => $w->blocks,
            'tags'                   => $w->tags ?? [],
            'estimated_distance_km'  => $w->estimated_distance_km,
            'estimated_duration_min' => $w->estimated_duration_min,
            'times_used'             => $w->times_used,
            'last_used_at'           => $w->last_used_at?->format('d.m.Y'),
            'updated_at'             => $w->updated_at->format('d.m.Y'),
            'is_public'              => (bool) $w->is_public,
            // Warum ein Admin die Freigabe zurueckgenommen hat. Ohne Grund
            // stuende der Ersteller vor einem stillen Verschwinden.
            'unpublished_reason'     => $w->unpublished_reason,
            // Der Ablauf mit den Tempi dieses Athleten — für das Höhenprofil
            // in der Liste (dieselbe Zeichnung wie Plan und Heute).
            'steps'                  => app(WorkoutPaceResolver::class)->resolve($w, Auth::user()?->runnerProfile)['steps'],
        ];
    }

}
