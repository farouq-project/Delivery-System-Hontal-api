<?php

namespace App\Services\Intake;

/**
 * Plain yes/no answers to the bot's yes/no questions, read without the AI ("iya kak", "betul",
 * "gak", "bukan"). Anything longer or mixed goes to the AI.
 */
class QuickReply
{
    private const YES = ['ya', 'iya', 'iyaa', 'iyaaa', 'iy', 'y', 'yes', 'yap', 'yup', 'ok', 'oke', 'okey', 'okay', 'okee', 'sip', 'siap',
                         'betul', 'benar', 'bener', 'sesuai', 'lanjut', 'gas', 'boleh', 'mantap', 'setuju', 'cocok', 'pas', 'udah', 'sudah', 'bisa'];
    private const NO = ['tidak', 'tdk', 'nggak', 'ngga', 'gak', 'ga', 'gk', 'enggak', 'engga', 'no', 'bukan', 'salah', 'belum', 'blm', 'beda', 'kurang'];
    private const FILLER = ['kak', 'ka', 'kk', 'kakak', 'min', 'mas', 'mba', 'mbak', 'bu', 'pak', 'dong', 'deh', 'aja', 'saja', 'ya', 'yah',
                            'nya', 'itu', 'sih', 'kok', 'tuh', 'betul', 'benar', 'bener', 'sudah', 'udah', 'sesuai', 'lanjut', 'terima', 'kasih', 'makasih', 'thanks'];

    /** true, false, or null when the message is not a plain yes/no */
    public static function yesNo(string $text): ?bool
    {
        $clean = trim(preg_replace('/[^\p{L}\s]+/u', ' ', mb_strtolower($text)));
        $words = preg_split('/\s+/u', $clean, -1, PREG_SPLIT_NO_EMPTY);
        if (!$words || count($words) > 4) {
            return null;
        }
        $first = $words[0];
        $isYes = in_array($first, self::YES, true);
        $isNo = in_array($first, self::NO, true);
        if (!$isYes && !$isNo) {
            return null;
        }
        foreach (array_slice($words, 1) as $w) {
            if (!in_array($w, self::FILLER, true) && !in_array($w, $isYes ? self::YES : self::NO, true)) {
                return null; // "ya tapi galonnya 3" and the like: let the AI read it
            }
        }
        return $isYes;
    }
}
