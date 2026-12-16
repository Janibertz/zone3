<?php
// 16.12.2026 (Jan: mehr feste Bausteine im Katalog, „desto mehr Auswahl und
// Abwechslung“): Yasso-800er gibt es jetzt als Baustein. Erwartet: der
// Intervall am Donnerstag wird 10 × 800 m mit 400 m Traben, Tempo aus der
// Form (folgt der Schwelle), kein zweiter Lauf.
return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['thu'] = $t->addSession($ctx, '2026-11-26', 'interval', ['duration_min' => 60, 'distance_km' => 11]);
        return $ctx;
    },
    'message' => 'Mach aus den Intervallen am Donnerstag bitte Yasso-800er.',
    'expect' => function ($t, $ctx) {
        $s = $ctx['thu']->fresh();
        $work = array_values(array_filter($s->steps ?? [], fn ($x) => ($x['type'] ?? null) === 'work'));
        $t->assertCount(1, $work, 'Belastung nicht als ein Wiederholungsblock');
        $t->assertSame(10, (int) ($work[0]['repetitions'] ?? 0), 'nicht 10 Wiederholungen');
        $t->assertSame(800, (int) ($work[0]['distance_m'] ?? 0), 'nicht 800 m');
        $t->assertArrayHasKey('pace_key', $work[0], 'Tempo folgt nicht der Form');
        $runs = \App\Models\TrainingSession::where('user_id', $ctx['user']->id)->whereDate('planned_date', '2026-11-26')
            ->whereNotIn('type', ['rest', 'strength', 'core', 'mobility', 'cross_training'])->count();
        $t->assertSame(1, $runs, 'zweiter Lauf am Donnerstag');
    },
];
