<?php

namespace App\Services\BotTraining;

use App\Models\Bot\BotExample;
use App\Models\Bot\BotLabel;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * DRAFTS from the analysis: knowledge-base entries per intent, a style guide (greetings, closings,
 * tone, handover rules) and example conversations (the best real exchanges, anonymized). Held-out
 * test messages are never used. Nothing becomes active until a Hontal admin approves it.
 */
final class DraftGenerator
{
    private const SKIP_INTENTS = ['greeting', 'other', 'complaint'];

    public function __construct(private readonly AiJson $ai, private readonly KnowledgeBase $kb, private readonly PatternAnalyzer $analyzer) {}

    /** @return array{entries: int, examples: int, style: bool, cost: float} */
    public function generate(int $merchantId, User $user): array
    {
        TrainingData::requireConsent($merchantId);
        $labels = BotLabel::where('merchant_id', $merchantId)->where('held_out', false)->whereNotNull('intent')->get();
        $cost = 0.0;
        $entries = 0;

        foreach ($labels->groupBy('intent') as $intent => $rows) {
            $human = $rows->filter(fn (BotLabel $l) => $l->reply_role === 'admin_app' && $l->reply_text);
            if (in_array($intent, self::SKIP_INTENTS, true) || $human->count() < 2) {
                continue;
            }
            $pairs = $human->sortByDesc(fn (BotLabel $l) => PatternAnalyzer::score($l))->take(12)
                ->map(fn (BotLabel $l) => ['customer' => mb_substr($l->customer_text, 0, 400), 'shop' => mb_substr($l->reply_text, 0, 500)])->values()->all();
            $result = $this->ai->ask($merchantId, $this->entrySystem($intent), json_encode($pairs, JSON_UNESCAPED_UNICODE), 'kb_entries', [
                'type' => 'object', 'additionalProperties' => false, 'required' => ['entries'],
                'properties' => ['entries' => ['type' => 'array', 'items' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['questions', 'answer'],
                    'properties' => ['questions' => ['type' => 'array', 'items' => ['type' => 'string']], 'answer' => ['type' => 'string']],
                ]]],
            ]);
            $cost += $result['cost'];
            foreach (array_slice($result['data']['entries'] ?? [], 0, 4) as $e) {
                try {
                    $this->kb->saveEntry($merchantId, $user, ['intent' => $intent, 'questions' => array_slice($e['questions'] ?? [], 0, 6), 'answer' => $e['answer'] ?? ''], null, 'ai_draft');
                    $entries++;
                } catch (\RuntimeException) {
                    // an empty suggestion is skipped
                }
            }
        }

        $cost += $this->style($merchantId, $user, $labels);
        $examples = $this->examples($merchantId, $user, $labels);
        return ['entries' => $entries, 'examples' => $examples, 'style' => true, 'cost' => round($cost, 5)];
    }

    /** The style guide draft: measured habits plus the tone in words */
    private function style(int $merchantId, User $user, Collection $labels): float
    {
        $profile = $this->analyzer->report($labels)['style'];
        $replies = $labels->where('reply_role', 'admin_app')->pluck('reply_text')->filter()->take(30)->values()->all();
        $tone = '';
        $cost = 0.0;
        if ($replies) {
            $result = $this->ai->ask($merchantId, 'Describe in one or two English sentences the tone and style of these WhatsApp replies an Indonesian shop sent to its customers (formality, warmth, length, emojis). Also suggest up to 3 greetings and 3 closings in Indonesian that match.',
                json_encode($replies, JSON_UNESCAPED_UNICODE), 'tone', [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['tone', 'greetings', 'closings'],
                    'properties' => ['tone' => ['type' => 'string'], 'greetings' => ['type' => 'array', 'items' => ['type' => 'string']],
                                     'closings' => ['type' => 'array', 'items' => ['type' => 'string']]],
                ], 800);
            $cost = $result['cost'];
            $tone = (string) $result['data']['tone'];
            $profile['greetings'] = array_merge(array_keys($profile['greetings']), $result['data']['greetings'] ?? []);
            $profile['closings'] = array_merge(array_keys($profile['closings']), $result['data']['closings'] ?? []);
        }
        $this->kb->saveStyle($merchantId, $user, [
            'tone' => $tone, 'greetings' => array_values(array_unique((array) $profile['greetings'])), 'closings' => array_values(array_unique((array) $profile['closings'])),
            'emojis' => array_keys($profile['emojis'] ?? []), 'address_terms' => array_keys($profile['address_terms'] ?? []),
            'max_words' => max(20, (int) round(($profile['avg_words'] ?? 30) * 1.5)), 'handover_rules' => KnowledgeBase::DEFAULT_HANDOVER,
        ], 'ai_draft');
        return $cost;
    }

    /** The best real exchanges as draft examples (one exchange per example; at most 30 drafts) */
    private function examples(int $merchantId, User $user, Collection $labels): int
    {
        $taken = BotExample::where('merchant_id', $merchantId)->whereNotNull('label_key')->pluck('label_key')->flip();
        $best = $labels->filter(fn (BotLabel $l) => $l->reply_role === 'admin_app' && $l->reply_text && !isset($taken[$l->exchange_key])
                && !in_array($l->intent, ['greeting', 'other'], true))
            ->sortByDesc(fn (BotLabel $l) => PatternAnalyzer::score($l))->groupBy('intent')->flatMap(fn ($rows) => $rows->take(4))->take(30);
        foreach ($best as $l) {
            BotExample::create([
                'merchant_id' => $merchantId, 'title' => mb_substr($l->customer_text, 0, 80), 'intent' => $l->intent, 'label_key' => $l->exchange_key,
                'turns' => [['role' => 'customer', 'text' => $l->customer_text], ['role' => 'business', 'text' => $l->reply_text]],
                'status' => 'draft', 'source' => 'ai_draft', 'created_by' => $user->id,
            ]);
        }
        return $best->count();
    }

    private function entrySystem(string $intent): string
    {
        $what = IntentClassifier::INTENTS[$intent] ?? $intent;
        return "From these real exchanges between customers and an Indonesian shop (intent: {$intent} — {$what}), write knowledge-base entries for the shop's chatbot.\n"
            . "Each entry: 3 to 6 short question variants the way customers write them (informal Indonesian, abbreviations welcome), and one answer in the shop's style.\n"
            . "Never put a price, stock level or total in an answer (the bot takes those from the catalogue): write the policy, not the number.\n"
            . "Never include placeholders like [NAMA_1] or personal data. Up to 4 entries; skip anything that only applies to one customer.";
    }
}
