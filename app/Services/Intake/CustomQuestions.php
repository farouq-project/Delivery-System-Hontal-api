<?php

namespace App\Services\Intake;

/**
 * The merchant owner's own questions ("jam buka?", "bisa COD?", "ongkir berapa?"): recognised
 * from the example phrases they wrote, without the model. A phrase matches when each of its words
 * is in the message (a typo in a longer word is forgiven), and the message is mainly that
 * question: at most MAX_OTHER other words that carry meaning. The phrase with the most words wins.
 */
final class CustomQuestions
{
    /** Other meaningful words allowed in the message besides the phrase */
    public const MAX_OTHER = 2;

    /** Longer messages are never a quick question */
    public const MAX_WORDS = 20;

    /** Polite words in a phrase that the message does not need to repeat */
    private const SOFT = ['kak', 'ka', 'kk', 'ya', 'yah', 'min', 'admin', 'dong', 'deh', 'sih', 'nih', 'mau', 'tanya', 'nanya', 'boleh', 'bisa',
                          'apa', 'apakah', 'gimana', 'gmn', 'kah', 'nya', 'saya', 'aku', 'sy', 'mohon', 'tolong', 'info', 'halo', 'hai', 'permisi'];

    /**
     * @param list<array{id: int, phrases: list<string>, reply: string}> $questions
     * @return array{id: int, phrases: list<string>, reply: string}|null
     */
    public static function match(string $text, array $questions): ?array
    {
        $words = CatalogueQuestions::words($text);
        if (!$words || count($words) > self::MAX_WORDS) {
            return null;
        }
        $best = null;
        $bestScore = 0;
        foreach ($questions as $question) {
            foreach ($question['phrases'] ?? [] as $phrase) {
                $need = self::needed($phrase);
                if (!$need) {
                    continue;
                }
                $hit = [];
                foreach ($need as $w) {
                    $i = self::find($w, $words);
                    if ($i === null) {
                        continue 2;
                    }
                    $hit[$i] = true;
                }
                $other = 0;
                foreach ($words as $i => $w) {
                    if (!isset($hit[$i]) && mb_strlen($w) > 2 && !in_array($w, CatalogueQuestions::FILLERS, true) && !in_array($w, self::SOFT, true)) {
                        $other++;
                    }
                }
                if ($other > self::MAX_OTHER) {
                    continue;
                }
                $score = count($need) * 10 - $other;
                if ($score > $bestScore) {
                    [$best, $bestScore] = [$question, $score];
                }
            }
        }
        return $best;
    }

    /** The words of a phrase the message must have; empty when the phrase is only polite words */
    public static function needed(string $phrase): array
    {
        return array_values(array_unique(array_filter(CatalogueQuestions::words($phrase), fn ($w) => !in_array($w, self::SOFT, true))));
    }

    private static function find(string $word, array $words): ?int
    {
        foreach ($words as $i => $w) {
            if ($w === $word) {
                return $i;
            }
        }
        if (mb_strlen($word) >= 5) { // "pengirman" for "pengiriman", "ongkr" for "ongkir" is too short to guess
            foreach ($words as $i => $w) {
                if (mb_strlen($w) >= 4 && levenshtein($w, $word) <= 1) {
                    return $i;
                }
            }
        }
        return null;
    }
}
