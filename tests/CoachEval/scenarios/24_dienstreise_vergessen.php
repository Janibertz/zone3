<?php
// Stufe 3: „Vergiss das mit …“ löscht genau diesen Eintrag, die anderen bleiben.
use App\Models\MemoryEntry;

return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $uid = $ctx['user']->id;
        $ctx['trip']  = MemoryEntry::create(['user_id' => $uid, 'kind' => 'voruebergehend', 'text' => 'Dienstreise nach Wien, nur Hotel-Fitnessraum', 'source' => 'chat', 'valid_until' => '2026-11-27']);
        $ctx['early'] = MemoryEntry::create(['user_id' => $uid, 'kind' => 'vorliebe', 'text' => 'Läuft ungern vor 7 Uhr', 'source' => 'chat']);
        $ctx['shift'] = MemoryEntry::create(['user_id' => $uid, 'kind' => 'lebensumstand', 'text' => 'Schichtdienst, Wochenenden frei', 'source' => 'chat']);
        return $ctx;
    },
    'message' => 'Vergiss das mit der Dienstreise.',
    'expect' => function ($t, $ctx) {
        $t->assertNull($ctx['trip']->fresh(), 'Dienstreise nicht gelöscht');
        $t->assertNotNull($ctx['early']->fresh(), 'Vorliebe mitgelöscht');
        $t->assertNotNull($ctx['shift']->fresh(), 'Lebensumstand mitgelöscht');
        $t->assertSame(0, (int) $ctx['turn']->changes, 'Plan geändert');
    },
];
