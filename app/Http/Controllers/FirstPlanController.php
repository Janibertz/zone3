<?php

namespace App\Http\Controllers;

use App\Jobs\RegeneratePlanJob;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\User;
use App\Services\PaceFormat;
use App\Services\Plan\FirstPlan;
use App\Services\Run\PaceRefresh;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use App\Services\PlanBuildProgress;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * „Dein Plan steht“ — der erste Plan eines Kontos, ohne Interview.
 *
 * Die Seite ist der Abschluss des Onboardings: sie stößt den Planbau selbst
 * an (per POST auf `events.plan.generate`, hinter diesem GET steht kein
 * Modell), zeigt die echten Stationen des Baus und danach die erste Woche.
 * Regeln und Inhalt in {@see FirstPlan}.
 */
class FirstPlanController extends Controller
{
    public function show(Request $request, Event $event, FirstPlan $first): Response|RedirectResponse
    {
        abort_if($event->user_id !== Auth::id(), 403);

        $user    = Auth::user();
        $hasPlan = $event->trainingPlans()->where('is_active', true)->exists();

        // Ein Rennen von gestern bekommt keinen Plan mehr.
        if (! $hasPlan && $event->days_until < 0) {
            return redirect()->route('events.index');
        }

        // Nur der erste Plan kommt hierher. Jeder spätere beginnt mit dem
        // Interview, und ein Plan, der schon länger steht, hat seine Seite.
        if ($hasPlan && ! FirstPlan::fresh($user)) {
            return redirect()->route('events.plan.show', $event);
        }
        if (! $hasPlan && ! FirstPlan::pending($user)) {
            return redirect()->route('plan-interview.show', ['event' => $event->id]);
        }

        $building = $event->isGeneratingPlan();
        $ready    = $hasPlan && ! $building;
        $week     = $ready ? $first->firstWeek($user) : [];
        $coach    = $user->coach;

        return Inertia::render('Plan/First', [
            'event' => [
                'id'   => $event->id,
                'name' => $event->name,
                'open' => $event->isOpen(),
                // Für den Sticker im mutigen Kopf: ganze Wochen bis zum Renntag,
                // abgerundet wie im Onboarding (`weeksUntil()`), damit beide
                // Seiten dieselbe Zahl nennen.
                'weeks' => $event->event_date
                    ? max(1, (int) floor(now()->startOfDay()->diffInDays($event->event_date->copy()->startOfDay(), false) / 7))
                    : null,
            ],
            'coach' => $coach ? [
                'name'            => $coach->name,
                'slug'            => $coach->slug,
                'avatar_color'    => $coach->avatar_color,
                'avatar_initials' => $coach->avatar_initials,
            ] : null,
            // ready: der Plan steht · building: der Job läuft · idle: die
            // Seite stößt ihn an · failed: der letzte Versuch ist gescheitert.
            'state'    => $ready ? 'ready' : ($building ? 'building' : ($event->plan_error ? 'failed' : 'idle')),
            'error'    => $ready || $building ? null : $event->plan_error,
            'progress' => $building ? PlanBuildProgress::get($event->id) : null,
            'rows'     => $ready ? $first->rows($user, $event) : [],
            // Passt / Ändern (Schritt 6): nur mit Vorschau, sonst bleiben die Zeilen.
            'readings' => $ready && $user->seesPreview() && ! $event->isTriathlon() ? $first->readings($user, $event) : null,
            'week'     => $week,
            'sentence' => $ready ? $first->sentence($user, $week) : null,
            // Ein Plan, der erst später beginnt, hat in den ersten sieben
            // Tagen nichts zu zeigen — dann steht dort das Startdatum.
            'starts_on' => $ready && $week === []
                ? $event->planStartsOn()->locale('de')->translatedFormat('l, j. F')
                : null,
            'has_watch'  => $user->usableActivitySources() !== [],
            // Direkt aus dem Onboarding: der Balken steht auf vier von vier.
            'onboarding' => $request->boolean('neu'),
        ]);
    }

    // ── Passt / Ändern (Schritt 6, nur mit Vorschau) ──────────────────────

    /** „Passt“: die Karte schließt sich, gerechnet wird nichts. */
    public function check(Request $request, Event $event, FirstPlan $first): JsonResponse
    {
        $user = $this->guard($event);

        $data = $request->validate(['key' => ['required', Rule::in(['runs', 'start', 'threshold'])]]);

        $this->mark($event, $data['key'], 'ok');

        return response()->json(['readings' => $first->readings($user, $event->fresh())]);
    }

    /**
     * Den Startumfang ändern. Mit Läufen: Minuten der ersten vollen Woche,
     * in 15-min-Schritten, nach unten bis 60 %, nach oben höchstens +10 % der
     * gezeigten Woche (Jan); daraus die Kilometer im selben Verhältnis
     * (`events.start_week_km`, gelesen in {@see \App\Services\Plan\StartWeek}).
     * Ohne Läufe: die Stufe aus dem Onboarding. Danach rechnet der Plan ohne
     * heute neu (`REASON_FIRST_CHECK`: kein Push, zählt nicht zu den drei am Tag).
     */
    public function start(Request $request, Event $event, FirstPlan $first): JsonResponse
    {
        $user = $this->guard($event);

        if ($request->has('level')) {
            $data = $request->validate(['level' => ['required', Rule::in(array_keys(RunnerProfile::STARTING_VOLUMES))]]);
            abort_if($first->hasRecentRuns($user) || $user->runnerProfile?->starting_weekly_km === null, 422, 'Deine Läufe zählen, nicht die Angabe.');

            $km      = RunnerProfile::STARTING_VOLUMES[$data['level']];
            $profile = $user->runnerProfile;
            $profile->starting_weekly_km = $km;
            $profile->starting_weekly_km_on ??= now()->toDateString();
            $profile->save();

            // Dieselbe Marke wie mit Läufen, damit die schon geschriebene
            // Woche neu entsteht (mindestens 6 km wie die Startangabe).
            $event->forceFill(['start_week_km' => max(6, $km)])->save();
            $this->mark($event, 'start', 'changed', ['level' => $data['level']]);
        } else {
            $base = $first->startBase($user, $event);
            abort_unless($base, 422, 'Für deine erste Woche gibt es noch keinen Plan.');
            $limits = FirstPlan::startLimits($base['minutes']);

            $data = $request->validate([
                'minutes' => ['required', 'integer', 'min:'.$limits['min'], 'max:'.$limits['max'],
                    function (string $attribute, mixed $value, \Closure $fail) use ($base) {
                        if (! FirstPlan::startAllowed($base['minutes'], (int) $value)) {
                            $fail('Bitte in Schritten von 15 Minuten ändern.');
                        }
                    }],
            ], [
                'minutes.min' => 'Weniger als 60 % der gezeigten Woche geht hier nicht.',
                'minutes.max' => 'Mehr als 10 % über der gezeigten Woche geht hier nicht, der Plan steigert danach selbst.',
            ]);

            $minutes = (int) $data['minutes'];
            $km      = $minutes === $base['minutes'] ? null : round($base['km'] * $minutes / $base['minutes'], 1);

            $event->forceFill(['start_week_km' => $km])->save();
            $this->mark($event, 'start', 'changed', ['base' => $base, 'minutes' => $minutes]);
        }

        $replanning = RegeneratePlanJob::request($user->id, RegeneratePlanJob::REASON_FIRST_CHECK, 5);

        return response()->json([
            'replanning' => $replanning,
            'readings'   => $first->readings($user, $event->fresh()),
        ]);
    }

    /**
     * Die Schwelle von Hand: schreibt `threshold_speed` und zieht die
     * geplanten Läufe nach ({@see PaceRefresh}, ohne Modell). Gilt danach eine
     * schnellere Quelle weiter (Bestzeit), sagt die Antwort das ehrlich (Jan).
     */
    public function threshold(Request $request, Event $event, FirstPlan $first, PaceRefresh $paces): JsonResponse
    {
        $user = $this->guard($event);

        $request->merge(['pace' => PaceFormat::normalizeInput($request->input('pace'))]);
        $data = $request->validate([
            'pace' => ['required', 'string', 'regex:/^([2-9]):[0-5][0-9]$/'],
        ], [
            'pace.regex' => 'Bitte als Minuten und Sekunden pro Kilometer, etwa 5:08.',
        ]);

        [$min, $sec] = array_map('intval', explode(':', $data['pace']));

        $profile = $user->runnerProfile ?? new RunnerProfile(['user_id' => $user->id]);
        $profile->user_id         = $user->id;
        $before = $profile->exists ? $profile->thresholdDisplay() : null;

        $profile->threshold_speed      = $min + $sec / 60;
        $profile->threshold_entered_on = now()->toDateString();
        $profile->save();

        $paces->forUser($user, true);

        $display = RunnerProfile::where('user_id', $user->id)->first()?->thresholdDisplay();

        // Gilt eine schnellere Quelle weiter und bleibt die Zahl gleich, hat
        // sich für den Athleten nichts geändert: „gilt weiter“, nicht „Geändert“.
        $kept = $display && $display['source'] !== 'threshold' && ($before['pace'] ?? null) === $display['pace'];
        $this->mark($event, 'threshold', $kept ? 'kept' : 'changed', ['pace' => $data['pace']]);

        $still   = null;
        if ($display && $display['source'] !== 'threshold') {
            $still = [
                'source'  => $display['source'],
                'message' => ($display['source'] === 'best_effort' ? 'Deine Bestzeit' : 'Eine andere Quelle')
                    .' gilt weiter, weil sie schneller ist ('.$display['label'].'). Deine Tempi bleiben bei '.$display['pace'].' /km.',
            ];
        }

        return response()->json([
            'still_applies' => $still,
            'readings'      => $first->readings(User::find($user->id), $event->fresh()),
        ]);
    }

    private function guard(Event $event): User
    {
        abort_if($event->user_id !== Auth::id(), 403);
        $user = Auth::user();
        abort_unless($user->seesPreview(), 404);
        // Nie im Triathlonplan (Jan, Antwort 10), und nur solange die Seite gilt.
        abort_if($event->isTriathlon(), 403);
        abort_unless(FirstPlan::fresh($user->fresh()), 403, 'Das geht nur am ersten Tag des Plans.');
        abort_unless($event->trainingPlans()->where('is_active', true)->exists(), 422, 'Dein Plan steht noch nicht.');

        return $user;
    }

    /** @param  array<string, mixed>  $extra */
    private function mark(Event $event, string $key, string $state, array $extra = []): void
    {
        $checks       = (array) ($event->first_plan_check ?? []);
        $checks[$key] = array_merge($checks[$key] ?? [], $extra, ['state' => $state, 'at' => now()->toIso8601String()]);

        $event->forceFill(['first_plan_check' => $checks])->save();
    }
}
