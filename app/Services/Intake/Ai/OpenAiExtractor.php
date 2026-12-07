<?php

namespace App\Services\Intake\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * OpenAI Chat Completions with a strict JSON schema (structured outputs). GPT-5 models bill their
 * hidden reasoning as output tokens, so the cost uses completion_tokens, which include them.
 */
class OpenAiExtractor implements OrderExtractor
{
    public function name(): array
    {
        return ['openai', (string) config('intake.ai.model')];
    }

    public function extract(array $input): Extraction
    {
        $key = (string) config('intake.ai.api_key');
        if ($key === '') {
            throw new AiException('No OpenAI API key is configured (OPENAI_API_KEY).');
        }
        $model = (string) config('intake.ai.model');
        $started = microtime(true);

        try {
            $response = Http::withToken($key)->acceptJson()->timeout((int) config('intake.ai.timeout', 45))
                ->post(rtrim((string) config('intake.ai.base_url'), '/') . '/chat/completions', [
                    'model'            => $model,
                    'reasoning_effort' => config('intake.ai.reasoning_effort', 'low'),
                    'messages'         => [
                        ['role' => 'system', 'content' => ExtractionPrompt::SYSTEM],
                        ['role' => 'user', 'content' => ExtractionPrompt::user($input)],
                    ],
                    'response_format' => [
                        'type' => 'json_schema',
                        'json_schema' => ['name' => 'order_details', 'strict' => true, 'schema' => ExtractionPrompt::schema()],
                    ],
                    'max_completion_tokens' => 4000,
                ]);
        } catch (ConnectionException $e) {
            throw new AiException('Could not reach OpenAI: ' . $e->getMessage());
        }

        $json = $response->json() ?? [];
        $usage = $this->usage($model, $json['usage'] ?? [], $started);
        if ($response->failed()) {
            throw new AiException('OpenAI error ' . $response->status() . ': ' . mb_substr((string) ($json['error']['message'] ?? $response->body()), 0, 300), $usage);
        }

        $message = $json['choices'][0]['message'] ?? [];
        if (!empty($message['refusal'])) {
            throw new AiException('The model refused: ' . mb_substr((string) $message['refusal'], 0, 300), $usage);
        }
        $data = json_decode((string) ($message['content'] ?? ''), true);
        if (!is_array($data)) {
            $reason = $json['choices'][0]['finish_reason'] ?? 'unknown';
            throw new AiException("The model returned no valid JSON (finish reason: {$reason}).", $usage);
        }
        return Extraction::fromArray($data, $usage);
    }

    private function usage(string $model, array $u, float $started): Usage
    {
        $input  = (int) ($u['prompt_tokens'] ?? 0);
        $cached = (int) ($u['prompt_tokens_details']['cached_tokens'] ?? 0);
        $output = (int) ($u['completion_tokens'] ?? 0);
        return new Usage('openai', $model, $input, $cached, $output,
            (int) ($u['completion_tokens_details']['reasoning_tokens'] ?? 0),
            Usage::cost($model, $input, $cached, $output),
            (int) round((microtime(true) - $started) * 1000));
    }
}
