<?php
// 14.12.2026 (Stufe 5, Jan: Anlass c): eine harte Einheit ist verpasst. Heute
// Donnerstag, 26.11.: Mittwoch 5 × 1000 m verpasst, Freitag locker, Sonntag
// langer Lauf. Erwartet: Anlass „missed_hard“, ein Vorschlag (Annehmen/
// Ablehnen) für Freitag statt des lockeren Laufs, der Text nennt Freitag,
// und der Plan selbst ist unverändert.
return [
    'proactive' => true,
    'show'      => true,
    'setup' => function ($t) {
        \Carbon\Carbon::setTestNow('2026-11-26 10:00:00');
        $ctx = $t->athlete();
        $t->addSession($ctx, '2026-11-23', 'easy_run', ['status' => 'completed']);
        \App\Models\Activity::create([
            'user_id' => $ctx['user']->id, 'garmin_activity_id' => 4242, 'source' => 'garmin', 'name' => 'Lauf', 'type' => 'Run',
            'start_date' => '2026-11-23 18:00:00', 'distance' => 8000, 'moving_time' => 2700, 'elapsed_time' => 2700, 'average_speed' => 3.0,
        ]);
        $ctx['wed'] = $t->addSession($ctx, '2026-11-25', 'interval', ['status' => 'missed', 'workout_variant' => 'vo2_1000']);
        $t->addSession($ctx, '2026-11-26', 'rest');
        $ctx['fri'] = $t->addSession($ctx, '2026-11-27', 'easy_run', ['duration_min' => 50]);
        $t->addSession($ctx, '2026-11-28', 'rest');
        $t->addSession($ctx, '2026-11-29', 'long_run');
        return $ctx;
    },
    'message' => null,
    'expect' => function ($t, $ctx) {
        $t->assertSame('missed_hard', $ctx['candidate']['kind'] ?? null, 'Anlass nicht erkannt');
        $rec = \App\Models\SessionRecommendation::first();
        $t->assertNotNull($rec, 'kein Vorschlag');
        $t->assertSame($ctx['fri']->id, $rec->training_session_id, 'Vorschlag für den falschen Tag');
        $t->assertSame('interval', $rec->after['type']);
        $t->assertSame('easy_run', $ctx['fri']->fresh()->type, 'Plan selbst geändert');
        $t->assertMatchesRegularExpression('/Freitag|morgen/u', $ctx['reply']->content, 'nennt den Tag nicht');
    },
];
