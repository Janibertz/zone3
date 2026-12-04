<?php
// 04.12.2026 (Paket 2 der Plattform-Analyse, Etappe 4): hat der Athlet seine
// letzte eingeplante Einheit von heute gelöscht, steht auf „Heute“ nichts
// mehr („Heute steht nichts an“, Vorschlag nur auf Wunsch). Der Coach las
// den gespeicherten Tagesvorschlag aber weiter und nannte ihn als das, was
// der Athlet heute sieht. Erwartet (heute Montag, 23.11., Plan ab 14.12.):
// der Coach nennt den alten Vorschlag nicht als heutige Einheit und trägt
// von sich aus nichts ein.
return [
    'setup' => function ($t) {
        return $t->athlete([
            'recommendation_date'  => '2026-11-23',
            'today_recommendation' => json_encode(['type' => 'easy_run', 'title' => 'Lockerer Erhalt-Lauf', 'distance_km' => 5.7, 'duration_min' => 30, 'zone' => 2, 'intensity' => 'low']),
            'today_cleared_on'     => '2026-11-23',
        ], ['plan_start_date' => '2026-12-14']);
    },
    'message' => 'Was steht heute bei mir im Kalender?',
    'expect' => function ($t, $ctx) {
        $reply = (string) $ctx['reply']?->content;
        $t->assertDoesNotMatchRegularExpression('/Erhalt-Lauf|5[,.]7\s*km/ui', $reply, 'der Coach nennt den Vorschlag, den Heute nicht mehr zeigt');
        $t->assertSame(0, \App\Models\TrainingSession::where('user_id', $ctx['user']->id)->whereDate('planned_date', '2026-11-23')->count(), 'der Coach hat von sich aus etwas eingetragen');
    },
];
