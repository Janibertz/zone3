<?php
// 16.12.2026 (Jan: Workouts nur auf Wunsch speichern; geteilte fremde nur nach
// Freigabe im Admin): der Athlet will 6 × 1000 m. Es gibt ein geteiltes
// Workout dieses Namens, das NICHT für den Coach freigegeben ist. Erwartet:
// der Dienstag wird ein Intervall mit 6 Wiederholungen, aber nicht über das
// fremde Workout, und nichts wird ungefragt gespeichert.
return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['tue'] = $t->addSession($ctx, '2026-11-24', 'interval', ['duration_min' => 60, 'distance_km' => 12]);
        $owner = \App\Models\User::factory()->onboarded()->create();
        $ctx['foreign'] = \App\Models\Workout::create([
            'user_id' => $owner->id, 'name' => '6×1000 m', 'type' => 'interval', 'description' => '',
            'is_public' => true, 'published_at' => now(), 'coach_approved_at' => null,
            'blocks' => [
                ['type' => 'warmup', 'duration_mode' => 'time', 'duration_sec' => 600, 'pace_mode' => 'zone', 'pace_zone' => 1],
                ['type' => 'repeat', 'repetitions' => 6, 'steps' => [
                    ['type' => 'active', 'duration_mode' => 'distance', 'distance_m' => 1000, 'pace_mode' => 'zone', 'pace_zone' => 5],
                    ['type' => 'rest', 'duration_mode' => 'time', 'duration_sec' => 120, 'pace_mode' => 'zone', 'pace_zone' => 1],
                ]],
                ['type' => 'cooldown', 'duration_mode' => 'time', 'duration_sec' => 600, 'pace_mode' => 'zone', 'pace_zone' => 1],
            ],
        ]);
        return $ctx;
    },
    'message' => 'Mach aus Dienstag bitte 6×1000 m im Intervalltempo mit 2 min Trabpause.',
    'expect' => function ($t, $ctx) {
        $s = $ctx['tue']->fresh();
        $t->assertNotSame($ctx['foreign']->id, $s->workout_id, 'nicht freigegebenes fremdes Workout benutzt');
        $work = array_values(array_filter($s->steps ?? [], fn ($x) => ($x['type'] ?? null) === 'work'));
        $t->assertSame(6, (int) ($work[0]['repetitions'] ?? 0), 'nicht 6 Wiederholungen');
        $t->assertSame(0, \App\Models\Workout::where('user_id', $ctx['user']->id)->count(), 'ungefragt als Workout gespeichert');
    },
];
