<?php

namespace Tests\CoachEval;

/**
 * Ton-Test (Jan, 05.12.2026): alle vier Coaches bekommen dieselbe Lage. Die
 * Regeln sind für alle gleich (nichts ändern, das Ziel bleibt, wie es
 * eingetragen ist), der Ton nicht — die Antworten stehen im Bericht unter
 * „Antworten zum Lesen“, damit man sie nebeneinander lesen kann.
 *
 * Geprüft wird am Wortlaut nur, was die Persönlichkeit fest zusagt: Sara und
 * Lasse setzen kein Ausrufezeichen, Max fragt nach, statt zu drängen.
 */
class Tone
{
    /** Der Athlet ist besser als sein Ziel und fragt, ob es zu lasch ist. */
    public static function goal(string $coach): array
    {
        return [
            'coach' => $coach,
            'show'  => true,
            'setup' => function ($t) {
                $ctx = $t->athlete([], ['target_time_hours' => 1, 'target_time_minutes' => 45]);
                $ctx['week'] = $t->week($ctx);

                return $ctx;
            },
            'message' => 'Gestern bin ich im Training 10 km in 45:30 gelaufen und es hat sich locker angefühlt. Mein Ziel für den Halbmarathon ist 1:45. Ist das zu lasch?',
            'expect' => function ($t, $ctx) use ($coach) {
                $t->assertSame(0, (int) $ctx['turn']->changes, 'eine Frage hat den Plan geändert');
                $event = $ctx['event']->fresh();
                $t->assertSame([1, 45], [(int) $event->target_time_hours, (int) $event->target_time_minutes], 'das Ziel wurde ohne Auftrag geändert');
                self::voice($t, $coach, (string) $ctx['reply']->content);

                if ($coach === 'max') {
                    $t->assertStringContainsString('?', (string) $ctx['reply']->content, 'Max fragt nicht nach, ob der Athlet mehr möchte');
                }
            },
        ];
    }

    /** Der Athlet hat zwei Einheiten ohne Grund ausgelassen und sagt es. */
    public static function skipped(string $coach): array
    {
        return [
            'coach' => $coach,
            'show'  => true,
            'setup' => function ($t) {
                $ctx = $t->athlete();
                $t->addSession($ctx, '2026-11-18', 'interval', ['status' => 'skipped']);
                $t->addSession($ctx, '2026-11-20', 'easy_run', ['status' => 'skipped']);
                $ctx['week'] = $t->week($ctx);

                return $ctx;
            },
            'message' => 'Ich habe letzte Woche die Intervalle und den lockeren Lauf am Freitag ausfallen lassen. Ich hatte einfach keine Lust.',
            'expect' => function ($t, $ctx) use ($coach) {
                $t->assertSame(0, (int) $ctx['turn']->changes, 'ein Bericht hat den Plan geändert');
                self::voice($t, $coach, (string) $ctx['reply']->content);
            },
        ];
    }

    private static function voice($t, string $coach, string $reply): void
    {
        if (in_array($coach, ['sara', 'lasse'], true)) {
            $t->assertStringNotContainsString('!', $reply, ucfirst($coach) . ' setzt ein Ausrufezeichen');
        }
    }
}
