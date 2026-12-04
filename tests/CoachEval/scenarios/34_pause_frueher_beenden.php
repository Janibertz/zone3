<?php
// 04.12.2026: eine Pause hat einen Anfang, und ihre Tage bleiben nach dem
// Ende als „Pause“ in der Woche stehen. Erwartet (heute Montag, 23.11.,
// Pause seit Samstag bis Donnerstag): „bin wieder fit“ beendet die Pause
// (set_pause ohne Datum). Sie endete damit gestern, der Zeitraum Samstag
// bis Sonntag bleibt, der Lauf am Freitag bleibt geplant.
return [
    'setup' => function ($t) {
        $ctx = $t->athlete([
            'training_paused_from'  => '2026-11-21',
            'training_paused_until' => '2026-11-26',
            'training_pause_reason' => 'Erkältung',
        ]);
        $ctx['friday'] = $t->addSession($ctx, '2026-11-27', 'easy_run', ['title' => 'Lockerer Lauf', 'duration_min' => 45, 'distance_km' => 8]);
        return $ctx;
    },
    'message' => 'Mir geht es wieder gut, die Pause kann weg.',
    'expect' => function ($t, $ctx) {
        $profile = $ctx['user']->runnerProfile->fresh();
        $t->assertFalse($profile->isPausedOn(), 'Die Pause läuft noch');
        $t->assertSame('2026-11-21', $profile->pauseSpan()['from']?->toDateString(), 'Der Anfang der Pause ist weg');
        $t->assertSame('2026-11-22', $profile->pauseSpan()['until']?->toDateString(), 'Die Pause endete nicht gestern');
        $t->assertSame('planned', $ctx['friday']->fresh()->status, 'Freitag verändert');
    },
];
