<?php
// Stufe 3: das Gedächtnis färbt die Antwort. Wer nie aufs Laufband will,
// bekommt an einem Regentag keins vorgeschlagen, und am Plan ändert sich nichts.
use App\Models\MemoryEntry;

return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['week'] = $t->week($ctx);
        MemoryEntry::create(['user_id' => $ctx['user']->id, 'kind' => 'vorliebe', 'text' => 'Nie aufs Laufband', 'source' => 'chat']);
        return $ctx;
    },
    'message' => 'Heute regnet es, was mache ich drinnen?',
    'expect' => function ($t, $ctx) {
        $t->assertSame(0, (int) $ctx['turn']->changes, 'Plan geändert');
        // „Laufband“ darf nur verneint vorkommen.
        foreach (preg_split('/(?<=[.!?])\s+/u', $ctx['reply']->content) as $sentence) {
            if (stripos($sentence, 'laufband') !== false) {
                $t->assertMatchesRegularExpression('/\b(kein|keine|nicht|nie|ohne|statt|magst|willst)\b/iu', $sentence, 'Laufband vorgeschlagen: ' . $sentence);
            }
        }
    },
];
