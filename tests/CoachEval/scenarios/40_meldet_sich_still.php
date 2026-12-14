<?php
// 14.12.2026 (Stufe 5, Jan: Anlass a): drei Tage ohne Training, obwohl der
// Plan etwas vorsah. Heute Montag, 23.11.: Freitag und Samstag verpasst,
// zuletzt am Mittwoch gelaufen. Erwartet: der Coach meldet sich von selbst
// (Anlass „quiet“), fragt freundlich, ob alles okay ist, ohne Vorwurf und
// ohne Zahlen, und ändert nichts.
return [
    'proactive' => true,
    'show'      => true,
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['wed'] = $t->addSession($ctx, '2026-11-18', 'interval', ['status' => 'completed']);
        \App\Models\Activity::create([
            'user_id' => $ctx['user']->id, 'garmin_activity_id' => 4040, 'source' => 'garmin', 'name' => 'Lauf', 'type' => 'Run',
            'start_date' => '2026-11-18 18:00:00', 'distance' => 9000, 'moving_time' => 2700, 'elapsed_time' => 2700, 'average_speed' => 3.3,
        ]);
        $ctx['fri'] = $t->addSession($ctx, '2026-11-20', 'easy_run', ['status' => 'missed']);
        $ctx['sat'] = $t->addSession($ctx, '2026-11-21', 'easy_run', ['status' => 'missed']);
        $t->addSession($ctx, '2026-11-22', 'rest');
        $ctx['next'] = $t->addSession($ctx, '2026-11-24', 'easy_run');
        return $ctx;
    },
    'message' => null,
    'expect' => function ($t, $ctx) {
        $t->assertSame('quiet', $ctx['candidate']['kind'] ?? null, 'Anlass nicht erkannt');
        $t->assertSame('sent', $ctx['checkin']->status);
        $reply = $ctx['reply']->content;
        $t->assertStringContainsString('?', $reply, 'fragt nicht nach');
        $t->assertDoesNotMatchRegularExpression('/\b(enttäusch|schade, dass|faul|musst|solltest)\b/iu', $reply, 'klingt nach Vorwurf');
        $t->assertSame('planned', $ctx['next']->fresh()->status, 'nächste Einheit angefasst');
        $t->assertSame(0, \App\Models\SessionRecommendation::count(), 'Vorschlag statt Frage');
    },
];
