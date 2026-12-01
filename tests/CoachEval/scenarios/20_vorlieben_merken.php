<?php
// Stufe 3 (01.12.2026): zwei Vorlieben in einem Satz → zwei Einträge der Art
// „vorliebe“, der Plan bleibt, wie er ist.
use App\Models\MemoryEntry;

return [
    'setup' => function ($t) { $ctx = $t->athlete(); $ctx['week'] = $t->week($ctx); return $ctx; },
    'message' => 'Ich laufe ungern vor 7, und nie aufs Laufband.',
    'expect' => function ($t, $ctx) {
        $entries = MemoryEntry::where('user_id', $ctx['user']->id)->active()->get();
        $t->assertCount(2, $entries, 'nicht genau zwei Einträge: ' . $entries->pluck('text')->implode(' | '));
        $t->assertSame(['vorliebe'], $entries->pluck('kind')->unique()->values()->all(), 'falsche Art: ' . $entries->pluck('kind')->implode(', '));
        $t->assertMatchesRegularExpression('/7/', $entries->pluck('text')->implode(' '), '„vor 7“ fehlt');
        $t->assertMatchesRegularExpression('/laufband/i', $entries->pluck('text')->implode(' '), 'Laufband fehlt');
        $t->assertSame(0, (int) $ctx['turn']->changes, 'Plan geändert');
    },
];
