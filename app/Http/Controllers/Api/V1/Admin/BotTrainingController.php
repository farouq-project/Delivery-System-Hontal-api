<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Bot\BotAnalysisRun;
use App\Models\Bot\BotEvalItem;
use App\Models\Bot\BotEvalResult;
use App\Models\Bot\BotEvalRun;
use App\Models\Bot\BotEvalSet;
use App\Models\Bot\BotExample;
use App\Models\Bot\BotKbEntry;
use App\Models\Bot\BotLabel;
use App\Models\Bot\BotShadowDraft;
use App\Models\Bot\BotStyleGuide;
use App\Models\Merchant;
use App\Models\WaDataAudit;
use App\Models\WaDataSetting;
use App\Services\BotTraining\DraftGenerator;
use App\Services\BotTraining\Evaluator;
use App\Services\BotTraining\IntentClassifier;
use App\Services\BotTraining\KnowledgeBase;
use App\Services\BotTraining\PatternAnalyzer;
use App\Services\BotTraining\ShadowMode;
use App\Services\BotTraining\TrainingData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Hontal platform admin: turning one merchant's chats into its own bot. Analysis, drafts and
 * evaluation need the merchant's consent and use anonymized text only; every entity belongs to one
 * merchant and is checked against the merchant in the URL.
 */
class BotTrainingController extends Controller
{
    /** Labels the AI gave with less confidence than this are listed as "uncertain" */
    private const UNCERTAIN_BELOW = 0.7;

    public function __construct(private readonly KnowledgeBase $kb) {}

    public function show(Merchant $merchant): JsonResponse
    {
        return response()->json(['data' => $this->overview($merchant)]);
    }

    /** Collects new exchanges, labels the unlabelled ones with the AI (up to $limit) and builds the report */
    public function analyze(Request $request, Merchant $merchant, TrainingData $data, IntentClassifier $classifier, PatternAnalyzer $analyzer): JsonResponse
    {
        $limit = (int) ($request->validate(['limit' => ['nullable', 'integer', 'min:1', 'max:1000']])['limit'] ?? 400);
        return $this->guard(function () use ($request, $merchant, $data, $classifier, $analyzer, $limit) {
            $added = $data->sync($merchant->id);
            $todo = BotLabel::where('merchant_id', $merchant->id)->whereNull('intent')->orderBy('id')->limit($limit)->get();
            $result = $todo->isNotEmpty() ? $classifier->classify($merchant->id, $todo) : ['classified' => 0, 'cost' => 0.0];
            $labels = BotLabel::where('merchant_id', $merchant->id)->get();
            BotAnalysisRun::create(['merchant_id' => $merchant->id, 'user_id' => $request->user()->id, 'status' => 'done', 'exchanges' => $labels->count(),
                'classified' => $result['classified'], 'cost_usd' => $result['cost'], 'report' => $analyzer->report($labels)]);
            WaDataAudit::record($merchant->id, $request->user(), 'analysis', 'training', ['added' => $added, 'classified' => $result['classified'], 'cost_usd' => $result['cost']]);
        }, $merchant);
    }

    public function labels(Request $request, Merchant $merchant): JsonResponse
    {
        $q = BotLabel::where('merchant_id', $merchant->id)->orderByDesc('id');
        if ($intent = $request->query('intent')) {
            $intent === 'none' ? $q->whereNull('intent') : $q->where('intent', $intent);
        }
        if ($request->boolean('uncertain')) {
            // Worth a look: what the AI labelled with low confidence (an admin's correction is never "uncertain")
            $q->where(fn ($w) => $w->whereNull('labeled_by')->orWhere('labeled_by', '!=', 'admin'))
              ->where(fn ($w) => $w->whereNull('confidence')->orWhere('confidence', '<', self::UNCERTAIN_BELOW));
        }
        return response()->json(['data' => $q->limit(200)->get(['id', 'source', 'customer_text', 'reply_text', 'reply_role', 'reply_seconds', 'led_to_order',
            'intent', 'confidence', 'labeled_by', 'held_out', 'sent_at'])]);
    }

    /** A Hontal admin corrects a label; the AI never overwrites it */
    public function relabel(Request $request, Merchant $merchant, BotLabel $label): JsonResponse
    {
        $this->owns($merchant, $label);
        $data = $request->validate(['intent' => ['required', Rule::in(array_keys(IntentClassifier::INTENTS))]]);
        $label->update(['intent' => $data['intent'], 'labeled_by' => 'admin', 'labeled_by_user' => $request->user()->id, 'confidence' => 1]);
        return response()->json(['data' => $label->fresh()]);
    }

    public function drafts(Request $request, Merchant $merchant, DraftGenerator $generator): JsonResponse
    {
        return $this->guard(function () use ($request, $merchant, $generator) {
            $r = $generator->generate($merchant->id, $request->user());
            WaDataAudit::record($merchant->id, $request->user(), 'drafts', 'training', $r);
        }, $merchant);
    }

    // ── Knowledge base ───────────────────────────────────────────────────────────────

    public function saveEntry(Request $request, Merchant $merchant, ?BotKbEntry $entry = null): JsonResponse
    {
        $entry && $this->owns($merchant, $entry);
        $data = $request->validate([
            'intent' => ['nullable', Rule::in(array_keys(IntentClassifier::INTENTS))],
            'questions' => ['required', 'array', 'min:1', 'max:12'], 'questions.*' => ['string', 'max:200'],
            'answer' => ['required', 'string', 'max:2000'],
        ]);
        return $this->guard(fn () => $this->kb->saveEntry($merchant->id, $request->user(), $data, $entry), $merchant, false);
    }

    public function entryAction(Request $request, Merchant $merchant, BotKbEntry $entry, string $action): JsonResponse
    {
        $this->owns($merchant, $entry);
        return $this->guard(fn () => match ($action) {
            'approve' => $this->kb->approveEntry($entry, $request->user()),
            'reject' => $this->kb->setEntryStatus($entry, 'rejected'),
            'archive' => $this->kb->setEntryStatus($entry, 'archived'),
        }, $merchant, false);
    }

    /**
     * Several knowledge-base entries at once. Approving takes drafts only and never an answer with a
     * price in it: those are approved one by one, after the price is taken out (the bot takes prices
     * from the catalogue).
     */
    public function bulkEntries(Request $request, Merchant $merchant): JsonResponse
    {
        $data = $request->validate(['ids' => 'required|array|min:1|max:500', 'ids.*' => 'integer', 'action' => ['required', Rule::in(['approve', 'reject', 'archive'])]]);
        $done = 0;
        $skipped = ['price' => 0, 'not_draft' => 0];
        foreach (BotKbEntry::where('merchant_id', $merchant->id)->whereIn('id', $data['ids'])->orderBy('id')->get() as $entry) {
            if ($data['action'] === 'approve') {
                if ($entry->status !== 'draft') {
                    $skipped['not_draft']++;
                    continue;
                }
                if ($entry->price_warning) {
                    $skipped['price']++;
                    continue;
                }
                $this->kb->approveEntry($entry, $request->user());
            } else {
                $this->kb->setEntryStatus($entry, $data['action'] === 'reject' ? 'rejected' : 'archived');
            }
            $done++;
        }
        return response()->json(['data' => $this->overview($merchant), 'result' => ['done' => $done, 'skipped' => $skipped]]);
    }

    /** Several example conversations at once; approving stops at the limit of approved examples */
    public function bulkExamples(Request $request, Merchant $merchant): JsonResponse
    {
        $data = $request->validate(['ids' => 'required|array|min:1|max:500', 'ids.*' => 'integer', 'action' => ['required', Rule::in(['approve', 'reject', 'archive'])]]);
        $done = 0;
        $skipped = ['full' => 0, 'not_draft' => 0];
        foreach (BotExample::where('merchant_id', $merchant->id)->whereIn('id', $data['ids'])->orderBy('id')->get() as $example) {
            if ($data['action'] === 'approve') {
                if ($example->status !== 'draft') {
                    $skipped['not_draft']++;
                    continue;
                }
                try {
                    $this->kb->approveExample($example, $request->user());
                } catch (RuntimeException) {
                    $skipped['full']++; // the limit of approved examples is reached
                    continue;
                }
            } else {
                $example->update(['status' => $data['action'] === 'reject' ? 'rejected' : 'archived']);
            }
            $done++;
        }
        return response()->json(['data' => $this->overview($merchant), 'result' => ['done' => $done, 'skipped' => $skipped]]);
    }

    public function versions(Merchant $merchant, string $key): JsonResponse
    {
        return response()->json(['data' => BotKbEntry::where('merchant_id', $merchant->id)->where('entry_key', $key)->orderByDesc('version')
            ->get()->map(fn ($e) => $e->only(['id', 'version', 'status', 'questions', 'answer', 'source', 'price_warning', 'created_by', 'approved_by', 'approved_at', 'created_at']))]);
    }

    public function saveStyle(Request $request, Merchant $merchant): JsonResponse
    {
        $data = $request->validate([
            'tone' => ['nullable', 'string', 'max:500'], 'greetings' => ['nullable', 'array'], 'closings' => ['nullable', 'array'],
            'emojis' => ['nullable', 'array'], 'address_terms' => ['nullable', 'array'], 'max_words' => ['nullable', 'integer'],
            'handover_rules' => ['nullable', 'array'], 'handover_rules.*' => ['string', 'max:300'],
        ]);
        return $this->guard(fn () => $this->kb->saveStyle($merchant->id, $request->user(), $data), $merchant, false);
    }

    public function approveStyle(Request $request, Merchant $merchant, BotStyleGuide $style): JsonResponse
    {
        $this->owns($merchant, $style);
        return $this->guard(fn () => $this->kb->approveStyle($style, $request->user()), $merchant, false);
    }

    public function saveExample(Request $request, Merchant $merchant): JsonResponse
    {
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:191'], 'intent' => ['nullable', Rule::in(array_keys(IntentClassifier::INTENTS))],
            'turns' => ['required', 'array', 'min:2', 'max:20'], 'turns.*.role' => ['required', Rule::in(['customer', 'business'])],
            'turns.*.text' => ['required', 'string', 'max:1000'],
        ]);
        BotExample::create($data + ['merchant_id' => $merchant->id, 'status' => 'draft', 'source' => 'manual', 'created_by' => $request->user()->id]);
        return response()->json(['data' => $this->overview($merchant)]);
    }

    public function exampleAction(Request $request, Merchant $merchant, BotExample $example, string $action): JsonResponse
    {
        $this->owns($merchant, $example);
        return $this->guard(fn () => match ($action) {
            'approve' => $this->kb->approveExample($example, $request->user()),
            'reject' => $example->update(['status' => 'rejected']),
            'archive' => $example->update(['status' => 'archived']),
        }, $merchant, false);
    }

    // ── Evaluation ───────────────────────────────────────────────────────────────────

    public function createEvalSet(Request $request, Merchant $merchant, Evaluator $evaluator): JsonResponse
    {
        $size = (int) ($request->validate(['size' => ['nullable', 'integer', 'min:5', 'max:100']])['size'] ?? 40);
        return $this->guard(fn () => $evaluator->createSet($merchant->id, $request->user(), $size), $merchant);
    }

    public function runEval(Request $request, Merchant $merchant, BotEvalSet $set, Evaluator $evaluator): JsonResponse
    {
        $this->owns($merchant, $set);
        $drafts = (bool) ($request->validate(['include_drafts' => ['nullable', 'boolean']])['include_drafts'] ?? false);
        return $this->guard(function () use ($request, $merchant, $set, $evaluator, $drafts) {
            $run = $evaluator->run($set, $request->user(), $drafts);
            WaDataAudit::record($merchant->id, $request->user(), 'evaluation', 'training', ['run_id' => $run->id, 'cost_usd' => (float) $run->cost_usd]);
        }, $merchant);
    }

    public function evalRun(Merchant $merchant, BotEvalRun $run): JsonResponse
    {
        $this->owns($merchant, $run);
        $items = BotEvalItem::where('eval_set_id', $run->eval_set_id)->get()->keyBy('id');
        return response()->json(['data' => [
            'run' => $run->only(['id', 'eval_set_id', 'include_drafts', 'kb_snapshot', 'status', 'cost_usd', 'created_at']),
            'scores' => Evaluator::scores($run),
            'results' => BotEvalResult::where('eval_run_id', $run->id)->orderBy('id')->get()->map(fn (BotEvalResult $r) => [
                'id' => $r->id, 'customer_text' => $items[$r->eval_item_id]->customer_text ?? '', 'reference_reply' => $items[$r->eval_item_id]->reference_reply ?? '',
                'intent' => $items[$r->eval_item_id]->intent ?? null, 'bot_reply' => $r->bot_reply, 'handover' => $r->handover, 'rating' => $r->rating, 'error' => $r->error]),
        ]]);
    }

    public function rateResult(Request $request, Merchant $merchant, BotEvalResult $result): JsonResponse
    {
        $run = BotEvalRun::findOrFail($result->eval_run_id);
        $this->owns($merchant, $run);
        $data = $request->validate(['rating' => ['required', Rule::in(Evaluator::RATINGS)]]);
        $result->update(['rating' => $data['rating'], 'rated_by' => $request->user()->id, 'rated_at' => now()]);
        return response()->json(['data' => ['scores' => Evaluator::scores($run)]]);
    }

    // ── Shadow mode ──────────────────────────────────────────────────────────────────

    public function shadow(Merchant $merchant): JsonResponse
    {
        return response()->json(['data' => [
            'report' => ShadowMode::report($merchant->id),
            'drafts' => BotShadowDraft::where('merchant_id', $merchant->id)->latest('id')->limit(100)->get()
                ->map(fn ($d) => $d->only(['id', 'customer_text', 'draft', 'handover', 'admin_text', 'similarity', 'rating', 'error', 'created_at'])),
        ]]);
    }

    public function rateShadow(Request $request, Merchant $merchant, BotShadowDraft $draft): JsonResponse
    {
        $this->owns($merchant, $draft);
        $data = $request->validate(['rating' => ['required', Rule::in(['as_good', 'worse', 'better'])]]);
        $draft->update(['rating' => $data['rating']]);
        return $this->shadow($merchant);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────

    private function owns(Merchant $merchant, object $model): void
    {
        abort_unless((int) $model->merchant_id === (int) $merchant->id, 404);
    }

    private function guard(callable $action, Merchant $merchant, bool $needsConsent = true): JsonResponse
    {
        try {
            if ($needsConsent) {
                TrainingData::requireConsent($merchant->id);
            }
            $action();
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage(), 'data' => $this->overview($merchant)], 422);
        }
        return response()->json(['data' => $this->overview($merchant)]);
    }

    private function overview(Merchant $merchant): array
    {
        $id = $merchant->id;
        $settings = WaDataSetting::for($id);
        $run = BotAnalysisRun::where('merchant_id', $id)->latest('id')->first();
        $entries = BotKbEntry::where('merchant_id', $id)->whereIn('status', ['draft', 'active'])->orderBy('intent')->orderByDesc('version')->get();
        $sets = BotEvalSet::where('merchant_id', $id)->latest('id')->limit(10)->get();
        return [
            'merchant' => ['id' => $id, 'name' => $merchant->company_name],
            'settings' => $settings->only(['training_consent', 'shadow_mode', 'kb_live']),
            'intents' => IntentClassifier::INTENTS,
            'labels' => ['total' => BotLabel::where('merchant_id', $id)->count(), 'unlabelled' => BotLabel::where('merchant_id', $id)->whereNull('intent')->count(),
                         'by_admin' => BotLabel::where('merchant_id', $id)->where('labeled_by', 'admin')->count(), 'held_out' => BotLabel::where('merchant_id', $id)->where('held_out', true)->count()],
            'analysis' => $run ? $run->only(['id', 'status', 'exchanges', 'classified', 'cost_usd', 'report', 'created_at']) : null,
            'analysis_cost_usd' => round((float) BotAnalysisRun::where('merchant_id', $id)->sum('cost_usd'), 5),
            'entries' => $entries->map(fn ($e) => $e->only(['id', 'entry_key', 'version', 'intent', 'questions', 'answer', 'status', 'source', 'price_warning', 'approved_at'])),
            'style' => BotStyleGuide::where('merchant_id', $id)->whereIn('status', ['draft', 'active'])->latest('id')->get()
                ->map(fn ($s) => $s->only(['id', 'version', 'status', 'source', 'content', 'approved_at'])),
            'examples' => BotExample::where('merchant_id', $id)->whereIn('status', ['draft', 'active'])->latest('id')->get()
                ->map(fn ($x) => $x->only(['id', 'title', 'intent', 'turns', 'status', 'source'])),
            'examples_active' => BotExample::where('merchant_id', $id)->where('status', 'active')->count(),
            'eval_sets' => $sets->map(fn (BotEvalSet $s) => ['id' => $s->id, 'name' => $s->name, 'items' => BotEvalItem::where('eval_set_id', $s->id)->count(),
                'runs' => BotEvalRun::where('eval_set_id', $s->id)->latest('id')->get()->map(fn (BotEvalRun $r) => ['id' => $r->id, 'include_drafts' => $r->include_drafts,
                    'created_at' => $r->created_at, 'scores' => Evaluator::scores($r)])]),
            'shadow' => ShadowMode::report($id),
        ];
    }
}
