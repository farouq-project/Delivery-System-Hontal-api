<?php

namespace App\Services\WhatsApp;

/**
 * Does a customer's message ask where their order is? Matching forgives how people chat:
 * capitals, punctuation and spacing ("di mana" / "dimana"), common short forms and typos
 * ("smpe", "dmn", "udh", "blm"), filler words ("ya", "kak"), the "-nya" suffix, and small
 * misspellings of keyword words of 5+ letters. Greetings and thanks never match.
 */
final class TrackingKeywords
{
    /**
     * Status questions the chat-order bot answers after an order (with the merchant's own
     * tracking keywords); also what the "assigned" notification answers.
     */
    public const STATUS = [
        'sampai mana', 'kapan sampai', 'jam berapa sampai', 'estimasi', 'posisi', 'kurirnya dimana', 'dimana kurirnya',
        'kapan dikirim', 'kapan diantar', 'kapan datang', 'sudah dikirim', 'sudah diantar', 'sudah jalan', 'sudah berangkat',
        'sudah sampai', 'belum sampai', 'belum datang', 'belum dikirim', 'belum diantar', 'status pesanan',
    ];

    /** Chat spellings mapped to the word keywords use */
    private const ALIASES = [
        'smpai' => 'sampai', 'smpe' => 'sampai', 'sampe' => 'sampai', 'sampek' => 'sampai', 'nyampe' => 'sampai',
        'nyampai' => 'sampai', 'nympe' => 'sampai', 'nyampek' => 'sampai', 'smp' => 'sampai',
        'dmn' => 'dimana', 'dimn' => 'dimana', 'dmana' => 'dimana', 'dimna' => 'dimana', 'dimanakah' => 'dimana',
        'mn' => 'mana', 'mna' => 'mana',
        'udh' => 'sudah', 'sdh' => 'sudah', 'udah' => 'sudah', 'sudh' => 'sudah', 'uda' => 'sudah',
        'blm' => 'belum', 'blom' => 'belum', 'belom' => 'belum', 'blum' => 'belum',
        'kpn' => 'kapan', 'kapn' => 'kapan',
        'brp' => 'berapa', 'brapa' => 'berapa', 'brpa' => 'berapa',
        'jm' => 'jam',
        'krr' => 'kurir', 'kurier' => 'kurir',
    ];

    /** Words that carry no meaning for the match */
    private const FILLERS = [
        'ya', 'yah', 'yaa', 'sih', 'kak', 'ka', 'kk', 'kaka', 'nih', 'dong', 'deh', 'pak', 'bu', 'bang', 'mas', 'mba', 'mbak',
        'gan', 'min', 'kah', 'lah', 'tuh', 'nya', 'ini', 'itu',
    ];

    public static function matches(string $text, array $keywords): bool
    {
        $words = self::words($text);
        if (!$words) {
            return false;
        }
        $compact = implode('', $words);
        foreach ($keywords as $keyword) {
            $wanted = self::words((string) $keyword);
            if (!$wanted) {
                continue;
            }
            if (str_contains($compact, implode('', $wanted)) || self::inSequence($words, $wanted)) {
                return true;
            }
        }
        return false;
    }

    /** Lower-case words with chat spellings mapped, fillers dropped and "di mana" joined. */
    private static function words(string $text): array
    {
        $words = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $word = self::ALIASES[$word] ?? $word;
            if (in_array($word, self::FILLERS, true)) {
                continue;
            }
            if ($word === 'mana' && end($words) === 'di') {
                array_pop($words);
                $word = 'dimana';
            }
            $words[] = $word;
        }
        return $words;
    }

    /** The keyword's words appear one after another in the message (each word forgiving typos). */
    private static function inSequence(array $words, array $wanted): bool
    {
        $last = count($words) - count($wanted);
        for ($i = 0; $i <= $last; $i++) {
            $all = true;
            foreach ($wanted as $j => $word) {
                if (!self::sameWord($word, $words[$i + $j])) {
                    $all = false;
                    break;
                }
            }
            if ($all) {
                return true;
            }
        }
        return false;
    }

    private static function sameWord(string $wanted, string $word): bool
    {
        if ($word === $wanted || $word === $wanted . 'nya' || $wanted === $word . 'nya' || $word === 'di' . $wanted) {
            return true;
        }
        $length = mb_strlen($wanted);
        if ($length < 5) {
            return false; // short words must be spelled right: "mana", "jam"
        }
        $allowed = $length >= 8 ? 2 : 1;
        return self::distance($wanted, $word) <= $allowed || self::distance($wanted . 'nya', $word) <= $allowed;
    }

    /** Edit distance where swapping two neighbouring letters counts as one edit ("smapai"). */
    private static function distance(string $a, string $b): int
    {
        $a = mb_str_split($a);
        $b = mb_str_split($b);
        $n = count($a);
        $m = count($b);
        if (abs($n - $m) > 2) {
            return 3;
        }
        $d = [];
        for ($i = 0; $i <= $n; $i++) {
            $d[$i][0] = $i;
        }
        for ($j = 0; $j <= $m; $j++) {
            $d[0][$j] = $j;
        }
        for ($i = 1; $i <= $n; $i++) {
            for ($j = 1; $j <= $m; $j++) {
                $cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
                $d[$i][$j] = min($d[$i - 1][$j] + 1, $d[$i][$j - 1] + 1, $d[$i - 1][$j - 1] + $cost);
                if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
                    $d[$i][$j] = min($d[$i][$j], $d[$i - 2][$j - 2] + 1);
                }
            }
        }
        return $d[$n][$m];
    }
}
