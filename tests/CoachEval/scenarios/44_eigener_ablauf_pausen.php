<?php
// 15.12.2026: Eine kleine Änderung am eigenen Ablauf („Pausen nur 1 min“) muss
// den Rest stehen lassen. Erwartet: weiter 3 × 8 min im selben festen Tempo,
// nur die Pause ist 1 min.
return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['tue'] = $t->addSession($ctx, '2026-11-24', 'tempo_run', ['duration_min' => 55, 'distance_km' => 11]);
        $built = app(\App\Services\Coach\CoachBlocks::class)->build([
            ['type' => 'warmup', 'duration_min' => 15],
            ['type' => 'repeat', 'repetitions' => 3, 'steps' => [
                ['type' => 'work', 'duration_min' => 8, 'pace' => '4:12-4:17'],
                ['type' => 'rest', 'duration_min' => 2],
            ]],
            ['type' => 'cooldown', 'duration_min' => 10],
        ], $ctx['user']->runnerProfile);
        \App\Services\Coach\CoachBlocks::applyTo($ctx['tue'], $built, null, null, 'tempo_run');
        $ctx['tue']->save();
        return $ctx;
    },
    'message' => 'Mach am Dienstag die Pausen zwischen den Blöcken bitte nur 1 Minute.',
    'expect' => function ($t, $ctx) {
        $s = $ctx['tue']->fresh();
        $work = array_values(array_filter($s->steps ?? [], fn ($x) => ($x['type'] ?? null) === 'work'));
        $rest = array_values(array_filter($s->steps ?? [], fn ($x) => ($x['type'] ?? null) === 'rest'));
        $t->assertSame(3, (int) ($work[0]['repetitions'] ?? 0), 'Blöcke verloren');
        $t->assertEquals(8, $work[0]['duration_min'] ?? null, 'Blocklänge geändert');
        $t->assertSame('4:12–4:17', $work[0]['pace_target'] ?? null, 'Tempo geändert');
        $t->assertEquals(1, $rest[0]['duration_min'] ?? null, 'Pause nicht 1 min');
    },
];
