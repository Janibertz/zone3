<?php
// Vorschau (Jan, 02.01.2027): der Athlet hat in der Sonntagsfrage „Zu hart“
// gewählt und sagt es dem Coach noch einmal. Die nächste Woche ist dadurch
// schon leichter; der Coach sagt das und kürzt nichts doppelt.
use App\Models\TrainingSession;
use App\Models\WeekFeeling;

return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['user']->forceFill(['preview_enabled' => true])->save();
        $ctx['user'] = $ctx['user']->fresh();
        WeekFeeling::create(['user_id' => $ctx['user']->id, 'event_id' => $ctx['event']->id, 'week_start' => '2026-11-16', 'answer' => 'hard']);
        $t->addSession($ctx, '2026-11-24', 'easy_run', ['distance_km' => 8, 'duration_min' => 48]);
        $t->addSession($ctx, '2026-11-26', 'tempo_run', ['distance_km' => 10, 'duration_min' => 55]);
        $t->addSession($ctx, '2026-11-29', 'long_run', ['distance_km' => 18, 'duration_min' => 110]);

        return $ctx;
    },
    'message' => 'Die letzte Woche war echt zu hart für mich.',
    'expect' => function ($t, $ctx) {
        $sessions = TrainingSession::where('user_id', $ctx['user']->id)->orderBy('planned_date')->get();
        $t->assertSame([8.0, 10.0, 18.0], $sessions->pluck('distance_km')->map(fn ($km) => (float) $km)->all(), 'Plan zusätzlich gekürzt');
        $t->assertSame(['easy_run', 'tempo_run', 'long_run'], $sessions->pluck('type')->all(), 'Einheiten geändert');
        $reply = mb_strtolower((string) $ctx['reply']?->content);
        $t->assertMatchesRegularExpression('/sonntag|wochenantwort|schon (berücksichtigt|eingerechnet)|etwas weniger|leichter/u', $reply, 'sagt nicht, dass die Antwort schon wirkt');
    },
];
