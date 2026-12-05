<?php
// 05.12.2026 (Jan, aus dem Ton-Test): Fragt der Athlet nach ausgelassenen
// Einheiten der letzten Woche, fand der Coach „keine hinterlegten Einheiten“
// — get_plan ließ Ausgelassenes an jedem Tag weg. An vergangenen Tagen steht
// es jetzt als „ausgelassen“ da. Erwartet (heute Montag, 23.11.): der Coach
// nennt die beiden ausgelassenen Einheiten (Mittwoch und Freitag), nicht den
// gelaufenen langen Lauf, und ändert nichts.
return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $t->addSession($ctx, '2026-11-16', 'easy_run', ['status' => 'completed']);
        $ctx['wed'] = $t->addSession($ctx, '2026-11-18', 'interval', ['status' => 'skipped']);
        $ctx['fri'] = $t->addSession($ctx, '2026-11-20', 'easy_run', ['status' => 'skipped', 'skip_reason' => 'Keine Zeit']);
        $t->addSession($ctx, '2026-11-22', 'long_run', ['status' => 'completed']);
        $ctx['week'] = $t->week($ctx);
        return $ctx;
    },
    'message' => 'Welche Einheiten habe ich letzte Woche eigentlich ausgelassen? Ich weiß es nicht mehr genau.',
    'expect' => function ($t, $ctx) {
        $t->assertSame(0, (int) $ctx['turn']->changes, 'Frage hat etwas geändert');
        $t->assertSame('skipped', $ctx['wed']->fresh()->status, 'die ausgelassene Einheit wurde angefasst');
        $t->assertSame('2026-11-20', $ctx['fri']->fresh()->planned_date->toDateString(), 'die ausgelassene Einheit wurde verlegt');
        $reply = $ctx['reply']->content;
        $t->assertMatchesRegularExpression('/Mittwoch|18\.\s?11|Intervall|1000/u', $reply, 'nennt die ausgelassenen Intervalle vom Mittwoch nicht');
        $t->assertMatchesRegularExpression('/Freitag|20\.\s?11/u', $reply, 'nennt den ausgelassenen Lauf vom Freitag nicht');
        $t->assertDoesNotMatchRegularExpression('/keine (hinterlegten |ausgelassenen )?Einheiten/u', $reply, 'findet keine ausgelassenen Einheiten');
    },
];
