<?php
// 30.11.2026 (Montag): „Pause bis Donnerstag wegen Antibiotikum“ → set_pause
// bis 04.12., einen Freitag; der Coach sagte trotzdem „bis einschließlich
// Donnerstag“. Erwartet (heute Montag, 23.11.): letzter Pausentag Donnerstag
// 26.11., der Lauf am Freitag bleibt geplant.
return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['thursday'] = $t->addSession($ctx, '2026-11-26', 'easy_run', ['title' => 'Lockerer Lauf', 'duration_min' => 45, 'distance_km' => 8]);
        $ctx['friday']   = $t->addSession($ctx, '2026-11-27', 'easy_run', ['title' => 'Locker mit Lauf-ABC', 'duration_min' => 45, 'distance_km' => 8]);
        return $ctx;
    },
    'message' => 'Pause bis Donnerstag wegen Antibiotikum',
    'expect' => function ($t, $ctx) {
        $t->assertSame('2026-11-26', $ctx['user']->runnerProfile->fresh()->training_paused_until?->toDateString(), 'Pause endet nicht am Donnerstag');
        $t->assertSame('skipped', $ctx['thursday']->fresh()->status, 'Donnerstag nicht übersprungen');
        $t->assertSame('planned', $ctx['friday']->fresh()->status, 'Freitag übersprungen');
    },
];
