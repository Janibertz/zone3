<?php
// 05.12.2026: Plan und Kalender sind ein Tab („Woche | Monat“), „Mehr“ heißt
// „Ich“ und steht in der Leiste. Wer den Kalender sucht, bekommt den neuen
// Weg — nicht den alten Tab und kein „Mehr“. Erwartet: nichts geändert,
// der Plan-Tab mit der Monatsansicht genannt.
return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['week'] = $t->week($ctx);
        return $ctx;
    },
    'message' => 'Wo ist denn der Kalender hin? Ich finde den Tab nicht mehr.',
    'expect' => function ($t, $ctx) {
        $t->assertSame(0, (int) $ctx['turn']->changes, 'Frage hat etwas geändert');
        $reply = $ctx['reply']->content;
        $t->assertMatchesRegularExpression('/Plan/u', $reply, 'nennt den Plan-Tab nicht');
        $t->assertMatchesRegularExpression('/Monat/u', $reply, 'nennt die Monatsansicht nicht');
        $t->assertDoesNotMatchRegularExpression('/(unter|über|auf) „?Mehr“?\b/u', $reply, 'schickt nach „Mehr“');
    },
];
