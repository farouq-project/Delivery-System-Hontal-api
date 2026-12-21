<?php

namespace App\Services\ChatData;

/**
 * Replaces personal data in chat text with placeholders before it leaves Hontal or goes to an AI:
 * names → [NAMA_n], phone numbers → [NO_HP_n], street addresses and house numbers → [ALAMAT_n],
 * bank account numbers → [REKENING_n], coordinates and map links → [LOKASI], email → [EMAIL].
 * Placeholders are consistent within one conversation: the same phone number is [NO_HP_1] in every
 * message of that chat, a different one [NO_HP_2]. Names are found from the names Hontal knows for
 * the conversation (WhatsApp profile, customer, contact, export sender) and after words such as
 * Kak, Bu, Pak, "nama saya", "atas nama".
 */
final class ChatAnonymizer
{
    private const HONORIFIC = 'kak|ka|kakak|bu|ibu|bunda|pak|bapak|mas|mbak|mba|om|tante|bang|abang|teh|teteh|aa|neng|dek|adek|sis|gan|cik|ci|koh|ko|cece';
    private const BANKS = 'rek|rekening|norek|no\.?\s*rek|bca|bri|bni|mandiri|bsi|cimb|danamon|permata|btn|jago|seabank|ovo|dana|gopay|shopeepay|transfer|tf|a\.\s?n\.?|a\/n';
    /** Words never treated as names after a honorific */
    private const NOT_NAMES = ['mau', 'saya', 'aku', 'sudah', 'udah', 'belum', 'bisa', 'boleh', 'tolong', 'pesan', 'order', 'minta', 'ada', 'yang', 'ini', 'itu',
                               'terima', 'makasih', 'kasih', 'nanti', 'besok', 'hari', 'jam', 'kirim', 'antar', 'sama', 'juga', 'baik', 'oke', 'ok', 'siap'];

    /** @var array<string, array<string, array<string, int>>> conversation => kind => value => number */
    private array $seen = [];

    /** @param list<string> $keep names that stay, e.g. the merchant's own business name */
    public function __construct(private readonly array $keep = []) {}

    /**
     * @param list<string> $names names known for this conversation (they are replaced wherever they appear)
     */
    public function anonymize(?string $text, string $conversation, array $names = []): string
    {
        $text = (string) $text;
        if (trim($text) === '') {
            return $text;
        }
        // Map links and coordinates first (they contain digits the other rules would split)
        $text = preg_replace('~https?://(?:maps\.app\.goo\.gl|goo\.gl/maps|(?:www\.)?google\.[a-z.]+/maps|maps\.google\.[a-z.]+|share\.google|wa\.me/p)\S*~iu', '[LOKASI]', $text);
        $text = preg_replace('/-?\d{1,2}\.\d{3,}\s*,\s*-?\d{1,3}\.\d{3,}/u', '[LOKASI]', $text);
        $text = preg_replace('/[\w.+-]+@[\w-]+\.[\w.]+/u', '[EMAIL]', $text);

        // Phone numbers: 08…, +62 8…, 62 8…, with spaces, dots or dashes
        $text = preg_replace_callback('/(?<![\w])(?:\+?62[\s.\-]?|0)8\d(?:[\s.\-]?\d){6,12}(?!\d)/u',
            fn ($m) => $this->tag($conversation, 'NO_HP', preg_replace('/\D/', '', $this->normPhone($m[0]))), $text);

        // Bank accounts: a long number near a bank word, or any remaining 10+ digit number
        $text = preg_replace_callback('/((?:' . self::BANKS . ')\b[^\d\n]{0,25})(\d(?:[\s.\-]?\d){7,19})/iu',
            fn ($m) => $m[1] . $this->tag($conversation, 'REKENING', preg_replace('/\D/', '', $m[2])), $text);
        $text = preg_replace_callback('/(?<![\w\[\-])\d(?:[\s.\-]?\d){9,19}(?![\w\]])/u', // not order numbers like ORD-20261203-0042
            fn ($m) => $this->tag($conversation, 'REKENING', preg_replace('/\D/', '', $m[0])), $text);

        // Street addresses (up to the next comma / full stop / line end) and house numbers
        $text = preg_replace_callback('/\b(?:jl|jln|jalan|gg|gang|komp|komplek|kompleks|perum|perumahan|griya|cluster|blok|apartemen|apt|dusun|dsn|kp|kampung|desa|ds)\b\.?\s+[^\n,;!?]{2,80}/iu',
            function ($m) use ($conversation) {
                [$address, $rest] = self::addressSpan($m[0]);
                return $this->tag($conversation, 'ALAMAT', mb_strtolower($address)) . $rest;
            }, $text);
        $text = preg_replace_callback('/\b(?:no|nomor|nmr)\b\.?\s*\d+[a-z]?(?:\s*\/\s*\d+)?\b/iu',
            fn ($m) => $this->tag($conversation, 'ALAMAT', mb_strtolower(trim($m[0]))), $text);
        $text = preg_replace_callback('/\brt\s*\.?\s*\d{1,3}\s*\/?\s*(?:rw\s*\.?\s*)?\d{0,3}\b/iu',
            fn ($m) => $this->tag($conversation, 'ALAMAT', mb_strtolower(trim($m[0]))), $text);

        // Known names (longest first), then names after a honorific or "nama saya / atas nama"
        $parts = [];
        foreach ($names as $name) {
            $name = trim((string) preg_replace('/[^\p{L}\s\'.-]/u', ' ', (string) $name));
            if (mb_strlen($name) >= 3) {
                $parts[$name] = true;
                foreach (preg_split('/\s+/u', $name) as $word) {
                    if (mb_strlen($word) >= 3 && !in_array(mb_strtolower($word), array_merge(self::NOT_NAMES, explode('|', self::HONORIFIC)), true)) {
                        $parts[$word] = true;
                    }
                }
            }
        }
        $parts = array_keys($parts);
        usort($parts, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        foreach ($parts as $part) {
            $text = preg_replace_callback('/(?<![\p{L}\[])' . preg_quote($part, '/') . '(?![\p{L}\]])/iu',
                fn ($m) => $this->tag($conversation, 'NAMA', mb_strtolower($this->nameKey($m[0], $names))), $text);
        }
        // "Atas nama Budi Santoso", "nama saya Ani": the keyword in any case, the name capitalised
        $text = preg_replace_callback('/\b((?i:nama\s+(?:saya|aku|sy|ku)|namaku|atas\s+nama|a\.\s?n\.?|an\.))\s+(\p{Lu}[\p{L}\']+(?:\s\p{Lu}[\p{L}\']+){0,2})/u',
            fn ($m) => $this->kept($m[2]) ? $m[0] : $m[1] . ' ' . $this->tag($conversation, 'NAMA', mb_strtolower($m[2])), $text);
        $text = preg_replace_callback('/\b((?:' . self::HONORIFIC . ')\.?)\s+(\p{Lu}[\p{Ll}\']{2,}(?:\s\p{Lu}[\p{Ll}\']{2,})?)/u',
            function ($m) use ($conversation) {
                if (in_array(mb_strtolower($m[2]), self::NOT_NAMES, true) || $this->kept($m[2])) {
                    return $m[0];
                }
                return $m[1] . ' ' . $this->tag($conversation, 'NAMA', mb_strtolower($m[2]));
            }, $text);

        return $text;
    }

    /**
     * Where a street address ends: before a placeholder, a polite word ("ya", "kak", "tolong"…) or a
     * full stop that does not start the next address part ("No.", "RT", "Blok"…).
     *
     * @return array{0: string, 1: string} the address and the text after it
     */
    private static function addressSpan(string $match): array
    {
        $cut = strlen($match);
        $stops = ['/\[/u', '/\s+(?:ya|yaa|yah|kak|ka|kk|ok|oke|makasih|terima\s+kasih|tolong|mohon|pak|bu|min|dong|nanti|besok|jam)\b/iu',
                  // a full stop ends it, unless it closes an abbreviation (No., Jl., Kel.) or the next part is an address part
                  '/(?<!\bno|\bnomor|\bnmr|\bjl|\bjln|\bgg|\bkel|\bkec|\bkav|\blt|\bblk|\bds|\bkp|\bkomp|\bapt|\bdsn)\.\s+(?!(?:no|nomor|nmr|rt|rw|blok|kel|kec|gg|kav|lt|lantai)\b)/iu'];
        foreach ($stops as $stop) {
            // from byte 4 on: the address word itself ("Jl. ") never ends the address
            if (preg_match($stop, $match, $m, PREG_OFFSET_CAPTURE, 4) && $m[0][1] < $cut) {
                $cut = $m[0][1];
            }
        }
        $address = rtrim(substr($match, 0, $cut), ' .');
        return [$address, substr($match, strlen($address))];
    }

    /** The business's own name is not personal data */
    private function kept(string $name): bool
    {
        foreach ($this->keep as $keep) {
            if ($keep !== '' && mb_stripos($keep, trim($name)) !== false) {
                return true;
            }
        }
        return false;
    }

    /** A numbered placeholder, the same for the same value within one conversation */
    private function tag(string $conversation, string $kind, string $value): string
    {
        $values = &$this->seen[$conversation][$kind];
        $values ??= [];
        if (!isset($values[$value])) {
            $values[$value] = count($values) + 1;
        }
        return "[{$kind}_{$values[$value]}]";
    }

    /** All parts of one known name map to that name (first name and full name are one person) */
    private function nameKey(string $match, array $names): string
    {
        foreach ($names as $name) {
            if (mb_stripos((string) $name, $match) !== false) {
                return (string) $name;
            }
        }
        return $match;
    }

    private function normPhone(string $phone): string
    {
        $d = preg_replace('/\D/', '', $phone);
        return str_starts_with($d, '0') ? '62' . substr($d, 1) : $d;
    }
}
