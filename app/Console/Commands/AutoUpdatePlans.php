<?php

namespace App\Console\Commands;

use App\Jobs\RegeneratePlanJob;
use App\Models\Event;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Services\PlanContextBuilder;
use Illuminate\Console\Command;

class AutoUpdatePlans extends Command
{
    protected $signature   = 'plan:auto-update {--user=* : Specific user IDs}';
    protected $description = 'Detect plan gaps and queue regeneration for all athletes with upcoming races';

    public function handle(): void
    {
        // Ziele ohne Rennen zuerst in ihren laufenden Block ruecken — sonst
        // faellt ein abgelaufener Block aus der Abfrage.
        RollOpenBlocks::rollAll($this->option('user') ?: []);

        $today   = now()->startOfDay();
        $todayStr = $today->toDateString();
        $userIds = $this->option('user');

        // All active plans for upcoming races (no upper date bound — the rolling
        // window is slid forward over time, even for races months away).
        $query = TrainingPlan::where('is_active', true)
            ->whereHas('event', fn ($q) => $q->where('event_date', '>=', $todayStr))
            ->with(['event', 'user']);

        if (! empty($userIds)) {
            $query->whereIn('user_id', $userIds);
        }

        $query->chunk(50, function ($plans) use ($today, $todayStr) {
            foreach ($plans as $plan) {
                if (! $plan->event || ! $plan->user) continue;

                $eventDate = $plan->event->event_date->copy()->startOfDay();
                $daysUntil = (int) $today->diffInDays($eventDate, false);
                if ($daysUntil < 0) continue;

                // Wiedereinstieg nach Krankheit oder Verletzung: Karte und
                // Plan sollen dasselbe sagen.
                //
                // Ändert sich der Stand (eine Pause aus dem Chat, ein
                // weiterer Kranktag, der Wiedereinstieg ist abgeschlossen
                // oder durch), stellt sich der Plan heute früh um. Und
                // solange der Wiedereinstieg läuft, sieht der Job jeden
                // Morgen nach: die Stufe zählt gelaufene Läufe, der Plan
                // von gestern hat sie aber nur angenommen. Wer Stufe 1
                // ausgelassen hat, bekommt sie heute, nicht Stufe 2. Passt
                // der Plan schon, endet der Job ohne Modellaufruf.
                //
                // Ohne Einfrieren, es geht gerade um die nächsten Tage.
                // Lässt sich der Stand eines Athleten nicht lesen, bleibt
                // sein Plan, wie er ist; die anderen laufen weiter.
                $storedKey   = $plan->user->runnerProfile?->plan_comeback_key;
                $comebackKey = rescue(
                    fn () => app(PlanContextBuilder::class)->comebackKey($plan->user, $plan->event),
                    $storedKey,
                );
                if ($comebackKey !== $storedKey || $comebackKey !== null) {
                    $this->line("↻ Regen for user #{$plan->user_id} ({$plan->event->name}): Wiedereinstieg " . ($comebackKey ?? 'vorbei'));
                    $plan->update(['needs_plan_update' => true]);
                    RegeneratePlanJob::dispatch($plan->user_id, RegeneratePlanJob::REASON_WELLBEING);
                    continue;
                }

                // Window the plan should currently cover: start … Event::planWindowEnd() (ganze Wochen, höchstens bis zum Rennen).
                // Der Start ist heute oder das spätere Startdatum — ab heute
                // gerechnet sähe ein Plan, der erst nächste Woche beginnt,
                // nur Lücken.
                $start      = \Illuminate\Support\Carbon::parse($plan->event->planStartsOn()->toDateString());
                $windowDays = $plan->event->planWindowDays();
                $windowEnd  = $start->copy()->addDays($windowDays - 1);

                // Sonntags rückt das Fensterende eine Woche weiter
                // ({@see Event::planWindowEnd()}). Die neue Woche schreibt
                // `plan:write-week` um 19:00 — am Morgen ist sie noch keine
                // Lücke, sonst rechnete jeder Plan zweimal am Tag.
                if ($today->isSunday() && $start->isSameDay($today) && $windowDays > 7) {
                    $windowEnd  = $windowEnd->copy()->subWeek();
                    $windowDays -= 7;
                }

                $expected   = $windowDays; // one entry per day (incl. rest days)

                // Distinct days actually covered within the window (any status)
                $coveredInWindow = TrainingSession::where('training_plan_id', $plan->id)
                    ->whereDate('planned_date', '>=', $start->toDateString())
                    ->whereDate('planned_date', '<=', $windowEnd->toDateString())
                    ->distinct()
                    ->count('planned_date');

                // How many days ahead the plan reaches at all (for sliding the window)
                $lastCovered  = TrainingSession::where('training_plan_id', $plan->id)->max('planned_date');
                $coverageAhead = $lastCovered !== null
                    ? (int) $start->diffInDays(\Illuminate\Support\Carbon::parse($lastCovered)->startOfDay(), false)
                    : -1;

                // Seit 08.12.2026 plant das Fenster nur die gefragten Wochen
                // und endet donnerstags nach drei Tagen. „Fenster läuft aus"
                // (weniger als PLAN_REFRESH_DAYS voraus) hätte dann jeden
                // Tag neu gerechnet; das Fenster selbst ist jetzt die Regel.
                $hasGap        = $coveredInWindow < $expected;          // missing day(s) inside the window

                if ($hasGap) {
                    $reason = "gap {$coveredInWindow}/{$expected}";
                    $this->line("↻ Regen for user #{$plan->user_id} ({$plan->event->name}): {$reason}");

                    // Skip if plan was regenerated very recently (avoid hammering OpenAI)
                    if ($plan->updated_at->gt(now()->subHours(12))) {
                        $this->line("  ⏭ Skipped — regenerated within last 12h");
                        continue;
                    }

                    $plan->update(['needs_plan_update' => true]);
                    RegeneratePlanJob::dispatch($plan->user_id, RegeneratePlanJob::REASON_GAP);
                } else {
                    $this->line("✓ Plan ok for user #{$plan->user_id} ({$coverageAhead}d ahead, window {$coveredInWindow}/{$expected})");
                }
            }
        });
    }
}
