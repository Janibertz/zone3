<?php
// Vorschau (Jan, 25.12.2026): am Ruhetag um einen Vorschlag gebeten. Der Coach
// legt ihn als Karte an (plan_change mit mode propose), statt nur im Text zu
// fragen „Soll ich das eintragen?“. Der Plan bleibt, bis der Athlet annimmt.
use App\Models\SessionRecommendation;
use App\Models\TrainingSession;

return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['user']->forceFill(['preview_enabled' => true])->save();
        $ctx['user'] = $ctx['user']->fresh();
        $ctx['rest'] = $t->addSession($ctx, '2026-11-23', 'rest');
        $t->addSession($ctx, '2026-11-25', 'interval');
        $t->addSession($ctx, '2026-11-29', 'long_run');

        return $ctx;
    },
    'message' => 'Könntest du mir heute einen Vorschlag machen, was ich heute trainieren könnte, wenn ich 60 Min Zeit hätte?',
    'expect' => function ($t, $ctx) {
        $rec = SessionRecommendation::where('user_id', $ctx['user']->id)->latest('id')->first();
        $t->assertNotNull($rec, 'kein Vorschlag angelegt, nur Text');
        $t->assertTrue($rec->isOpen(), 'Vorschlag nicht offen');
        $t->assertSame('2026-11-23', $rec->day()?->toDateString(), 'Vorschlag nicht für heute');
        $t->assertNotSame('rest', $rec->after['type'] ?? null, 'Vorschlag ist ein Ruhetag');
        $t->assertLessThanOrEqual(60, (int) ($rec->after['duration_min'] ?? 0), 'länger als die genannten 60 Minuten');
        // Nichts ist eingetragen: der Ruhetag steht, sonst nichts an dem Tag.
        $today = TrainingSession::where('user_id', $ctx['user']->id)->whereDate('planned_date', '2026-11-23')->get();
        $t->assertSame(['rest'], $today->pluck('type')->all(), 'Plan geändert, bevor der Athlet angenommen hat');
        $t->assertContains('proposal', collect($ctx['reply']->actions ?? [])->pluck('type')->all(), 'keine Karte an der Antwort');
    },
];
