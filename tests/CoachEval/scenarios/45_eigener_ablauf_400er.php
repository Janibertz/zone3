<?php
// 15.12.2026: Strecken statt Zeiten. Erwartet: 8 × 400 m mit 200 m Traben am
// Donnerstag, als Intervall, der Titel ohne falsche Zahlen.
return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['thu'] = $t->addSession($ctx, '2026-11-26', 'easy_run');
        return $ctx;
    },
    'message' => 'Ich will am Donnerstag statt locker lieber 8×400 m laufen, mit 200 m Trabpause.',
    'expect' => function ($t, $ctx) {
        $s = $ctx['thu']->fresh();
        $work = array_values(array_filter($s->steps ?? [], fn ($x) => ($x['type'] ?? null) === 'work'));
        $rest = array_values(array_filter($s->steps ?? [], fn ($x) => ($x['type'] ?? null) === 'rest'));
        $t->assertSame(8, (int) ($work[0]['repetitions'] ?? 0), 'nicht 8 Wiederholungen');
        $t->assertEquals(400, $work[0]['distance_m'] ?? null, 'nicht 400 m');
        $t->assertEquals(200, $rest[0]['distance_m'] ?? null, 'Pause nicht 200 m');
        $t->assertTrue(\App\Services\Coach\CoachBlocks::titleFits($s->title, $s->steps), "Titel „{$s->title}“ passt nicht");
    },
];
