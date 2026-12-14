<?php

namespace App\Services\Intake;

use App\Models\ChatbotReply;
use App\Models\Merchant;
use App\Models\TenantWaSetting;
use App\Models\User;
use App\Services\Alerts\AdminAlerts;
use App\Services\FeatureManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The owner's chatbot texts and the approval by Hontal. Hontal shows the page per merchant
 * (feature chatbot_replies). Every change the owner makes waits until Hontal approves it; the
 * bot keeps using the live text meanwhile. A rejection keeps the proposal and Hontal's note, so
 * the owner can correct it and send it again. Approved texts stay in use when Hontal hides the
 * page again.
 */
class ChatbotReplyService
{
    public function __construct(private readonly FeatureManager $features, private readonly AdminAlerts $alerts) {}

    // ───────────────────────────── The owner's page ─────────────────────────────

    public function isVisible(int $merchantId): bool
    {
        return $this->features->isEnabled($merchantId, ChatbotTexts::FEATURE);
    }

    /** Everything on the owner's page: each standard text and each custom question, with its state */
    public function overview(int $merchantId): array
    {
        $rows = ChatbotReply::withoutGlobalScopes()->where('merchant_id', $merchantId)->with('submitter:id,name')->orderBy('id')->get();
        $standard = $rows->where('kind', ChatbotReply::STANDARD)->keyBy('text_key');
        $settings = TenantWaSetting::forMerchant($merchantId);

        $texts = [];
        foreach (ChatbotTexts::KEYS as $key => $def) {
            $row = $standard->get($key);
            $legacy = isset($def['legacy']) && trim((string) $settings->{$def['legacy']}) !== '';
            $texts[] = [
                'key' => $key, 'group' => $def['group'], 'label' => $def['label'], 'hint' => $def['hint'],
                'optional' => !empty($def['optional']), 'enabled' => ChatbotTexts::enabled($merchantId, $key),
                'default_on' => (bool) ($def['default_on'] ?? true), 'off' => $def['off'] ?? null,
                'vars' => ChatbotTexts::vars($key), 'required' => $def['required'] ?? [],
                'default' => $def['default'],
                'current' => ChatbotTexts::template($merchantId, $key, $settings),
                'customised' => ($row?->is_live ?? false) || $legacy,
            ] + $this->state($row);
        }

        $questions = $rows->where('kind', ChatbotReply::QUESTION)->map(fn (ChatbotReply $r) => [
            'id' => $r->id, 'title' => $r->title, 'phrases' => $r->phrases ?? [], 'reply' => $r->reply, 'is_live' => $r->is_live,
        ] + $this->state($r))->values()->all();

        return [
            'texts' => $texts, 'questions' => $questions, 'max_questions' => ChatbotTexts::MAX_QUESTIONS,
            'pending' => $rows->whereNotNull('pending_action')->count(),
        ];
    }

    /**
     * The owner rewords a standard text; empty = back to the default. Waits for Hontal.
     *
     * @throws ValidationException
     */
    public function saveText(int $merchantId, string $key, ?string $text, User $user): ChatbotReply
    {
        if (!isset(ChatbotTexts::KEYS[$key])) {
            throw ValidationException::withMessages(['key' => 'Teks ini tidak bisa diubah.']);
        }
        $text = self::clean($text);
        if ($text !== '' && ($problems = ChatbotTexts::problems($key, $text))) {
            throw ValidationException::withMessages(['text' => $problems]);
        }
        if (mb_strlen($text) > 1000) {
            throw ValidationException::withMessages(['text' => 'Teks terlalu panjang (paling banyak 1.000 huruf).']);
        }
        $row = ChatbotReply::withoutGlobalScopes()->firstOrNew(['merchant_id' => $merchantId, 'kind' => ChatbotReply::STANDARD, 'text_key' => $key]);
        if (in_array($row->pending_action, ['enable', 'disable'], true)) {
            throw ValidationException::withMessages(['text' => 'Permintaan menyalakan/mematikan teks ini masih menunggu Hontal: batalkan dulu atau tunggu disetujui.']);
        }
        $current = ChatbotTexts::template($merchantId, $key, TenantWaSetting::forMerchant($merchantId));
        $default = ChatbotTexts::KEYS[$key]['default'];
        if (($text === '' && $current === $default) || $text === $current) {
            // No change from what the bot says now: any request waiting is withdrawn
            return $row->exists ? $this->clearPending($row) : $row;
        }
        $row->fill(['pending_action' => $text === '' ? 'reset' : 'save', 'pending_reply' => $text === '' ? null : $text,
                    'submitted_by' => $user->id, 'submitted_at' => now()])->save();
        return $row;
    }

    /**
     * The owner switches an optional text on or off. Waits for Hontal; the bot keeps doing what
     * it does now until then. Switching back to the current state withdraws the request.
     *
     * @throws ValidationException
     */
    public function switchText(int $merchantId, string $key, bool $on, User $user): ChatbotReply
    {
        if (empty(ChatbotTexts::KEYS[$key]['optional'])) {
            throw ValidationException::withMessages(['enabled' => 'Teks ini dibutuhkan untuk pesanan, jadi tidak bisa dimatikan.']);
        }
        $row = ChatbotReply::withoutGlobalScopes()->firstOrNew(['merchant_id' => $merchantId, 'kind' => ChatbotReply::STANDARD, 'text_key' => $key]);
        if (in_array($row->pending_action, ['save', 'reset'], true)) {
            throw ValidationException::withMessages(['enabled' => 'Perubahan kata-kata teks ini masih menunggu Hontal: batalkan dulu atau tunggu disetujui.']);
        }
        if (ChatbotTexts::enabled($merchantId, $key) === $on) {
            return $row->exists ? $this->clearPending($row) : $row;
        }
        $row->fill(['pending_action' => $on ? 'enable' : 'disable', 'pending_reply' => null, 'submitted_by' => $user->id, 'submitted_at' => now()])->save();
        return $row;
    }

    /**
     * A new custom question, or a change to one. Waits for Hontal.
     *
     * @throws ValidationException
     */
    public function saveQuestion(int $merchantId, ?int $id, array $data, User $user): ChatbotReply
    {
        $title = Str::limit(self::clean($data['title'] ?? ''), 80, '');
        $reply = self::clean($data['reply'] ?? '');
        $phrases = collect($data['phrases'] ?? [])->map(fn ($p) => Str::limit(self::clean((string) $p), 60, ''))->filter()->unique()->values();

        $errors = [];
        if (mb_strlen($title) < 2) {
            $errors['title'] = 'Beri nama pertanyaannya, misalnya "Jam buka".';
        }
        if ($phrases->isEmpty() || $phrases->count() > 10) {
            $errors['phrases'] = 'Tulis 1 sampai 10 contoh kalimat pelanggan.';
        } elseif ($vague = $phrases->first(fn ($p) => !CustomQuestions::needed($p))) {
            $errors['phrases'] = "\"{$vague}\" terlalu umum: tambahkan kata yang khas untuk pertanyaan ini (misalnya \"jam buka\", \"cod\", \"ongkir\").";
        }
        if ($reply === '' || mb_strlen($reply) > 500) {
            $errors['reply'] = 'Tulis balasannya (paling banyak 500 huruf).';
        } elseif ($problems = ChatbotTexts::problems(null, $reply)) {
            $errors['reply'] = $problems;
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        if ($id) {
            $row = ChatbotReply::withoutGlobalScopes()->where('merchant_id', $merchantId)->where('kind', ChatbotReply::QUESTION)->findOrFail($id);
        } else {
            if (ChatbotReply::withoutGlobalScopes()->where('merchant_id', $merchantId)->where('kind', ChatbotReply::QUESTION)->count() >= ChatbotTexts::MAX_QUESTIONS) {
                throw ValidationException::withMessages(['title' => 'Sudah ada ' . ChatbotTexts::MAX_QUESTIONS . ' pertanyaan: hapus yang tidak dipakai dulu.']);
            }
            $row = new ChatbotReply(['merchant_id' => $merchantId, 'kind' => ChatbotReply::QUESTION]);
        }
        $row->fill(['pending_action' => 'save', 'pending_title' => $title, 'pending_phrases' => $phrases->all(), 'pending_reply' => $reply,
                    'submitted_by' => $user->id, 'submitted_at' => now()])->save();
        return $row;
    }

    /** Removing a custom question: one never approved goes at once, a live one waits for Hontal */
    public function deleteQuestion(int $merchantId, int $id, User $user): ?ChatbotReply
    {
        $row = ChatbotReply::withoutGlobalScopes()->where('merchant_id', $merchantId)->where('kind', ChatbotReply::QUESTION)->findOrFail($id);
        if (!$row->is_live) {
            $row->delete();
            return null;
        }
        $row->update(['pending_action' => 'delete', 'pending_title' => null, 'pending_phrases' => null, 'pending_reply' => null,
                      'submitted_by' => $user->id, 'submitted_at' => now()]);
        return $row;
    }

    /** The owner withdraws a change waiting for Hontal (a question never approved disappears with it) */
    public function cancel(int $merchantId, int $id): ?ChatbotReply
    {
        $row = ChatbotReply::withoutGlobalScopes()->where('merchant_id', $merchantId)->findOrFail($id);
        if ($row->kind === ChatbotReply::QUESTION && !$row->is_live) {
            $row->delete();
            return null;
        }
        return $this->clearPending($row);
    }

    /**
     * Which custom question a customer's message would get, among the live ones and the ones
     * waiting for Hontal (for the owner's "try a sentence" box).
     */
    public function test(int $merchantId, string $text): array
    {
        $rows = ChatbotReply::withoutGlobalScopes()->where('merchant_id', $merchantId)->where('kind', ChatbotReply::QUESTION)->get();
        $live = $rows->filter(fn (ChatbotReply $r) => $r->is_live && $r->pending_action !== 'delete')
            ->map(fn (ChatbotReply $r) => ['id' => $r->id, 'phrases' => $r->phrases ?? [], 'reply' => (string) $r->reply])->values()->all();
        $proposed = $rows->map(fn (ChatbotReply $r) => $r->pending_action === 'save'
            ? ['id' => $r->id, 'phrases' => $r->pending_phrases ?? [], 'reply' => (string) $r->pending_reply]
            : ($r->is_live && $r->pending_action !== 'delete' ? ['id' => $r->id, 'phrases' => $r->phrases ?? [], 'reply' => (string) $r->reply] : null))
            ->filter()->values()->all();
        $now = CustomQuestions::match($text, $live);
        $after = CustomQuestions::match($text, $proposed);
        $title = fn (?array $m) => $m ? $rows->firstWhere('id', $m['id'])?->pending_title ?? $rows->firstWhere('id', $m['id'])?->title : null;
        return [
            'now' => $now ? ['id' => $now['id'], 'title' => $rows->firstWhere('id', $now['id'])?->title, 'reply' => $now['reply']] : null,
            'after_approval' => $after ? ['id' => $after['id'], 'title' => $title($after), 'reply' => $after['reply']] : null,
        ];
    }

    // ───────────────────────────── Hontal ─────────────────────────────

    /** The changes waiting for Hontal, oldest first, optionally for one merchant */
    public function pending(?int $merchantId = null): array
    {
        $rows = ChatbotReply::withoutGlobalScopes()->whereNotNull('pending_action')
            ->when($merchantId, fn ($q) => $q->where('merchant_id', $merchantId))
            ->with(['submitter:id,name', 'merchant:id,company_name'])->orderBy('submitted_at')->get();
        $settings = [];
        return $rows->map(function (ChatbotReply $r) use (&$settings) {
            $settings[$r->merchant_id] ??= TenantWaSetting::forMerchant($r->merchant_id);
            $def = $r->text_key ? ChatbotTexts::KEYS[$r->text_key] ?? null : null;
            return [
                'id' => $r->id, 'merchant_id' => $r->merchant_id, 'merchant' => $r->merchant?->company_name,
                'kind' => $r->kind, 'action' => $r->pending_action, 'key' => $r->text_key, 'label' => $def['label'] ?? $r->pending_title ?? $r->title,
                'submitted_at' => $r->submitted_at?->toIso8601String(), 'submitted_by' => $r->submitter?->name,
                'current' => in_array($r->pending_action, ['enable', 'disable'], true)
                    ? ['reply' => (ChatbotTexts::enabled($r->merchant_id, (string) $r->text_key) ? 'Menyala' : 'Mati') . ' — "' . ChatbotTexts::template($r->merchant_id, (string) $r->text_key, $settings[$r->merchant_id]) . '"']
                    : ($r->kind === ChatbotReply::STANDARD
                    ? ['reply' => ChatbotTexts::template($r->merchant_id, (string) $r->text_key, $settings[$r->merchant_id])]
                    : ($r->is_live ? ['title' => $r->title, 'phrases' => $r->phrases, 'reply' => $r->reply] : null)),
                'proposed' => match ($r->pending_action) {
                    'reset' => ['reply' => $def['default'] ?? null],
                    'delete' => null,
                    'enable' => ['reply' => 'Dinyalakan: chatbot mengirim teks ini.'],
                    'disable' => ['reply' => 'Dimatikan: ' . ($def['off'] ?? 'teks ini tidak dikirim.')],
                    default => $r->kind === ChatbotReply::STANDARD ? ['reply' => $r->pending_reply]
                        : ['title' => $r->pending_title, 'phrases' => $r->pending_phrases, 'reply' => $r->pending_reply],
                },
            ];
        })->values()->all();
    }

    /**
     * Hontal approves several changes at once: each merchant's owner hears it in one alert.
     *
     * @param list<int> $ids
     */
    public function approveMany(array $ids, User $admin): int
    {
        $rows = ChatbotReply::withoutGlobalScopes()->whereIn('id', $ids)->whereNotNull('pending_action')->orderBy('submitted_at')->get();
        $names = $rows->mapWithKeys(fn (ChatbotReply $r) => [$r->id => $this->name($r)]); // before a deleted one goes
        foreach ($rows as $row) {
            $this->approve($row, $admin, false);
        }
        foreach ($rows->groupBy('merchant_id') as $merchantId => $group) {
            $list = $group->map(fn (ChatbotReply $r) => '"' . $names[$r->id] . '"')->implode(', ');
            $this->tell((int) $merchantId, $group->count() === 1 ? 'Perubahan teks chatbot disetujui' : "{$group->count()} perubahan teks chatbot disetujui",
                Str::limit($list, 400) . ' sudah berlaku di chatbot.');
        }
        return $rows->count();
    }

    /** Hontal approves: the bot uses the new text from its next message */
    public function approve(ChatbotReply $row, User $admin, bool $tell = true): void
    {
        $merchantId = (int) $row->merchant_id;
        DB::transaction(function () use ($row, $admin, $merchantId) {
            $row = ChatbotReply::withoutGlobalScopes()->lockForUpdate()->findOrFail($row->id);
            if (!$row->pending_action) {
                throw ValidationException::withMessages(['id' => 'Tidak ada perubahan yang menunggu persetujuan.']);
            }
            $legacy = $row->text_key && in_array($row->pending_action, ['save', 'reset'], true) ? ChatbotTexts::KEYS[$row->text_key]['legacy'] ?? null : null;
            if ($legacy) {
                TenantWaSetting::forMerchant($merchantId)->update([$legacy => null]); // the older setting is replaced (or reset) for good
            }
            if ($row->pending_action === 'delete') {
                $row->delete();
                return;
            }
            $live = match (true) {
                $row->pending_action === 'enable' => ['enabled' => true],
                $row->pending_action === 'disable' => ['enabled' => false],
                $row->pending_action === 'reset' => ['is_live' => false, 'reply' => null],
                $row->kind === ChatbotReply::STANDARD => ['is_live' => true, 'reply' => $row->pending_reply],
                default => ['is_live' => true, 'title' => $row->pending_title, 'phrases' => $row->pending_phrases, 'reply' => $row->pending_reply],
            };
            $row->update($live + self::NO_PENDING + ['last_decision' => 'approved', 'review_note' => null, 'reviewed_by' => $admin->id, 'reviewed_at' => now()]);
        });
        ChatbotTexts::forget($merchantId);
        if ($tell) {
            $this->tell($merchantId, 'Perubahan teks chatbot disetujui', '"' . $this->name($row) . '" sudah berlaku di chatbot.');
        }
    }

    /** Hontal rejects, with a note: the live text stays; the proposal is kept for the owner to correct */
    public function reject(ChatbotReply $row, User $admin, string $note): void
    {
        if (!$row->pending_action) {
            throw ValidationException::withMessages(['id' => 'Tidak ada perubahan yang menunggu persetujuan.']);
        }
        $row->update(['pending_action' => null, 'submitted_at' => null, 'last_decision' => 'rejected', 'review_note' => Str::limit(trim($note), 500, ''),
                      'reviewed_by' => $admin->id, 'reviewed_at' => now()]);
        $this->tell((int) $row->merchant_id, 'Perubahan teks chatbot belum disetujui', '"' . $this->name($row) . '": ' . trim($note));
    }

    /** Hontal shows or hides the owner's page, recorded with who, when and why (approved texts stay in use) */
    public function setVisible(int $merchantId, bool $visible, ?string $reason, User $user): array
    {
        Merchant::withoutGlobalScopes()->findOrFail($merchantId);
        $old = $this->isVisible($merchantId);
        if ($old !== $visible) {
            $visible ? $this->features->enable($merchantId, ChatbotTexts::FEATURE) : $this->features->disable($merchantId, ChatbotTexts::FEATURE);
            DB::table('merchant_admin_events')->insert([
                'merchant_id' => $merchantId, 'setting' => ChatbotTexts::FEATURE, 'old_value' => $old ? 'on' : 'off', 'new_value' => $visible ? 'on' : 'off',
                'reason' => $reason, 'user_id' => $user->id, 'created_at' => now(),
            ]);
        }
        return ['visible' => $visible, 'changed' => $old !== $visible];
    }

    /** The show/hide history of the owner's page */
    public function history(int $merchantId): array
    {
        return DB::table('merchant_admin_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->where('e.merchant_id', $merchantId)->where('e.setting', ChatbotTexts::FEATURE)->orderByDesc('e.id')->limit(20)
            ->get(['e.new_value', 'e.reason', 'e.created_at', 'u.name as by'])
            ->map(fn ($e) => ['visible' => $e->new_value === 'on', 'reason' => $e->reason, 'at' => $e->created_at, 'by' => $e->by])->all();
    }

    // ───────────────────────────── Helpers ─────────────────────────────

    private const NO_PENDING = ['pending_action' => null, 'pending_title' => null, 'pending_phrases' => null, 'pending_reply' => null,
                                'submitted_by' => null, 'submitted_at' => null];

    /** The state shown with a text: what waits for Hontal, and Hontal's last decision */
    private function state(?ChatbotReply $row): array
    {
        return [
            'id' => $row?->id,
            'pending' => $row?->pending_action ? [
                'action' => $row->pending_action, 'title' => $row->pending_title, 'phrases' => $row->pending_phrases, 'reply' => $row->pending_reply,
                'submitted_at' => $row->submitted_at?->toIso8601String(), 'submitted_by' => $row->submitter?->name,
            ] : null,
            'review' => $row?->last_decision ? [
                'decision' => $row->last_decision, 'note' => $row->review_note, 'at' => $row->reviewed_at?->toIso8601String(),
                // a rejected proposal, to correct and send again
                'proposal' => $row->last_decision === 'rejected' && !$row->pending_action
                    ? ['title' => $row->pending_title, 'phrases' => $row->pending_phrases, 'reply' => $row->pending_reply] : null,
            ] : null,
        ];
    }

    private function clearPending(ChatbotReply $row): ChatbotReply
    {
        $row->update(self::NO_PENDING);
        return $row;
    }

    private function name(ChatbotReply $row): string
    {
        return $row->kind === ChatbotReply::STANDARD
            ? (ChatbotTexts::KEYS[$row->text_key]['label'] ?? (string) $row->text_key)
            : (string) ($row->pending_title ?: $row->title ?: 'Pertanyaan');
    }

    /** The merchant's admins hear Hontal's decision (bell / push, as they set it) */
    private function tell(int $merchantId, string $title, string $body): void
    {
        try {
            $this->alerts->send($merchantId, 'chatbot_review', $title, $body, config('whatsapp.dashboard_url') . '/chatbot');
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Trimmed, with Windows line breaks and repeated blank lines tidied */
    private static function clean(?string $text): string
    {
        return trim((string) preg_replace("/\n{3,}/", "\n\n", str_replace("\r\n", "\n", (string) $text)));
    }
}
