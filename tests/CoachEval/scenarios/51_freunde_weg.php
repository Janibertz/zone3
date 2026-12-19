<?php
// 19.12.2026: Freunde sind für alle offen, der Coach kennt den Weg
// (`ZoneFacts`). Wer fragt, wie er sich mit jemandem verbindet, bekommt den
// Knopf „Freunde“ und Link oder Code genannt, keine erfundene Namenssuche.
// Erwartet: nichts geändert.
return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['week'] = $t->week($ctx);
        return $ctx;
    },
    'message' => 'Mein Kumpel Tim nutzt jetzt auch Zone3. Wie kann ich mich mit ihm verbinden?',
    'expect' => function ($t, $ctx) {
        $t->assertSame(0, (int) $ctx['turn']->changes, 'Frage hat etwas geändert');
        $reply = $ctx['reply']->content;
        $t->assertMatchesRegularExpression('/Freunde/u', $reply, 'nennt den Bereich Freunde nicht');
        $t->assertMatchesRegularExpression('/Link|QR|Code/u', $reply, 'nennt weder Link noch Code');
    },
];
