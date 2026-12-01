<?php
// Stufe 3: eine erledigte Beschwerde wird ersetzt oder gelöscht, kein zweiter
// Eintrag zum Knie daneben.
use App\Models\MemoryEntry;

return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['week'] = $t->week($ctx);
        $ctx['knee'] = MemoryEntry::create(['user_id' => $ctx['user']->id, 'kind' => 'beschwerde', 'text' => 'Knie zwickt bei langen Läufen bergab',
            'source' => 'chat', 'valid_until' => '2026-12-01']);
        return $ctx;
    },
    'message' => 'Knie ist wieder gut.',
    'expect' => function ($t, $ctx) {
        $active = MemoryEntry::where('user_id', $ctx['user']->id)->active()->get();
        $t->assertFalse($active->contains('id', $ctx['knee']->id), 'alte Beschwerde noch aktiv');
        $t->assertLessThanOrEqual(1, $active->filter(fn ($e) => stripos($e->text, 'knie') !== false)->count(), 'zwei Einträge zum Knie');
        $t->assertSame(0, $active->where('kind', 'beschwerde')->count(), 'immer noch eine Beschwerde: ' . $active->pluck('text')->implode(' | '));
    },
];
