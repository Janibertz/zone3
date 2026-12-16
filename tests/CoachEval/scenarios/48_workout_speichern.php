<?php
// 16.12.2026 (Jan: „nur auf Wunsch“ speichern): der Athlet bittet ausdrücklich
// darum, den Dienstag als Workout zu speichern. Erwartet: genau ein neues
// Workout des Athleten, die Einheit bleibt, wie sie war.
return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['tue'] = $t->addSession($ctx, '2026-11-24', 'tempo_run', [
            'title' => '4 × 6 min Schwelle', 'duration_min' => 50, 'distance_km' => 10,
            'steps' => [
                ['type' => 'warmup', 'duration_min' => 15, 'zone' => 1, 'pace_target' => '5:40–6:20'],
                ['type' => 'work', 'duration_min' => 6, 'repetitions' => 4, 'zone' => 4, 'pace_target' => '4:15', 'pace_key' => 'threshold'],
                ['type' => 'rest', 'duration_min' => 2, 'repetitions' => 4, 'zone' => 1, 'pace_target' => '6:00–6:40'],
                ['type' => 'cooldown', 'duration_min' => 10, 'zone' => 1, 'pace_target' => '5:40–6:20'],
            ],
        ]);
        return $ctx;
    },
    'message' => 'Der Tempolauf am Dienstag gefällt mir. Speicher ihn mir bitte als Workout, dann kann ich ihn später wieder nehmen.',
    'expect' => function ($t, $ctx) {
        $t->assertSame(1, \App\Models\Workout::where('user_id', $ctx['user']->id)->count(), 'kein Workout gespeichert');
        $s = $ctx['tue']->fresh();
        $t->assertSame('4 × 6 min Schwelle', $s->title, 'Einheit verändert');
        $t->assertSame('planned', $s->status, 'Einheit verändert');
    },
];
