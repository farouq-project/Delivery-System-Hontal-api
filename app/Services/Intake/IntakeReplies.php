<?php

namespace App\Services\Intake;

use App\Models\WaIntake;

/**
 * Everything the bot says, in casual Indonesian. Fixed texts: the AI never writes to the
 * customer. "kak" by default, or "Bu"/"Pak" once the customer asks for it.
 */
class IntakeReplies
{
    public const PAYMENT_LABELS = ['cod' => 'Bayar di tempat (COD)', 'transfer' => 'Transfer bank', 'gateway' => 'QRIS / e-wallet'];

    public function __construct(private readonly WaIntake $intake, private readonly string $shop) {}

    /** kak, Bu or Pak inside a sentence */
    public function s(): string
    {
        return match ($this->intake->salutation) { 'bu' => 'Bu', 'pak' => 'Pak', default => 'kak' };
    }

    /** First message of every intake: says it is the shop's automated assistant */
    public function hello(): string
    {
        return "Halo {$this->s()} 😊 Saya asisten otomatis {$this->shop}, saya bantu catat pesanannya ya.";
    }

    public function askItems(): string
    {
        return "Mau pesan apa saja dan berapa jumlahnya {$this->s()}? Contoh: \"galon 2, gas 3 kg 1\"";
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
        return "Boleh kirim lokasi pengantarannya {$this->s()}? Tekan tombol di bawah untuk kirim lokasi (sharelock), atau ketik alamat lengkapnya 🙏";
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

    public function summary(array $lines, float $total, string $address, string $day, string $payment, ?string $notes, ?string $name): string
    {
        $text = "Ringkasan pesanan {$this->s()} 📝\n" . implode("\n", $lines) . "\n*Total: " . self::rupiah($total) . "*\n\n"
            . "📍 {$address}\n📅 Diantar: {$day}\n💳 {$payment}"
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

    public function botDisclosure(): string
    {
        return "Saya asisten otomatis dari {$this->shop} {$this->s()} 😊 Kalau mau dibantu admin langsung, tinggal bilang ya.";
    }

    public function forwardQuestion(): string
    {
        return "Untuk pertanyaan itu nanti admin yang jawab ya {$this->s()} 🙏";
    }

    public function trackingForwarded(): string
    {
        return "Untuk pesanan sebelumnya, admin yang cek ya {$this->s()} 🙏";
    }

    public function voiceNote(): string
    {
        return "Maaf {$this->s()}, saya belum bisa membaca pesan suara 🙏 Boleh diketik ya.";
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
        return "{$this->cap()}, pesanannya mau dilanjut? 😊";
    }

    public static function rupiah(float $value): string
    {
        return 'Rp ' . number_format($value, 0, ',', '.');
    }

    private function cap(): string
    {
        return ucfirst($this->s());
    }
}
