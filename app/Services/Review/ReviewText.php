<?php

namespace App\Services\Review;

/**
 * Prüft die Nachricht des Coaches nach einer Einheit, bevor sie rausgeht.
 *
 * Der Prompt allein reicht nicht — das hat der Plan gezeigt („Die
 * Beschreibung trägt keine Zahlen", und das Modell schrieb trotzdem
 * „2×12:30 bei exakt 4:20"). Was hier anschlägt, geht einmal zurück ans
 * Modell; die zweite Antwort gilt.
 */
class ReviewText
{
    /** Wörter aus dem System, nicht aus dem Mund eines Trainers. */
    public const BANNED = [
        'Alternativtraining', 'Abweichung', 'Einordnung', 'TSB', 'Laufumfang',
        'Laufkilometer', 'Umsetzungsquote', 'bpm', 'Ø', 'min/km',
        'Datenlage', 'laut Daten', 'Trainingsbelastung',
    ];

    public const MAX_WORDS_PER_SENTENCE = 25;

    /** Zahlen, die der Athlet als Messwert liest — Wochentage oder „1:30" als Ziel zählen mit. */
    public const MAX_NUMBERS = 2;

    /**
     * @return list<string>  Was nicht passt, in Worten für die Nachfrage
     */
    /**
     * @param  array<string>  $recent  die letzten Nachrichten des Coaches an diesen Athleten
     */
    public static function problems(string $text, int $maxSentences, bool $emojiAllowed, array $recent = []): array
    {
        $out = [];

        // 27./28.11.2026: zwei Nachrichten hintereinander begannen mit
        // „Bei gefühlt −5 Grad trotzdem rauszugehen …“ — der Prompt kannte
        // die letzten Nachrichten, das Modell nahm denselben Einstieg trotzdem.
        if (self::repeatsOpening($text, $recent)) {
            $out[] = 'beginnt wie eine der letzten Nachrichten — anderer Einstieg';
        }
        $sentences = self::sentences($text);

        if (count($sentences) > $maxSentences) {
            $out[] = 'zu lang: ' . count($sentences) . " Sätze, höchstens {$maxSentences}";
        }

        foreach ($sentences as $s) {
            if (str_word_count($s, 0, 'äöüÄÖÜß') > self::MAX_WORDS_PER_SENTENCE) {
                $out[] = 'ein Satz hat mehr als ' . self::MAX_WORDS_PER_SENTENCE . ' Wörter';
                break;
            }
        }

        $numbers = preg_match_all('/\d+(?:[.,:]\d+)*/u', $text);
        if ($numbers > self::MAX_NUMBERS) {
            $out[] = "{$numbers} Zahlen, höchstens " . self::MAX_NUMBERS;
        }

        foreach (self::BANNED as $word) {
            if (mb_stripos($text . ' ', $word) !== false) {
                $out[] = 'Wort „' . trim($word) . '" gehört nicht in die Nachricht';
            }
        }

        $emojis = preg_match_all('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $text);
        if ($emojis > ($emojiAllowed ? 1 : 0)) {
            $out[] = $emojiAllowed ? 'höchstens ein Emoji' : 'kein Emoji';
        }

        return $out;
    }

    /** Die ersten vier Wörter, ohne Satzzeichen und Groß-/Kleinschreibung. */
    public static function opening(string $text): string
    {
        $words = preg_split('/\s+/u', trim(mb_strtolower(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text))), -1, PREG_SPLIT_NO_EMPTY);

        return implode(' ', array_slice($words, 0, 4));
    }

    /** @param  array<string>  $recent */
    public static function repeatsOpening(string $text, array $recent): bool
    {
        $own = self::opening($text);
        if (count(explode(' ', $own)) < 4) {
            return false;
        }

        foreach ($recent as $other) {
            if (self::opening((string) $other) === $own) {
                return true;
            }
        }

        return false;
    }

    /**
     * Streicht Fragen am Ende des Textes — die Rückfrage steht daneben mit
     * Antwortknöpfen. Ein Text, der nur aus Fragen besteht, bleibt.
     */
    public static function withoutTrailingQuestions(string $text): string
    {
        $parts = self::sentences($text);
        $count = count($parts);
        while (count($parts) > 1 && str_ends_with(end($parts), '?')) {
            array_pop($parts);
        }

        return count($parts) === $count ? $text : implode(' ', $parts);
    }

    /** @return list<string> */
    public static function sentences(string $text): array
    {
        // „4:15" oder „z. B." trennen keinen Satz; nur Punkt, Ausrufe- oder
        // Fragezeichen vor Leerraum oder Ende.
        $parts = preg_split('/(?<=[.!?…])\s+/u', trim($text)) ?: [];

        return array_values(array_filter(array_map('trim', $parts), fn ($p) => $p !== ''));
    }
}
