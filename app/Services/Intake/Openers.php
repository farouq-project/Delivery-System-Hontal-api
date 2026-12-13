<?php

namespace App\Services\Intake;

/**
 * Is a message only a greeting or an order opener ("halo kak mau pesan", "bisa pesan?", "mau order
 * dong", "kak masih buka?", "P", "permisi kak")? Then the customer wants to order: the bot asks
 * what, never hands the chat over. Typos are allowed: repeated letters ("haloooo", "kakk") and one
 * wrong, missing or extra letter in a word of five letters or more ("permsi", "selamt"). Anything
 * else in the message, a product, a number, a question word, goes to the model.
 */
final class Openers
{
    /** Words that greet or open an order: at least one must be there */
    private const SIGNALS = [
        'halo', 'hallo', 'hlo', 'halow', 'helo', 'hello', 'hai', 'hay', 'hy', 'hi', 'hey', 'hei', 'p', 'ping', 'permisi', 'misi', 'punten', 'sampurasun',
        'assalamualaikum', 'assalamu', 'asalamualaikum', 'assalamualaikom', 'assalam', 'aslm', 'salam', 'samlekom', 'selamat', 'slmt', 'met',
        'pagi', 'siang', 'sore', 'malam', 'malem',
        'mau', 'mo', 'mw', 'ingin', 'pengen', 'pengin', 'pgn', 'pesan', 'pesen', 'psn', 'pesanan', 'pemesanan', 'order', 'oder', 'ordr', 'orderan',
        'beli', 'bli', 'belanja', 'buka', 'open', 'ready', 'redi',
    ];

    /** Words that may come with them */
    private const ALLOWED = [
        'bisa', 'bs', 'bsa', 'bisakah', 'boleh', 'blh', 'masih', 'msh', 'ada', 'ga', 'gak', 'gk', 'nggak', 'ngga', 'engga', 'enggak', 'tidak',
        'kah', 'apa', 'apakah', 'sekarang', 'skrg', 'skg', 'hari', 'ini', 'lagi', 'lg', 'nih', 'ni', 'dong', 'donk', 'deh', 'ya', 'yah', 'y',
        'sih', 'kan', 'nya', 'tuh', 'aja', 'ajah', 'saya', 'sy', 'aku', 'ak', 'gw', 'gue', 'mohon', 'maaf', 'mf', 'dulu', 'dl',
        'alaikum', 'alaikom', 'wr', 'wb', 'warahmatullahi', 'warahmatullah', 'wabarakatuh', 'wabarakatu',
        'kak', 'ka', 'kk', 'kakak', 'kaka', 'min', 'mimin', 'admin', 'sis', 'gan', 'bos', 'boss', 'pak', 'bu', 'ibu', 'bapak', 'mas', 'mba', 'mbak',
        'teh', 'aa', 'a', 'kang', 'akang', 'om', 'tante', 'bun', 'bunda', 'ce', 'cik', 'ko', 'koh',
    ];

    private const MAX_WORDS = 15;

    /** Openers that say the customer wants to order (not only a greeting) */
    private const ORDER_WORDS = ['pesan', 'pesen', 'psn', 'pesanan', 'pemesanan', 'order', 'oder', 'ordr', 'orderan', 'beli', 'bli', 'belanja'];

    /** An opener that says the customer wants to order ("kak mau pesan", "bisa order?"), not only a greeting ("pagi kak") */
    public static function ordering(string $text): bool
    {
        if (!self::only($text)) {
            return false;
        }
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $word = self::squeeze($word);
            if (in_array($word, self::ORDER_WORDS, true) || (strlen($word) >= 5 && self::nearly($word, ['pesanan', 'pemesanan', 'orderan', 'belanja']))) {
                return true;
            }
        }
        return false;
    }

    /** @var array{0: array<string, true>, 1: array<string, true>, 2: list<string>}|null */
    private static ?array $words = null;

    public static function only(string $text): bool
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY);
        if (!$words || count($words) > self::MAX_WORDS) {
            return false;
        }
        [$signals, $allowed, $long] = self::$words ??= self::vocabulary();
        $opens = false;
        foreach ($words as $word) {
            $word = self::squeeze($word);
            if (isset($signals[$word]) || self::nearly($word, $long)) {
                $opens = true;
            } elseif (!isset($allowed[$word])) {
                return false;
            }
        }
        return $opens;
    }

    /** One wrong, missing or extra letter in a word of five letters or more */
    private static function nearly(string $word, array $long): bool
    {
        if (strlen($word) < 5 || !preg_match('/^[a-z]+$/', $word)) {
            return false;
        }
        foreach ($long as $signal) {
            if (levenshtein($word, $signal) <= 1) {
                return true;
            }
        }
        return false;
    }

    /** "haloooo" → "halo", "kakk" → "kak" (the vocabulary is squeezed the same way) */
    private static function squeeze(string $word): string
    {
        return (string) preg_replace('/(\p{L})\1+/u', '$1', $word);
    }

    private static function vocabulary(): array
    {
        $signals = array_fill_keys(array_map(self::squeeze(...), self::SIGNALS), true);
        $allowed = array_fill_keys(array_map(self::squeeze(...), self::ALLOWED), true);
        return [$signals, $allowed, array_values(array_filter(array_keys($signals), fn ($w) => strlen($w) >= 5))];
    }
}
