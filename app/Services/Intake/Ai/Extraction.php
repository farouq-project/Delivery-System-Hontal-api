<?php

namespace App\Services\Intake\Ai;

/**
 * What the model read from the customer's messages. Every field is optional; the engine checks
 * catalogue ids and quantities itself and asks for anything missing.
 */
final class Extraction
{
    public const INTENTS = ['order', 'confirm', 'reject', 'cancel', 'tracking', 'question', 'smalltalk', 'other'];

    /**
     * @param list<array{catalogue_id: ?int, text: string, quantity: ?float, unit: ?string, action: string}> $items
     */
    public function __construct(
        public readonly string $intent = 'other',
        public readonly array $items = [],
        public readonly bool $replaceItems = false,
        public readonly ?string $customerName = null,
        public readonly ?string $addressText = null,
        public readonly ?string $deliveryDate = null,
        public readonly ?string $paymentMethod = null,
        public readonly ?string $notes = null,
        public readonly ?string $salutation = null,
        public readonly bool $asksIfBot = false,
        public readonly bool $wantsHuman = false,
        public readonly ?Usage $usage = null,
        public readonly bool $shopMustAnswer = false, // a question only the shop's staff can answer (not an order opener)
    ) {}

    /** From the model's JSON (already schema-shaped); anything unexpected is dropped */
    public static function fromArray(array $d, ?Usage $usage = null): self
    {
        $str = fn ($v) => is_string($v) && trim($v) !== '' ? trim($v) : null;
        $items = [];
        foreach (is_array($d['items'] ?? null) ? $d['items'] : [] as $it) {
            if (!is_array($it) || !$str($it['text'] ?? null)) {
                continue;
            }
            $items[] = [
                'catalogue_id' => is_numeric($it['catalogue_id'] ?? null) ? (int) $it['catalogue_id'] : null,
                'text'         => $str($it['text']),
                'quantity'     => is_numeric($it['quantity'] ?? null) ? (float) $it['quantity'] : null,
                'unit'         => $str($it['unit'] ?? null),
                'action'       => in_array($it['action'] ?? null, ['add', 'set', 'remove'], true) ? $it['action'] : 'add',
            ];
        }
        $date = $str($d['delivery_date'] ?? null);

        return new self(
            intent: in_array($d['intent'] ?? null, self::INTENTS, true) ? $d['intent'] : 'other',
            items: $items,
            replaceItems: (bool) ($d['replace_items'] ?? false),
            customerName: $str($d['customer_name'] ?? null),
            addressText: $str($d['address_text'] ?? null),
            deliveryDate: $date && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : null,
            paymentMethod: in_array($d['payment_method'] ?? null, ['cod', 'transfer', 'qris'], true) ? $d['payment_method'] : null,
            notes: $str($d['notes'] ?? null),
            salutation: in_array($d['salutation'] ?? null, ['kak', 'bu', 'pak'], true) ? $d['salutation'] : null,
            asksIfBot: (bool) ($d['asks_if_bot'] ?? false),
            wantsHuman: (bool) ($d['wants_human'] ?? false),
            usage: $usage,
            shopMustAnswer: (bool) ($d['shop_must_answer'] ?? false),
        );
    }

    public function toArray(): array
    {
        return [
            'intent' => $this->intent, 'items' => $this->items, 'replace_items' => $this->replaceItems,
            'customer_name' => $this->customerName, 'address_text' => $this->addressText,
            'delivery_date' => $this->deliveryDate, 'payment_method' => $this->paymentMethod, 'notes' => $this->notes,
            'salutation' => $this->salutation, 'asks_if_bot' => $this->asksIfBot, 'wants_human' => $this->wantsHuman,
            'shop_must_answer' => $this->shopMustAnswer,
        ];
    }
}
