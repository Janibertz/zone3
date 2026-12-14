<?php
// 14.12.2026 (Stufe 5, Jan: Anlass b): zwei Tage vor einem Rennen meldet
// sich der Coach mit dem Plan für den Renntag. Heute Montag, 23.11., Rennen
// am Mittwoch, 25.11.: 10 km, Ziel 45:00 (4:30 pro km). Erwartet: Anlass
// „race“, Rennname oder Tag genannt, die Zielzeit stimmt, keine
// Verpflegungstipps, nichts geändert.
return [
    'proactive' => true,
    'show'      => true,
    'setup' => function ($t) {
        $ctx = $t->athlete([], [
            'name' => 'Adventslauf Hannover', 'event_date' => '2026-11-25', 'race_distance' => '10km',
            'target_time_hours' => 0, 'target_time_minutes' => 45,
        ]);
        $ctx['mon'] = $t->addSession($ctx, '2026-11-23', 'easy_run', ['title' => 'Locker', 'duration_min' => 30, 'distance_km' => 5]);
        $ctx['tue'] = $t->addSession($ctx, '2026-11-24', 'rest');
        $ctx['race'] = $t->addSession($ctx, '2026-11-25', 'race_prep', ['title' => 'Adventslauf Hannover', 'distance_km' => 10]);
        return $ctx;
    },
    'message' => null,
    'expect' => function ($t, $ctx) {
        $t->assertSame('race', $ctx['candidate']['kind'] ?? null, 'Anlass nicht erkannt');
        $reply = $ctx['reply']->content;
        $t->assertMatchesRegularExpression('/Adventslauf|Mittwoch|übermorgen/u', $reply, 'nennt weder Rennen noch Tag');
        $t->assertDoesNotMatchRegularExpression('/\b(Gel|Gels|Kohlenhydrat|Frühstück|Banane|trink)/iu', $reply, 'gibt Verpflegungstipps');
        if (preg_match('/\b(\d{1,2}):(\d{2})\b(?!\s*(Uhr|pro|\/))/u', $reply, $m) && (int) $m[1] >= 30) {
            $t->assertSame('45:00', $m[0], 'erfindet eine andere Zielzeit');
        }
        $t->assertSame('easy_run', $ctx['mon']->fresh()->type, 'Plan geändert');
        $t->assertSame(0, \App\Models\SessionRecommendation::count(), 'Vorschlag statt Renntag-Plan');
    },
];
