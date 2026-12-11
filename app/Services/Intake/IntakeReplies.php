<?php

namespace App\Services\Intake;

use App\Models\TenantWaSetting;
use App\Models\WaIntake;

/**
 * Everything the bot says, in casual Indonesian. Fixed texts: the AI never writes to the
 * customer. "kak" by default, or "Bu"/"Pak" once the customer asks for it. The greeting, the
 * answer to "is this a bot?", the hand-over text and the reply to a change request can be edited
 * per merchant.
 */
class IntakeReplies
{
    public const PAYMENT_LABELS = ['cod' => 'Bayar di tempat (COD)', 'transfer' => 'Transfer bank', 'gateway' => 'QRIS / e-wallet'];

    public const DEFAULT_GREETING = 'Halo kak 😊 Mau pesan apa kak?';

    public const DEFAULT_BOT_REPLY = 'Iya kak, kami sistem otomatis yang bantu toko {shop} mencatat pesanan 😊 Tapi admin toko standby kalau kakak mau pesan langsung ke admin.';

    public const DEFAULT_CANNOT_ANSWER = 'Untuk itu kami belum bisa jawab kak, sudah kami sampaikan ke admin ya. Admin sebentar lagi akan membalas kakak langsung 😊';

    public const DEFAULT_CHANGE_REPLY = 'Baik kak, permintaannya sudah kami sampaikan ke admin ya, admin akan konfirmasi sebentar lagi 😊';

    public function __construct(private readonly WaIntake $intake, private readonly string $shop, private readonly ?TenantWaSetting $settings = null) {}

    /** kak, Bu or Pak inside a sentence */
    public function s(): string
    {
        return match ($this->intake->salutation) { 'bu' => 'Bu', 'pak' => 'Pak', default => 'kak' };
    }

    /** The first message when the bot asks what to order (editable per merchant) */
    public function greeting(): string
    {
        return $this->own($this->settings?->intake_greeting, self::DEFAULT_GREETING);
    }

    /** In front of the first message when the bot already knows what is ordered */
    public function hello(): string
    {
        return "Halo {$this->s()} 😊";
    }

    public function askItems(): string
    {
        return "Mau pesan apa {$this->s()}? Tulis nama barang dan jumlahnya ya 😊";
    }

    public function askQuantity(string $item): string
    {
        return "Untuk {$item}, berapa jumlahnya {$this->s()}?";
    }

    public function askSavedAddress(string $address): string
    {
        return "Diantar ke alamat biasa ya {$this->s()}?\n📍 {$address}";
    }

    public function askLocation(): string
    {
        return "Mau dikirim ke alamat mana {$this->s()}? Tekan tombol di bawah untuk kirim lokasi (sharelock), atau ketik alamat lengkapnya 🙏";
    }

    /** The prices and the total, sent before the address is asked */
    public function breakdown(array $lines, float $total): string
    {
        return implode("\n", $lines) . "\nTotal " . self::rupiah($total) . " ya {$this->s()}.";
    }

    public function vagueAddress(): string
    {
        return "Alamatnya belum ketemu titik yang pas {$this->s()} 🙏 Boleh kirim lokasi (sharelock) lewat tombol di bawah?";
    }

    public function confirmShared(string $address): string
    {
        return "Lokasinya di sini ya {$this->s()}?\n📍 {$address}";
    }

    public function confirmPin(): string
    {
        return "Titik di peta di atas sudah sesuai {$this->s()}?";
    }

    public function askAddressDetail(): string
    {
        return "Boleh ditambah detail alamatnya {$this->s()}? (blok/no. rumah, patokan, mis. rumah pojok warna hijau)";
    }

    public function outOfArea(float $km): string
    {
        $km = number_format($km, 1, ',', '.');
        return "Lokasi {$this->s()} sekitar {$km} km dari toko kami, di luar area antar biasa. Admin akan konfirmasi dulu ya {$this->s()} 🙏";
    }

    public function needsPrice(array $items): string
    {
        return 'Untuk ' . implode(', ', $items) . " admin cek dulu ketersediaan dan harganya ya {$this->s()}, sebentar 🙏";
    }

    public function stillWaiting(): string
    {
        return "Masih dicek admin ya {$this->s()}, sebentar 🙏";
    }

    public function askName(): string
    {
        return "Pesanannya atas nama siapa {$this->s()}?";
    }

    public function askPayment(): string
    {
        return "Pembayarannya mau pakai apa {$this->s()}?";
    }

    public function paymentNotAvailable(array $methods): string
    {
        $list = implode(' atau ', array_map(fn ($m) => self::PAYMENT_LABELS[$m], $methods));
        return "Maaf {$this->s()}, untuk sekarang pembayarannya bisa {$list} 🙏";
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
        return "Baik {$this->s()}, mau ubah bagian mana? (barang, jumlah, alamat, hari antar atau pembayaran)";
    }

    public function orderCreated(string $orderNumber, string $day, float $total, string $method): string
    {
        $pay = $method === 'cod' ? 'Pembayaran di tempat ' . self::rupiah($total) . '.' : 'Pembayaran sudah diterima.';
        return "Pesanan sudah dicatat ✅\nNo. {$orderNumber}\nDiantar: {$day}\n{$pay}\nTerima kasih {$this->s()} 🙏";
    }

    public function transferInstructions(float $total, string $bank): string
    {
        return 'Silakan transfer *' . self::rupiah($total) . "* ke:\n{$bank}\n\nLalu kirim foto bukti transfernya di chat ini ya {$this->s()} 🙏";
    }

    public function askProof(): string
    {
        return "Ditunggu foto bukti transfernya ya {$this->s()} 🙏";
    }

    public function proofReceived(): string
    {
        return "Bukti transfer sudah kami terima, admin cek dulu ya {$this->s()} 🙏";
    }

    public function paymentLink(float $total, string $url): string
    {
        return 'Silakan bayar *' . self::rupiah($total) . "* lewat link berikut (QRIS / e-wallet):\n{$url}\n\nPesanan langsung kami proses setelah pembayaran masuk ya {$this->s()} 🙏";
    }

    /** "Is this a bot?": honest, never a person (editable per merchant) */
    public function botDisclosure(): string
    {
        return $this->own($this->settings?->intake_bot_reply, self::DEFAULT_BOT_REPLY);
    }

    /** Something the bot cannot answer: the admin takes over (editable per merchant) */
    public function cannotAnswer(): string
    {
        return $this->own($this->settings?->intake_cannot_answer, self::DEFAULT_CANNOT_ANSWER);
    }

    /** Products answered from the catalogue: the list, the prices or the stock */
    public function catalogue(string $kind, array $lines, int $more): string
    {
        $head = match ($kind) {
            'price' => "Harganya ya {$this->s()} 😊",
            'stock' => "Stoknya ya {$this->s()} 😊",
            default => "Produk yang tersedia ya {$this->s()} 😊",
        };
        return $head . "\n" . implode("\n", $lines) . ($more > 0 ? "\n…dan {$more} produk lain" : '');
    }

    /** After the catalogue, when nothing is ordered yet */
    public function askWhich(): string
    {
        return "Mau pesan yang mana {$this->s()}? Tulis nama barang dan jumlahnya ya 😊";
    }

    /** A change to an order already made: the admin confirms (editable per merchant) */
    public function changeReceived(): string
    {
        return $this->own($this->settings?->intake_change_reply, self::DEFAULT_CHANGE_REPLY);
    }

    /** "Where is my order?" while no driver has it yet */
    public function stillProcessing(): string
    {
        return "Pesanannya masih diproses ya {$this->s()}, nanti kami kabari saat driver sudah berangkat 😊";
    }

    /** "Where is my order?" while it is on the way and there is no tracking link to send */
    public function onTheWay(): string
    {
        return "Pesanannya sedang dalam pengantaran ya {$this->s()}, mohon ditunggu 😊";
    }

    /** "Where is my order?" after it was delivered */
    public function delivered(string $orderNumber, ?string $time): string
    {
        return "Pesanan {$orderNumber} sudah diantar" . ($time ? " pukul {$time}" : '') . " ya {$this->s()}. Terima kasih 🙏";
    }

    public function voiceNote(): string
    {
        return "Maaf {$this->s()}, kami belum bisa membaca pesan suara 🙏 Boleh diketik ya.";
    }

    public function handover(): string
    {
        return "Baik {$this->s()}, admin kami yang lanjut bantu ya 🙏";
    }

    public function cancelled(): string
    {
        return "Baik {$this->s()}, pesanannya dibatalkan ya. Kalau mau pesan lagi tinggal chat 😊";
    }

    public function reminder(): string
    {
        return ucfirst($this->s()) . ', pesanannya mau dilanjut? 😊';
    }

    public static function rupiah(float $value): string
    {
        return 'Rp ' . number_format($value, 0, ',', '.');
    }

    /** A merchant's own text (or the default), with {shop} filled in and kak turned into Bu/Pak when asked */
    private function own(?string $text, string $default): string
    {
        $text = trim((string) $text) !== '' ? trim((string) $text) : $default;
        return self::salute(str_replace('{shop}', $this->shop, $text), (string) $this->intake->salutation);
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
