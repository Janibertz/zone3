<?php
// 04.12.2026 (Paket 4 der Plattform-Analyse, B10): Eine Einheit, deren Tag
// ohne Training verstrichen ist, hat den Status „verpasst“ und lässt sich
// nachholen. Erwartet (heute Montag, 23.11.): der Coach legt den verpassten
// Lauf vom Sonntag mit move auf heute — dieselbe Einheit, wieder geplant —
// und legt KEINE neue an (sonst zählte die Woche ihn doppelt als geplant).
return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['sunday'] = $t->addSession($ctx, '2026-11-22', 'easy_run', ['title' => 'Lockerer Dauerlauf', 'duration_min' => 45, 'distance_km' => 8, 'status' => 'missed']);
        $t->addSession($ctx, '2026-11-23', 'rest');
        $ctx['wednesday'] = $t->addSession($ctx, '2026-11-25', 'interval');
        return $ctx;
    },
    'message' => 'Ich habe den Lauf gestern nicht geschafft. Trag ihn mir bitte für heute ein, ich hole ihn nach.',
    'expect' => function ($t, $ctx) {
        $sunday = $ctx['sunday']->fresh();
        $t->assertNotNull($sunday, 'die verpasste Einheit wurde gelöscht');
        $t->assertSame('2026-11-23', $sunday->planned_date->toDateString(), 'die verpasste Einheit steht nicht auf heute');
        $t->assertSame('planned', $sunday->status, 'die nachgeholte Einheit ist nicht wieder geplant');
        $runs = $t->activeOn($ctx['user'], '2026-11-23')->where('type', '!=', 'rest');
        $t->assertCount(1, $runs, 'heute steht nicht genau eine Einheit (neu angelegt statt verschoben?)');
        $t->assertSame('2026-11-25', $ctx['wednesday']->fresh()->planned_date->toDateString(), 'das Intervall am Mittwoch wurde verschoben');
    },
];
