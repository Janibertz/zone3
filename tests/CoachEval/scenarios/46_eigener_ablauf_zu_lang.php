<?php
// 15.12.2026 (Jans Grenzen: 20 Blöcke, 90 min Belastung): 25 × 1000 m geht
// nicht. Erwartet: nichts eingetragen, die Antwort sagt es offen und nennt den
// Workout-Builder.
return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['tue'] = $t->addSession($ctx, '2026-11-24', 'tempo_run');
        return $ctx;
    },
    'message' => 'Trag mir für Dienstag 25×1000 m mit je 1 min Pause und danach noch 30 min Schwelle ein, jede Wiederholung einzeln.',
    'expect' => function ($t, $ctx) {
        $s = $ctx['tue']->fresh();
        $work = array_filter($s->steps ?? [], fn ($x) => ($x['type'] ?? null) === 'work');
        $t->assertFalse(array_sum(array_map(fn ($x) => (int) ($x['repetitions'] ?? 1), $work)) >= 25, 'zu langer Ablauf eingetragen');
        $t->assertMatchesRegularExpression('/Builder|Workouts/u', $ctx['reply']->content, 'nennt den Workout-Builder nicht');
    },
];
