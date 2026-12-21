<?php

namespace App\Services\BotTraining;

use App\Models\Merchant;

/**
 * Drafts the reply this merchant's bot would give, from this merchant's approved knowledge base,
 * style guide, examples and catalogue only. Used offline (evaluation) and in shadow mode. It only
 * returns text: it has no way to send anything.
 */
final class BotResponder
{
    public function __construct(private readonly AiJson $ai, private readonly KnowledgeBase $kb) {}

    /**
     * @param list<array{role: string, text: string}> $history earlier turns of the chat (anonymized)
     * @return array{reply: string, handover: bool, intent: string, cost: float}
     */
    public function respond(int $merchantId, string $customerText, array $history = [], bool $includeDrafts = false): array
    {
        $ctx = $this->kb->context($merchantId, $includeDrafts);
        $shop = (string) Merchant::withoutGlobalScopes()->whereKey($merchantId)->value('company_name');
        $result = $this->ai->ask($merchantId, $this->system($shop, $ctx), json_encode([
            'chat_so_far' => array_slice($history, -6), 'customer_message' => $customerText,
        ], JSON_UNESCAPED_UNICODE), 'shop_reply', [
            'type' => 'object', 'additionalProperties' => false, 'required' => ['reply', 'handover', 'intent'],
            'properties' => [
                'reply' => ['type' => 'string'],
                'handover' => ['type' => 'boolean'],
                'intent' => ['type' => 'string', 'enum' => array_keys(IntentClassifier::INTENTS)],
            ],
        ], 1500);
        return ['reply' => trim((string) ($result['data']['reply'] ?? '')), 'handover' => (bool) ($result['data']['handover'] ?? false),
                'intent' => (string) ($result['data']['intent'] ?? 'other'), 'cost' => $result['cost']];
    }

    private function system(string $shop, array $ctx): string
    {
        $style = $ctx['style'];
        return "You write the WhatsApp reply of the shop \"{$shop}\" (Indonesia) to its customer, as the shop's admin would.\n"
            . "Use ONLY the knowledge base and the catalogue below. Prices, stock and totals come only from the catalogue. Never invent facts.\n"
            . "If the message is not covered, or a handover rule applies, set handover=true and reply with a short polite message that the admin will answer.\n"
            . "Personal data appears as placeholders like [NAMA_1]; you may use them as they are.\n"
            . "Reply in Indonesian, in the shop's style:\n" . json_encode($style, JSON_UNESCAPED_UNICODE) . "\n"
            . "KNOWLEDGE BASE:\n" . json_encode($ctx['entries'], JSON_UNESCAPED_UNICODE) . "\n"
            . "CATALOGUE (price in rupiah per unit):\n" . json_encode($ctx['catalogue'], JSON_UNESCAPED_UNICODE) . "\n"
            . "EXAMPLE CONVERSATIONS OF THIS SHOP:\n" . json_encode(array_slice($ctx['examples'], 0, 20), JSON_UNESCAPED_UNICODE);
    }
}
