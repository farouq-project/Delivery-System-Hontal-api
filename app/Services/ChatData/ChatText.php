<?php

namespace App\Services\ChatData;

/**
 * The full readable text of a stored WhatsApp message, built from the original webhook payload:
 * captions, file names, location coordinates, shared contacts, button and list replies,
 * reactions, edits (the new text) and deletions. Used by exports and analysis; the live `body`
 * column keeps the short form the bot and alerts read.
 */
final class ChatText
{
    public const MEDIA = ['image', 'audio', 'voice', 'video', 'document', 'sticker'];

    /** @param array<string, mixed>|null $payload the inbound message or echo as Meta sent it */
    public static function describe(string $type, ?array $payload, ?string $body): string
    {
        $p = $payload ?? [];
        // Outbound rows keep the request sent to Meta; their body is the full rendered text already
        if (isset($p['messaging_product'])) {
            return (string) $body;
        }
        $part = $p[$type] ?? [];
        return trim(match ($type) {
            'text' => (string) ($p['text']['body'] ?? $body),
            'image', 'video', 'document', 'sticker', 'audio', 'voice' => self::media($type, is_array($part) ? $part : []),
            'location' => self::location(is_array($part) ? $part : []),
            'contacts' => '[kontak] ' . collect($p['contacts'] ?? [])->map(fn ($c) => trim(($c['name']['formatted_name'] ?? '') . ' '
                . collect($c['phones'] ?? [])->pluck('phone')->implode(', ')))->filter()->implode('; '),
            'interactive' => (string) ($part['button_reply']['title'] ?? $part['list_reply']['title'] ?? $part['nfm_reply']['body'] ?? $body)
                . (isset($part['list_reply']['description']) ? ' — ' . $part['list_reply']['description'] : ''),
            'button' => (string) ($part['text'] ?? $body),
            'reaction' => '[reaksi] ' . ($part['emoji'] ?? '(dihapus)'),
            'edit' => '[diedit] ' . self::describe((string) ($part['message']['type'] ?? 'text'), $part['message'] ?? [], null),
            'revoke' => '[pesan dihapus]',
            'order' => '[pesanan katalog] ' . count($part['product_items'] ?? []) . ' produk' . (isset($part['text']) ? ' — ' . $part['text'] : ''),
            'system' => '[sistem] ' . ($part['body'] ?? ''),
            'unsupported', 'unknown', 'errors' => '[tidak didukung] ' . ($p['errors'][0]['title'] ?? ''),
            default => (string) ($body ?? "[{$type}]"),
        });
    }

    /** The media ID Meta gave for a file in this message, if any */
    public static function mediaId(string $type, ?array $payload): ?string
    {
        $id = in_array($type, self::MEDIA, true) ? ($payload[$type]['id'] ?? null) : null;
        return $id ? (string) $id : null;
    }

    private static function media(string $type, array $m): string
    {
        $label = match ($type) { 'image' => '[foto]', 'video' => '[video]', 'document' => '[dokumen]', 'sticker' => '[stiker]', default => '[pesan suara]' };
        $name = isset($m['filename']) ? ' ' . $m['filename'] : '';
        $caption = trim((string) ($m['caption'] ?? ''));
        return $label . $name . ($caption !== '' ? ' ' . $caption : '');
    }

    private static function location(array $l): string
    {
        $where = trim(implode(', ', array_filter([$l['name'] ?? null, $l['address'] ?? null])));
        $coords = isset($l['latitude'], $l['longitude']) ? " ({$l['latitude']}, {$l['longitude']})" : '';
        return '[lokasi] ' . ($where !== '' ? $where : 'dibagikan') . $coords;
    }
}
