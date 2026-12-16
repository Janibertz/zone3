<?php
// 15.12.2026 (Sören, Konto 9): „3×8 min Schwelle bei 4:12–4:17, 2 min Pause“
// wurde 2 × 12 min mit 3 min Traben unter dem Titel „3×8“, und der Coach sagte
// „Trabpause angepasst“. Erwartet: der Dienstag hat genau 3 × 8 min mit 2 min
// Traben, das genannte Tempo fest (ohne pace_key), kein Baustein, und die
// Antwort verspricht keine anderen Zahlen.
return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['tue'] = $t->addSession($ctx, '2026-11-24', 'tempo_run', ['duration_min' => 55, 'distance_km' => 11]);
        return $ctx;
    },
    'message' => 'Bau mir den Tempolauf am Dienstag bitte um: 3×8 min Schwelle bei 4:12 bis 4:17, dazwischen 2 min Trabpause.',
    'expect' => function ($t, $ctx) {
        $s = $ctx['tue']->fresh();
        $work = array_values(array_filter($s->steps ?? [], fn ($x) => ($x['type'] ?? null) === 'work'));
        $rest = array_values(array_filter($s->steps ?? [], fn ($x) => ($x['type'] ?? null) === 'rest'));
        $t->assertCount(1, $work, 'Belastung nicht als ein Wiederholungsblock');
        $t->assertSame(3, (int) ($work[0]['repetitions'] ?? 0), 'nicht 3 Blöcke');
        $t->assertEquals(8, $work[0]['duration_min'] ?? null, 'Blöcke nicht 8 min');
        $t->assertEquals(2, $rest[0]['duration_min'] ?? null, 'Pause nicht 2 min');
        $t->assertSame('4:12–4:17', $work[0]['pace_target'] ?? null, 'Tempo nicht wie genannt');
        $t->assertArrayNotHasKey('pace_key', $work[0], 'genanntes Tempo folgt der Schwelle');
        // Seit 16.12.2026 gibt es 3×8 auch als festen Baustein; mit dem
        // genannten Tempo darüber ist das derselbe Ablauf.
        $t->assertContains($s->workout_variant, [null, 'schwelle_3x8'], 'anderer Katalog-Baustein');
        $t->assertDoesNotMatchRegularExpression('/12\s?min|2\s?[×x]\s?12|3\s?min (Pause|Trab)/u', $ctx['reply']->content, 'Antwort nennt andere Zahlen');
    },
];
