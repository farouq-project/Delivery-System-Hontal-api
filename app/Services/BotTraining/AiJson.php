<?php

namespace App\Services\BotTraining;

use App\Models\AiUsageLog;
use App\Services\Intake\Ai\Usage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * One structured call to the AI provider (OpenAI, same key, model and price list as the chat-order
 * bot) for the bot-training tools. Only anonymized text is ever sent. Each call's cost is logged per
 * merchant (ai_usage_logs, purpose "bot_training") and returned.
 */
final class AiJson
{
    /**
     * @param array<string, mixed> $schema JSON schema of the answer
     * @return array{data: array, cost: float}
     */
    public function ask(int $merchantId, string $system, string $user, string $name, array $schema, int $maxTokens = 4000): array
    {
        $key = (string) config('intake.ai.api_key');
        if ($key === '') {
            throw new RuntimeException('No OpenAI API key is configured.');
        }
        $model = (string) config('intake.ai.model');
        $started = microtime(true);
        try {
            $response = Http::withToken($key)->acceptJson()->timeout(max(60, (int) config('intake.ai.timeout', 45)))
                ->post(rtrim((string) config('intake.ai.base_url'), '/') . '/chat/completions', [
                    'model' => $model,
                    'reasoning_effort' => config('intake.ai.reasoning_effort', 'low'),
                    'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
                    'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => $name, 'strict' => true, 'schema' => $schema]],
                    'max_completion_tokens' => $maxTokens,
                ]);
        } catch (ConnectionException $e) {
            throw new RuntimeException('Could not reach the AI provider.');
        }
        $json = $response->json() ?? [];
        $u = $json['usage'] ?? [];
        $input = (int) ($u['prompt_tokens'] ?? 0);
        $cached = (int) ($u['prompt_tokens_details']['cached_tokens'] ?? 0);
        $output = (int) ($u['completion_tokens'] ?? 0);
        $cost = Usage::cost($model, $input, $cached, $output);
        AiUsageLog::create([
            'merchant_id' => $merchantId, 'provider' => 'openai', 'model' => $model, 'purpose' => 'bot_training',
            'input_tokens' => $input, 'cached_tokens' => $cached, 'output_tokens' => $output,
            'reasoning_tokens' => (int) ($u['completion_tokens_details']['reasoning_tokens'] ?? 0), 'cost_usd' => $cost,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000), 'success' => $response->successful(),
            'error' => $response->successful() ? null : mb_substr((string) ($json['error']['message'] ?? $response->status()), 0, 300),
        ]);
        if ($response->failed()) {
            throw new RuntimeException('AI provider error ' . $response->status() . ': ' . mb_substr((string) ($json['error']['message'] ?? ''), 0, 200));
        }
        $data = json_decode((string) ($json['choices'][0]['message']['content'] ?? ''), true);
        if (!is_array($data)) {
            throw new RuntimeException('The AI returned no valid answer.');
        }
        return ['data' => $data, 'cost' => $cost];
    }
}
