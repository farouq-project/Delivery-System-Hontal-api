<?php

namespace App\Services\BotTraining;

use App\Models\Bot\BotExample;
use App\Models\Bot\BotKbEntry;
use App\Models\Bot\BotStyleGuide;
use App\Models\ProductUnit;
use App\Models\User;
use App\Models\WaDataSetting;
use App\Services\Intake\ChatbotTexts;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A merchant's knowledge base: entries (question variants and an answer) with versions and
 * approvals, a style guide with handover rules, and 20–40 example conversations. Drafts never
 * reach a bot; a Hontal admin approves each. Prices and stock always come from the catalogue: an
 * entry that mentions a price is flagged. Everything is per merchant, never shared.
 */
final class KnowledgeBase
{
    public const MAX_EXAMPLES = 40;

    /** Handover rules every style guide starts with */
    public const DEFAULT_HANDOVER = [
        'Complaints, damaged or wrong items: always hand over to the admin.',
        'Refunds and cancellations of paid orders: always hand over.',
        'Anything not in the knowledge base or the catalogue: hand over, never guess.',
        'Prices, stock and totals come from the catalogue only.',
    ];

    /** A price in Indonesian chat: "Rp 65.000", "65rb", "65 ribu", "harga 65000", "65k" */
    public static function hasPrice(string $text): bool
    {
        return (bool) preg_match('/\brp\.?\s?\d|\b\d+([.,]\d{3})*\s?(rb|ribu|k|jt|juta)\b|\bharga(nya)?\s*:?\s*\d|\b\d{1,3}([.,]\d{3})+\b/iu', $text);
    }

    // ── Entries ──────────────────────────────────────────────────────────────────────

    /** A new entry, or a new draft version of an existing one (the active version stays until this is approved) */
    public function saveEntry(int $merchantId, User $user, array $data, ?BotKbEntry $from = null, string $source = 'manual'): BotKbEntry
    {
        $questions = array_values(array_filter(array_map(fn ($q) => trim((string) $q), (array) ($data['questions'] ?? [])), fn ($q) => $q !== ''));
        $answer = trim((string) ($data['answer'] ?? ''));
        if (!$questions || $answer === '') {
            throw new RuntimeException('Add at least one question and an answer.');
        }
        if ($from && (int) $from->merchant_id !== $merchantId) {
            throw new RuntimeException('Not this merchant\'s entry.');
        }
        $key = $from?->entry_key ?? (string) Str::uuid();
        $version = $from ? (int) BotKbEntry::where('merchant_id', $merchantId)->where('entry_key', $key)->max('version') + 1 : 1;
        // A draft being edited is replaced rather than piling up versions
        if ($from && $from->status === 'draft') {
            $from->update(['questions' => $questions, 'answer' => $answer, 'intent' => $data['intent'] ?? $from->intent,
                           'price_warning' => self::hasPrice($answer)]);
            return $from->fresh();
        }
        return BotKbEntry::create([
            'merchant_id' => $merchantId, 'entry_key' => $key, 'version' => $version, 'intent' => $data['intent'] ?? $from?->intent,
            'questions' => $questions, 'answer' => $answer, 'status' => 'draft', 'source' => $source,
            'price_warning' => self::hasPrice($answer), 'created_by' => $user->id,
        ]);
    }

    /** Approves a draft: it becomes the active version; the previous active version is archived */
    public function approveEntry(BotKbEntry $entry, User $user): BotKbEntry
    {
        if ($entry->status !== 'draft') {
            throw new RuntimeException('Only drafts can be approved.');
        }
        DB::transaction(function () use ($entry, $user) {
            BotKbEntry::where('merchant_id', $entry->merchant_id)->where('entry_key', $entry->entry_key)->where('status', 'active')
                ->update(['status' => 'archived']);
            $entry->update(['status' => 'active', 'approved_by' => $user->id, 'approved_at' => now()]);
        });
        self::forget((int) $entry->merchant_id);
        return $entry->fresh();
    }

    public function setEntryStatus(BotKbEntry $entry, string $status): BotKbEntry
    {
        $entry->update(['status' => $status]);
        self::forget((int) $entry->merchant_id);
        return $entry->fresh();
    }

    // ── Style guide ──────────────────────────────────────────────────────────────────

    public function saveStyle(int $merchantId, User $user, array $content, string $source = 'manual'): BotStyleGuide
    {
        $content = [
            'tone' => trim((string) ($content['tone'] ?? '')),
            'greetings' => array_values(array_filter((array) ($content['greetings'] ?? []))),
            'closings' => array_values(array_filter((array) ($content['closings'] ?? []))),
            'emojis' => array_values(array_filter((array) ($content['emojis'] ?? []))),
            'address_terms' => array_values(array_filter((array) ($content['address_terms'] ?? []))),
            'max_words' => max(10, min(200, (int) ($content['max_words'] ?? 60))),
            'handover_rules' => array_values(array_filter((array) ($content['handover_rules'] ?? self::DEFAULT_HANDOVER))),
        ];
        $draft = BotStyleGuide::where('merchant_id', $merchantId)->where('status', 'draft')->latest('id')->first();
        if ($draft) {
            $draft->update(['content' => $content, 'source' => $source]);
            return $draft->fresh();
        }
        return BotStyleGuide::create([
            'merchant_id' => $merchantId, 'version' => (int) BotStyleGuide::where('merchant_id', $merchantId)->max('version') + 1,
            'content' => $content, 'status' => 'draft', 'source' => $source, 'created_by' => $user->id,
        ]);
    }

    public function approveStyle(BotStyleGuide $style, User $user): BotStyleGuide
    {
        DB::transaction(function () use ($style, $user) {
            BotStyleGuide::where('merchant_id', $style->merchant_id)->where('status', 'active')->update(['status' => 'archived']);
            $style->update(['status' => 'active', 'approved_by' => $user->id, 'approved_at' => now()]);
        });
        return $style->fresh();
    }

    // ── Examples ─────────────────────────────────────────────────────────────────────

    public function approveExample(BotExample $example, User $user): BotExample
    {
        $active = BotExample::where('merchant_id', $example->merchant_id)->where('status', 'active')->count();
        if ($active >= self::MAX_EXAMPLES) {
            throw new RuntimeException('There are already ' . self::MAX_EXAMPLES . ' approved examples. Archive one first.');
        }
        $example->update(['status' => 'active', 'approved_by' => $user->id, 'approved_at' => now()]);
        return $example->fresh();
    }

    // ── What a bot may use ───────────────────────────────────────────────────────────

    /**
     * Context for the drafting bot (evaluation, shadow mode): approved entries, the active style
     * guide, approved examples and the catalogue. With $includeDrafts (evaluation only) drafts count too.
     */
    public function context(int $merchantId, bool $includeDrafts = false): array
    {
        $statuses = $includeDrafts ? ['active', 'draft'] : ['active'];
        $entries = BotKbEntry::where('merchant_id', $merchantId)->whereIn('status', $statuses)->orderBy('intent')->get()
            ->unique('entry_key'); // the active version, or the newest draft
        $style = BotStyleGuide::where('merchant_id', $merchantId)->whereIn('status', $statuses)->orderByRaw("status = 'active' desc")->latest('id')->first();
        $examples = BotExample::where('merchant_id', $merchantId)->whereIn('status', $statuses)->latest('approved_at')->limit(self::MAX_EXAMPLES)->get();
        $catalogue = ProductUnit::withoutGlobalScopes()->where('product_units.merchant_id', $merchantId)->where('product_units.is_active', true)
            ->where('selling_price', '>', 0)->join('products', 'products.id', '=', 'product_units.product_id')->where('products.is_active', true)
            ->orderBy('products.name')->limit(80)->get(['products.name', 'product_units.unit_label', 'product_units.selling_price']);
        return [
            'entries' => $entries->map(fn ($e) => ['intent' => $e->intent, 'questions' => $e->questions, 'answer' => $e->answer])->values()->all(),
            'style' => $style?->content ?? ['handover_rules' => self::DEFAULT_HANDOVER],
            'examples' => $examples->map(fn ($x) => $x->turns)->all(),
            'catalogue' => $catalogue->map(fn ($p) => ['product' => $p->name, 'unit' => $p->unit_label, 'price' => (int) $p->selling_price])->all(),
            'snapshot' => ['entries' => $entries->count(), 'examples' => $examples->count(), 'style_version' => $style?->version, 'drafts' => $includeDrafts],
        ];
    }

    /**
     * For the live chat-order bot: the merchant's approved entries as extra owner questions
     * (phrase match, fixed answer) — only when Hontal switched kb_live ON for this merchant.
     *
     * @return list<array{id: int, title: ?string, phrases: list<string>, reply: string}>
     */
    public static function liveQuestions(int $merchantId): array
    {
        return Cache::remember("kb-live:{$merchantId}", 600, function () use ($merchantId) {
            if (!WaDataSetting::for($merchantId)->kb_live) {
                return [];
            }
            return BotKbEntry::where('merchant_id', $merchantId)->where('status', 'active')->orderBy('id')->get()
                ->map(fn (BotKbEntry $e) => ['id' => -$e->id, 'title' => $e->intent, 'phrases' => array_values($e->questions), 'reply' => $e->answer])
                ->values()->all();
        });
    }

    public static function forget(int $merchantId): void
    {
        Cache::forget("kb-live:{$merchantId}");
        ChatbotTexts::forget($merchantId);
    }
}
