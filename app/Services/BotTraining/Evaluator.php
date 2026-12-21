<?php

namespace App\Services\BotTraining;

use App\Models\Bot\BotEvalItem;
use App\Models\Bot\BotEvalResult;
use App\Models\Bot\BotEvalRun;
use App\Models\Bot\BotEvalSet;
use App\Models\Bot\BotExample;
use App\Models\Bot\BotLabel;
use App\Models\User;
use RuntimeException;

/**
 * Offline evaluation: a held-out test set of the merchant's real customer messages (marked so drafts
 * never use them), the bot run against it with the merchant's knowledge base, and a Hontal admin's
 * rating of each answer (good / needs fix / should hand over). Nothing is sent to anyone.
 */
final class Evaluator
{
    public const RATINGS = ['good', 'needs_fix', 'should_handover'];

    public function __construct(private readonly BotResponder $responder, private readonly KnowledgeBase $kb) {}

    /** Picks up to $size answered customer messages, spread over intents, and holds them out */
    public function createSet(int $merchantId, User $user, int $size = 40): BotEvalSet
    {
        TrainingData::requireConsent($merchantId);
        $used = BotExample::where('merchant_id', $merchantId)->whereNotNull('label_key')->pluck('label_key')->flip();
        $pool = BotLabel::where('merchant_id', $merchantId)->where('held_out', false)->whereNotNull('intent')
            ->where('reply_role', 'admin_app')->whereNotNull('reply_text')->get()
            ->reject(fn (BotLabel $l) => isset($used[$l->exchange_key]))->shuffle();
        if ($pool->isEmpty()) {
            throw new RuntimeException('No answered, labelled customer messages left to test with. Run the analysis first.');
        }
        // Round-robin over intents so rare questions are tested too
        $byIntent = $pool->groupBy('intent')->map->values();
        $picked = collect();
        for ($i = 0; $picked->count() < $size && $byIntent->sum(fn ($r) => $r->count()) > $picked->count(); $i++) {
            foreach ($byIntent as $rows) {
                if (isset($rows[$i]) && $picked->count() < $size) {
                    $picked->push($rows[$i]);
                }
            }
            if ($i > $size) {
                break;
            }
        }
        $set = BotEvalSet::create(['merchant_id' => $merchantId, 'name' => 'Test set ' . now()->format('Y-m-d H:i'), 'created_by' => $user->id]);
        foreach ($picked as $l) {
            BotEvalItem::create(['eval_set_id' => $set->id, 'merchant_id' => $merchantId, 'label_id' => $l->id,
                'customer_text' => $l->customer_text, 'reference_reply' => $l->reply_text, 'intent' => $l->intent]);
        }
        BotLabel::whereIn('id', $picked->pluck('id'))->update(['held_out' => true]);
        return $set;
    }

    public function run(BotEvalSet $set, User $user, bool $includeDrafts = false): BotEvalRun
    {
        TrainingData::requireConsent((int) $set->merchant_id);
        $run = BotEvalRun::create(['eval_set_id' => $set->id, 'merchant_id' => $set->merchant_id, 'user_id' => $user->id,
            'include_drafts' => $includeDrafts, 'kb_snapshot' => $this->kb->context((int) $set->merchant_id, $includeDrafts)['snapshot'], 'status' => 'running']);
        $cost = 0.0;
        foreach (BotEvalItem::where('eval_set_id', $set->id)->orderBy('id')->get() as $item) {
            try {
                $r = $this->responder->respond((int) $set->merchant_id, $item->customer_text, [], $includeDrafts);
                $cost += $r['cost'];
                BotEvalResult::create(['eval_run_id' => $run->id, 'eval_item_id' => $item->id, 'bot_reply' => $r['reply'], 'handover' => $r['handover']]);
            } catch (\Throwable $e) {
                BotEvalResult::create(['eval_run_id' => $run->id, 'eval_item_id' => $item->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            }
        }
        $run->update(['status' => 'done', 'cost_usd' => round($cost, 5)]);
        return $run->fresh();
    }

    /** Ratings so far, the share rated good, how often the bot handed over, and the cost */
    public static function scores(BotEvalRun $run): array
    {
        $results = BotEvalResult::where('eval_run_id', $run->id)->get();
        $rated = $results->whereNotNull('rating');
        return [
            'items' => $results->count(), 'rated' => $rated->count(),
            'good' => $rated->where('rating', 'good')->count(), 'needs_fix' => $rated->where('rating', 'needs_fix')->count(),
            'should_handover' => $rated->where('rating', 'should_handover')->count(),
            'good_share' => $rated->count() ? round($rated->where('rating', 'good')->count() / $rated->count(), 3) : null,
            'handover_share' => $results->count() ? round($results->where('handover', true)->count() / $results->count(), 3) : null,
            'errors' => $results->whereNotNull('error')->count(), 'cost_usd' => (float) $run->cost_usd,
        ];
    }
}
