<?php

namespace App\Services\Intake;

use App\Jobs\IntakeSilenceCheck;
use App\Models\AiUsageLog;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Merchant;
use App\Models\MerchantSubscription;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Models\User;
use App\Models\WaAccount;
use App\Models\WaConversation;
use App\Models\WaIntake;
use App\Models\WaMessage;
use App\Services\Alerts\AdminAlerts;
use App\Services\Intake\Ai\AiException;
use App\Services\Intake\Ai\Extraction;
use App\Services\Intake\Ai\OrderExtractor;
use App\Services\Intake\Ai\Usage;
use App\Services\Orders\OrderLines;
use App\Services\Payments\PaymentGateways;
use App\Services\WhatsApp\Pleasantries;
use App\Services\WhatsApp\PhoneNumber;
use App\Services\WhatsApp\TrackingAutoReply;
use App\Services\WhatsApp\TrackingKeywords;
use App\Services\WhatsApp\UnansweredWatcher;
use App\Services\WhatsApp\UnknownMessageReminders;
use App\Services\FeatureManager;
use App\Services\LocationService;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Order via WhatsApp chat. The bot collects products and quantities, the delivery location,
 * the name (new customers), the payment method and the day, then sends a summary to confirm.
 *
 * - Starts from the "Start order" button in Hontal, "#order" inside an admin's message from the
 *   WhatsApp Business app, or (separate switch, default off) the customer's own words.
 * - The AI only reads the chat; every reply is a fixed text, every price comes from the
 *   merchant's catalogue. Items without a price, and locations outside the delivery radius,
 *   wait for an admin (alerted) before the bot goes on.
 * - Coordinates are proposed to the customer first and saved only once confirmed.
 * - Any other reply from the WhatsApp Business app pauses the bot ("#bot" resumes, "#stop"
 *   cancels); so do a customer asking for a person, the same question unanswered after
 *   max_retries repeats, an AI failure and the monthly AI budget — each with an admin alert.
 * - Cash on delivery creates the order at once; a transfer waits for the payment-proof photo
 *   and an admin marking it paid; an online payment waits for the gateway's notification.
 * - The order is an ordinary order: notifications, tracking and alerts work as for any other.
 *   It is filed under the cashier "Chat WhatsApp" and its product lines are stored with prices.
 * - Answers go out after a natural delay (IntakeScheduler). Asked whether it is a bot, it says
 *   so; asked again, it hands the chat to the admin. Something it cannot answer gets no reply:
 *   the admins are reminded after 5 and 30 minutes until someone answers. A greeting or "mau
 *   pesan bisa?" always goes on with the order.
 * - "ada barang apa saja?", "harga telur berapa?", "galon ready?" are answered from the
 *   merchant's catalogue (prices, and stock where inventory is kept), without the model; such
 *   a question from a customer with no chat order starts one.
 * - The model sees only this chat order's own messages, never older requests, deleted messages,
 *   reactions or edits.
 * - Once the items are known the customer sees the prices and the total, then the address is
 *   asked; then the payment and the final summary.
 * - After the order the bot stays with the customer until it is delivered, failed or cancelled
 *   ("after-order mode"): rules first (status questions, thanks), the AI only when needed and at
 *   most intake_followup_ai_cap times per order. A change request (e.g. "tambah 1 kg") never
 *   changes the order: the admin is alerted and confirms. More than three hand-overs for one
 *   order, or "#stop", pause the bot in that chat; an admin reply from the WhatsApp Business app
 *   keeps it quiet for 10 minutes.
 */
class IntakeEngine
{
    /** What the bot is waiting for => how the model is told */
    private const QUESTIONS = [
        'items' => 'What would you like to order, and how many?', 'quantity' => 'How many of that product?',
        'location' => 'Please share the delivery location or type the address.', 'location_confirm' => 'Is this location right? (yes/no)',
        'saved_address' => 'Deliver to your usual address? (yes/no)', 'name' => 'Whose name is the order under?',
        'payment' => 'How would you like to pay?', 'confirm' => 'Is this order summary right? (yes/no)',
        'change' => 'What would you like to change?', 'payment_proof' => 'Please send the transfer proof photo.',
        'address_detail' => 'Please add address details: block / house number and a landmark.',
        'form' => 'Please fill in this order form: name, products and quantities, address (with a landmark), special requests (delivery day or notes).',
    ];

    private const HANDOVER_REASONS = [
        'customer_asked' => 'pelanggan minta dibantu admin', 'ai_error' => 'bot gagal membaca pesan (AI tidak bisa dihubungi)',
        'budget' => 'batas biaya AI bulan ini sudah tercapai', 'payment_link_failed' => 'link pembayaran online gagal dibuat',
        'window_closed' => 'jendela 24 jam WhatsApp sudah tertutup',
        'bot_probe' => 'pelanggan terus bertanya soal sistem / bot', 'cannot_answer' => 'pelanggan bertanya hal yang tidak bisa dijawab bot',
        'order_change' => 'pelanggan minta perubahan untuk pesanan yang sudah dibuat',
        'ai_cap' => 'batas pemakaian AI untuk pesanan ini sudah tercapai',
        'auto_pause' => 'lebih dari 3 kali diteruskan ke admin untuk pesanan ini',
        'admin_stop' => 'dihentikan admin (#stop)',
        'admin_closed' => 'ditutup admin di Hontal',
        'admin_handled' => 'admin menandai chat sudah ditangani',
    ];

    /** The longest catalogue answer, in lines */
    private const CATALOGUE_LINES = 30;

    /** After-order mode: the bot pauses in the chat after more hand-overs than this for one order */
    public const FOLLOWUP_MAX_HANDOVERS = 3;

    /** Words that make a "where is my order?" message more than a status question (the model reads it) */
    private const CHANGE_WORDS = ['tambah', 'nambah', 'ganti', 'ubah', 'batal', 'cancel', 'kurang', 'kurangi', 'jadi', 'besok', 'lusa',
                                  'alamat', 'pindah', 'gak', 'ga', 'nggak', 'tidak', 'jangan', 'sekalian'];

    // State of one processing run
    private bool $heard = false;    // the customer said something
    private bool $changed = false;  // the order details changed
    private bool $chatty = false;   // ...only small talk
    private bool $quiet = false;    // nothing to ask back (e.g. a tracking question was answered)
    private bool $ordering = false; // the customer said they want to order ("mau pesan kak")
    private bool $said = false;     // the bot already sent something
    private ?string $asked = null;  // the question already asked in this run
    /** @var list<string> what the customer asked for that is not in the catalogue, this run */
    private array $unavailable = [];
    private ?string $prefix = null; // the greeting, put in front of the first message
    private ?WaMessage $lastMessage = null; // the customer's latest text read in this run
    private int $firstNew = PHP_INT_MAX; // the first new customer message of this run

    /** @var array<int, IntakeCatalogue> */
    private array $catalogues = [];

    public function __construct(
        private readonly OrderExtractor $ai,
        private readonly IntakeLocation $location,
        private readonly IntakeMessenger $send,
        private readonly AdminAlerts $alerts,
        private readonly WhatsAppClient $client,
        private readonly IntakeScheduler $scheduler,
    ) {}

    // ───────────────────────────── Starting ─────────────────────────────

    /**
     * Opens an intake in the chat. The customer's messages of the last lookback minutes are read
     * first (with $fromMessageId: from that message on). Call process() afterwards.
     *
     * @throws IntakeException
     */
    public function start(WaConversation $conversation, string $source, ?User $by = null, ?int $fromMessageId = null): WaIntake
    {
        $merchantId = (int) $conversation->merchant_id;
        $settings = TenantWaSetting::forMerchant($merchantId);
        $account = WaAccount::withoutGlobalScope(MerchantScope::class)->find($conversation->wa_account_id);
        if (!$settings->intakes()) {
            throw new IntakeException('Order via chat is switched off for this merchant.');
        }
        if (!$account || $account->status !== 'active') {
            throw new IntakeException('The WhatsApp number is not connected.');
        }
        if ($conversation->wa_id === PhoneNumber::toWaId($settings->admin_wa_number) || $account->isOwnNumber($conversation->wa_id)) {
            throw new IntakeException('This chat is the admin number, not a customer.');
        }
        if (!$conversation->windowOpen()) {
            throw new IntakeException('The customer has not written in the last 24 hours, so WhatsApp does not allow the bot to message them first.');
        }

        return DB::transaction(function () use ($conversation, $source, $by, $fromMessageId, $merchantId, $account) {
            $active = WaIntake::withoutGlobalScope(MerchantScope::class)->where('wa_conversation_id', $conversation->id)
                ->whereNotIn('status', WaIntake::CLOSED)->lockForUpdate()->latest('id')->first();
            if ($active?->isOpen()) {
                throw new IntakeException('The bot is already taking an order in this chat.');
            }
            $inbound = WaMessage::withoutGlobalScope(MerchantScope::class)->where('wa_conversation_id', $conversation->id)->where('direction', 'inbound');
            if ($fromMessageId) {
                $from = $fromMessageId;
            } else {
                // The customer's recent messages, never from before a closed chat order or the admin's "Mark handled".
                // A handed-over one being replaced: what it read stays behind, what came since is read.
                $since = now()->subMinutes((int) config('intake.lookback_minutes', 120));
                $after = false;
                $lastClosed = WaIntake::withoutGlobalScope(MerchantScope::class)->where('wa_conversation_id', $conversation->id)->max('closed_at');
                foreach ([$lastClosed, $conversation->handled_at] as $cut) {
                    if ($cut && Carbon::parse($cut)->gte($since)) {
                        [$since, $after] = [Carbon::parse($cut), true];
                    }
                }
                $from = (clone $inbound)->where('created_at', $after ? '>' : '>=', $since)->whereNotIn('type', WaMessage::NON_CONTENT_TYPES)
                    ->when($active, fn ($q) => $q->where('id', '>', (int) $active->last_processed_message_id))->min('id');
            }
            $active?->update(['status' => 'cancelled', 'closed_at' => now()]); // a handed-over one is replaced
            // The chat's customer, or one added in Hontal since the chat began (matched by phone like the webhook)
            $customer = $conversation->customer_id
                ? Customer::withoutGlobalScope(MerchantScope::class)->find($conversation->customer_id)
                : Customer::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)
                    ->where('phone', 'like', '%' . substr($conversation->wa_id, -4))->get()
                    ->first(fn (Customer $c) => PhoneNumber::toWaId($c->phone) === $conversation->wa_id);
            if ($customer && !$conversation->customer_id) {
                $conversation->update(['customer_id' => $customer->id]);
            }

            return WaIntake::create([
                'ulid' => (string) Str::ulid(), 'merchant_id' => $merchantId, 'wa_account_id' => $account->id,
                'wa_conversation_id' => $conversation->id, 'customer_id' => $customer?->id, 'wa_id' => $conversation->wa_id,
                'status' => 'collecting', 'started_by' => $source, 'started_by_user_id' => $by?->id,
                'customer_name' => $customer?->customer_name, 'salutation' => 'kak', 'items' => [], 'retries' => [],
                'last_processed_message_id' => $from ? $from - 1 : (int) (clone $inbound)->max('id'),
            ]);
        });
    }

    /** The customer's own words may start an intake (keyword switch on): the model decides */
    public function keywordCandidate(int $messageId): void
    {
        $this->fresh();
        $message = WaMessage::withoutGlobalScope(MerchantScope::class)->find($messageId);
        $conversation = $message ? WaConversation::withoutGlobalScope(MerchantScope::class)->find($message->wa_conversation_id) : null;
        if (!$message || !$conversation || !Cache::add("wa-intake-keyword:{$messageId}", 1, now()->addDay())) {
            return; // each message is classified once
        }
        $settings = TenantWaSetting::forMerchant((int) $message->merchant_id);
        if (!$settings->intakes() || !$settings->intake_keywords_enabled || WaIntake::activeFor($conversation->id)) {
            return;
        }
        $x = $log = null;
        if (!Openers::only((string) $message->body)) { // "halo kak mau pesan" needs no model
            if ($this->overBudget((int) $message->merchant_id)) {
                return;
            }
            [$provider, $model] = $this->ai->name();
            try {
                $x = $this->ai->extract($this->input((int) $message->merchant_id, null, collect(), [(string) $message->body]));
            } catch (AiException $e) {
                $this->logUsage((int) $message->merchant_id, null, $e->usage, $provider, $model, 'classify', $e->getMessage());
                return;
            }
            $log = $this->logUsage((int) $message->merchant_id, null, $x->usage, $provider, $model, 'classify');
            if ($x->intent !== 'order') {
                return;
            }
        }
        try {
            $intake = $this->start($conversation, 'keyword', null, $message->id);
        } catch (IntakeException) {
            return;
        }
        if ($log) {
            $log->update(['wa_intake_id' => $intake->id]);
            $this->count($intake, $x->usage);
        }
        $this->scheduler->nudge($intake);
    }

    /**
     * Nobody took up a customer's message within the merchant's minutes (no "Start order", no
     * reply from the admin, not marked handled): when it greets or is about ordering, the bot
     * starts by itself and answers what the customer wrote since the admin last wrote. Anything
     * else (a complaint, a question for the shop) stays with the admin and their usual alerts.
     * Only the customer's latest message decides; an earlier one's turn has passed.
     */
    public function autoStart(int $messageId): void
    {
        $this->fresh();
        $message = WaMessage::withoutGlobalScope(MerchantScope::class)->find($messageId);
        $conversation = $message ? WaConversation::withoutGlobalScope(MerchantScope::class)->find($message->wa_conversation_id) : null;
        if (!$message || !$conversation || !Cache::add("wa-intake-auto:{$messageId}", 1, now()->addDay())) {
            return;
        }
        $settings = TenantWaSetting::forMerchant((int) $conversation->merchant_id);
        if (!$settings->intakes() || !$settings->intake_auto_start_minutes || WaIntake::activeFor($conversation->id)
            || $this->pausedInChat($conversation->id)) {
            return;
        }
        $chat = WaMessage::withoutGlobalScope(MerchantScope::class)->where('wa_conversation_id', $conversation->id);
        $latest = (int) (clone $chat)->where('direction', 'inbound')->whereNotIn('type', WaMessage::NON_CONTENT_TYPES)->max('id');
        $adminLast = (int) (clone $chat)->where('direction', 'outbound')->whereIn('event', ['app_reply', 'reply'])->max('id');
        if ($latest !== $message->id || $adminLast > $message->id
            || ($conversation->handled_at && $conversation->handled_at->gte($message->created_at))) {
            return;
        }
        // What the customer wrote since the shop last answered them (the admin, the bot or an auto-reply),
        // never what an earlier chat order already read, nor anything from before "Mark handled"
        $answered = max((int) (clone $chat)->where('direction', 'outbound')->whereIn('event', ['app_reply', 'reply', 'intake_bot', 'auto_reply'])->max('id'),
            (int) WaIntake::withoutGlobalScope(MerchantScope::class)->where('wa_conversation_id', $conversation->id)->max('last_processed_message_id'));
        $texts = (clone $chat)->where('direction', 'inbound')->where('type', 'text')->where('id', '>', $answered)
            ->where('created_at', '>=', now()->subMinutes((int) config('intake.lookback_minutes', 120)))
            ->when($conversation->handled_at, fn ($q) => $q->where('created_at', '>', $conversation->handled_at))->orderBy('id')->get()
            ->filter(fn (WaMessage $m) => Pleasantries::needsReply('text', (string) $m->body))->values();
        if ($texts->isEmpty() || !$this->aboutOrdering((int) $conversation->merchant_id, trim($texts->pluck('body')->implode("\n")))) {
            return;
        }
        try {
            $intake = $this->start($conversation, 'auto', null, (int) $texts->first()->id);
        } catch (IntakeException) {
            return;
        }
        if ((int) $settings->intake_reply_delay_max > 0) {
            $this->scheduler->nudge($intake); // "typing…", then the answer, like any delayed answer
        } else {
            $this->process($intake->id, true); // already in a queued job: answered now
        }
    }

    /** A greeting or opener, or what the model reads as an order (a question or a complaint is not) */
    private function aboutOrdering(int $merchantId, string $text): bool
    {
        if (Openers::only($text)) {
            return true;
        }
        if ($this->overBudget($merchantId)) {
            return false;
        }
        [$provider, $model] = $this->ai->name();
        try {
            $x = $this->ai->extract($this->input($merchantId, null, collect(), [$text]));
        } catch (AiException $e) {
            $this->logUsage($merchantId, null, $e->usage, $provider, $model, 'classify', $e->getMessage());
            return false;
        }
        $this->logUsage($merchantId, null, $x->usage, $provider, $model, 'classify');
        return !$x->wantsHuman && ($x->intent === 'order' || ($x->items && $x->intent !== 'question'));
    }

    // ───────────────────────────── Processing ─────────────────────────────

    /**
     * Reads the customer's new messages and answers. One run at a time per intake. Without new
     * messages a run does nothing, except the first (the greeting) or a $nudge after an admin
     * action (resume, price set, area approved), which asks the next question.
     */
    public function process(int $intakeId, bool $nudge = false): void
    {
        $lock = Cache::lock("wa-intake:{$intakeId}", 180);
        try {
            $lock->block(90);
        } catch (\Throwable) {
            return; // another run holds it and will read the new messages too
        }
        try {
            $this->run($intakeId, $nudge);
        } finally {
            $lock->release();
        }
    }

    /** The delayed answer is due (SendIntakeReply): reads everything that came in meanwhile and answers once */
    /** @param int|null $typing seconds of "typing…" before the bot's first message (delayed answers) */
    public function processDue(int $intakeId, ?int $typing = null): void
    {
        $lock = Cache::lock("wa-intake:{$intakeId}", 180);
        try {
            $lock->block(90);
        } catch (\Throwable) {
            return;
        }
        try {
            $this->send->typingFirst($typing);
            $intake = WaIntake::withoutGlobalScope(MerchantScope::class)->find($intakeId);
            if (!$intake?->reply_due_at) {
                return; // answered by another run
            }
            $nudge = (bool) $intake->reply_nudge;
            $intake->update(['reply_due_at' => null, 'reply_nudge' => false]);
            if ($intake->status === 'handed_over' && $intake->handover_reason === 'order_change') {
                $this->orderChangeReply($intake); // a change request from before after-order mode
                return;
            }
            if ($intake->status === 'completed') {
                $this->followUp($intake);
                return;
            }
            $this->run($intakeId, $nudge);
        } finally {
            $this->send->typingFirst(null);
            $lock->release();
        }
    }

    private function run(int $intakeId, bool $nudge): void
    {
        $intake = WaIntake::withoutGlobalScope(MerchantScope::class)->find($intakeId);
        if (!$intake || !$intake->isOpen()) {
            return;
        }
        if (!TenantWaSetting::forMerchant((int) $intake->merchant_id)->intakes()) {
            $intake->update(['status' => 'handed_over', 'handover_reason' => 'switched_off', 'pending_question' => null]);
            return;
        }
        $this->fresh();
        $this->prefix = WaMessage::withoutGlobalScope(MerchantScope::class)->where('wa_intake_id', $intake->id)->where('event', 'intake_bot')->exists()
            ? null : (ChatbotTexts::enabled((int) $intake->merchant_id, 'hello') ? $this->replies($intake)->hello() : ''); // replaced by the full greeting when the first question is "what to order"

        $messages = WaMessage::withoutGlobalScope(MerchantScope::class)
            ->where('wa_conversation_id', $intake->wa_conversation_id)->where('direction', 'inbound')
            ->where('id', '>', (int) $intake->last_processed_message_id)->orderBy('id')->get();
        if ($messages->isEmpty() && $this->prefix === null && !$nudge) {
            return; // nothing new (e.g. a second run for the same webhook)
        }
        // Deleted messages and the messages they deleted, reactions, edits: never read nor answered
        $revoked = $messages->map(fn (WaMessage $m) => $m->revokedWamid())->filter()->values()->all();
        $content = $messages->filter(fn (WaMessage $m) => $m->isContent() && !($m->wamid && in_array($m->wamid, $revoked, true)))->values();
        $this->firstNew = (int) ($content->min('id') ?? PHP_INT_MAX);
        if ($messages->isNotEmpty()) {
            WaMessage::withoutGlobalScope(MerchantScope::class)->whereIn('id', $messages->pluck('id'))->update(['wa_intake_id' => $intake->id]);
            $intake->update(['last_processed_message_id' => $messages->max('id')]
                + ($content->isNotEmpty() ? ['last_customer_message_at' => $content->last()->created_at ?? now()] : []));
            if ($content->isEmpty() && $this->prefix === null && !$nudge) {
                return; // nothing to answer; the silence clock goes on
            }
            $this->read($intake, $content);
        }
        if ($intake->isOpen()) {
            $this->advance($intake);
        }
        if ($this->prefix !== null && $intake->isOpen() && !$this->quiet) {
            $this->prefix = null;
            $this->say($intake, $this->replies($intake)->greeting()); // nothing else was said (and nothing left for the admin)
        }
        $this->waitForCustomer($intake);
    }

    /** @param Collection<int, WaMessage> $messages */
    private function read(WaIntake $intake, Collection $messages): void
    {
        $texts = [];
        $last = null;
        $flush = function () use (&$texts, &$last, $intake) {
            if ($texts) {
                $this->text($intake, implode("\n", $texts), $last);
                $texts = [];
            }
        };
        foreach ($messages as $m) {
            if (!$intake->isOpen()) {
                return;
            }
            $payload = $m->payload ?? [];
            switch ($m->type) {
                case 'text':
                    $texts[] = (string) $m->body;
                    $last = $m;
                    break;
                case 'button': // a template's quick-reply button
                    $texts[] = (string) ($payload['button']['text'] ?? $m->body);
                    $last = $m;
                    break;
                case 'interactive':
                    $flush();
                    $this->button($intake, $payload['interactive'] ?? []);
                    break;
                case 'location':
                    $flush();
                    $this->heard = true;
                    $loc = $payload['location'] ?? [];
                    if (isset($loc['latitude'], $loc['longitude'])) {
                        $this->candidate($intake, (float) $loc['latitude'], (float) $loc['longitude'], 'sharelock', $loc['address'] ?? $loc['name'] ?? null);
                    }
                    break;
                case 'image':
                case 'document':
                    $flush();
                    $this->media($intake, $m, $payload);
                    break;
                case 'audio':
                case 'voice':
                    $flush();
                    $this->heard = true;
                    if (ChatbotTexts::enabled((int) $intake->merchant_id, 'voice_note')) {
                        $this->say($intake, $this->replies($intake)->voiceNote());
                    } else {
                        $this->leaveForAdmin($m); // switched off: the admin listens and answers
                    }
                    $this->quiet = true;
                    break;
                default:
                    break; // stickers, reactions
            }
        }
        $flush();
    }

    private function text(WaIntake $intake, string $text, ?WaMessage $last): void
    {
        $this->heard = true;
        $this->lastMessage = $last ?? $this->lastMessage;
        $text = trim($text);
        if ($text === '') {
            return;
        }
        if ($link = $this->location->fromMapsLink($text)) {
            $this->candidate($intake, $link['latitude'], $link['longitude'], 'maps_link', null);
            $text = trim(str_replace($link['url'], '', $text));
            if ($text === '' || QuickReply::yesNo($text) !== null) {
                return;
            }
        }
        if (in_array($intake->pending_question, ['confirm', 'location_confirm', 'saved_address'], true) && ($yes = QuickReply::yesNo($text)) !== null) {
            $this->answer($intake, $yes);
            return;
        }
        if ($intake->status === 'payment_review' || ($intake->status === 'awaiting_payment' && $intake->payment_method === 'gateway')) {
            if (Pleasantries::needsReply('text', $text) && !Openers::only($text)) {
                // The total is being paid or checked: no automatic change; the admin answers
                $this->handover($intake, 'order_change', $this->replies($intake)->changeReceived(), '"' . Str::limit($text, 300) . '"');
            }
            return;
        }
        if ($this->catalogueAnswer($intake, $text, !($intake->items ?? []))) {
            return; // "ada barang apa saja?", "harga galon berapa?": from the merchant's data
        }
        if ($this->customAnswer($intake, $text)) {
            return; // "jam buka?", "bisa COD?": the owner's own questions
        }
        $text = $this->catalogueLines($intake, $text);
        if ($text === '') {
            return;
        }
        if (Openers::only($text)) {
            $this->chatty = true; // "halo kak mau pesan bisa?": the bot asks what to order (or its question again)
            $this->ordering = $this->ordering || Openers::ordering($text);
            return;
        }
        if ($intake->pending_question === 'address_detail' && ($no = QuickReply::yesNo($text)) === false) {
            $this->addressDetail($intake, null); // "gak ada": no details
            return;
        }
        $x = $this->extract($intake, [$this->withoutFormHints($intake, $text)]);
        if ($x) {
            $this->apply($intake, $x, $last, $text);
        }
    }

    private function apply(WaIntake $intake, Extraction $x, ?WaMessage $last, string $text): void
    {
        // Used for the rest of the chat. Back to "kak" only when asked in so many words: customers
        // call the shop "kak" all the time, which must not undo a "panggil bu aja".
        if ($x->salutation && $x->salutation !== $intake->salutation
            && ($x->salutation !== 'kak' || preg_match('/\b(panggil|sebut)\w*\b/iu', $text))) {
            $intake->update(['salutation' => $x->salutation]);
        }
        if ($x->asksIfBot) {
            $asked = (int) (($intake->retries ?? [])['bot_asked'] ?? 0) + 1;
            $intake->update(['retries' => ['bot_asked' => $asked] + ($intake->retries ?? [])]);
            if ($asked > 1) { // still probing about the system: a person answers (no reply; the admins are reminded)
                $this->handover($intake, 'bot_probe', false, null, false);
                if ($last) {
                    $this->leaveForAdmin($last);
                }
                return;
            }
            $disclose = ChatbotTexts::enabled((int) $intake->merchant_id, 'bot_disclosure');
            if ($disclose) {
                $this->say($intake, $this->replies($intake)->botDisclosure());
            } elseif ($last) {
                $this->leaveForAdmin($last); // switched off: the admin answers it themselves
            }
            if ($x->intent !== 'order' && !$x->items) {
                if (!$disclose) {
                    $this->quiet = true;
                    return;
                }
                $this->chatty = true;
            }
        }
        if ($x->wantsHuman) {
            $this->handover($intake, 'customer_asked');
            return;
        }
        if ($x->intent === 'order') {
            $this->ordering = true;
        }
        switch ($x->intent) {
            case 'cancel':
                $this->cancel($intake, true);
                return;
            case 'tracking':
                $this->tracking($intake, $last);
                if (!$x->items && !$x->addressText) {
                    $this->quiet = true;
                    return;
                }
                break;
            case 'question':
                // Only a clear question for the shop, with nothing to order in it, goes to the admin: no reply,
                // the admins are reminded; the bot goes on with the order on the next message.
                // "mau pesan bisa?" or an unsure reading: the bot goes on and asks what to order.
                if (!$x->asksIfBot && $x->shopMustAnswer && !$this->hasOrderDetails($x) && !Openers::only($text)) {
                    if ($last) {
                        $this->leaveForAdmin($last);
                    }
                    $this->quiet = true;
                    return;
                }
                $this->chatty = true;
                break;
            case 'smalltalk':
                $this->chatty = true;
                break;
        }

        if ($intake->pending_question === 'address_detail') {
            $detail = $x->addressText ?? (!$x->items && !$x->paymentMethod && !$x->deliveryDate && !$x->customerName
                && in_array($x->intent, ['order', 'other'], true) ? Str::limit($text, 300, '') : null);
            $x = new Extraction(...(['addressText' => null] + $this->extractionArgs($x)));
            $this->addressDetail($intake, $detail);
        }
        $changed = $this->applyFields($intake, $x);
        $yesNo = in_array($intake->pending_question, ['confirm', 'location_confirm', 'saved_address'], true);
        if ($x->intent === 'confirm' && $yesNo && !$changed) {
            $this->answer($intake, true);
        } elseif ($x->intent === 'reject' && $yesNo && !$changed) {
            $this->answer($intake, false);
        }
    }

    /** Applies what the model read; true when the order itself changed (not just notes) */
    private function applyFields(WaIntake $intake, Extraction $x): bool
    {
        $changed = false;
        if ($x->items || ($x->replaceItems && $intake->items)) {
            $changed = $this->applyItems($intake, $x->items, $x->replaceItems);
            if ($this->unavailable) {
                $this->notAvailable($intake);
            }
        }
        if ($x->customerName && $x->customerName !== $intake->customer_name) {
            $intake->update(['customer_name' => Str::limit($x->customerName, 100, '')]);
            $changed = true;
        }
        if ($x->addressText) {
            $this->typedAddress($intake, $x->addressText);
            $changed = true;
        }
        $tz = $this->tz($intake);
        if ($x->deliveryDate && IntakeSchedule::acceptable($x->deliveryDate, $tz) && $x->deliveryDate !== $intake->delivery_date?->format('Y-m-d')) {
            $intake->update(['delivery_date' => $x->deliveryDate, 'delivery_date_requested' => true]);
            $changed = true;
        }
        if ($x->paymentMethod) {
            $method = $x->paymentMethod === 'qris' ? 'gateway' : $x->paymentMethod;
            $methods = TenantWaSetting::forMerchant((int) $intake->merchant_id)->intakePaymentMethods();
            if (!in_array($method, $methods, true)) {
                $this->say($intake, $this->replies($intake)->paymentNotAvailable($methods));
            } elseif ($method !== $intake->payment_method) {
                $intake->update(['payment_method' => $method]);
                $changed = true;
            }
        }
        if ($x->notes && !str_contains(mb_strtolower((string) $intake->notes), mb_strtolower($x->notes))) {
            $intake->update(['notes' => Str::limit(trim(($intake->notes ? $intake->notes . '; ' : '') . $x->notes), 500, '')]);
        }
        if ($changed) {
            $this->changed = true;
        }
        return $changed;
    }

    private function applyItems(WaIntake $intake, array $items, bool $replace): bool
    {
        $catalogue = $this->catalogue($intake);
        $list = $replace ? [] : array_values($intake->items ?? []);
        $changed = $replace && !empty($intake->items);

        foreach ($items as $it) {
            $entry = $catalogue->find($it['catalogue_id']); // an id outside the merchant's catalogue counts as unknown
            $qty = $it['quantity'];
            if ($qty !== null && ($qty <= 0 || $qty > 1000)) {
                $qty = null; // asked again
            }
            $i = $this->findItem($list, $entry, $it['text']);
            if ($it['action'] === 'remove') {
                if ($i !== null) {
                    array_splice($list, $i, 1);
                    $changed = true;
                }
                continue;
            }
            if ($i !== null) {
                if ($qty !== null && (float) $list[$i]['quantity'] !== $qty) {
                    $list[$i]['quantity'] = $qty;
                    $changed = true;
                }
                continue;
            }
            if (!$entry && !$catalogue->isEmpty()) {
                // Not sold here: never added, never asked a quantity or sent to the admin for a price
                // (that would read as "available"); the customer is told and sees what there is
                $this->unavailable[] = Str::limit(trim((string) $it['text']), 40, '');
                continue;
            }
            $priced = $entry && $entry['price'] > 0;
            $list[] = [
                'catalogue_id' => $entry['id'] ?? null, 'product_id' => $entry['product_id'] ?? null,
                'name' => $entry ? $entry['name'] : self::label($it['text'], $it['unit']), 'text' => Str::limit($it['text'], 100, ''),
                'unit' => $entry['unit'] ?? $it['unit'], 'quantity' => $qty,
                'unit_price' => $priced ? $entry['price'] : null, 'price_source' => $priced ? 'catalogue' : null,
            ];
            $changed = true;
        }
        $intake->update(['items' => array_values($list)]);
        return $changed;
    }

    /**
     * "Sate" where the shop has no sate: "Maaf kak, Sate belum tersedia", the products it has, and (when nothing is
     * ordered yet) what to order; otherwise the bot goes on with its next question.
     */
    private function notAvailable(WaIntake $intake): void
    {
        $names = array_values(array_unique(array_filter($this->unavailable)));
        $this->unavailable = [];
        if (!$names) {
            return;
        }
        $r = $this->replies($intake);
        $entries = $this->catalogue($intake)->entries();
        $lines = array_map(fn (array $e) => "• {$e['name']} — " . IntakeReplies::rupiah($e['price']), array_slice($entries, 0, self::CATALOGUE_LINES));
        $answer = $r->notAvailable(implode(', ', $names)) . "\n\n" . $r->catalogue(CatalogueQuestions::LIST, $lines, max(0, count($entries) - self::CATALOGUE_LINES));
        if (!($intake->items ?? []) && $intake->isOpen()) {
            $intake->update(['pending_question' => 'items', 'status' => 'collecting']);
            $this->asked = 'items';
            $this->say($intake, ChatbotTexts::enabled((int) $intake->merchant_id, 'ask_which') ? $answer . "\n\n" . $r->askWhich() : $answer);
            return;
        }
        $this->say($intake, $answer);
    }

    private function findItem(array $list, ?array $entry, string $text): ?int
    {
        $norm = fn ($s) => trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower((string) $s)));
        foreach ($list as $i => $item) {
            if ($entry && $item['catalogue_id'] === $entry['id']) {
                return $i;
            }
            if (!$entry && $item['catalogue_id'] === null) {
                $a = $norm($item['text'] ?? $item['name']);
                $b = $norm($text);
                if ($a === $b || (mb_strlen($b) >= 3 && (str_contains($a, $b) || str_contains($b, $a)))) {
                    return $i;
                }
            }
        }
        return null;
    }

    // ───────────────────────────── Location ─────────────────────────────

    /** A written address next to a shared pin is a correction, not a new location, up to this far (km) */
    private const NOTE_NEAR_KM = 0.5;
    /** … when the written address could only be placed roughly (a street or an area) */
    private const NOTE_NEAR_ROUGH_KM = 1.0;

    private function typedAddress(WaIntake $intake, string $text): void
    {
        $note = Str::limit($text, 500, '');
        // A pin the customer gave (sharelock, maps link, saved address) before writing this address
        $pin = $intake->latitude !== null && in_array($intake->location_source, ['sharelock', 'maps_link', 'saved'], true)
            ? [(float) $intake->latitude, (float) $intake->longitude] : null;
        $intake->update(['address_detail' => $note]); // the customer's words: house number, block, landmark
        $geo = $this->location->geocode($text, (int) $intake->merchant_id);
        if ($pin) {
            // "bukan kak, alamatnya Wangsa Kencana no 5": near the pin, the pin stays and the words are the driver's
            // note; far from it, the written address is proposed instead (with the note); not on the map, asked once
            $km = $geo ? LocationService::distance($pin[0], $pin[1], $geo['latitude'], $geo['longitude']) : null;
            $r = $this->replies($intake);
            if ($km !== null && $km <= ($geo['precise'] ? self::NOTE_NEAR_KM : self::NOTE_NEAR_ROUGH_KM)) {
                $this->confirmLocation($intake);
                $this->say($intake, $r->pinWithNote($note));
                return;
            }
            if (!$geo || !$geo['precise']) {
                $intake->update(['location_confirmed_at' => null, 'pending_question' => 'location_confirm']);
                $this->changed = true;
                $this->buttons($intake, $r->confirmPinNote($note), ['loc:yes' => 'Sesuai', 'loc:no' => 'Bukan, kirim lokasi']);
                $this->asked = 'location_confirm';
                return;
            }
            $this->candidate($intake, $geo['latitude'], $geo['longitude'], 'geocoded', $geo['address'], $note);
            return;
        }
        if ($geo && $geo['precise']) {
            $this->candidate($intake, $geo['latitude'], $geo['longitude'], 'geocoded', $geo['address']);
            return;
        }
        // Too vague to trust: ask for the pin instead
        $intake->update(['latitude' => null, 'longitude' => null, 'location_source' => null, 'location_confirmed_at' => null, 'pending_question' => 'location']);
        $this->send->locationRequest($intake, $this->withPrefix($this->withBreakdown($intake, $this->replies($intake)->vagueAddress())));
        $this->asked = 'location';
    }

    /** A proposed location: shown back to the customer, saved only when they confirm it */
    private function candidate(WaIntake $intake, float $lat, float $lng, string $source, ?string $label, ?string $note = null): void
    {
        $this->changed = true;
        if ($source !== 'geocoded') {
            $label = $this->location->reverse($lat, $lng) ?? $label ?? sprintf('%.5f, %.5f', $lat, $lng);
        }
        $intake->update([
            'latitude' => $lat, 'longitude' => $lng, 'location_source' => $source, 'location_confirmed_at' => null,
            'distance_km' => null, 'out_of_area' => false, 'area_approved_at' => null, 'pending_question' => 'location_confirm',
            'address' => Str::limit((string) $label, 500, ''), // the map address
        ]);
        $r = $this->replies($intake);
        if ($source === 'geocoded') {
            if ($breakdown = $this->breakdown($intake)) {
                $this->say($intake, $breakdown);
            }
            $this->said = true;
            $this->send->pin($intake, $lat, $lng, (string) $label);
            $this->buttons($intake, $r->confirmPin() . ($note ? "\n" . $r->addressNote($note) : ''), ['loc:yes' => 'Sesuai', 'loc:no' => 'Bukan, kirim lokasi']);
        } else {
            $this->buttons($intake, $this->withBreakdown($intake, $r->confirmShared((string) $label)), ['loc:yes' => 'Benar', 'loc:no' => 'Bukan']);
        }
        $this->asked = 'location_confirm';
    }

    private function confirmLocation(WaIntake $intake): void
    {
        $area = IntakeLocation::serviceArea((int) $intake->merchant_id, (float) $intake->latitude, (float) $intake->longitude);
        $intake->update([
            'location_confirmed_at' => now(), 'distance_km' => $area['km'], 'out_of_area' => !$area['inside'], 'pending_question' => null,
        ]);
        $this->changed = true;
    }

    // ───────────────────────────── Answers ─────────────────────────────

    /** The details after a shared location (asked once); null when the customer has none */
    private function addressDetail(WaIntake $intake, ?string $detail): void
    {
        $intake->update(['address_detail' => $detail ? Str::limit($detail, 500, '') : $intake->address_detail, 'pending_question' => null,
                         'retries' => ['detail_asked' => 1] + ($intake->retries ?? [])]);
        $this->changed = true;
    }

    /** A yes/no to the question the bot is waiting on */
    private function answer(WaIntake $intake, bool $yes): void
    {
        $this->heard = true;
        $r = $this->replies($intake);
        switch ($intake->pending_question) {
            case 'location_confirm':
                if ($yes && $intake->latitude !== null) {
                    $this->confirmLocation($intake);
                } else {
                    $intake->update(['latitude' => null, 'longitude' => null, 'location_source' => null, 'pending_question' => 'location']);
                    $this->send->locationRequest($intake, $this->withPrefix($this->withBreakdown($intake, $r->askLocation())));
                    $this->asked = 'location';
                    $this->changed = true;
                }
                return;
            case 'saved_address':
                $customer = $this->customer($intake);
                if ($yes && $customer?->default_latitude) {
                    $intake->update(['address' => $customer->default_address, 'latitude' => $customer->default_latitude,
                                     'longitude' => $customer->default_longitude, 'location_source' => 'saved']);
                    $this->confirmLocation($intake);
                } else {
                    $intake->update(['retries' => ['saved_offer' => 'declined'] + ($intake->retries ?? []), 'pending_question' => null]);
                    $this->changed = true;
                }
                return;
            case 'confirm':
                if ($yes) {
                    $this->finalize($intake);
                } else {
                    $intake->update(['status' => 'collecting', 'pending_question' => 'change']);
                    $this->say($intake, $r->askChange());
                    $this->asked = 'change';
                }
                return;
        }
    }

    /** A reply button: "<question>:<value>"; a button of an older question is ignored */
    private function button(WaIntake $intake, array $interactive): void
    {
        $this->heard = true;
        $id = (string) ($interactive['button_reply']['id'] ?? $interactive['list_reply']['id'] ?? '');
        [$question, $value] = array_pad(explode(':', $id, 2), 2, '');
        if ($question === 'pay') {
            $methods = TenantWaSetting::forMerchant((int) $intake->merchant_id)->intakePaymentMethods();
            if (in_array($value, $methods, true) && in_array($intake->status, ['collecting', 'awaiting_confirmation'], true)) {
                $intake->update(['payment_method' => $value, 'pending_question' => null]);
                $this->changed = true;
            }
            return;
        }
        $expected = ['loc' => 'location_confirm', 'saved' => 'saved_address', 'confirm' => 'confirm'][$question] ?? null;
        if ($expected !== null && $expected === $intake->pending_question) {
            $this->answer($intake, $value === 'yes');
        }
    }

    private function media(WaIntake $intake, WaMessage $m, array $payload): void
    {
        $this->heard = true;
        if ($intake->status === 'awaiting_payment' && $intake->payment_method === 'transfer') {
            $this->paymentProof($intake, $m, $payload);
            return;
        }
        if ($intake->status === 'payment_review') {
            return; // another photo while the admin checks: advance() says it is being checked
        }
        $caption = trim((string) ($payload[$m->type]['caption'] ?? ''));
        if ($caption !== '') {
            $this->text($intake, $caption, $m);
            return;
        }
        $this->leaveForAdmin($m); // a photo without words: the admin looks at it
        $this->quiet = true;
    }

    private function paymentProof(WaIntake $intake, WaMessage $m, array $payload): void
    {
        $path = null;
        $mediaId = $payload[$m->type]['id'] ?? null;
        $account = WaAccount::withoutGlobalScope(MerchantScope::class)->find($intake->wa_account_id);
        if ($mediaId && $account) {
            try {
                $file = $this->client->downloadMedia($account, (string) $mediaId);
                $ext = match (true) {
                    str_contains($file['mime'], 'png') => 'png', str_contains($file['mime'], 'pdf') => 'pdf',
                    str_contains($file['mime'], 'webp') => 'webp', default => 'jpg',
                };
                $path = "intakes/{$intake->merchant_id}/{$intake->ulid}/proof-{$m->id}.{$ext}";
                Storage::disk(config('intake.proof_disk', 'local'))->put($path, $file['body']);
            } catch (\Throwable $e) {
                Log::warning('[WA INTAKE] payment proof download failed', ['intake_id' => $intake->id, 'error' => $e->getMessage()]);
                $path = null;
            }
        }
        $intake->update(['status' => 'payment_review', 'payment_proof_path' => $path, 'payment_proof_message_id' => $m->id, 'pending_question' => null]);
        if (ChatbotTexts::enabled((int) $intake->merchant_id, 'proof_received')) {
            $this->say($intake, $this->replies($intake)->proofReceived());
        }
        $this->alert($intake, 'intake_payment', 'Bukti transfer perlu dicek',
            'bukti transfer ' . IntakeReplies::rupiah((float) $intake->total) . ' sudah dikirim. Cek lalu tandai lunas agar pesanan dibuat'
            . ($path ? '.' : ' (foto tidak bisa diunduh, lihat di WhatsApp).'));
    }

    private function tracking(WaIntake $intake, ?WaMessage $m): void
    {
        $account = WaAccount::withoutGlobalScope(MerchantScope::class)->find($intake->wa_account_id);
        $conversation = $intake->conversation()->withoutGlobalScopes()->first();
        if (!$m || !$account || !$conversation) {
            return;
        }
        $reply = app(TrackingAutoReply::class)->handle($account, $conversation, $m, Carbon::parse($m->created_at));
        if (!$reply && !$m->fresh()->attention_reason) { // not answered and not flagged by the auto-reply either: the admin answers
            $this->leaveForAdmin($m);
        }
    }

    // ───────────────────────────── Next step ─────────────────────────────

    private function advance(WaIntake $intake): void
    {
        if ($this->quiet) {
            return;
        }
        $r = $this->replies($intake);
        if ($this->changed && in_array($intake->status, ['awaiting_confirmation', 'awaiting_payment'], true)) {
            $intake->update(['status' => 'collecting', 'payment_url' => null]); // a new summary follows
        }
        if ($intake->status === 'payment_review') {
            if ($this->heard && !$this->said) {
                $this->hold($intake);
            }
            return;
        }
        if ($intake->status === 'awaiting_payment') {
            if ($this->heard && !$this->said) {
                $this->say($intake, $intake->payment_method === 'transfer'
                    ? $r->askProof() : $r->paymentLink((float) $intake->total, (string) $intake->payment_url));
            }
            return;
        }

        $step = $this->nextStep($intake);
        if ($step === $this->asked || ($this->asked !== null && $step === 'location_confirm')) {
            return;
        }
        if (!$this->heard && $step === $intake->pending_question) {
            return; // already asked and the customer has not answered yet (e.g. a repeated nudge)
        }
        if ($this->heard && !$this->changed && !$this->chatty && $step === $intake->pending_question) {
            $retries = $intake->retries ?? [];
            $retries[$step] = ($retries[$step] ?? 0) + 1;
            $intake->update(['retries' => $retries]);
            if ($retries[$step] > (int) config('intake.max_retries', 2)) {
                $this->handover($intake, "no_answer_{$step}");
                return;
            }
        }
        $this->ask($intake, $step);
    }

    private function nextStep(WaIntake $intake): string
    {
        $items = $intake->items ?? [];
        if (!$items) {
            return 'items';
        }
        foreach ($items as $it) {
            if ($it['quantity'] === null) {
                return 'quantity';
            }
        }
        // A location the customer already sent is confirmed first; otherwise every price is known
        // before the address is asked, so the customer sees the total first
        if (!$intake->location_confirmed_at && $intake->latitude !== null && $intake->pending_question === 'location_confirm') {
            return 'location_confirm';
        }
        foreach ($items as $it) {
            if ($it['unit_price'] === null) {
                return 'price';
            }
        }
        if (!$intake->location_confirmed_at) {
            $customer = $this->customer($intake);
            if ($customer?->default_latitude && $customer->default_address && ($intake->retries['saved_offer'] ?? null) !== 'declined') {
                return 'saved_address';
            }
            return 'location';
        }
        if ($intake->out_of_area && !$intake->area_approved_at) {
            return 'area';
        }
        if (in_array($intake->location_source, ['sharelock', 'maps_link'], true) && !$intake->address_detail
            && empty(($intake->retries ?? [])['detail_asked']) && ChatbotTexts::enabled((int) $intake->merchant_id, 'ask_address_detail')) {
            return 'address_detail';
        }
        if (!$intake->customer_id && !$intake->customer_name) {
            return 'name';
        }
        if (!$intake->payment_method) {
            $methods = TenantWaSetting::forMerchant((int) $intake->merchant_id)->intakePaymentMethods();
            if (count($methods) > 1) {
                return 'payment';
            }
            $intake->update(['payment_method' => $methods[0]]);
        }
        return 'confirm';
    }

    private function ask(WaIntake $intake, string $step): void
    {
        $r = $this->replies($intake);
        if (!in_array($step, ['area', 'price'], true)) {
            $intake->update(['pending_question' => $step, 'status' => $step === 'confirm' ? 'awaiting_confirmation' : 'collecting', 'admin_reason' => null]);
        }
        $this->asked = $step;
        switch ($step) {
            case 'items':
                if ($this->orderForm($intake)) { // a first-time customer who wants to order: everything at once
                    $this->prefix = null;
                    $intake->update(['retries' => ['form' => 1] + ($intake->retries ?? [])]);
                    $this->say($intake, $r->orderForm());
                } elseif ($this->prefix !== null) { // the first message: the merchant's greeting asks what to order
                    $this->prefix = null;
                    $this->say($intake, $r->greeting());
                } else {
                    $this->say($intake, $r->askItems());
                }
                break;
            case 'quantity':
                $item = collect($intake->items)->first(fn ($it) => $it['quantity'] === null);
                $this->say($intake, $r->askQuantity($item['name']));
                break;
            case 'location_confirm':
                $this->buttons($intake, $r->confirmShared((string) $intake->address), ['loc:yes' => 'Benar', 'loc:no' => 'Bukan']);
                break;
            case 'saved_address': // the prices first, the usual-address buttons in the same message
                $this->buttons($intake, $this->withBreakdown($intake, $r->askSavedAddress((string) $this->customer($intake)->default_address)),
                    ['saved:yes' => 'Ya, alamat ini', 'saved:no' => 'Alamat lain']);
                break;
            case 'location':
                $this->send->locationRequest($intake, $this->withPrefix($this->withBreakdown($intake, $r->askLocation())));
                break;
            case 'address_detail':
                $intake->update(['retries' => ['detail_asked' => 1] + ($intake->retries ?? [])]); // asked once
                $this->say($intake, $r->askAddressDetail());
                break;
            case 'name':
                $this->say($intake, $r->askName());
                break;
            case 'payment':
                $methods = TenantWaSetting::forMerchant((int) $intake->merchant_id)->intakePaymentMethods();
                $labels = ['cod' => 'Bayar di tempat', 'transfer' => 'Transfer bank', 'gateway' => 'QRIS / e-wallet'];
                $this->buttons($intake, $r->askPayment(), collect($methods)->mapWithKeys(fn ($m) => ["pay:{$m}" => $labels[$m]])->all());
                break;
            case 'area':
            case 'price':
                $this->waitForAdmin($intake, $step);
                break;
            case 'confirm':
                $this->summary($intake);
                break;
        }
    }

    /**
     * The admin decides. A location outside the radius: the customer is told. An item with no
     * catalogue price (not in the products, or the model was unsure): no reply; the admins get an
     * alert now and the 5- and 30-minute reminders, and the bot carries on by itself once the
     * admin prices it (or the customer changes the order to products it knows).
     */
    private function waitForAdmin(WaIntake $intake, string $reason): void
    {
        if ($intake->status === 'awaiting_admin' && $intake->admin_reason === $reason) {
            if ($reason === 'price') {
                $this->quiet = true; // still with the admin: nothing to say
            } elseif ($this->heard && !$this->said) {
                $this->hold($intake);
            }
            return;
        }
        $intake->update(['status' => 'awaiting_admin', 'admin_reason' => $reason, 'pending_question' => null]);
        $r = $this->replies($intake);
        if ($reason === 'area') {
            $area = IntakeLocation::serviceArea((int) $intake->merchant_id, (float) $intake->latitude, (float) $intake->longitude);
            $this->say($intake, $r->outOfArea((float) $intake->distance_km));
            $this->alert($intake, 'intake_area', 'Lokasi pengantaran di luar area',
                'lokasi ' . number_format((float) $intake->distance_km, 1, ',', '.') . " km dari depot/cabang terdekat (radius {$area['radius']} km): {$intake->address}. Setujui atau batalkan di Pesanan Chat.");
            return;
        }
        $names = collect($intake->items)->filter(fn ($it) => $it['unit_price'] === null)->pluck('name')->all();
        $this->quiet = true;
        if ($this->lastMessage) {
            $this->leaveForAdmin($this->lastMessage);
        }
        $this->alert($intake, 'intake_price', 'Harga barang belum ada',
            'belum ada harga untuk: ' . implode(', ', $names) . '. Bot belum membalas pelanggan: isi harganya di Pesanan Chat (bot lanjut sendiri), atau balas langsung lalu tandai sudah ditangani (bot berhenti untuk pesanan ini).');
    }

    /**
     * The order form (merchant switch, off by default): for a customer Hontal has no address for
     * yet, once per chat order, when they said they want to order (or the admin started the
     * order). Their filled-in form is read in one go; the bot then confirms the location and
     * asks only what is still missing, as usual. A known customer gets the usual questions.
     */
    private function orderForm(WaIntake $intake): bool
    {
        if (!ChatbotTexts::enabled((int) $intake->merchant_id, 'order_form')
            || !empty(($intake->retries ?? [])['form']) || ($intake->items ?? [])) {
            return false;
        }
        $customer = $this->customer($intake);
        if ($customer?->default_latitude && $customer->default_address) {
            return false; // a repeat customer: the usual questions, the saved address offered
        }
        return $this->ordering || in_array($intake->started_by, ['button', 'admin_command'], true);
    }

    /**
     * A customer who copied the order form keeps its hints, e.g. "(dikirim besok / ...)": those are
     * the shop's words, not a request (the model would read "besok" as the delivery day). Every
     * bracketed hint of the merchant's form is taken out before the model reads the reply.
     */
    private function withoutFormHints(WaIntake $intake, string $text): string
    {
        if (empty(($intake->retries ?? [])['form'])) {
            return $text;
        }
        preg_match_all('/\([^()]{3,}\)/u', ChatbotTexts::template((int) $intake->merchant_id, 'order_form'), $m);
        return trim(str_replace($m[0], '', $text));
    }

    /** "Still being checked", at most every 15 minutes */
    private function hold(WaIntake $intake): void
    {
        if (ChatbotTexts::enabled((int) $intake->merchant_id, 'still_waiting') && Cache::add("wa-intake-hold:{$intake->id}", 1, now()->addMinutes(15))) {
            $this->say($intake, $this->replies($intake)->stillWaiting());
        }
    }

    private function summary(WaIntake $intake): void
    {
        $tz = $this->tz($intake);
        if (!$intake->delivery_date) {
            $intake->update(['delivery_date' => IntakeSchedule::nextDeliveryDay((int) $intake->merchant_id, $tz)->toDateString()]);
        }
        [$lines, $total] = $this->priceLines($intake);
        $lines = array_map(fn ($l) => "• {$l}", $lines);
        $intake->update(['total' => $total, 'status' => 'awaiting_confirmation', 'pending_question' => 'confirm']);
        $r = $this->replies($intake);
        $this->buttons($intake, $r->summary(
            $lines, $total, (string) $intake->address, $intake->address_detail, IntakeSchedule::label($intake->delivery_date, $tz),
            IntakeReplies::PAYMENT_LABELS[$intake->payment_method ?? 'cod'], $intake->notes,
            $intake->customer_id ? null : $intake->customer_name,
        ), ['confirm:yes' => 'Ya, pesan', 'confirm:no' => 'Ubah']);
    }

    /** "Name × qty — Rp line" for every item, and the total */
    private function priceLines(WaIntake $intake): array
    {
        $lines = [];
        $total = 0.0;
        foreach ($intake->items ?? [] as $it) {
            $line = round((float) $it['unit_price'] * (float) $it['quantity'], 2);
            $total += $line;
            $lines[] = "{$it['name']} × " . self::qty((float) $it['quantity']) . ' — ' . IntakeReplies::rupiah($line);
        }
        return [$lines, $total];
    }

    /**
     * The prices and the total, once before the address is asked (again when the items change);
     * null when every item is not priced yet, the address is settled, or it was shown already.
     */
    private function breakdown(WaIntake $intake): ?string
    {
        $items = $intake->items ?? [];
        if (!$items || $intake->location_confirmed_at
            || collect($items)->contains(fn ($it) => $it['quantity'] === null || $it['unit_price'] === null)) {
            return null;
        }
        [$lines, $total] = $this->priceLines($intake);
        $key = md5(json_encode([$lines, $total]));
        if ((($intake->retries ?? [])['breakdown'] ?? null) === $key) {
            return null;
        }
        $intake->update(['retries' => ['breakdown' => $key] + ($intake->retries ?? [])]);
        return $this->replies($intake)->breakdown(count($lines) > 1 ? array_map(fn ($l) => "• {$l}", $lines) : $lines, $total);
    }

    private function withBreakdown(WaIntake $intake, string $text): string
    {
        $breakdown = $this->breakdown($intake);
        return $breakdown ? "{$breakdown}\n\n{$text}" : $text;
    }

    // ───────────────────────────── Closing ─────────────────────────────

    private function finalize(WaIntake $intake): void
    {
        $r = $this->replies($intake);
        $settings = TenantWaSetting::forMerchant((int) $intake->merchant_id);
        $method = $intake->payment_method ?? 'cod';
        if ($method === 'cod') {
            $this->complete($intake);
            return;
        }
        if ($method === 'transfer') {
            $intake->update(['status' => 'awaiting_payment', 'pending_question' => 'payment_proof']);
            $this->say($intake, $r->transferInstructions((float) $intake->total, (string) $settings->intake_bank_details));
            $this->asked = 'payment_proof';
            return;
        }
        try {
            $gateway = PaymentGateways::for($settings) ?? throw new \RuntimeException('No payment gateway is switched on.');
            $link = $gateway->createPayment($intake, $settings);
            $intake->update(['status' => 'awaiting_payment', 'pending_question' => 'payment_link', 'payment_url' => $link['url'], 'payment_reference' => $link['reference']]);
            $this->say($intake, $r->paymentLink((float) $intake->total, $link['url']));
            $this->asked = 'payment_link';
        } catch (\Throwable $e) {
            Log::warning('[WA INTAKE] payment link failed', ['intake_id' => $intake->id, 'error' => $e->getMessage()]);
            $this->handover($intake, 'payment_link_failed');
        }
    }

    /** Creates the order and tells the customer */
    private function complete(WaIntake $intake, ?User $actor = null): DeliveryOrder
    {
        $order = $this->createOrder($intake, $actor);
        $tz = $this->tz($intake);
        $this->say($intake, $this->replies($intake)->orderCreated(
            (string) $order->order_number, IntakeSchedule::label($intake->delivery_date, $tz), (float) $intake->total, (string) $intake->payment_method,
        ));
        return $order;
    }

    private function createOrder(WaIntake $intake, ?User $actor): DeliveryOrder
    {
        return DB::transaction(function () use ($intake, $actor) {
            $intake->refresh();
            if ($intake->order_id && ($existing = DeliveryOrder::withoutGlobalScope(MerchantScope::class)->find($intake->order_id))) {
                return $existing;
            }
            $merchantId = (int) $intake->merchant_id;
            $customer = $this->saveCustomer($intake);
            $items = collect($intake->items)->map(fn ($it) => ['name' => $it['name'], 'quantity' => (float) $it['quantity']])->all();

            $order = DeliveryOrder::create([
                'ulid' => (string) Str::ulid(), 'order_number' => $this->orderNumber($merchantId), 'merchant_id' => $merchantId,
                'customer_id' => $customer->id, 'customer_name' => $intake->customer_name ?: $customer->customer_name,
                'customer_phone' => $customer->phone ?: self::localPhone($intake->wa_id),
                'items' => $items, 'product_name' => collect($items)->map(fn ($it) => $it['name'] . ' x' . self::qty($it['quantity']))->implode(', '),
                'order_value' => $intake->total, 'delivery_address' => $intake->address ?: ($intake->address_detail ?: '-'),
                'address_detail' => $intake->address_detail,
                'delivery_latitude' => $intake->latitude, 'delivery_longitude' => $intake->longitude,
                'delivery_notes' => trim('Pesanan via WhatsApp. ' . ($intake->notes ?? '')),
                'cashier_name' => config('intake.cashier_name', 'Chat WhatsApp'),
                'requested_delivery_date' => $intake->delivery_date?->format('Y-m-d') ?? today()->toDateString(),
                'requested_delivery_start' => now()->format('H:i'),
                'payment_method' => ['cod' => 'cash', 'transfer' => 'transfer', 'gateway' => 'qris'][$intake->payment_method ?? 'cod'],
                'status' => 'pending', 'order_created_at' => now(), 'created_by' => $actor?->id ?? $intake->started_by_user_id,
            ]);

            OrderLines::write($order, collect($intake->items)->map(fn ($it) => [
                'name' => $it['catalogue_id'] ? ($this->catalogue($intake)->find($it['catalogue_id'])['product'] ?? $it['name']) : self::bareName($it['name']),
                'unit' => $it['unit'], 'quantity' => (float) $it['quantity'], 'unit_price' => (float) $it['unit_price'],
                'product_id' => $it['product_id'] ?? null, 'product_unit_id' => $it['catalogue_id'] ?? null,
            ])->all(), 'chat');

            // Same delivery credit usage as an order made in Hontal
            $subscription = MerchantSubscription::where('merchant_id', $merchantId)->whereIn('status', ['active', 'trial'])->latest()->first();
            if ($subscription && $subscription->plan?->delivery_limit !== null) {
                $subscription->increment('credits_used');
            }

            $intake->update(['order_id' => $order->id, 'customer_id' => $customer->id, 'status' => 'completed',
                             'completed_at' => now(), 'closed_at' => now(), 'pending_question' => null, 'waiting_since' => null]);
            WaMessage::withoutGlobalScope(MerchantScope::class)->where('wa_intake_id', $intake->id)->whereNull('order_id')->update(['order_id' => $order->id]);
            return $order;
        });
    }

    /** The customer: created on the first order; a confirmed location fills in a customer that has none */
    private function saveCustomer(WaIntake $intake): Customer
    {
        $source = ['sharelock' => 'manual_pin', 'maps_link' => 'google_maps_link', 'geocoded' => 'address_geocoding'][$intake->location_source] ?? null;
        $customer = $this->customer($intake);
        if (!$customer) {
            $conversation = WaConversation::withoutGlobalScope(MerchantScope::class)->find($intake->wa_conversation_id);
            $customer = Customer::create([
                'ulid' => (string) Str::ulid(), 'merchant_id' => $intake->merchant_id,
                'customer_name' => $intake->customer_name ?: ($conversation?->profile_name ?: 'Pelanggan WhatsApp'),
                'phone' => self::localPhone($intake->wa_id), 'default_address' => $this->fullAddress($intake),
                'default_latitude' => $intake->latitude, 'default_longitude' => $intake->longitude,
                'location_source' => $source ?? 'unknown', 'location_last_verified_at' => $intake->location_confirmed_at, 'is_active' => true,
            ]);
            $conversation?->update(['customer_id' => $customer->id]);
        } elseif (!$customer->default_latitude && $intake->location_confirmed_at && $source) {
            $customer->update([
                'default_address' => $customer->default_address ?: $this->fullAddress($intake), 'default_latitude' => $intake->latitude,
                'default_longitude' => $intake->longitude, 'location_source' => $source, 'location_last_verified_at' => now(),
            ]);
        }
        return $customer;
    }

    /** Same numbering and cache key as orders made in Hontal, so the sequences never collide */
    private function orderNumber(int $merchantId): string
    {
        $today = now()->format('Ymd');
        $cacheKey = "order_seq:{$merchantId}:{$today}";
        if (!Cache::has($cacheKey)) {
            $max = DeliveryOrder::withoutGlobalScope(MerchantScope::class)->withTrashed()->where('merchant_id', $merchantId)
                ->where('order_number', 'like', "ORD-{$today}-%")->max('order_number');
            Cache::put($cacheKey, $max ? (int) substr($max, -4) : 0, now()->endOfDay());
        }
        return "ORD-{$today}-" . str_pad((string) Cache::increment($cacheKey), 4, '0', STR_PAD_LEFT);
    }

    private function handover(WaIntake $intake, string $reason, bool|string $tell = true, ?string $quote = null, bool $alertNow = true): void
    {
        $intake->update(['status' => 'handed_over', 'handover_reason' => $reason, 'pending_question' => null, 'waiting_since' => null,
                         'reply_due_at' => null, 'reply_nudge' => false]);
        $this->prefix = null; // never "Halo kak" and the handover in one message
        if ($tell !== false && $reason !== 'window_closed' && (is_string($tell) || ChatbotTexts::enabled((int) $intake->merchant_id, 'handover'))) {
            $this->say($intake, is_string($tell) ? $tell : $this->replies($intake)->handover());
        }
        if ($alertNow && !in_array($reason, ['admin_replied', 'admin_stop', 'admin_handled'], true)) {
            $this->alert($intake, $reason === 'order_change' ? 'intake_change' : 'intake_handover',
                $reason === 'order_change' ? 'Permintaan perubahan pesanan' : 'Chat pesanan perlu dibantu admin',
                self::reasonText($reason) . ($quote ? ": {$quote}" : '') . '. Bot berhenti di chat ini; mohon dibalas langsung.');
        }
    }

    private function cancel(WaIntake $intake, bool $byCustomer): void
    {
        $intake->update(['status' => 'cancelled', 'closed_at' => now(), 'pending_question' => null, 'waiting_since' => null]);
        if ($byCustomer && ChatbotTexts::enabled((int) $intake->merchant_id, 'cancelled')) {
            $this->say($intake, $this->replies($intake)->cancelled());
        }
    }

    public static function reasonText(?string $reason): string
    {
        if ($reason && str_starts_with($reason, 'no_answer_')) {
            return 'bot sudah 3x bertanya (' . substr($reason, 10) . ') tanpa jawaban yang jelas';
        }
        return self::HANDOVER_REASONS[$reason] ?? ($reason ?? '-');
    }

    // ───────────────────────────── After the order ─────────────────────────────

    /**
     * After-order mode: the bot stays with the customer until their chat order is delivered,
     * failed or cancelled. Returns the chat order when it takes this message (answered after the
     * natural delay); null when the usual flow handles it: no such order, another chat order in
     * progress or with the admin, the bot paused or quiet while the admin replies, or the order
     * finished (a "sudah sampai?" within six hours of delivery is still answered).
     */
    public function followUpTake(WaConversation $conversation, WaMessage $message): ?WaIntake
    {
        $settings = TenantWaSetting::forMerchant((int) $conversation->merchant_id);
        if (!$settings->intakes() || $message->type !== 'text') {
            return null;
        }
        $intake = $this->followUpIntake($conversation->id);
        if (!$intake || $intake->followupPaused()) {
            return null;
        }
        $order = DeliveryOrder::withoutGlobalScope(MerchantScope::class)->find($intake->order_id);
        $mode = self::followUpMode($order);
        if ($mode === null || ($mode === 'delivered' && !$this->isStatusQuestion((string) $message->body, $settings))) {
            return null;
        }
        $message->update(['wa_intake_id' => $intake->id, 'order_id' => $order->id]);
        $this->scheduler->customerWrote($intake, $message);
        return $intake;
    }

    /**
     * Whether a pause after an earlier order still keeps the bot from starting a new chat order
     * here (by itself, or for a product or owner's question): only "#stop" or the automatic pause,
     * and only while that order is under way (the admin is dealing with it). "Stop following up"
     * only ends the bot's answers about that order; a finished order holds nothing back.
     */
    private function pausedInChat(int $conversationId): bool
    {
        $previous = $this->followUpIntake($conversationId);
        if (!$previous?->followupPaused() || $previous->followup_pause_reason === 'admin_closed') {
            return false;
        }
        return self::followUpMode(DeliveryOrder::withoutGlobalScope(MerchantScope::class)->find($previous->order_id)) === 'active';
    }

    /** The chat's latest chat order that was made (in the last 14 days), when no other is in progress or with the admin */
    private function followUpIntake(int $conversationId): ?WaIntake
    {
        if (WaIntake::activeFor($conversationId)) {
            return null;
        }
        return WaIntake::withoutGlobalScope(MerchantScope::class)->where('wa_conversation_id', $conversationId)
            ->where('status', 'completed')->whereNotNull('order_id')->where('completed_at', '>=', now()->subDays(14))->latest('id')->first();
    }

    /** "active" until the order is finished, "delivered" for six hours after delivery (status questions only), else null */
    public static function followUpMode(?DeliveryOrder $order): ?string
    {
        if (!$order) {
            return null;
        }
        if (in_array($order->status, WaIntake::FOLLOWUP_ORDER_STATUSES, true)) {
            return 'active';
        }
        $deliveredAt = $order->delivered_at ?? $order->updated_at;
        return $order->status === 'delivered' && $deliveredAt && Carbon::parse($deliveredAt)->gt(now()->subHours(6)) ? 'delivered' : null;
    }

    /** Only asks where the order is (short, no numbers, nothing to change): answered without the model */
    private function isStatusQuestion(string $text, TenantWaSetting $settings): bool
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY);
        if (!$words || count($words) > 12 || preg_match('/\d/', $text) || array_intersect($words, self::CHANGE_WORDS)) {
            return false;
        }
        return TrackingKeywords::matches($text, array_merge($settings->keywords(), TrackingKeywords::STATUS));
    }

    /**
     * The delayed answer after an order. Rules first: thanks and acknowledgements get nothing,
     * "sudah sampai mana?" gets the order's status, "halo kak mau pesan" starts a new chat order.
     * The model reads the rest (at most intake_followup_ai_cap times per order): a change request
     * is passed to the admin, a question the bot cannot answer too, both with an alert; anything
     * else waits for the admin like any unanswered message.
     */
    private function followUp(WaIntake $intake): void
    {
        $this->fresh();
        $settings = TenantWaSetting::forMerchant((int) $intake->merchant_id);
        $quietUntil = $intake->followup_quiet_until;
        $messages = WaMessage::withoutGlobalScope(MerchantScope::class)->where('wa_conversation_id', $intake->wa_conversation_id)
            ->where('direction', 'inbound')->where('id', '>', (int) $intake->last_processed_message_id)
            ->when($quietUntil, fn ($q) => $q->where('created_at', '>', $quietUntil)) // what came while the admin replied is theirs
            ->orderBy('id')->get();
        if ($messages->isEmpty()) {
            return;
        }
        WaMessage::withoutGlobalScope(MerchantScope::class)->whereIn('id', $messages->pluck('id'))->update(['wa_intake_id' => $intake->id]);
        $intake->update(['last_processed_message_id' => $messages->max('id'), 'last_customer_message_at' => $messages->last()->created_at]);
        $revoked = $messages->map(fn (WaMessage $m) => $m->revokedWamid())->filter()->values()->all();
        $texts = $messages->filter(fn (WaMessage $m) => $m->type === 'text' && !($m->wamid && in_array($m->wamid, $revoked, true)))->values();
        $order = DeliveryOrder::withoutGlobalScope(MerchantScope::class)->find($intake->order_id);
        $mode = self::followUpMode($order);
        if ($texts->isEmpty() || !$settings->intakes() || $intake->followupPaused()) {
            return;
        }
        $text = trim($texts->pluck('body')->implode("\n"));
        if ($texts->every(fn (WaMessage $m) => !Pleasantries::needsReply('text', $m->body))) {
            return; // "baik kak", "oke", "makasih": no reply, no alert
        }
        if ($mode !== null && $this->isStatusQuestion($text, $settings)) {
            $this->orderStatus($intake, $order, $texts->last());
            return;
        }
        if ($mode !== 'active') {
            $this->toAdmin($intake, $texts->last()); // the order is finished: the usual unanswered-message flow
            return;
        }
        if ($this->catalogueAnswer($intake, $text, false)) {
            return;
        }
        if ($this->customAnswer($intake, $text)) {
            return;
        }
        if (Openers::only($text)) {
            $this->newOrder($intake, $texts->first());
            return;
        }

        // The model reads the rest, within the order's limit
        $r = $this->replies($intake);
        $cap = max(1, (int) ($settings->intake_followup_ai_cap ?? 10));
        if ($intake->followup_ai_calls >= $cap) {
            $this->followUpHandover($intake, $order, 'ai_cap', null, $text, $texts->last());
            return;
        }
        if ($this->overBudget((int) $intake->merchant_id)) {
            $this->leaveForAdmin($texts->last()); // this month's AI budget is spent: no reply, the admins are reminded
            return;
        }
        $intake->update(['followup_ai_calls' => $intake->followup_ai_calls + 1]);
        $this->firstNew = (int) $texts->min('id');
        [$provider, $model] = $this->ai->name();
        try {
            $x = $this->ai->extract($this->input((int) $intake->merchant_id, $intake, $this->history($intake), [$text]));
        } catch (AiException $e) {
            Log::warning('[WA INTAKE] AI failed after the order', ['intake_id' => $intake->id, 'error' => $e->getMessage()]);
            $this->logUsage((int) $intake->merchant_id, $intake, $e->usage, $provider, $model, 'followup', $e->getMessage());
            $this->leaveForAdmin($texts->last()); // no reply, the admins are reminded; the bot stays on
            return;
        }
        $this->logUsage((int) $intake->merchant_id, $intake, $x->usage, $provider, $model, 'followup');

        if ($x->intent === 'tracking') {
            $this->orderStatus($intake, $order, $texts->last());
        } elseif ($x->wantsHuman) {
            $this->followUpHandover($intake, $order, 'customer_asked', $r->handover(), $text);
        } elseif ($x->intent === 'cancel' || $this->hasOrderDetails($x) || ($x->notes && in_array($x->intent, ['order', 'reject'], true))) {
            $this->followUpHandover($intake, $order, 'order_change', $r->changeReceived(), $text); // the order is never changed by the bot
        } elseif ($x->intent === 'order') {
            $this->newOrder($intake, $texts->first()); // "mau order lagi dong": a new chat order
        } elseif ($x->asksIfBot) {
            if (ChatbotTexts::enabled((int) $intake->merchant_id, 'bot_disclosure')) {
                $this->say($intake, $r->botDisclosure());
            } else {
                $this->leaveForAdmin($texts->last());
            }
        } elseif ($x->intent === 'question' && $x->shopMustAnswer) {
            $this->followUpHandover($intake, $order, 'cannot_answer', null, $text, $texts->last());
        } else {
            $this->leaveForAdmin($texts->last()); // not something the bot can answer: no reply, the admins are reminded
        }
    }

    /** "Where is my order?": being prepared, the tracking link while on the way, or when it was delivered */
    private function orderStatus(WaIntake $intake, DeliveryOrder $order, WaMessage $question): void
    {
        $r = $this->replies($intake);
        $on = fn (string $key) => ChatbotTexts::enabled((int) $intake->merchant_id, $key);
        if ($order->status === 'pending') {
            $on('still_processing') ? $this->say($intake, $r->stillProcessing()) : $this->leaveForAdmin($question);
            return;
        }
        if ($order->status === 'delivered') {
            $at = $order->delivered_at ? Carbon::parse($order->delivered_at)->setTimezone($this->tz($intake))->format('H:i') : null;
            $on('delivered') ? $this->say($intake, $r->delivered((string) $order->order_number, $at)) : $this->leaveForAdmin($question);
            return;
        }
        $account = WaAccount::withoutGlobalScope(MerchantScope::class)->find($intake->wa_account_id);
        $conversation = WaConversation::withoutGlobalScope(MerchantScope::class)->find($intake->wa_conversation_id);
        $this->send->aboutToSpeak($intake); // the link or the "on the way" text follows
        $sent = $account && $conversation ? app(TrackingAutoReply::class)->linkFor($account, $conversation, $order, $question) : null;
        if (!$sent) {
            $on('on_the_way') ? $this->say($intake, $r->onTheWay()) : $this->leaveForAdmin($question); // tracking off, or the link went out minutes ago
        }
    }

    /**
     * A change request or a question for the admin, and the pause after too many. A change request
     * gets the merchant's reply and an alert at once; what the bot cannot answer gets no reply and
     * the 5- and 30-minute reminders ($reply null, $message given).
     */
    private function followUpHandover(WaIntake $intake, DeliveryOrder $order, string $reason, ?string $reply, string $text, ?WaMessage $message = null): void
    {
        if ($reply !== null) {
            $this->say($intake, $reply);
        }
        $count = $intake->followup_handovers + 1;
        $pause = $count > self::FOLLOWUP_MAX_HANDOVERS;
        $intake->update(['followup_handovers' => $count]
            + ($pause ? ['followup_paused_at' => now(), 'followup_pause_reason' => 'auto_pause', 'reply_due_at' => null] : []));
        if ($reply === null && $message) {
            $this->leaveForAdmin($message);
            if (!$pause) {
                return; // the reminders tell the admins
            }
        }
        $change = $reason === 'order_change';
        $name = $intake->customer_name ?: WaConversation::withoutGlobalScope(MerchantScope::class)->whereKey($intake->wa_conversation_id)->value('profile_name');
        $phone = PhoneNumber::display($intake->wa_id);
        $this->alerts->send((int) $intake->merchant_id, $pause ? 'intake_handover' : ($change ? 'intake_change' : 'intake_handover'),
            $pause ? 'Bot dijeda otomatis' : ($change ? 'Permintaan perubahan pesanan' : 'Chat pesanan perlu dibantu admin'),
            ($name ? "{$name} ({$phone})" : $phone) . " menulis soal pesanan {$order->order_number} ({$order->status}): \"" . Str::limit($text, 300) . '". '
            . ($change ? 'Bot tidak mengubah pesanan; mohon dikonfirmasi.' : ucfirst(self::reasonText($reason)) . '; mohon dibalas langsung.')
            . ($pause ? ' Bot dijeda otomatis, mohon cek percakapan (lanjutkan dengan "Resume bot").' : ''),
            config('whatsapp.dashboard_url') . ($pause ? '/chat-orders?intake=' . $intake->ulid : '/orders?search=' . rawurlencode((string) $order->order_number)),
            ['order_id' => $order->id]);
    }

    /**
     * Something the bot cannot answer: no reply. The message waits for an admin and the admins get a
     * push reminder after 5 and 30 minutes, until someone answers or marks the chat handled.
     */
    private function leaveForAdmin(WaMessage $message): void
    {
        app(UnknownMessageReminders::class)->schedule($message);
    }

    /**
     * "ada barang apa saja?", "harga galon berapa?", "telur ready?": answered from the merchant's
     * catalogue (prices; stock where inventory is kept). With nothing ordered yet the answer asks
     * what to order; otherwise the bot asks its own question again. False when it is not one.
     */
    private function catalogueAnswer(WaIntake $intake, string $text, bool $askWhich): bool
    {
        $catalogue = $this->catalogue($intake);
        $question = $catalogue->isEmpty() ? null : CatalogueQuestions::detect($text, $catalogue->entries());
        if (!$question) {
            return false;
        }
        $r = $this->replies($intake);
        $entries = $question['ids'] ? array_values(array_filter(array_map(fn ($id) => $catalogue->find($id), $question['ids']))) : $catalogue->entries();
        $tracked = app(FeatureManager::class)->isEnabled((int) $intake->merchant_id, 'inventory');
        // Stock numbers only when the merchant shows them (WhatsApp → Chat orders); otherwise ready / habis
        $numbers = $tracked && (bool) TenantWaSetting::forMerchant((int) $intake->merchant_id)->intake_show_stock;
        $lines = array_map(function (array $e) use ($question, $tracked, $numbers) {
            $price = IntakeReplies::rupiah($e['price']);
            $units = IntakeCatalogue::unitsInStock($e);
            if ($question['kind'] === CatalogueQuestions::STOCK) {
                return "• {$e['name']}: " . (!$tracked ? "ready — {$price}" : ($units > 0 ? ($numbers ? "stok {$units} {$e['unit']}" : 'ready') . " — {$price}" : 'habis'));
            }
            return "• {$e['name']} — {$price}" . ($tracked && $question['kind'] === CatalogueQuestions::LIST
                ? ($units > 0 ? ($numbers ? " (stok {$units})" : '') : ' (habis)') : '');
        }, array_slice($entries, 0, self::CATALOGUE_LINES));
        $answer = $r->catalogue($question['kind'], $lines, max(0, count($entries) - self::CATALOGUE_LINES));
        if ($askWhich && $intake->isOpen()) {
            $intake->update(['pending_question' => 'items', 'status' => 'collecting']);
            $this->asked = 'items';
            $this->say($intake, ChatbotTexts::enabled((int) $intake->merchant_id, 'ask_which') ? $answer . "\n\n" . $r->askWhich() : $answer);
            return true;
        }
        $this->say($intake, $answer);
        $this->chatty = true; // then the bot's own question again, if any
        return true;
    }

    /**
     * Several customer messages read together ("adanya apa aja kak?" + "jam buka?" + "mau pesan
     * susu bisa kak?"): the owner's questions among them get their replies, a product question is
     * answered from the catalogue (once: the full list when it was asked for), and the other
     * messages are read as usual. Returns what is left to read; '' when nothing is (then the
     * product answer also asks what to order, as for one question alone).
     */
    private function catalogueLines(WaIntake $intake, string $text): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $text)), fn ($l) => $l !== ''));
        $catalogue = $this->catalogue($intake);
        if (count($lines) < 2 || ($catalogue->isEmpty() && !ChatbotTexts::questions((int) $intake->merchant_id))) {
            return $text;
        }
        $questions = $custom = $rest = [];
        foreach ($lines as $line) {
            if (!$catalogue->isEmpty() && ($q = CatalogueQuestions::detect($line, $catalogue->entries()))) {
                $questions[] = ['line' => $line, 'kind' => $q['kind']];
            } elseif ($c = $this->customQuestion($intake, $line)) {
                $custom[$c['id']] = $c; // the same question twice: one reply
            } else {
                $rest[] = $line;
            }
        }
        if (!$questions && !$custom) {
            return $text;
        }
        $left = array_values(array_filter($rest, fn ($l) => Pleasantries::needsReply('text', $l) && !Openers::only($l)));
        foreach ($custom as $c) {
            $this->say($intake, $this->replies($intake)->custom($c['reply']));
        }
        if ($questions) {
            $asked = collect($questions)->firstWhere('kind', CatalogueQuestions::LIST) ?? last($questions);
            $this->catalogueAnswer($intake, $asked['line'], !$left && !($intake->items ?? []));
        } else {
            $this->afterCustom($intake);
        }
        return $left ? implode("\n", $left) : '';
    }

    /**
     * One of the owner's custom questions ("jam buka?", "bisa COD?"): their approved reply. Not
     * when the message is an order ("galon 2, bisa cod?" is read by the model).
     */
    private function customAnswer(WaIntake $intake, string $text): bool
    {
        $question = $this->customQuestion($intake, $text);
        if (!$question) {
            return false;
        }
        $this->say($intake, $this->replies($intake)->custom($question['reply']));
        $this->afterCustom($intake);
        return true;
    }

    private function customQuestion(WaIntake $intake, string $text): ?array
    {
        $questions = ChatbotTexts::questions((int) $intake->merchant_id);
        if (!$questions || (preg_match('/\d/', $text) && CatalogueQuestions::mentionsProduct($text, $this->catalogue($intake)->entries()))) {
            return null;
        }
        return CustomQuestions::match($text, $questions);
    }

    /** After an owner's answer the bot asks its own question again; a chat order started by the question itself only answers it */
    private function afterCustom(WaIntake $intake): void
    {
        if ($intake->started_by === 'question' && !($intake->items ?? []) && $intake->pending_question === null) {
            $this->quiet = true;
        } else {
            $this->chatty = true;
        }
    }

    /**
     * A customer with no chat order asks one of the owner's questions: the reply, in a chat order
     * started for it (so a following order is taken by the bot). It asks nothing further, and
     * ends quietly when nothing else comes. Only where the bot is on and not paused in the chat.
     */
    public function questionStart(WaConversation $conversation, WaMessage $message): bool
    {
        $settings = TenantWaSetting::forMerchant((int) $conversation->merchant_id);
        if (!$settings->intakes() || $message->type !== 'text' || WaIntake::activeFor($conversation->id)) {
            return false;
        }
        if ($this->pausedInChat($conversation->id)) {
            return false; // the admin paused the bot in this chat
        }
        $questions = ChatbotTexts::questions((int) $conversation->merchant_id);
        if (!$questions || !CustomQuestions::match((string) $message->body, $questions)) {
            return false;
        }
        try {
            $intake = $this->start($conversation, 'question', null, $message->id);
        } catch (IntakeException) {
            return false;
        }
        $message->update(['wa_intake_id' => $intake->id]);
        $this->scheduler->nudge($intake);
        return true;
    }

    /**
     * A customer with no chat order asks about the products: the answer, and a chat order starts
     * (the bot then waits for what they want). Only where the bot is on and not paused in the chat.
     */
    public function catalogueStart(WaConversation $conversation, WaMessage $message): bool
    {
        $settings = TenantWaSetting::forMerchant((int) $conversation->merchant_id);
        if (!$settings->intakes() || $message->type !== 'text' || WaIntake::activeFor($conversation->id)) {
            return false;
        }
        if ($this->pausedInChat($conversation->id)) {
            return false; // the admin paused the bot in this chat
        }
        $catalogue = new IntakeCatalogue((int) $conversation->merchant_id);
        if ($catalogue->isEmpty() || !CatalogueQuestions::detect((string) $message->body, $catalogue->entries())) {
            return false;
        }
        try {
            $intake = $this->start($conversation, 'catalogue', null, $message->id);
        } catch (IntakeException) {
            return false;
        }
        $message->update(['wa_intake_id' => $intake->id]);
        $this->scheduler->nudge($intake);
        return true;
    }

    /** Nothing for the bot to say: the message waits for the admin like any unanswered one */
    private function toAdmin(WaIntake $intake, WaMessage $message): void
    {
        $account = WaAccount::withoutGlobalScope(MerchantScope::class)->find($intake->wa_account_id);
        $conversation = WaConversation::withoutGlobalScope(MerchantScope::class)->find($intake->wa_conversation_id);
        if ($account && $conversation) {
            app(UnansweredWatcher::class)->received($account, $conversation, $message);
        }
    }

    /** "Halo kak mau pesan" after an order: a new chat order from that message */
    private function newOrder(WaIntake $intake, WaMessage $first): void
    {
        $conversation = WaConversation::withoutGlobalScope(MerchantScope::class)->find($intake->wa_conversation_id);
        try {
            $new = $this->start($conversation, 'followup', null, $first->id);
        } catch (IntakeException) {
            $this->toAdmin($intake, $first);
            return;
        }
        $this->run($new->id, true);
    }

    /** The delayed answer to a change request made before after-order mode: the admin will confirm (skipped when the admin already replied) */
    private function orderChangeReply(WaIntake $intake): void
    {
        $this->fresh();
        $first = WaMessage::withoutGlobalScope(MerchantScope::class)->where('wa_intake_id', $intake->id)->where('direction', 'inbound')->min('id');
        $adminReplied = WaMessage::withoutGlobalScope(MerchantScope::class)->where('wa_conversation_id', $intake->wa_conversation_id)
            ->where('event', 'app_reply')->where('id', '>', (int) $first)->exists();
        $conversation = WaConversation::withoutGlobalScope(MerchantScope::class)->find($intake->wa_conversation_id);
        if (!$adminReplied && $conversation?->windowOpen() && TenantWaSetting::forMerchant((int) $intake->merchant_id)->intakes()) {
            $this->say($intake, $this->replies($intake)->changeReceived());
        }
    }

    // ───────────────────────────── Admin actions ─────────────────────────────

    /**
     * A reply the admin sent from the WhatsApp Business app: "#order" (inside a sentence) starts an
     * intake, "#bot" resumes a paused one, "#stop" cancels it (after the order: pauses the bot in
     * the chat). Any other reply answers what the customer wrote before it: the bot never reads
     * that, and goes on as usual with the customer's next messages, while an order is taken and
     * after it (no pause, no Resume needed). What it cannot read still waits for the admin.
     */
    public function appReply(WaConversation $conversation, WaMessage $echo): ?int
    {
        $settings = TenantWaSetting::forMerchant((int) $conversation->merchant_id);
        if (!$settings->intakes()) {
            return null;
        }
        $this->fresh();
        $intake = WaIntake::activeFor($conversation->id);
        $followUp = $intake ? null : $this->followUpIntake($conversation->id);
        $command = preg_match('/#(order|pesan|pesanan|bot|stop)\b/u', mb_strtolower((string) $echo->body), $m) ? $m[1] : null;

        if ($command === 'stop') {
            if ($intake) {
                $this->cancel($intake, false);
            } elseif ($followUp) {
                $followUp->update(['followup_paused_at' => now(), 'followup_pause_reason' => 'admin_stop', 'reply_due_at' => null]);
            }
            return null;
        }
        if ($command !== null) {
            if ($intake?->isOpen()) {
                return null; // already running
            }
            if ($command === 'bot' && ($intake?->status === 'handed_over' || $followUp?->followupPaused())) {
                return $this->reopenAny($intake ?? $followUp)->id;
            }
            try {
                return $this->start($conversation, 'admin_command')->id;
            } catch (IntakeException $e) {
                Log::info('[WA INTAKE] #order not started', ['conversation_id' => $conversation->id, 'reason' => $e->getMessage()]);
                return null;
            }
        }
        $target = $intake?->isOpen() ? $intake : ($followUp && !$followUp->followup_paused_at ? $followUp : null);
        if ($target) {
            // The admin answered what the customer wrote so far: never read by the bot (also not a
            // reply about to go out); the customer's next message is answered as usual
            $answered = (int) WaMessage::withoutGlobalScope(MerchantScope::class)->where('wa_conversation_id', $conversation->id)
                ->where('direction', 'inbound')->where('id', '<', $echo->id)->max('id');
            $target->update(['last_processed_message_id' => max((int) $target->last_processed_message_id, $answered), 'followup_quiet_until' => null]);
        }
        return null;
    }

    /**
     * "Resume bot" from Hontal, for any paused state: a chat order with the admin, the bot paused
     * or quiet after an order, or a change request from before after-order mode. Returns the chat
     * order the bot now answers in (to nudge).
     */
    public function resume(WaIntake $intake): WaIntake
    {
        if ($intake->status !== 'handed_over' && !($intake->status === 'completed' && $intake->followupPaused())) {
            throw new IntakeException('The bot is not paused in this chat.');
        }
        $conversation = WaConversation::withoutGlobalScope(MerchantScope::class)->find($intake->wa_conversation_id);
        if (!$conversation?->windowOpen()) {
            throw new IntakeException('The customer has not written in the last 24 hours, so the bot cannot message them.');
        }
        return $this->reopenAny($intake);
    }

    private function reopenAny(WaIntake $intake): WaIntake
    {
        if ($intake->status === 'handed_over' && $intake->handover_reason === 'order_change') {
            // A change request from before after-order mode: closed; the bot follows the order up again
            $intake->update(['status' => 'cancelled', 'closed_at' => now(), 'reply_due_at' => null]);
            $followUp = $this->followUpIntake($intake->wa_conversation_id);
            if ($followUp) {
                $this->reopenFollowUp($followUp);
                return $followUp;
            }
            return $intake;
        }
        if ($intake->status === 'completed') {
            $this->reopenFollowUp($intake);
            return $intake;
        }
        $this->reopen($intake);
        return $intake;
    }

    /** After-order mode again; what the admin answered or marked handled meanwhile is not read */
    private function reopenFollowUp(WaIntake $intake): void
    {
        $intake->update(['followup_paused_at' => null, 'followup_pause_reason' => null, 'followup_quiet_until' => null, 'followup_handovers' => 0,
                         'last_processed_message_id' => max((int) $intake->last_processed_message_id, $this->answeredUpTo($intake))]);
    }

    /**
     * Back to the bot after a pause. The customer's messages received meanwhile are read on the
     * next run (after the natural delay), except those the admin already answered or marked
     * handled; with none, the bot asks its current question again.
     */
    private function reopen(WaIntake $intake): void
    {
        $intake->update([
            'status' => 'collecting', 'handover_reason' => null, 'followup_quiet_until' => null,
            'retries' => array_intersect_key($intake->retries ?? [], ['saved_offer' => 1, 'breakdown' => 1, 'form' => 1]),
            'last_processed_message_id' => max((int) $intake->last_processed_message_id, $this->answeredUpTo($intake)),
        ]);
    }

    /** The customer's last message the admin answered (a real reply from Hontal or the WhatsApp app, not just "#bot") or marked handled */
    private function answeredUpTo(WaIntake $intake): int
    {
        $messages = WaMessage::withoutGlobalScope(MerchantScope::class)->where('wa_conversation_id', $intake->wa_conversation_id)
            ->where('id', '>', (int) $intake->last_processed_message_id);
        $answered = (clone $messages)->where('direction', 'outbound')->whereIn('event', ['reply', 'app_reply'])->orderByDesc('id')->get(['id', 'body'])
            ->first(fn (WaMessage $m) => trim((string) preg_replace('/#(order|pesan|pesanan|bot|stop)\b/iu', '', (string) $m->body)) !== '');
        $handled = WaConversation::withoutGlobalScope(MerchantScope::class)->whereKey($intake->wa_conversation_id)->value('handled_at');
        return max(
            $answered ? (int) (clone $messages)->where('direction', 'inbound')->where('id', '<', $answered->id)->max('id') : 0,
            $handled ? (int) (clone $messages)->where('direction', 'inbound')->where('created_at', '<=', $handled)->max('id') : 0,
        );
    }

    /** "Stop following up": the bot no longer answers about this order (the order itself is not touched) */
    public function closeFollowUp(WaIntake $intake): void
    {
        if ($intake->status !== 'completed' || !$intake->order_id) {
            throw new IntakeException('Only a chat order whose order was made can be closed this way.');
        }
        $intake->update(['followup_paused_at' => now(), 'followup_pause_reason' => 'admin_closed', 'followup_quiet_until' => null, 'reply_due_at' => null]);
    }

    public function cancelByAdmin(WaIntake $intake): void
    {
        if (in_array($intake->status, WaIntake::CLOSED, true)) {
            throw new IntakeException('This chat order is already closed.');
        }
        $this->cancel($intake, false);
    }

    /**
     * The admin priced the items that had no catalogue price, optionally naming them properly
     * and saving them as products so the bot knows them next time.
     *
     * @param array<int, float|array{price: float, name?: ?string, unit?: ?string, save_as_product?: bool}> $prices by item index
     */
    public function setPrices(WaIntake $intake, array $prices): void
    {
        if (!in_array($intake->status, ['awaiting_admin', 'collecting', 'awaiting_confirmation', 'handed_over'], true)) {
            throw new IntakeException('Prices can no longer be changed for this chat order.');
        }
        $items = $intake->items ?? [];
        foreach ($prices as $index => $entry) {
            $entry = is_array($entry) ? $entry : ['price' => $entry];
            $price = $entry['price'] ?? null;
            if (!isset($items[$index]) || !is_numeric($price) || $price <= 0) {
                throw new IntakeException('Every price must be above zero.');
            }
            $name = trim((string) ($entry['name'] ?? '')) ?: self::bareName($items[$index]['name']);
            $unit = trim((string) ($entry['unit'] ?? '')) ?: ($items[$index]['unit'] ?? null);
            $items[$index] = array_merge($items[$index], [
                'name' => self::label($name, $unit), 'unit' => $unit, 'unit_price' => (float) $price, 'price_source' => 'admin',
            ]);
            if (!empty($entry['save_as_product'])) {
                [$productId, $unitId] = $this->saveProduct((int) $intake->merchant_id, $name, $unit ?: 'pcs', (float) $price);
                $items[$index] = array_merge($items[$index], ['catalogue_id' => $unitId, 'product_id' => $productId, 'unit' => $unit ?: 'pcs',
                                                              'name' => self::label($name, $unit ?: 'pcs')]);
            }
        }
        $intake->update(['items' => $items]);
        unset($this->catalogues[$intake->merchant_id]);
        $this->continueAfterAdmin($intake, 'price');
    }

    /** A product and selling unit for the merchant's catalogue (the existing one when the name and unit match) */
    private function saveProduct(int $merchantId, string $name, string $unit, float $price): array
    {
        return DB::transaction(function () use ($merchantId, $name, $unit, $price) {
            $product = Product::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first()
                ?? Product::create(['merchant_id' => $merchantId, 'name' => Str::limit($name, 255, ''), 'base_unit' => Str::limit($unit, 30, ''), 'is_active' => true]);
            $u = ProductUnit::withoutGlobalScope(MerchantScope::class)->where('product_id', $product->id)->whereRaw('LOWER(unit_label) = ?', [mb_strtolower($unit)])->first()
                ?? ProductUnit::create(['merchant_id' => $merchantId, 'product_id' => $product->id, 'unit_label' => Str::limit($unit, 30, ''),
                                        'conversion_to_base' => 1, 'selling_price' => $price, 'is_default' => true, 'is_active' => true]);
            return [$product->id, $u->id];
        });
    }

    /**
     * "Mark handled" on a chat whose order waits for the admin (a price or an out-of-area location): the admin took
     * care of it, so the bot steps back for this order (no message to the customer, no new alert) and does not pick
     * the chat up again by itself later. The admin can start the bot again ("Mulai pesanan" or #bot).
     */
    public function adminHandled(WaConversation $conversation): void
    {
        $intake = WaIntake::activeFor($conversation->id);
        if ($intake && $intake->status === 'awaiting_admin') {
            $this->fresh();
            $this->handover($intake, 'admin_handled', false, null, false);
            $intake->update(['admin_reason' => null]); // no "needs a price / approval" notice left behind
        }
    }

    /** The admin accepts a location outside the delivery radius */
    public function approveArea(WaIntake $intake): void
    {
        if (!$intake->out_of_area || $intake->area_approved_at) {
            throw new IntakeException('This location does not need approval.');
        }
        $intake->update(['area_approved_at' => now()]);
        $this->continueAfterAdmin($intake, 'area');
    }

    private function continueAfterAdmin(WaIntake $intake, string $reason): void
    {
        if ($intake->status === 'awaiting_admin' && $intake->admin_reason === $reason) {
            $intake->update(['status' => 'collecting', 'admin_reason' => null, 'followup_quiet_until' => null]);
            WaConversation::withoutGlobalScope(MerchantScope::class)->find($intake->wa_conversation_id)?->resolveQuestions('admin');
            $this->scheduler->nudge($intake); // the bot goes on: next question or the summary
        }
    }

    /** Owner or admin checked the transfer: the order is created */
    public function markPaid(WaIntake $intake, User $user): DeliveryOrder
    {
        $this->fresh();
        if (!in_array($intake->status, ['awaiting_payment', 'payment_review'], true) || $intake->payment_method === 'cod') {
            throw new IntakeException('This chat order is not waiting for a payment.');
        }
        $intake->update(['paid_at' => now(), 'paid_by' => $user->id]);
        return $this->complete($intake, $user);
    }

    /** The payment gateway reported the payment */
    public function gatewayPaid(WaIntake $intake, string $reference): void
    {
        $this->fresh();
        if ($intake->order_id || $intake->status !== 'awaiting_payment' || $intake->payment_method !== 'gateway') {
            return;
        }
        $intake->update(['paid_at' => now(), 'payment_reference' => $reference]);
        $this->complete($intake);
    }

    // ───────────────────────────── Silence ─────────────────────────────

    private function waitForCustomer(WaIntake $intake): void
    {
        if (!in_array($intake->status, WaIntake::WAITING_FOR_CUSTOMER, true)) {
            if ($intake->waiting_since) {
                $intake->update(['waiting_since' => null]);
            }
            return;
        }
        $now = now();
        $intake->update(['waiting_since' => $now]);
        [$remind, $expire] = self::silenceMinutes(TenantWaSetting::forMerchant((int) $intake->merchant_id));
        IntakeSilenceCheck::dispatch($intake->id, 'remind', $now->getTimestamp())->delay($now->copy()->addMinutes($remind));
        IntakeSilenceCheck::dispatch($intake->id, 'expire', $now->getTimestamp())->delay($now->copy()->addMinutes($expire));
    }

    /** [reminder, expiry] in minutes: the merchant's own (defaults 60 and 360) */
    public static function silenceMinutes(TenantWaSetting $settings): array
    {
        $remind = max(1, (int) ($settings->intake_remind_minutes ?: config('intake.remind_after_minutes', 60)));
        return [$remind, max($remind + 1, (int) ($settings->intake_expire_minutes ?: config('intake.expire_after_minutes', 360)))];
    }

    /** No answer for a while: one reminder; for longer: the intake expires and the admins are told */
    public function silence(int $intakeId, string $what, int $since): void
    {
        $this->fresh();
        $intake = WaIntake::withoutGlobalScope(MerchantScope::class)->find($intakeId);
        if (!$intake || !in_array($intake->status, WaIntake::WAITING_FOR_CUSTOMER, true)
            || $intake->waiting_since?->getTimestamp() !== $since) {
            return; // answered, closed, or waiting since a later question
        }
        $idle = !($intake->items ?? []) && $intake->pending_question === null; // only a question was answered: nothing to follow up
        if ($what === 'remind') {
            $conversation = WaConversation::withoutGlobalScope(MerchantScope::class)->find($intake->wa_conversation_id);
            if (!$idle && !$intake->reminded_at && $conversation?->windowOpen() && ChatbotTexts::enabled((int) $intake->merchant_id, 'reminder')) {
                $intake->update(['reminded_at' => now()]);
                $this->say($intake, $this->replies($intake)->reminder());
            }
            return;
        }
        $intake->update(['status' => 'expired', 'closed_at' => now(), 'pending_question' => null, 'waiting_since' => null]);
        if ($idle) {
            return;
        }
        $minutes = self::silenceMinutes(TenantWaSetting::forMerchant((int) $intake->merchant_id))[1];
        $span = $minutes % 60 === 0 ? ($minutes / 60) . ' jam' : "{$minutes} menit";
        $this->alert($intake, 'intake_expired', 'Chat pesanan tidak dilanjutkan',
            "pelanggan tidak membalas {$span}, pesanan belum dibuat. Isi terakhir: " . $this->draftText($intake) . '.');
    }

    // ───────────────────────────── AI ─────────────────────────────

    /**
     * The model reads the customer's words. When it cannot (AI unreachable, or this month's AI budget
     * spent), the bot stays on but says nothing: the message waits for an admin with the 5- and
     * 30-minute reminders, and the bot reads the customer's next message as usual.
     */
    private function extract(WaIntake $intake, array $texts): ?Extraction
    {
        if ($this->overBudget((int) $intake->merchant_id)) {
            $this->unread($intake, 'budget');
            return null;
        }
        [$provider, $model] = $this->ai->name();
        try {
            $x = $this->ai->extract($this->input((int) $intake->merchant_id, $intake, $this->history($intake), $texts));
        } catch (AiException $e) {
            Log::warning('[WA INTAKE] AI failed', ['intake_id' => $intake->id, 'error' => $e->getMessage()]);
            $this->logUsage((int) $intake->merchant_id, $intake, $e->usage, $provider, $model, 'extract', $e->getMessage());
            $this->unread($intake, 'ai_error');
            return null;
        }
        $this->logUsage((int) $intake->merchant_id, $intake, $x->usage, $provider, $model, 'extract');
        return $x;
    }

    /** The customer's message could not be read: no reply, it waits for an admin */
    private function unread(WaIntake $intake, string $why): void
    {
        Log::info('[WA INTAKE] message left for the admin', ['intake_id' => $intake->id, 'reason' => $why]);
        $this->quiet = true;
        if ($this->lastMessage) {
            $this->leaveForAdmin($this->lastMessage);
        }
    }

    private function input(int $merchantId, ?WaIntake $intake, Collection $history, array $texts): array
    {
        $tz = UnansweredWatcher::timezone($merchantId);
        $days = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
        $now = Carbon::now($tz);
        return [
            'shop' => $this->shop($merchantId),
            'today' => $days[$now->dayOfWeek] . ', ' . $now->format('Y-m-d'),
            'catalogue' => ($intake ? $this->catalogue($intake) : new IntakeCatalogue($merchantId))->forModel(),
            'draft' => $intake ? [
                'items' => collect($intake->items ?? [])->map(fn ($it) => ['product' => $it['name'], 'quantity' => $it['quantity']])->all(),
                'location' => $intake->location_confirmed_at ? 'confirmed' : ($intake->latitude !== null ? 'proposed' : 'missing'),
                'name' => $intake->customer_name, 'delivery_date' => $intake->delivery_date?->format('Y-m-d'),
                'payment' => $intake->payment_method, 'notes' => $intake->notes,
            ] : (object) [],
            'asked' => self::QUESTIONS[$intake?->pending_question === 'items' && !empty(($intake->retries ?? [])['form']) ? 'form' : ($intake?->pending_question ?? '')] ?? '-',
            'history' => $history->all(),
            'messages' => array_values(array_map(fn ($t) => Str::limit($t, 1000), $texts)),
        ];
    }

    /**
     * The chat before the new messages (last 8), as context: only this chat order's own part, from
     * its first message on, and nothing from before the admin's "Mark handled". Older requests
     * (e.g. a change to yesterday's order) were handled and must not colour the reading.
     */
    private function history(WaIntake $intake): Collection
    {
        $from = (int) WaMessage::withoutGlobalScope(MerchantScope::class)->where('wa_intake_id', $intake->id)->min('id');
        if (!$from || $from >= $this->firstNew) {
            return collect(); // the first run: its messages are the new ones
        }
        $handled = WaConversation::withoutGlobalScope(MerchantScope::class)->whereKey($intake->wa_conversation_id)->value('handled_at');
        $chat = WaMessage::withoutGlobalScope(MerchantScope::class)->where('wa_conversation_id', $intake->wa_conversation_id)
            ->where('id', '>=', $from)->where('id', '<', $this->firstNew)->when($handled, fn ($q) => $q->where('created_at', '>', $handled));
        $revoked = (clone $chat)->where('type', 'revoke')->get(['id', 'type', 'payload'])->map(fn (WaMessage $m) => $m->revokedWamid())->filter()->all();
        return $chat->whereNotIn('type', WaMessage::NON_CONTENT_TYPES)
            ->where(fn ($q) => $q->where('direction', 'inbound')->orWhereIn('event', ['intake_bot', 'app_reply', 'reply', 'auto_reply']))
            ->orderByDesc('id')->limit(8)->get()->reverse()
            ->reject(fn (WaMessage $m) => $m->wamid && in_array($m->wamid, $revoked, true))->values()
            ->map(fn (WaMessage $m) => ['from' => $m->direction === 'inbound' ? 'customer' : 'shop',
                                        'text' => Str::limit(preg_replace('/\n\[.*\]$/u', '', $m->displayText()), 300)]);
    }

    private function overBudget(int $merchantId): bool
    {
        $budget = (float) (TenantWaSetting::forMerchant($merchantId)->intake_ai_budget_usd ?? config('intake.default_budget_usd', 2.0));
        return AiUsageLog::spentThisMonth($merchantId, UnansweredWatcher::timezone($merchantId)) >= $budget;
    }

    private function logUsage(int $merchantId, ?WaIntake $intake, ?Usage $u, string $provider, string $model, string $purpose, ?string $error = null): AiUsageLog
    {
        $log = AiUsageLog::create([
            'merchant_id' => $merchantId, 'wa_intake_id' => $intake?->id, 'provider' => $u->provider ?? $provider, 'model' => $u->model ?? $model,
            'purpose' => $purpose, 'input_tokens' => $u->inputTokens ?? 0, 'cached_tokens' => $u->cachedTokens ?? 0,
            'output_tokens' => $u->outputTokens ?? 0, 'reasoning_tokens' => $u->reasoningTokens ?? 0, 'cost_usd' => $u->costUsd ?? 0,
            'duration_ms' => $u?->durationMs, 'success' => $error === null, 'error' => $error ? mb_substr($error, 0, 500) : null,
        ]);
        if ($intake) {
            $this->count($intake, $u);
        }
        return $log;
    }

    private function count(WaIntake $intake, ?Usage $u): void
    {
        $intake->update([
            'ai_calls' => $intake->ai_calls + 1,
            'ai_input_tokens' => $intake->ai_input_tokens + ($u->inputTokens ?? 0),
            'ai_cached_tokens' => $intake->ai_cached_tokens + ($u->cachedTokens ?? 0),
            'ai_output_tokens' => $intake->ai_output_tokens + ($u->outputTokens ?? 0),
            'ai_cost_usd' => round($intake->ai_cost_usd + ($u->costUsd ?? 0), 6),
        ]);
    }

    // ───────────────────────────── Helpers ─────────────────────────────

    /** Per-run state back to its start (the engine may serve several runs) */
    private function fresh(): void
    {
        $this->heard = $this->changed = $this->chatty = $this->quiet = $this->said = $this->ordering = false;
        $this->asked = $this->prefix = $this->lastMessage = null;
        $this->unavailable = [];
        $this->firstNew = PHP_INT_MAX;
    }

    private function say(WaIntake $intake, string $text): void
    {
        $this->send->text($intake, $this->withPrefix($text));
    }

    private function buttons(WaIntake $intake, string $text, array $buttons): void
    {
        $this->send->buttons($intake, $this->withPrefix($text), $buttons);
    }

    /** Every message the bot sends passes here (the greeting goes in front of the first) */
    private function withPrefix(string $text): string
    {
        $this->said = true;
        if ($this->prefix === null || $this->prefix === '') {
            $this->prefix = null; // '' = the opener switched off
            return $text;
        }
        $text = $this->prefix === $text ? $text : $this->prefix . "\n\n" . $text;
        $this->prefix = null;
        return $text;
    }

    private function alert(WaIntake $intake, string $kind, string $title, string $body): void
    {
        $name = $intake->customer_name ?: WaConversation::withoutGlobalScope(MerchantScope::class)->whereKey($intake->wa_conversation_id)->value('profile_name');
        $phone = PhoneNumber::display($intake->wa_id);
        $this->alerts->send((int) $intake->merchant_id, $kind, $title, ($name ? "{$name} ({$phone})" : $phone) . ': ' . $body,
            config('whatsapp.dashboard_url') . '/chat-orders?intake=' . $intake->ulid, ['order_id' => $intake->order_id]);
    }

    private function draftText(WaIntake $intake): string
    {
        $items = collect($intake->items ?? [])->map(fn ($it) => $it['name'] . ($it['quantity'] !== null ? ' × ' . self::qty((float) $it['quantity']) : ''))->implode(', ');
        return $items !== '' ? $items : 'belum ada barang';
    }

    private function catalogue(WaIntake $intake): IntakeCatalogue
    {
        return $this->catalogues[$intake->merchant_id] ??= new IntakeCatalogue((int) $intake->merchant_id);
    }

    private function customer(WaIntake $intake): ?Customer
    {
        return $intake->customer_id ? Customer::withoutGlobalScope(MerchantScope::class)->find($intake->customer_id) : null;
    }

    private function replies(WaIntake $intake): IntakeReplies
    {
        return new IntakeReplies($intake, $this->shop((int) $intake->merchant_id), TenantWaSetting::forMerchant((int) $intake->merchant_id));
    }

    /** The extraction's fields as named arguments, to copy it with a change */
    private function extractionArgs(Extraction $x): array
    {
        return [
            'intent' => $x->intent, 'items' => $x->items, 'replaceItems' => $x->replaceItems, 'customerName' => $x->customerName,
            'addressText' => $x->addressText, 'deliveryDate' => $x->deliveryDate, 'paymentMethod' => $x->paymentMethod, 'notes' => $x->notes,
            'salutation' => $x->salutation, 'asksIfBot' => $x->asksIfBot, 'wantsHuman' => $x->wantsHuman, 'usage' => $x->usage,
            'shopMustAnswer' => $x->shopMustAnswer,
        ];
    }

    /** The model read something to order from the messages */
    private function hasOrderDetails(Extraction $x): bool
    {
        return $x->items || $x->addressText || $x->customerName || $x->paymentMethod || $x->deliveryDate;
    }

    /** The map address with the customer's details, as a customer's saved address */
    private function fullAddress(WaIntake $intake): ?string
    {
        if (!$intake->address_detail || $intake->address_detail === $intake->address) {
            return $intake->address ?: $intake->address_detail;
        }
        return $intake->address ? "{$intake->address} ({$intake->address_detail})" : $intake->address_detail;
    }

    /**
     * "Telur Omega (tray)": a product not in the catalogue named like the catalogue does, from the
     * customer's words without quantities ("telur omega 2 tray" → "Telur Omega (tray)").
     */
    public static function label(string $text, ?string $unit): string
    {
        $name = preg_replace('/\b\d+(?:[.,]\d+)?\b/u', ' ', mb_strtolower($text));
        if ($unit) {
            $name = preg_replace('/\b' . preg_quote(mb_strtolower($unit), '/') . '\b/u', ' ', $name);
        }
        $name = trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N}\s\/.,-]+/u', ' ', $name)), ' ,.-');
        $name = $name !== '' ? mb_convert_case($name, MB_CASE_TITLE) : Str::limit(trim($text), 80, '');
        return Str::limit($name, 90, '') . ($unit ? ' (' . mb_strtolower(trim($unit)) . ')' : '');
    }

    /** "Telur Omega (tray)" → "Telur Omega" */
    public static function bareName(string $label): string
    {
        return trim(preg_replace('/\s*\([^)]*\)\s*$/u', '', $label)) ?: $label;
    }

    private function shop(int $merchantId): string
    {
        return (string) (Merchant::withoutGlobalScopes()->whereKey($merchantId)->value('company_name') ?: 'toko kami');
    }

    private function tz(WaIntake $intake): string
    {
        return UnansweredWatcher::timezone((int) $intake->merchant_id);
    }

    public static function qty(float $q): string
    {
        return rtrim(rtrim(number_format($q, 3, ',', ''), '0'), ',');
    }

    public static function localPhone(string $waId): string
    {
        return str_starts_with($waId, '62') ? '0' . substr($waId, 2) : '+' . $waId;
    }
}
