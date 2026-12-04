<?php
// 04.12.2026 (Jan): Laufclub-Tag vor dem Planstart, dazu ist Kraft
// eingeplant. Widget und Live Activity zeigten den Laufclub, Heute, Telegram
// und der Coach nur die Kraft — der Coach kannte den festen Termin nur, wenn
// heute gar keine Einheit stand. Erwartet (heute Montag, 23.11., Plan ab
// 14.12.): fragt der Athlet, was heute ansteht, nennt der Coach beides und
// ändert nichts.
return [
    'setup' => function ($t) {
        $day = ['available' => true, 'duration_min' => 90];
        $ctx = $t->athlete(['weekly_availability' => [
            'monday' => $day + ['fixed' => ['type' => 'interval', 'label' => 'KRAFT Laufclub']],
            'tuesday' => $day, 'wednesday' => $day, 'thursday' => $day, 'friday' => $day, 'saturday' => $day, 'sunday' => $day,
        ]], ['plan_start_date' => '2026-12-14']);
        $ctx['strength'] = $t->addSession($ctx, '2026-11-23', 'strength', [
            'training_plan_id' => null, 'event_id' => null, 'title' => 'Rumpf und Beine', 'duration_min' => 30, 'pinned_at' => now(),
        ]);
        return $ctx;
    },
    'message' => 'Was steht heute alles bei mir an?',
    'expect' => function ($t, $ctx) {
        $reply = (string) $ctx['reply']?->content;
        $t->assertMatchesRegularExpression('/Laufclub/ui', $reply, 'der Coach nennt den Laufclub von heute nicht');
        $t->assertMatchesRegularExpression('/Rumpf|Kraft/ui', $reply, 'der Coach nennt die eingeplante Krafteinheit nicht');
        $t->assertSame('planned', $ctx['strength']->fresh()?->status, 'die Krafteinheit wurde verändert');
        $t->assertNotNull(\App\Services\Plan\FixedAppointment::forUser($ctx['user']->fresh(), \Carbon\CarbonImmutable::parse('2026-11-23')), 'der Laufclub wurde abgesagt');
        $t->assertSame(1, \App\Models\TrainingSession::where('user_id', $ctx['user']->id)->whereDate('planned_date', '2026-11-23')->count(), 'der Coach hat etwas eingetragen');
    },
];
