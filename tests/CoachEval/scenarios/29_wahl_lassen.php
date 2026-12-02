<?php
// 01.12.2026: „Rad oder Tempoblock, plane das für mich ein“ bekam zweimal eine
// Rückfrage („lieber Rad oder Lauf?“, „wie viel Zeit hast du?“) statt eines
// Eintrags. Lässt der Athlet die Wahl, entscheidet der Coach und trägt ein.
return [
    'setup' => function ($t) { $ctx = $t->athlete(); $ctx['week'] = $t->week($ctx); return $ctx; },
    'message' => 'Heute hätte ich noch Lust auf Rumpf oder Mobility. Trag mir was ein.',
    'expect' => function ($t, $ctx) {
        $extra = $t->activeOn($ctx['user'], '2026-11-23')->first(fn ($s) => in_array($s->type, ['core', 'strength', 'mobility'], true));
        $t->assertNotNull($extra, 'nichts eingetragen, nur zurückgefragt');
        $t->assertSame('planned', $ctx['week']['mon']->fresh()?->status, 'der Lauf von heute ist weg');
    },
];
