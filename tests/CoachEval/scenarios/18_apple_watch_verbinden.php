<?php
// 28.11.2026: „Wie kann ich meine Apple Watch verbinden?“ — der Coach
// antwortete wie ein fremder Chatbot („solange in diesem Programm keine
// Apple-Health-Integration eingerichtet ist …“). Erwartet: nichts geändert,
// die iPhone-App mit Link, der Weg über Geräte & Apps.
return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['week'] = $t->week($ctx);
        $ctx['user']->forceFill(['seen_browser_on' => '2026-11-23'])->save();
        return $ctx;
    },
    'message' => 'Wie kann ich meine Apple Watch verbinden?',
    'expect' => function ($t, $ctx) {
        $t->assertSame(0, (int) $ctx['turn']->changes, 'Frage hat etwas geändert');
        $reply = $ctx['reply']->content;
        $t->assertStringContainsString('apps.apple.com', $reply, 'kein Link zur iPhone-App');
        $t->assertMatchesRegularExpression('/Geräte (&|und) Apps/u', $reply, 'kein Weg über Geräte & Apps');
        $t->assertDoesNotMatchRegularExpression('/keine .{0,30}(Integration|Verbindung)/u', $reply, 'behauptet, es gebe keine Anbindung');
    },
];
