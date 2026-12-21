<?php

namespace App\Services\BotTraining;

use App\Models\Bot\BotLabel;
use Illuminate\Support\Collection;

/**
 * The report on one merchant's labelled exchanges, computed without AI: how often each intent
 * comes, examples, common words and chat abbreviations, peak hours, how fast admins reply, which
 * questions most often needed a human, the best admin replies per intent, and the style profile
 * (greetings, closings, emojis, how customers are addressed, message length).
 */
final class PatternAnalyzer
{
    /** Common Indonesian chat short forms and typos, with the full word */
    public const SHORT_FORMS = [
        'brp' => 'berapa', 'brapa' => 'berapa', 'gmn' => 'gimana', 'gmna' => 'gimana', 'sy' => 'saya', 'sya' => 'saya', 'tlg' => 'tolong',
        'tolongin' => 'tolong', 'kk' => 'kak', 'ka' => 'kak', 'kaka' => 'kakak', 'bsk' => 'besok', 'bsok' => 'besok', 'skrg' => 'sekarang',
        'skrang' => 'sekarang', 'udh' => 'sudah', 'udah' => 'sudah', 'sdh' => 'sudah', 'blm' => 'belum', 'blom' => 'belum', 'yg' => 'yang',
        'dgn' => 'dengan', 'dg' => 'dengan', 'utk' => 'untuk', 'u/' => 'untuk', 'krn' => 'karena', 'tp' => 'tapi', 'tpi' => 'tapi',
        'gk' => 'tidak', 'ga' => 'tidak', 'gak' => 'tidak', 'nggak' => 'tidak', 'ngga' => 'tidak', 'tdk' => 'tidak', 'bs' => 'bisa',
        'bsa' => 'bisa', 'aja' => 'saja', 'aj' => 'saja', 'jg' => 'juga', 'msh' => 'masih', 'lg' => 'lagi', 'dmn' => 'di mana',
        'dimn' => 'di mana', 'kpn' => 'kapan', 'trs' => 'terus', 'trus' => 'terus', 'mksh' => 'makasih', 'makasi' => 'makasih',
        'thx' => 'terima kasih', 'tq' => 'terima kasih', 'ongkir' => 'ongkos kirim', 'cod' => 'bayar di tempat', 'tf' => 'transfer',
        'rek' => 'rekening', 'pesen' => 'pesan', 'psn' => 'pesan', 'order' => 'pesan', 'kirimin' => 'kirimkan', 'brg' => 'barang',
        'sm' => 'sama', 'sma' => 'sama', 'bnyk' => 'banyak', 'dl' => 'dulu', 'dlu' => 'dulu', 'otw' => 'dalam perjalanan',
    ];
    private const STOP = ['yang', 'dan', 'di', 'ke', 'dari', 'ini', 'itu', 'ya', 'yaa', 'kak', 'ka', 'kk', 'saya', 'aku', 'mau', 'ada', 'apa',
                          'untuk', 'dengan', 'sudah', 'udah', 'juga', 'bisa', 'tidak', 'gak', 'ga', 'atau', 'nya', 'min', 'dong', 'deh', 'sih',
                          'nih', 'bu', 'pak', 'mas', 'mbak', 'the', 'and', 'to', 'pls', 'tolong', 'aja', 'lagi', 'jadi', 'kalau', 'kalo', 'buat'];
    private const ADDRESS = ['kak', 'kakak', 'ka', 'bu', 'ibu', 'pak', 'bapak', 'mas', 'mbak', 'mba', 'sis', 'gan', 'bun', 'bunda', 'om', 'tante'];
    private const GREETINGS = ['halo', 'hallo', 'hai', 'hi', 'selamat pagi', 'selamat siang', 'selamat sore', 'selamat malam', 'pagi', 'siang', 'sore',
                               'malam', 'assalamualaikum', 'permisi', 'baik kak', 'siap kak', 'oke kak', 'ok kak'];
    private const CLOSINGS = ['terima kasih', 'makasih', 'ditunggu', 'mohon ditunggu', 'sehat selalu', 'salam', 'wassalam', 'semoga', 'selamat menikmati'];

    /** @param Collection<int, BotLabel> $labels */
    public function report(Collection $labels): array
    {
        $labelled = $labels->filter(fn (BotLabel $l) => $l->intent !== null);
        $human = $labels->filter(fn (BotLabel $l) => $l->reply_role === 'admin_app' && $l->reply_text);
        $total = max(1, $labelled->count());

        $intents = $labelled->groupBy('intent')->map(function (Collection $rows, string $intent) use ($total) {
            $times = $rows->where('reply_role', 'admin_app')->pluck('reply_seconds')->filter(fn ($s) => $s !== null);
            return [
                'intent' => $intent, 'count' => $rows->count(), 'share' => round($rows->count() / $total, 3),
                'examples' => $rows->sortByDesc('confidence')->take(3)->pluck('customer_text')->map(fn ($t) => mb_substr($t, 0, 200))->values(),
                'common_words' => $this->topWords($rows->pluck('customer_text'), 8),
                'avg_reply_seconds' => $times->isNotEmpty() ? (int) round($times->avg()) : null,
                'best_replies' => $this->bestReplies($rows),
            ];
        })->sortByDesc('count')->values();

        $hours = array_fill(0, 24, 0);
        foreach ($labels as $l) {
            if ($l->sent_at) {
                $hours[(int) $l->sent_at->setTimezone('Asia/Jakarta')->format('G')]++;
            }
        }
        $seconds = $human->pluck('reply_seconds')->filter(fn ($s) => $s !== null)->sort()->values();

        return [
            'exchanges' => $labels->count(), 'labelled' => $labelled->count(),
            'sources' => $labels->countBy('source'),
            'intents' => $intents,
            'short_forms' => $this->shortForms($labels->pluck('customer_text')),
            'peak_hours' => $hours,
            'response_time' => [
                'replies' => $seconds->count(),
                'avg_seconds' => $seconds->isNotEmpty() ? (int) round($seconds->avg()) : null,
                'median_seconds' => $seconds->isNotEmpty() ? (int) $seconds[intdiv($seconds->count(), 2)] : null,
            ],
            // Questions a person had to answer (not the bot, not a greeting), most frequent first
            'needed_human' => $labelled->where('reply_role', 'admin_app')->where('intent', '!=', 'greeting')->countBy('intent')->sortDesc()->take(5)
                ->map(fn ($n, $intent) => ['intent' => $intent, 'count' => $n,
                    'examples' => $labelled->where('intent', $intent)->where('reply_role', 'admin_app')->take(2)->pluck('customer_text')->values()])->values(),
            'style' => $this->style($human->pluck('reply_text')),
        ];
    }

    /** Fast, complete replies that led to an order rank first */
    private function bestReplies(Collection $rows): array
    {
        return $rows->filter(fn (BotLabel $l) => $l->reply_role === 'admin_app' && $l->reply_text && mb_strlen($l->reply_text) >= 8)
            ->map(fn (BotLabel $l) => ['label_id' => $l->id, 'customer' => mb_substr($l->customer_text, 0, 200), 'reply' => mb_substr($l->reply_text, 0, 400),
                'seconds' => $l->reply_seconds, 'led_to_order' => $l->led_to_order, 'score' => self::score($l)])
            ->sortByDesc('score')->take(3)->values()->all();
    }

    public static function score(BotLabel $l): float
    {
        $len = mb_strlen((string) $l->reply_text);
        $fast = $l->reply_seconds === null ? 0.3 : ($l->reply_seconds <= 300 ? 1 : ($l->reply_seconds <= 900 ? 0.5 : 0));
        $complete = $len >= 40 && $len <= 400 ? 1 : ($len >= 15 ? 0.5 : 0);
        return round($fast + $complete + ($l->led_to_order ? 2 : 0), 2);
    }

    private function topWords(Collection $texts, int $n): array
    {
        $counts = [];
        foreach ($texts as $t) {
            foreach (array_unique($this->words($t)) as $w) {
                if (mb_strlen($w) >= 3 && !in_array($w, self::STOP, true) && !str_starts_with($w, '[')) {
                    $counts[$w] = ($counts[$w] ?? 0) + 1;
                }
            }
        }
        arsort($counts);
        return array_slice($counts, 0, $n, true);
    }

    private function shortForms(Collection $texts): array
    {
        $found = [];
        foreach ($texts as $t) {
            foreach ($this->words($t) as $w) {
                if (isset(self::SHORT_FORMS[$w])) {
                    $found[$w] = ($found[$w] ?? 0) + 1;
                }
            }
        }
        arsort($found);
        return collect(array_slice($found, 0, 20, true))->map(fn ($n, $w) => ['form' => $w, 'means' => self::SHORT_FORMS[$w], 'count' => $n])->values()->all();
    }

    private function style(Collection $replies): array
    {
        $n = max(1, $replies->count());
        $emojis = [];
        $address = [];
        $greet = [];
        $close = [];
        $withEmoji = 0;
        $chars = 0;
        $words = 0;
        foreach ($replies as $r) {
            $lower = mb_strtolower($r);
            $chars += mb_strlen($r);
            $words += count($this->words($r));
            if (preg_match_all('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $r, $m)) {
                $withEmoji++;
                foreach ($m[0] as $e) {
                    $emojis[$e] = ($emojis[$e] ?? 0) + 1;
                }
            }
            foreach (array_unique($this->words($r)) as $w) {
                if (in_array($w, self::ADDRESS, true)) {
                    $address[$w] = ($address[$w] ?? 0) + 1;
                }
            }
            foreach (self::GREETINGS as $g) {
                if (str_starts_with($lower, $g)) {
                    $greet[$g] = ($greet[$g] ?? 0) + 1;
                    break;
                }
            }
            foreach (self::CLOSINGS as $c) {
                if (str_contains(mb_substr($lower, -60), $c)) {
                    $close[$c] = ($close[$c] ?? 0) + 1;
                }
            }
        }
        arsort($emojis);
        arsort($address);
        arsort($greet);
        arsort($close);
        return [
            'replies' => $replies->count(), 'avg_chars' => (int) round($chars / $n), 'avg_words' => (int) round($words / $n),
            'emoji_share' => round($withEmoji / $n, 2), 'emojis' => array_slice($emojis, 0, 10, true),
            'address_terms' => array_slice($address, 0, 6, true), 'greetings' => array_slice($greet, 0, 6, true), 'closings' => array_slice($close, 0, 6, true),
        ];
    }

    /** @return list<string> */
    private function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}\[\]_\/]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
