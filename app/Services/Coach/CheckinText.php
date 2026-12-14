<?php

namespace App\Services\Coach;

use App\Services\Review\ReviewText;

/**
 * Prompt und Prüfung für die Nachrichten, mit denen sich der Coach von selbst
 * meldet ({@see CoachCheckins}). Das Modell schreibt nur den Text; was darin
 * stehen darf, sagen die Fakten, und was nicht passt, geht einmal zurück.
 */
class CheckinText
{
    /** Sätze und Zahlen je Anlass. */
    public const LIMITS = [
        'quiet'       => ['sentences' => 3, 'numbers' => 0],
        'missed_hard' => ['sentences' => 3, 'numbers' => 2],
        'race'        => ['sentences' => 6, 'numbers' => 8],
    ];

    /** Der Coach meldet sich, ändert aber nichts — er darf es auch nicht behaupten. */
    private const CLAIM = '/\b(habe|hab|hätte)\b[^.!?]{0,50}\b(eingetragen|verschoben|geändert|getauscht|ersetzt|umgestellt|gestrichen|gelöscht|angepasst)\b/iu';

    private const TOOLS = '/\b(plan_change|set_pause|remember|undo_change|get_plan|propose)\b/u';

    public static function prompt(string $kind, array $facts): string
    {
        $name = $facts['name'] ?? 'du';

        return match ($kind) {
            'quiet' => self::quiet($name, $facts),
            'race' => self::race($name, $facts),
            'missed_hard' => self::missed($name, $facts),
        };
    }

    /**
     * @param  list<string>  $recent
     * @return list<string>
     */
    public static function problems(string $kind, string $text, array $recent = []): array
    {
        $limits = self::LIMITS[$kind];
        $out    = [];

        if (trim($text) === '') {
            return ['leer'];
        }
        if (ReviewText::repeatsOpening($text, $recent)) {
            $out[] = 'beginnt wie eine der letzten Nachrichten — anderer Einstieg';
        }
        $sentences = ReviewText::sentences($text);
        if (count($sentences) > $limits['sentences']) {
            $out[] = 'zu lang: ' . count($sentences) . " Sätze, höchstens {$limits['sentences']}";
        }
        foreach ($sentences as $s) {
            if (str_word_count($s, 0, 'äöüÄÖÜß') > ReviewText::MAX_WORDS_PER_SENTENCE) {
                $out[] = 'ein Satz hat mehr als ' . ReviewText::MAX_WORDS_PER_SENTENCE . ' Wörter';
                break;
            }
        }
        $numbers = preg_match_all('/\d+(?:[.,:]\d+)*/u', $text);
        if ($numbers > $limits['numbers']) {
            $out[] = "{$numbers} Zahlen, höchstens {$limits['numbers']}";
        }
        foreach (ReviewText::BANNED as $word) {
            if (mb_stripos($text . ' ', $word) !== false) {
                $out[] = 'Wort „' . trim($word) . '" gehört nicht in die Nachricht';
            }
        }
        if (preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $text)) {
            $out[] = 'kein Emoji';
        }
        if (preg_match(self::CLAIM, $text)) {
            $out[] = 'behauptet eine Änderung am Plan — du hast nichts geändert';
        }
        if (preg_match(self::TOOLS, $text)) {
            $out[] = 'nennt einen Werkzeugnamen';
        }
        if ($kind === 'quiet' && ! str_contains($text, '?')) {
            $out[] = 'endet ohne Frage';
        }

        return $out;
    }

    private static function quiet(string $name, array $f): string
    {
        $missed = implode("\n", array_map(fn ($l) => "- {$l}", $f['missed'] ?? []));
        $last   = $f['last'] ? "Zuletzt trainiert: {$f['last']}." : 'Seit Planstart noch kein Training.';
        $next   = $f['next'] ? "Nächste Einheit im Plan: {$f['next']}." : 'Gerade steht keine Einheit an.';

        return <<<PROMPT
Du meldest dich von dir aus bei {$name}. Seit drei Tagen hat Zone3 kein Training gesehen, obwohl diese Einheiten im Plan standen:
{$missed}
{$last}
{$next}

Schreib eine kurze Nachricht, wie ein Trainer, der kurz nachfragt:
- Höchstens drei kurze Sätze, direkte Ansprache, Vorname einmal.
- Kein Vorwurf, kein schlechtes Gewissen, keine Diagnose. Es kann Arbeit, Familie, Krankheit oder eine Uhr sein, die nicht synchronisiert hat.
- Ende mit genau einer Frage, ob alles okay ist.
- Sag, dass er dir einfach antworten kann, wenn die nächsten Tage anders laufen sollen.
- Keine Zahlen, kein Emoji, kein Markdown. Ändere nichts und behaupte nicht, etwas geändert zu haben.
PROMPT;
    }

    private static function race(string $name, array $f): string
    {
        $target = $f['target']
            ? 'Zielzeit ' . $f['target']['time'] . ($f['target']['pace'] ? ', also ' . $f['target']['pace'] . ' pro km' : '') . '.'
            : 'Keine Zielzeit eingetragen: es geht ums Ankommen.';
        $form = $f['form'] ? 'Die heutige Form sagt ' . $f['form']['time'] . ($f['form']['pace'] ? ' (' . $f['form']['pace'] . ' pro km)' : '') . '.' : '';
        $before = $f['before'] ? "Bis dahin im Plan:\n" . implode("\n", array_map(fn ($l) => "- {$l}", $f['before'])) : 'Bis dahin steht nichts mehr im Plan.';
        $when = $f['days'] === 1 ? 'morgen' : 'übermorgen';

        return <<<PROMPT
{$name} läuft {$when} ({$f['day']}) ein Rennen: {$f['race']}, {$f['distance']}. {$target} {$form}
{$before}

Schreib {$name} den Plan für den Renntag, wie ein Trainer zwei Tage vorher:
- Höchstens sechs kurze Sätze, direkte Ansprache.
- Was die Tage davor bedeuten (nur was oben steht), wie er das Rennen einteilt (gleichmäßig, die ersten Kilometer bewusst nicht schneller als das Zieltempo), und ein Satz zum Einlaufen.
- Nimm nur die Zahlen von oben, erfinde keine. Keine Tipps zu Essen, Trinken oder Gels.
- Ende mit einer kurzen Frage, ob er noch etwas wissen will.
- Kein Emoji, kein Markdown. Ändere nichts am Plan und behaupte nicht, etwas geändert zu haben.
PROMPT;
    }

    private static function missed(string $name, array $f): string
    {
        $when = $f['today'] ? 'heute' : "am {$f['on']}";

        return <<<PROMPT
{$name} hat diese harte Einheit verpasst: {$f['missed']}.
Zone3 schlägt vor, sie {$when} nachzuholen, statt des lockeren Laufs, der dort steht ({$f['easy']}). Der Vorschlag hängt mit Knöpfen „Annehmen“ und „Ablehnen“ unter deiner Nachricht. Lehnt er ab, bleibt die Woche, wie sie ist.

Schreib {$name} eine kurze Nachricht dazu:
- Höchstens drei kurze Sätze, direkte Ansprache, kein Vorwurf.
- Nenne den Vorschlag (welche Einheit, welcher Tag) und dass er selbst entscheidet.
- Wenn er sich nicht frisch fühlt, ist der lockere Lauf genauso richtig.
- Kein Emoji, kein Markdown. Sag nicht, dass du etwas geändert hast — es ist nur ein Vorschlag.
PROMPT;
    }
}
