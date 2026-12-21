<?php

namespace App\Services\BotTraining;

use App\Models\Bot\BotLabel;
use Illuminate\Support\Collection;

/** Labels anonymized customer messages with an intent, 40 at a time. A Hontal admin's correction is never overwritten. */
final class IntentClassifier
{
    public const INTENTS = [
        'order' => 'wants to order / buy',
        'price' => 'asks the price or total',
        'stock' => 'asks whether a product is available or in stock',
        'delivery' => 'delivery area, schedule, time or fee',
        'payment' => 'payment method, transfer, proof of payment',
        'tracking' => 'where is my order / when does it arrive',
        'order_change' => 'change or cancel an order',
        'complaint' => 'complaint, problem, refund, damaged or wrong item',
        'product_question' => 'question about a product (size, quality, how to use)',
        'greeting' => 'greeting, thanks, pleasantries only',
        'other' => 'anything else',
    ];

    public function __construct(private readonly AiJson $ai) {}

    /** @param Collection<int, BotLabel> $labels @return array{classified: int, cost: float} */
    public function classify(int $merchantId, Collection $labels): array
    {
        $classified = 0;
        $cost = 0.0;
        foreach ($labels->filter(fn (BotLabel $l) => $l->labeled_by !== 'admin')->chunk(40) as $chunk) {
            $items = $chunk->values()->map(fn (BotLabel $l, $i) => ['i' => $i, 'text' => mb_substr($l->customer_text, 0, 600)])->all();
            $result = $this->ai->ask($merchantId, $this->system(), json_encode($items, JSON_UNESCAPED_UNICODE), 'intents', [
                'type' => 'object', 'additionalProperties' => false, 'required' => ['items'],
                'properties' => ['items' => ['type' => 'array', 'items' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['i', 'intent', 'confidence'],
                    'properties' => ['i' => ['type' => 'integer'], 'intent' => ['type' => 'string', 'enum' => array_keys(self::INTENTS)],
                                     'confidence' => ['type' => 'number']],
                ]]],
            ]);
            $cost += $result['cost'];
            $byIndex = $chunk->values();
            foreach ($result['data']['items'] ?? [] as $r) {
                $label = $byIndex[$r['i']] ?? null;
                if ($label && isset(self::INTENTS[$r['intent']])) {
                    $label->update(['intent' => $r['intent'], 'confidence' => max(0, min(1, (float) $r['confidence'])), 'labeled_by' => 'ai']);
                    $classified++;
                }
            }
        }
        return ['classified' => $classified, 'cost' => $cost];
    }

    private function system(): string
    {
        $list = collect(self::INTENTS)->map(fn ($d, $k) => "- {$k}: {$d}")->implode("\n");
        return "You label WhatsApp messages that customers sent to an Indonesian shop that sells and delivers goods.\n"
            . "Messages are in Indonesian (often informal, with typos and abbreviations). Personal data is replaced by placeholders such as [NAMA_1].\n"
            . "Give each message exactly one intent from this list, the customer's main purpose:\n{$list}\n"
            . "Confidence is 0 to 1. Answer for every item, using its index i.";
    }
}
