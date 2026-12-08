<?php

namespace App\Services\WhatsApp;

use App\Models\WaMessage;

/**
 * Does a customer's message need a reply? Acknowledgements and thanks ("ok kak", "siap 👍",
 * "makasih min!"), emoji-only messages, stickers and reactions do not. Anything else does:
 * a question mark, any other word, or other media (photo, voice note, location, document).
 * Deleted messages, edits and other events without content do not either.
 */
final class Pleasantries
{
    /** Words that only acknowledge or thank */
    private const WORDS = [
        'ok', 'oke', 'okee', 'okeee', 'okey', 'okeyy', 'okay', 'okeh', 'oc', 'okk', 'okok', 'k',
        'sip', 'sipp', 'sippp', 'siap', 'siapp', 'siaap', 'baik', 'baiklah', 'noted', 'mantap', 'mantab', 'mantul', 'good', 'nice',
        'iya', 'iyaa', 'iyaaa', 'iyap', 'iy', 'y', 'yy', 'ya', 'yaa', 'yup', 'yoi', 'yes',
        'terima', 'kasih', 'terimakasih', 'trimakasih', 'trims', 'makasih', 'makasi', 'maksih', 'mksh', 'mksih', 'makaci',
        'thanks', 'thank', 'thankyou', 'you', 'thx', 'tq', 'ty', 'tks', 'banyak', 'sama', 'hehe', 'hihi', 'wkwk',
        'ditunggu', 'tunggu', 'tungguin',
    ];

    /** Forms of address that may come with them */
    private const FILLERS = ['kak', 'ka', 'kk', 'kaka', 'kakak', 'min', 'admin', 'sis', 'gan', 'bos', 'pak', 'bu', 'mas', 'mba', 'mbak', 'deh', 'ya'];

    public static function needsReply(string $type, ?string $body): bool
    {
        // Stickers, and events without content (deleted messages, reactions, edits…)
        if ($type === 'sticker' || in_array($type, WaMessage::NON_CONTENT_TYPES, true)) {
            return false;
        }
        if (!in_array($type, ['text', 'button', 'interactive'], true)) {
            return true; // photo, voice note, location, document, contact…
        }
        $text = mb_strtolower((string) $body);
        if (str_contains($text, '?')) {
            return true;
        }
        // Words only: emoji, punctuation and symbols are dropped ("ok kak 🙏!!" → ok, kak)
        $words = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($words as $word) {
            if (!in_array($word, self::WORDS, true) && !in_array($word, self::FILLERS, true)) {
                return true;
            }
        }
        return false; // only thanks/acknowledgements, or emoji only
    }
}
