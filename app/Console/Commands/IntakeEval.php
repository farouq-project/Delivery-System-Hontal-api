<?php

namespace App\Console\Commands;

use App\Services\Intake\Ai\AiException;
use App\Services\Intake\Ai\OrderExtractor;
use Illuminate\Console\Command;

/**
 * Accuracy test of the chat-order extraction on synthetic chats (never real customer data):
 * every case goes through the configured AI provider and each field is scored.
 */
class IntakeEval extends Command
{
    protected $signature = 'intake:eval {file=tests/Fixtures/intake-eval.json} {--only= : comma-separated case ids}';

    protected $description = 'Runs the synthetic chat-order cases through the AI extraction and reports accuracy and cost';

    private array $draft = [];

    private const FIELDS = ['intent', 'items', 'customer_name', 'address', 'delivery_date', 'payment_method', 'salutation', 'asks_if_bot', 'wants_human', 'notes', 'shop_must_answer'];

    public function handle(OrderExtractor $ai): int
    {
        $path = base_path($this->argument('file'));
        $data = json_decode((string) @file_get_contents($path), true);
        if (!is_array($data)) {
            $this->error("Cannot read {$path}");
            return self::FAILURE;
        }
        $only = $this->option('only') ? array_map('intval', explode(',', $this->option('only'))) : null;
        [$provider, $model] = $ai->name();
        $this->info("Provider {$provider}, model {$model}, reasoning " . config('intake.ai.reasoning_effort'));

        $fieldHits = array_fill_keys(self::FIELDS, 0);
        $fieldTotal = array_fill_keys(self::FIELDS, 0);
        $perfect = $cases = $errors = 0;
        $cost = 0.0;
        $tokens = ['input' => 0, 'cached' => 0, 'output' => 0, 'reasoning' => 0];
        $ms = [];
        $failures = [];

        foreach ($data['cases'] as $case) {
            if ($only && !in_array($case['id'], $only, true)) {
                continue;
            }
            $cases++;
            try {
                $x = $ai->extract([
                    'shop' => $data['shop'], 'today' => $data['today'], 'catalogue' => $data['catalogue'],
                    'draft' => $case['draft'] ?? (object) [], 'asked' => $case['asked'] ?? '-',
                    'history' => $case['history'] ?? [], 'messages' => $case['messages'],
                ]);
            } catch (AiException $e) {
                $errors++;
                $failures[] = "#{$case['id']} ERROR " . $e->getMessage();
                if ($e->usage) {
                    $cost += $e->usage->costUsd;
                }
                continue;
            }
            $u = $x->usage;
            $cost += $u->costUsd;
            $tokens['input'] += $u->inputTokens;
            $tokens['cached'] += $u->cachedTokens;
            $tokens['output'] += $u->outputTokens;
            $tokens['reasoning'] += $u->reasoningTokens;
            $ms[] = $u->durationMs;

            $got = $x->toArray();
            // the case's draft as [catalogue id, quantity], for scoring the resulting order
            $names = array_column($data['catalogue'], 'id', 'name');
            $this->draft = array_map(fn ($d) => [$names[$d['product']] ?? null, (float) $d['quantity']], $case['draft']['items'] ?? []);
            $wrong = [];
            foreach (self::FIELDS as $field) {
                $ok = $this->score($field, $case['expect'], $got);
                if ($ok === null) {
                    continue; // "any": not scored
                }
                $fieldTotal[$field]++;
                if ($ok) {
                    $fieldHits[$field]++;
                } else {
                    $wrong[] = $field;
                }
            }
            if (!$wrong) {
                $perfect++;
            } else {
                $failures[] = "#{$case['id']} " . implode(' | ', $case['messages']) . "\n    wrong: " . implode(', ', $wrong)
                    . "\n    got: " . json_encode(array_intersect_key($got, array_flip(array_merge($wrong, ['intent']))) + ['items' => $got['items']], JSON_UNESCAPED_UNICODE);
            }
        }

        foreach ($failures as $f) {
            $this->line($f);
        }
        $this->newLine();
        $this->info(sprintf('Cases fully right: %d / %d (%.1f%%), AI errors: %d', $perfect, $cases, $cases ? 100 * $perfect / $cases : 0, $errors));
        foreach (self::FIELDS as $field) {
            if ($fieldTotal[$field]) {
                $this->line(sprintf('  %-15s %3d / %3d  (%.1f%%)', $field, $fieldHits[$field], $fieldTotal[$field], 100 * $fieldHits[$field] / $fieldTotal[$field]));
            }
        }
        $calls = count($ms);
        $this->info(sprintf('Cost: $%.4f for %d calls ($%.5f per call); tokens in %d (cached %d), out %d (reasoning %d); average %.1f s per call',
            $cost, $calls, $calls ? $cost / $calls : 0, $tokens['input'], $tokens['cached'], $tokens['output'], $tokens['reasoning'],
            $calls ? array_sum($ms) / $calls / 1000 : 0));
        return self::SUCCESS;
    }

    /** true / false, or null when the case does not score this field */
    private function score(string $field, array $expect, array $got): ?bool
    {
        $want = $expect[$field] ?? match ($field) {
            'items' => [], 'asks_if_bot', 'wants_human', 'address' => false, 'notes', 'shop_must_answer' => 'any', default => null,
        };
        if ($want === 'any') {
            return null;
        }
        return match ($field) {
            'intent'        => in_array($got['intent'], (array) $want, true),
            'items'         => $this->finalItems($want, false) === $this->finalItems($got['items'], (bool) $got['replace_items']),
            'customer_name' => $want === null ? $got['customer_name'] === null : str_contains(mb_strtolower((string) $got['customer_name']), mb_strtolower($want)),
            'address'       => (bool) $want === ($got['address_text'] !== null),
            'notes'         => (bool) $want === ($got['notes'] !== null),
            default         => $got[$field] === $want,
        };
    }

    /**
     * The order the bot ends up with: the case's draft with the items applied the way the engine
     * applies them (an existing product gets the new quantity, "remove" drops it, unknown products
     * are kept apart). Expected items are [catalogue id, quantity, action]; got items are the model's.
     */
    private function finalItems(array $items, bool $replace): array
    {
        $final = [];
        if (!$replace) {
            foreach ($this->draft as $d) {
                $final[$d[0]] = $d[1];
            }
        }
        $unknown = 0;
        foreach ($items as $it) {
            [$id, $qty, $action] = isset($it['action']) ? [$it['catalogue_id'], $it['quantity'], $it['action']] : array_pad($it, 3, 'add');
            $key = $id === null ? 'unknown-' . $unknown++ : $id;
            if ($action === 'remove') {
                unset($final[$key]);
                continue;
            }
            if ($qty !== null && $qty !== 'any') {
                $final[$key] = (float) $qty;
            } elseif (!array_key_exists($key, $final)) {
                $final[$key] = null;
            }
        }
        ksort($final);
        return $final;
    }
}
