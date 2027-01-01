<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Services\Plan\FirstPlan;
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
}
