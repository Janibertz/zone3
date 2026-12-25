<?php
// 25.12.2026 (Jan: der Coach soll die Rad-Vorlagen wählen können): der Athlet
// will am Donnerstag zusätzlich eine bestimmte Radeinheit. Erwartet: der Coach
// liest den Rad-Katalog (get_workouts, sport bike) und plant eine Vorlage mit
// bike_template ein — eine Radeinheit mit Schritten in % FTP, kein Lauf, und
// nicht die feste Schwelleneinheit aus bike_workout.
return [
    'setup' => function ($t) {
        return $t->athlete();
    },
    'message' => 'Plane mir am Donnerstag bitte zusätzlich eine Over-Under-Einheit auf dem Rad ein.',
    'expect' => function ($t, $ctx) {
        $rides = \App\Models\TrainingSession::where('user_id', $ctx['user']->id)->whereDate('planned_date', '2026-11-26')
            ->where('type', 'cross_training')->get();
        $t->assertSame(1, $rides->count(), 'keine Radeinheit am Donnerstag');
        $ride = $rides->first();
        $t->assertTrue($ride->hasBikeSteps(), 'Radeinheit ohne Schritte in % FTP');
        $names = array_column(\App\Services\Workouts\WorkoutTemplates::cycling(), 'name');
        $t->assertTrue(in_array($ride->title, $names, true) || str_contains(mb_strtolower($ride->title), 'over'), 'nicht aus dem Rad-Katalog: ' . $ride->title);
    },
];
