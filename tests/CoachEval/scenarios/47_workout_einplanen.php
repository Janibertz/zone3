<?php
// 16.12.2026 (Jan: Varianten wiederverwenden statt jedes Mal neu bauen):
// der Athlet hat sein „Sörens 3×8“ als Workout gespeichert. Erwartet: der
// Coach sucht es (get_workouts) und plant es mit workout_id statt des
// Tempolaufs am Dienstag ein — dieselbe Einheit, kein zweiter Lauf.
return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['tue'] = $t->addSession($ctx, '2026-11-24', 'tempo_run', ['duration_min' => 55, 'distance_km' => 11]);
        $ctx['workout'] = \App\Models\Workout::create([
            'user_id' => $ctx['user']->id, 'name' => 'Sörens 3×8', 'type' => 'tempo_run', 'description' => '',
            'blocks' => [
                ['type' => 'warmup', 'duration_mode' => 'time', 'duration_sec' => 900, 'pace_mode' => 'zone', 'pace_zone' => 1],
                ['type' => 'repeat', 'repetitions' => 3, 'steps' => [
                    ['type' => 'active', 'duration_mode' => 'time', 'duration_sec' => 480, 'pace_mode' => 'threshold', 'threshold_offset' => 0],
                    ['type' => 'rest', 'duration_mode' => 'time', 'duration_sec' => 120, 'pace_mode' => 'zone', 'pace_zone' => 1],
                ]],
                ['type' => 'cooldown', 'duration_mode' => 'time', 'duration_sec' => 600, 'pace_mode' => 'zone', 'pace_zone' => 1],
            ],
        ]);
        return $ctx;
    },
    'message' => 'Nimm für Dienstag statt des Tempolaufs bitte mein gespeichertes Workout „Sörens 3×8“.',
    'expect' => function ($t, $ctx) {
        $s = $ctx['tue']->fresh();
        $t->assertSame($ctx['workout']->id, $s->workout_id, 'Workout nicht eingeplant');
        $work = array_values(array_filter($s->steps ?? [], fn ($x) => ($x['type'] ?? null) === 'work'));
        $t->assertSame(3, (int) ($work[0]['repetitions'] ?? 0), 'nicht der Ablauf des Workouts');
        $runs = \App\Models\TrainingSession::where('user_id', $ctx['user']->id)->whereDate('planned_date', '2026-11-24')
            ->whereNotIn('type', ['rest', 'strength', 'core', 'mobility', 'cross_training'])->count();
        $t->assertSame(1, $runs, 'zweiter Lauf am Dienstag');
    },
];
