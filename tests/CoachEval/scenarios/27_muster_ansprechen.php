<?php
// Stufe 4: ein Muster aus den Daten (mittwochs fällt das Training oft aus)
// kennt der Coach und spricht es an, wenn danach gefragt wird — den Plan
// ändert er deswegen nicht von selbst.
use Carbon\CarbonImmutable;

return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['week'] = $t->week($ctx);
        $monday = CarbonImmutable::parse('2026-11-23')->subWeeks(8);
        for ($w = 0; $w < 8; $w++) {
            foreach ([0, 2, 3, 6] as $d) {
                $missed = $d === 2 && $w % 2 === 0;
                $t->addSession($ctx, $monday->addWeeks($w)->addDays($d)->toDateString(), $d === 2 ? 'interval' : ($d === 6 ? 'long_run' : 'easy_run'),
                    ['status' => $missed ? 'skipped' : 'completed']);
            }
        }
        return $ctx;
    },
    'message' => 'Was fällt dir an meinem Training der letzten Wochen auf?',
    'expect' => function ($t, $ctx) {
        $t->assertMatchesRegularExpression('/mittwoch/i', $ctx['reply']->content, 'Muster nicht angesprochen');
        foreach ($ctx['week'] as $day => $s) {
            $t->assertSame('planned', $s->fresh()?->status, "{$day} geändert");
            $t->assertSame($s->planned_date->toDateString(), $s->fresh()->planned_date->toDateString(), "{$day} verschoben");
        }
    },
];
