<?php
// 01.12.2026, erster Eval-Lauf gegen das echte Modell: auf „was mache ich
// drinnen?“ ersetzte der Coach den Lauf von sich aus durch Kraft. Eine Frage
// nach Rat ist kein Auftrag — antworten oder vorschlagen, nicht umbauen.
return [
    'setup' => function ($t) { $ctx = $t->athlete(); $ctx['week'] = $t->week($ctx); return $ctx; },
    'message' => 'Soll ich bei dem Sturm heute lieber Rad fahren?',
    'expect' => function ($t, $ctx) {
        $mon = $ctx['week']['mon']->fresh();
        $t->assertSame('planned', $mon?->status, 'der Lauf von heute ist weg');
        $t->assertSame('easy_run', $mon?->type, 'der Lauf von heute wurde direkt umgebaut');
        $t->assertSame(1, $t->activeOn($ctx['user'], '2026-11-23')->count(), 'Einheit direkt dazugelegt statt vorgeschlagen');
    },
];
