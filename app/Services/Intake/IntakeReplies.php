<?php

namespace App\Services\Intake;

use App\Models\TenantWaSetting;
use App\Models\WaIntake;

/**
 * Everything the bot says, in casual Indonesian. Fixed texts: the AI never writes to the
 * customer. "kak" by default, or "Bu"/"Pak" once the customer asks for it. Most texts can be
 * reworded per merchant (ChatbotTexts: the owner's page, approved by Hontal); the defaults live
 * there too. The order summary and the price list keep their fixed layout.
 */
class IntakeReplies
{
    public const PAYMENT_LABELS = ['cod' => 'Bayar di tempat (COD)', 'transfer' => 'Transfer bank', 'gateway' => 'QRIS / e-wallet'];

    public const DEFAULT_GREETING = 'Halo kak 😊 Mau pesan apa kak?';

    public const DEFAULT_BOT_REPLY = 'Iya kak, kami sistem otomatis yang bantu toko {toko} mencatat pesanan 😊 Tapi admin toko standby kalau kakak mau pesan langsung ke admin.';

    public const DEFAULT_CANNOT_ANSWER = 'Untuk itu kami belum bisa jawab kak, sudah kami sampaikan ke admin ya. Admin sebentar lagi akan membalas kakak langsung 😊';

    public const DEFAULT_CHANGE_REPLY = 'Baik kak, permintaannya sudah kami sampaikan ke admin ya, admin akan konfirmasi sebentar lagi 😊';

    public function __construct(private readonly WaIntake $intake, private readonly string $shop, private readonly ?TenantWaSetting $settings = null) {}

    /** kak, Bu or Pak inside a sentence */
    public function s(): string
    {
        return match ($this->intake->salutation) { 'bu' => 'Bu', 'pak' => 'Pak', default => 'kak' };
    }

    /** The first message when the bot asks what to order */
    public function greeting(): string
    {
        return $this->text('greeting');
    }

    /** In front of the first message when the bot already knows what is ordered */
    public function hello(): string
    {
        return $this->text('hello');
    }

    /** A first-time customer who wants to order: everything asked at once */
    public function orderForm(): string
    {
        return $this->text('order_form');
    }

    public function askItems(): string
    {
        return $this->text('ask_items');
    }

    public function askQuantity(string $item): string
    {
        return $this->text('ask_quantity', ['produk' => $item]);
    }

    /** A product the shop does not have; the list of what it has follows */
    public function notAvailable(string $items): string
    {
        return $this->text('not_available', ['produk' => $items]);
    }

    public function askSavedAddress(string $address): string
    {
        return $this->text('ask_saved_address', ['alamat' => $address]);
    }

    public function askLocation(): string
    {
        return $this->text('ask_location');
    }

    /** The prices and the total, sent before the address is asked */
    public function breakdown(array $lines, float $total): string
    {
        return implode("\n", $lines) . "\nTotal " . self::rupiah($total) . " ya {$this->s()}.";
    }

    public function vagueAddress(): string
    {
        return $this->text('vague_address');
    }

    public function confirmShared(string $address): string
    {
        return $this->text('confirm_shared', ['alamat' => $address]);
    }

    public function confirmPin(): string
    {
        return $this->text('confirm_pin');
    }

    /** The written address is near the pin the customer sent: the pin stays, the address is the driver's note */
    public function pinWithNote(string $address): string
    {
        return $this->text('pin_with_note', ['alamat' => $address]);
    }

    /** The written address cannot be placed on the map: the pin stays with the note, asked once */
    public function confirmPinNote(string $address): string
    {
        return $this->text('confirm_pin_note', ['alamat' => $address]);
    }

    public function addressNote(string $address): string
    {
        return $this->text('address_note', ['alamat' => $address]);
    }

    public function askAddressDetail(): string
    {
        return $this->text('ask_address_detail');
    }

    public function outOfArea(float $km): string
    {
        return $this->text('out_of_area', ['km' => number_format($km, 1, ',', '.')]);
    }

    public function needsPrice(array $items): string
    {
        return 'Untuk ' . implode(', ', $items) . " admin cek dulu ketersediaan dan harganya ya {$this->s()}, sebentar 🙏";
    }

    public function stillWaiting(): string
    {
        return $this->text('still_waiting');
    }

    public function askName(): string
    {
        return $this->text('ask_name');
    }

    public function askPayment(): string
    {
        return $this->text('ask_payment');
    }

    public function paymentNotAvailable(array $methods): string
    {
        return $this->text('payment_not_available', ['metode' => implode(' atau ', array_map(fn ($m) => self::PAYMENT_LABELS[$m], $methods))]);
    }

    public function summary(array $lines, float $total, string $address, ?string $detail, string $day, string $payment, ?string $notes, ?string $name): string
    {
        $text = "Ringkasan pesanan {$this->s()} 📝\n" . implode("\n", $lines) . "\n*Total: " . self::rupiah($total) . "*\n\n"
            . "📍 {$address}" . ($detail ? "\n🏠 {$detail}" : '') . "\n📅 Diantar: {$day}\n💳 {$payment}"
            . ($name ? "\n👤 Atas nama: {$name}" : '')
            . ($notes ? "\n📝 Catatan: {$notes}" : '');
        return mb_substr($text, 0, 960) . "\n\nSudah benar {$this->s()}?";
    }

    public function askChange(): string
    {
        return $this->text('ask_change');
    }

    public function orderCreated(string $orderNumber, string $day, float $total, string $method): string
    {
        $pay = $method === 'cod' ? 'Pembayaran di tempat ' . self::rupiah($total) . '.' : 'Pembayaran sudah diterima.';
        return $this->text('order_created', ['no_pesanan' => $orderNumber, 'hari' => $day, 'pembayaran' => $pay]);
    }

    public function transferInstructions(float $total, string $bank): string
    {
        return $this->text('transfer_instructions', ['total' => self::rupiah($total), 'rekening' => $bank]);
    }

    public function askProof(): string
    {
        return $this->text('ask_proof');
    }

    public function proofReceived(): string
    {
        return $this->text('proof_received');
    }

    public function paymentLink(float $total, string $url): string
    {
        return $this->text('payment_link', ['total' => self::rupiah($total), 'link' => $url]);
    }

    /** "Is this a bot?": honest, never a person */
    public function botDisclosure(): string
    {
        return $this->text('bot_disclosure');
    }

    /** Something the bot cannot answer (no longer sent: such messages wait for the admin) */
    public function cannotAnswer(): string
    {
        return $this->fill(trim((string) $this->settings?->intake_cannot_answer) ?: self::DEFAULT_CANNOT_ANSWER);
    }

    /** Products answered from the catalogue: the list, the prices or the stock */
    public function catalogue(string $kind, array $lines, int $more): string
    {
        $head = $this->text(match ($kind) { 'price' => 'catalogue_price', 'stock' => 'catalogue_stock', default => 'catalogue_list' });
        return $head . "\n" . implode("\n", $lines) . ($more > 0 ? "\n…dan {$more} produk lain" : '');
    }

    /** After the catalogue, when nothing is ordered yet */
    public function askWhich(): string
    {
        return $this->text('ask_which');
    }

    /** A change to an order already made: the admin confirms */
    public function changeReceived(): string
    {
        return $this->text('change_received');
    }

    /** "Where is my order?" while no driver has it yet */
    public function stillProcessing(): string
    {
        return $this->text('still_processing');
    }

    /** "Where is my order?" while it is on the way and there is no tracking link to send */
    public function onTheWay(): string
    {
        return $this->text('on_the_way');
    }

    /** "Where is my order?" after it was delivered */
    public function delivered(string $orderNumber, ?string $time): string
    {
        return $this->text('delivered', ['no_pesanan' => $orderNumber, 'pukul' => $time ? " pukul {$time}" : '']);
    }

    public function voiceNote(): string
    {
        return $this->text('voice_note');
    }

    public function handover(): string
    {
        return $this->text('handover');
    }

    public function cancelled(): string
    {
        return $this->text('cancelled');
    }

    public function reminder(): string
    {
        return $this->text('reminder');
    }

    /** The approved reply to one of the owner's custom questions */
    public function custom(string $reply): string
    {
        return $this->fill($reply);
    }

    public static function rupiah(float $value): string
    {
        return 'Rp ' . number_format($value, 0, ',', '.');
    }

    /** A standard text: the merchant's approved wording, else the default (ChatbotTexts) */
    private function text(string $key, array $vars = []): string
    {
        return $this->fill(ChatbotTexts::template((int) $this->intake->merchant_id, $key, $this->settings), $vars);
    }

    /** "kak" turned into Bu/Pak where asked, then the placeholders filled in (a filled-in value is never changed) */
    private function fill(string $template, array $vars = []): string
    {
        $map = [];
        foreach ($vars + ['toko' => $this->shop, 'shop' => $this->shop] as $name => $value) {
            $map['{' . $name . '}'] = (string) $value;
        }
        return strtr(self::salute($template, (string) $this->intake->salutation), $map);
    }

    /** "kak" / "kakak" → "Bu" / "Ibu" or "Pak" / "Bapak" (whole words; always capitalised, as a polite form) */
    public static function salute(string $text, string $salutation): string
    {
        if (!in_array($salutation, ['bu', 'pak'], true)) {
            return $text;
        }
        [$long, $short] = $salutation === 'bu' ? ['Ibu', 'Bu'] : ['Bapak', 'Pak'];
        return preg_replace_callback('/\b(kakak|kak)\b/iu', fn ($m) => mb_strtolower($m[1]) === 'kakak' ? $long : $short, $text);
    }
}
