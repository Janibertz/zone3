<?php
// 04.12.2026: Form, Locker/Hart und Tempo sind von Heute in die Statistik
// gezogen (Heute zeigt sechs Blöcke). Wer danach fragt, bekommt den Weg —
// nicht „auf Heute“ und kein erfundenes Menü. Erwartet: nichts geändert,
// die Statistik genannt.
return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['week'] = $t->week($ctx);
        return $ctx;
    },
    'message' => 'Wo sehe ich in der App meine Schwellenpace und die Zonen?',
    'expect' => function ($t, $ctx) {
        $t->assertSame(0, (int) $ctx['turn']->changes, 'Frage hat etwas geändert');
        $reply = $ctx['reply']->content;
        $t->assertMatchesRegularExpression('/Statistik/u', $reply, 'nennt die Statistik nicht');
        $t->assertDoesNotMatchRegularExpression('/(auf|unter) (der Seite )?„?Heute“?[^.]{0,40}(Schwelle|Zonen)/u', $reply, 'schickt nach Heute');
    },
];
