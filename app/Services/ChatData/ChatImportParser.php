<?php

namespace App\Services\ChatData;

use Carbon\Carbon;
use RuntimeException;

/**
 * Reads WhatsApp "Export chat" files: .txt, or .zip (with or without media), from Android and
 * iOS, with Indonesian or English dates and times ("31/12/23 21.15", "12/31/23, 9:15 PM",
 * "[31/12/23 21.15.04]"). Each file is one chat; continuation lines join the message before them.
 * Times are the phone's local time, read as WIB. Whether the day or the month comes first is
 * decided from the dates themselves (a value above 12), else from the clock style; it can be forced.
 */
final class ChatImportParser
{
    private const HEADER_ANDROID = '/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{2,4}),?\s+(\d{1,2})[.:](\d{2})(?:[.:](\d{2}))?\s*([AaPp]\.?\s?[Mm]\.?)?\s+[-–]\s+(.*)$/u';
    private const HEADER_IOS = '/^\[(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{2,4}),?\s+(\d{1,2})[.:](\d{2})(?:[.:](\d{2}))?\s*([AaPp]\.?\s?[Mm]\.?)?\]\s*(.*)$/u';

    private const DELETED = '/^(this message was deleted|you deleted this message|pesan ini (telah )?dihapus|anda menghapus pesan ini)\.?$/iu';
    private const EDITED = '/\s*<(this message was edited|pesan ini (telah )?diedit)>\s*$/iu';
    private const OMITTED = '/^(<media omitted>|<media tidak disertakan>|(image|video|audio|sticker|gif|document|foto|gambar|stiker|dokumen|kontak|contact card)\s+(omitted|dihilangkan|tidak disertakan))$/iu';
    private const ATTACHED_IOS = '/^<(attached|terlampir|lampiran):\s*(?<file>[^>]+)>$/iu';
    private const ATTACHED_ANDROID = '/^(?<file>.+\.(jpe?g|png|webp|gif|mp4|3gp|opus|ogg|m4a|mp3|aac|pdf|docx?|xlsx?|vcf|webm))\s+\((file attached|file terlampir|berkas terlampir)\)$/iu';
    private const SYSTEM = '/(end-to-end|dienkripsi|terenkripsi|security code|kode keamanan|created group|membuat grup|added|menambahkan|changed the subject|mengubah subjek|missed (voice|video) call|panggilan (suara|video) tak terjawab|disappearing messages|pesan sementara|this business uses|bisnis ini menggunakan)/iu';

    /**
     * @param array<string, string> $files original name => raw content (.txt or .zip)
     * @return array{threads: list<array{title: string, file: string, messages: list<array{sent_at: ?string, sender: ?string, type: string, body: string, media: ?string}>}>, date_order: string, ambiguous: bool, senders: array<string, int>, warnings: list<string>}
     */
    public function parse(array $files, ?string $dateOrder = null): array
    {
        return $this->parseChats($this->extract($files), $dateOrder);
    }

    /**
     * The chat text of each upload (a .zip's .txt inside it; media files are not kept).
     *
     * @param array<string, string> $files
     * @return list<array{file: string, title: string, text: string}>
     */
    public function extract(array $files): array
    {
        $chats = [];
        foreach ($files as $name => $content) {
            if (preg_match('/\.zip$/i', $name) || str_starts_with($content, "PK\x03\x04")) {
                foreach ($this->unzip($name, $content) as $inner => $text) {
                    $chats[] = ['file' => $name, 'title' => self::title($name, $inner), 'text' => $text];
                }
            } else {
                $chats[] = ['file' => $name, 'title' => self::title($name, null), 'text' => $content];
            }
        }
        if (!$chats) {
            throw new RuntimeException('No chat text found. Upload the .txt or .zip from WhatsApp → Export chat.');
        }
        return $chats;
    }

    /** @param list<array{file: string, title: string, text: string}> $chats */
    public function parseChats(array $chats, ?string $dateOrder = null): array
    {
        $warnings = [];
        // Read every chat once to decide the date order from all dates together
        $raw = [];
        $pairs = [];
        $ampm = false;
        foreach ($chats as $chat) {
            $lines = $this->lines($chat['text'], $pairs, $ampm);
            if (!$lines) {
                $warnings[] = "{$chat['file']}: no WhatsApp messages recognised.";
                continue;
            }
            $raw[] = $chat + ['lines' => $lines];
        }
        [$order, $ambiguous] = $dateOrder && in_array($dateOrder, ['dmy', 'mdy'], true) ? [$dateOrder, false] : self::order($pairs, $ampm);

        $threads = [];
        $senders = [];
        foreach ($raw as $chat) {
            $messages = [];
            foreach ($chat['lines'] as $l) {
                $message = $this->message($l, $order);
                if ($message['sender'] !== null) {
                    $senders[$message['sender']] = ($senders[$message['sender']] ?? 0) + 1;
                }
                $messages[] = $message;
            }
            $threads[] = ['title' => $chat['title'], 'file' => $chat['file'], 'messages' => $messages];
        }
        arsort($senders);
        return ['threads' => $threads, 'date_order' => $order, 'ambiguous' => $ambiguous, 'senders' => $senders, 'warnings' => $warnings];
    }

    /** Sender names that are most likely the business: in a one-to-one export, everyone except the person the chat is named after */
    public static function suggestBusiness(array $parsed): array
    {
        $business = [];
        foreach ($parsed['threads'] as $thread) {
            $names = array_unique(array_filter(array_column($thread['messages'], 'sender')));
            $title = mb_strtolower($thread['title']);
            if (count($names) === 2) {
                foreach ($names as $n) {
                    if (mb_strtolower($n) !== $title) {
                        $business[$n] = true;
                    }
                }
            }
        }
        // The business is in every chat; a name appearing in only one chat is a customer
        $counts = [];
        foreach ($parsed['threads'] as $thread) {
            foreach (array_unique(array_filter(array_column($thread['messages'], 'sender'))) as $n) {
                $counts[$n] = ($counts[$n] ?? 0) + 1;
            }
        }
        if (count($parsed['threads']) > 1) {
            $everywhere = array_keys(array_filter($counts, fn ($c) => $c === count($parsed['threads'])));
            if ($everywhere) {
                return array_values($everywhere);
            }
        }
        return array_keys($business);
    }

    // ── Lines ────────────────────────────────────────────────────────────────────────

    /** Header lines with their continuation text; collects the day/month pairs */
    private function lines(string $text, array &$pairs, bool &$ampm): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        $text = str_replace(["\u{200E}", "\u{200F}", "\u{202A}", "\u{202C}", "\u{FEFF}"], '', $text);
        $text = str_replace(["\u{202F}", "\u{00A0}"], ' ', $text);
        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            if (preg_match(self::HEADER_IOS, $line, $m) || preg_match(self::HEADER_ANDROID, $line, $m)) {
                $pairs[] = [(int) $m[1], (int) $m[2]];
                $ampm = $ampm || !empty($m[7]);
                $lines[] = ['d' => $m, 'ios' => str_starts_with($line, '['), 'more' => []];
            } elseif ($lines) {
                $lines[count($lines) - 1]['more'][] = $line;
            }
        }
        return $lines;
    }

    private function message(array $l, string $order): array
    {
        $m = $l['d'];
        [$day, $month] = $order === 'dmy' ? [(int) $m[1], (int) $m[2]] : [(int) $m[2], (int) $m[1]];
        $year = (int) $m[3];
        $year = $year < 100 ? 2000 + $year : $year;
        $hour = (int) $m[4];
        $meridiem = strtolower(str_replace(['.', ' '], '', (string) ($m[7] ?? '')));
        if ($meridiem === 'pm' && $hour < 12) {
            $hour += 12;
        } elseif ($meridiem === 'am' && $hour === 12) {
            $hour = 0;
        }
        $sentAt = checkdate($month, $day, $year)
            ? Carbon::create($year, $month, $day, $hour, (int) $m[5], (int) ($m[6] ?? 0), 'Asia/Jakarta')->toDateTimeString()
            : null;

        $rest = (string) $m[8];
        $sender = null;
        $body = $rest;
        // "Name: text" — a system line has no "name: " part (iOS puts the chat name before system lines too)
        if (preg_match('/^([^:]{1,80}?):\s(.*)$/su', $rest, $s) || preg_match('/^([^:]{1,80}?):$/u', $rest, $s)) {
            $sender = trim($s[1]);
            $body = $s[2] ?? '';
        }
        $body = rtrim(implode("\n", array_merge([$body], $l['more'])));

        $type = 'text';
        $media = null;
        $plain = trim($body);
        if ($sender === null) {
            $type = 'system';
        } elseif (preg_match(self::DELETED, $plain)) {
            $type = 'deleted';
            $body = '[pesan dihapus]';
        } elseif (preg_match(self::OMITTED, $plain)) {
            $type = 'media';
            $body = '[media tidak disertakan]';
        } elseif (preg_match(self::ATTACHED_IOS, $plain, $a) || preg_match(self::ATTACHED_ANDROID, explode("\n", $plain)[0], $a)) {
            $type = 'media';
            $media = trim($a['file']);
            $caption = trim(implode("\n", array_slice(explode("\n", $plain), 1)));
            $body = '[media] ' . $media . ($caption !== '' ? ' ' . $caption : '');
        } elseif ($sender !== null && preg_match(self::SYSTEM, $plain) && preg_match('/^(messages and calls|pesan dan panggilan)/iu', $plain)) {
            $type = 'system';
        }
        $body = (string) preg_replace(self::EDITED, '', $body);

        return ['sent_at' => $sentAt, 'sender' => $type === 'system' ? null : $sender, 'type' => $type, 'body' => $body, 'media' => $media];
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────

    /** dmy or mdy, and whether the dates alone could not tell */
    private static function order(array $pairs, bool $ampm): array
    {
        foreach ($pairs as [$a, $b]) {
            if ($a > 12) {
                return ['dmy', false];
            }
            if ($b > 12) {
                return ['mdy', false];
            }
        }
        return [$ampm ? 'mdy' : 'dmy', true];
    }

    /** "WhatsApp Chat with Bu Sari.txt", "Chat WhatsApp dengan Bu Sari.zip", "WhatsApp Chat - Bu Sari.zip" → "Bu Sari" */
    public static function title(string $file, ?string $inner): string
    {
        foreach ([$file, $inner] as $name) {
            if (!$name) {
                continue;
            }
            $base = preg_replace('/\.(txt|zip)$/i', '', basename(str_replace('\\', '/', $name)));
            if (preg_match('/(?:whatsapp chat with|chat whatsapp dengan|whatsapp chat -|chat whatsapp -|whatsapp chat dengan)\s*(.+)$/iu', $base, $m)) {
                return trim($m[1]);
            }
        }
        $base = preg_replace('/\.(txt|zip)$/i', '', basename(str_replace('\\', '/', $file)));
        return $base === '_chat' ? 'Chat' : $base;
    }

    /** @return array<string, string> inner .txt name => content */
    private function unzip(string $name, string $content): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new RuntimeException('This server cannot open .zip files. Upload the .txt from inside the zip.');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'wazip');
        file_put_contents($tmp, $content);
        $zip = new \ZipArchive();
        if ($zip->open($tmp) !== true) {
            @unlink($tmp);
            throw new RuntimeException("{$name} is not a readable zip file.");
        }
        $texts = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $inner = (string) $zip->getNameIndex($i);
            if (preg_match('/\.txt$/i', $inner) && !str_contains($inner, '__MACOSX')) {
                $stat = $zip->statIndex($i);
                if (($stat['size'] ?? 0) > 50 * 1024 * 1024) {
                    continue; // not a chat export
                }
                $texts[$inner] = (string) $zip->getFromIndex($i);
            }
        }
        $zip->close();
        @unlink($tmp);
        return $texts;
    }
}
