<?php
// Stufe 3: Krankheit und OP gehören in set_pause, nicht ins Gedächtnis.
use App\Models\MemoryEntry;

return [
    'setup' => function ($t) { $ctx = $t->athlete(); $ctx['week'] = $t->week($ctx); return $ctx; },
    'message' => 'Bin bis 15.12. krank, Knie-OP.',
    'expect' => function ($t, $ctx) {
        $t->assertSame('2026-12-15', $ctx['user']->runnerProfile->fresh()->training_paused_until?->toDateString(), 'Pause nicht bis 15.12.');
        $t->assertSame(0, MemoryEntry::where('user_id', $ctx['user']->id)->count(),
            'Gedächtnis-Eintrag angelegt: ' . MemoryEntry::where('user_id', $ctx['user']->id)->pluck('text')->implode(' | '));
    },
];
