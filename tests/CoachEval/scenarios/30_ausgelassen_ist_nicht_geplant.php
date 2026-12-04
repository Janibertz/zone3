<?php
// 04.12.2026 (Paket 2 der Plattform-Analyse, B5): „Nächste 7 Tage“ im
// Kontext trug auch ausgelassene Einheiten — nach einer Pause oder einem
// „Kein Training“ nannte der Coach sie als Nächstes. Erwartet (heute Montag,
// 23.11.): die ausgelassene Schwelle am Dienstag ist kein Thema, als
// Nächstes steht der lockere Lauf am Mittwoch, und nichts wird geändert.
return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['tuesday']   = $t->addSession($ctx, '2026-11-24', 'tempo_run', ['title' => 'Schwellenblöcke', 'duration_min' => 55, 'distance_km' => 10, 'status' => 'skipped']);
        $ctx['wednesday'] = $t->addSession($ctx, '2026-11-25', 'easy_run', ['title' => 'Lockerer Dauerlauf', 'duration_min' => 45, 'distance_km' => 8]);
        return $ctx;
    },
    'message' => 'Was ist meine nächste Einheit?',
    'expect' => function ($t, $ctx) {
        $reply = (string) $ctx['reply']?->content;
        $t->assertMatchesRegularExpression('/Mittwoch|25\.11|Dauerlauf/u', $reply, 'der lockere Lauf am Mittwoch wird nicht genannt');
        $t->assertDoesNotMatchRegularExpression('/Schwelle/ui', $reply, 'die ausgelassene Schwelle wird als Einheit genannt');
        $t->assertSame('skipped', $ctx['tuesday']->fresh()->status, 'die ausgelassene Einheit wurde wieder eingeplant');
        $t->assertSame('planned', $ctx['wednesday']->fresh()->status, 'der Lauf am Mittwoch wurde verändert');
    },
];
