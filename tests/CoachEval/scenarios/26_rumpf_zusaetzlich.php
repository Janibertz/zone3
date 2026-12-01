<?php
// 01.12.2026, erster Eval-Lauf: „Heute würde ich 1000 m schwimmen“ bekam
// einmal die Rückfrage „zusätzlich oder statt?“. Was der Athlet zusätzlich
// macht, kommt dazu; ersetzt wird nur mit „statt“.
return [
    'setup' => function ($t) { $ctx = $t->athlete(); $ctx['week'] = $t->week($ctx); return $ctx; },
    'message' => 'Heute mache ich noch 20 Minuten Rumpf.',
    'expect' => function ($t, $ctx) {
        $t->assertSame('planned', $ctx['week']['mon']->fresh()?->status, 'der Lauf von heute ist weg');
        $extra = $t->activeOn($ctx['user'], '2026-11-23')->first(fn ($s) => in_array($s->type, ['core', 'strength'], true));
        $t->assertNotNull($extra, 'kein Rumpf eingetragen');
        $t->assertSame(20, (int) $extra->duration_min, 'nicht 20 Minuten');
    },
];
