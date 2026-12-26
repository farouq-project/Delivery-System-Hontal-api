<?php

namespace App\Services\Intake;

use App\Models\ChatbotReply;
use App\Models\TenantWaSetting;
use Illuminate\Support\Facades\Cache;

/**
 * The bot's texts a merchant owner can reword (with Hontal's approval), and the owner's custom
 * questions. Every text is written with "kak" (turned into Bu/Pak when the customer asks for it)
 * and {placeholders} the bot fills in. What the bot uses: the merchant's approved text, else the
 * older per-merchant setting (four texts that used to be edited in Settings → WhatsApp), else
 * the default below. The defaults are exactly what the bot said before this page existed.
 */
final class ChatbotTexts
{
    /** The feature that shows the owner's page (switched on and off by Hontal per merchant) */
    public const FEATURE = 'chatbot_replies';

    /** At most this many custom questions per merchant */
    public const MAX_QUESTIONS = 40;

    /** Placeholders every text may use */
    public const COMMON_VARS = ['toko' => 'nama toko Anda'];

    /**
     * key => group, label, when it is sent, the default text, its placeholders (name => meaning),
     * the ones it must keep, and the older setting it replaces.
     */
    public const KEYS = [
        'greeting' => ['group' => 'Mulai', 'label' => 'Pesan pertama', 'hint' => 'Saat bot mulai melayani dan menanyakan mau pesan apa.',
            'default' => IntakeReplies::DEFAULT_GREETING, 'legacy' => 'intake_greeting'],
        'hello' => ['optional' => true, 'default_on' => true, 'off' => 'Tidak ada sapaan pembuka: bot langsung menjawab.', 'group' => 'Mulai', 'label' => 'Sapaan pembuka', 'hint' => 'Di depan jawaban pertama bot, bila pelanggan langsung menyebut pesanannya.',
            'default' => 'Halo kak 😊'],
        'bot_disclosure' => ['optional' => true, 'default_on' => true, 'off' => 'Bot tidak menjawab pertanyaan "ini bot ya?": pesan menunggu admin (dengan pengingat).', 'group' => 'Mulai', 'label' => 'Jawaban "ini bot ya?"', 'hint' => 'Saat pelanggan bertanya apakah yang membalas bot. Harus jujur: bot bukan orang.',
            'default' => IntakeReplies::DEFAULT_BOT_REPLY, 'legacy' => 'intake_bot_reply'],

        'catalogue_list' => ['group' => 'Produk', 'label' => 'Judul daftar produk', 'hint' => 'Di atas daftar produk, harga dan stok ("ada produk apa saja?").',
            'default' => 'Produk yang tersedia ya kak 😊'],
        'catalogue_price' => ['group' => 'Produk', 'label' => 'Judul daftar harga', 'hint' => 'Di atas daftar harga ("harga telur berapa?").',
            'default' => 'Harganya ya kak 😊'],
        'catalogue_stock' => ['group' => 'Produk', 'label' => 'Judul daftar stok', 'hint' => 'Di atas daftar stok ("galon ready?").',
            'default' => 'Stoknya ya kak 😊'],
        'not_available' => ['group' => 'Produk', 'label' => 'Barang tidak tersedia', 'hint' => 'Saat pelanggan memesan barang yang tidak ada di katalog. Di bawahnya bot menampilkan produk yang tersedia.',
            'default' => 'Maaf kak, {produk} belum tersedia 🙏', 'vars' => ['produk' => 'barang yang diminta'], 'required' => ['produk']],
        'ask_which' => ['optional' => true, 'default_on' => true, 'off' => 'Setelah daftar produk bot tidak menanyakan mau pesan yang mana.', 'group' => 'Produk', 'label' => 'Setelah daftar produk', 'hint' => 'Di bawah daftar produk, bila pelanggan belum memesan apa pun.',
            'default' => 'Mau pesan yang mana kak? Tulis nama barang dan jumlahnya ya 😊'],

        'order_form' => ['optional' => true, 'default_on' => false, 'off' => 'Pelanggan baru ditanya satu per satu seperti biasa.', 'group' => 'Pesanan', 'label' => 'Formulir pesanan (pelanggan baru)',
            'hint' => 'Untuk pelanggan baru yang mau pesan (bila formulir dinyalakan di Pengaturan): semua data diminta sekaligus.',
            'default' => "Baik kak, untuk pemesanan mohon bantu dilengkapi ya kak 😊\n\nNama:\nProduk dan jumlah:\nAlamat: (tulis juga patokannya jika ada)\nSpecial request: (dikirim besok / disimpan di atas meja / extra kerupuk, dll)"],
        'ask_items' => ['group' => 'Pesanan', 'label' => 'Menanyakan barang', 'hint' => 'Saat bot menanyakan lagi mau pesan apa.',
            'default' => 'Mau pesan apa kak? Tulis nama barang dan jumlahnya ya 😊'],
        'ask_quantity' => ['group' => 'Pesanan', 'label' => 'Menanyakan jumlah', 'hint' => 'Saat jumlah barang belum disebut.',
            'default' => 'Untuk {produk}, berapa jumlahnya kak?', 'vars' => ['produk' => 'nama barang'], 'required' => ['produk']],
        'ask_change' => ['group' => 'Pesanan', 'label' => 'Menanyakan yang mau diubah', 'hint' => 'Saat pelanggan menjawab ringkasan pesanan dengan "ubah".',
            'default' => 'Baik kak, mau ubah bagian mana? (barang, jumlah, alamat, hari antar atau pembayaran)'],
        'ask_name' => ['group' => 'Pesanan', 'label' => 'Menanyakan nama', 'hint' => 'Untuk pelanggan baru yang belum diketahui namanya.',
            'default' => 'Pesanannya atas nama siapa kak?'],
        'still_waiting' => ['optional' => true, 'default_on' => true, 'off' => 'Bot diam saat lokasi di luar area sedang dicek admin.', 'group' => 'Pesanan', 'label' => 'Masih dicek admin', 'hint' => 'Saat lokasi di luar area sedang dicek admin dan pelanggan menulis lagi.',
            'default' => 'Masih dicek admin ya kak, sebentar 🙏'],
        'voice_note' => ['optional' => true, 'default_on' => true, 'off' => 'Pesan suara tidak dibalas bot: menunggu admin (dengan pengingat).', 'group' => 'Pesanan', 'label' => 'Pesan suara', 'hint' => 'Saat pelanggan mengirim pesan suara.',
            'default' => 'Maaf kak, kami belum bisa membaca pesan suara 🙏 Boleh diketik ya.'],
        'reminder' => ['optional' => true, 'default_on' => true, 'off' => 'Bot tidak mengingatkan pelanggan yang lama tidak membalas.', 'group' => 'Pesanan', 'label' => 'Pengingat', 'hint' => 'Bila pelanggan lama tidak membalas saat pesanan belum selesai.',
            'default' => 'Kak, pesanannya mau dilanjut? 😊'],
        'cancelled' => ['optional' => true, 'default_on' => true, 'off' => 'Pesanan tetap dibatalkan, tanpa pesan ke pelanggan.', 'group' => 'Pesanan', 'label' => 'Pesanan dibatalkan', 'hint' => 'Saat pelanggan membatalkan pesanan.',
            'default' => 'Baik kak, pesanannya dibatalkan ya. Kalau mau pesan lagi tinggal chat 😊'],
        'handover' => ['optional' => true, 'default_on' => true, 'off' => 'Chat tetap diteruskan ke admin, tanpa pesan ke pelanggan.', 'group' => 'Pesanan', 'label' => 'Diteruskan ke admin', 'hint' => 'Saat pelanggan minta dibantu admin.',
            'default' => 'Baik kak, admin kami yang lanjut bantu ya 🙏'],

        'ask_location' => ['group' => 'Alamat', 'label' => 'Menanyakan alamat', 'hint' => 'Dengan tombol kirim lokasi, setelah total harga.',
            'default' => 'Mau dikirim ke alamat mana kak? Tekan tombol di bawah untuk kirim lokasi (sharelock), atau ketik alamat lengkapnya 🙏'],
        'ask_saved_address' => ['group' => 'Alamat', 'label' => 'Alamat biasa', 'hint' => 'Untuk pelanggan lama yang alamatnya sudah tersimpan.',
            'default' => "Diantar ke alamat biasa ya kak?\n📍 {alamat}", 'vars' => ['alamat' => 'alamat tersimpan'], 'required' => ['alamat']],
        'vague_address' => ['group' => 'Alamat', 'label' => 'Alamat kurang jelas', 'hint' => 'Saat alamat yang diketik tidak ketemu titiknya.',
            'default' => 'Alamatnya belum ketemu titik yang pas kak 🙏 Boleh kirim lokasi (sharelock) lewat tombol di bawah?'],
        'confirm_shared' => ['group' => 'Alamat', 'label' => 'Konfirmasi lokasi', 'hint' => 'Setelah pelanggan mengirim lokasi atau alamat.',
            'default' => "Lokasinya di sini ya kak?\n📍 {alamat}", 'vars' => ['alamat' => 'alamat lokasi'], 'required' => ['alamat']],
        'confirm_pin' => ['group' => 'Alamat', 'label' => 'Konfirmasi titik peta', 'hint' => 'Di bawah titik peta dari alamat yang diketik.',
            'default' => 'Titik di peta di atas sudah sesuai kak?'],
        'pin_with_note' => ['group' => 'Alamat', 'label' => 'Pin tetap, alamat jadi catatan', 'hint' => 'Pelanggan mengoreksi lokasi dengan alamat yang dekat dengan pin yang dikirim: pin dipakai, alamatnya jadi catatan kurir.',
            'default' => "Siap kak, lokasinya tetap dari pin tadi ya 😊\n📝 Catatan untuk kurir: {alamat}", 'vars' => ['alamat' => 'alamat yang diketik pelanggan'], 'required' => ['alamat']],
        'confirm_pin_note' => ['group' => 'Alamat', 'label' => 'Konfirmasi pin dengan catatan', 'hint' => 'Alamat koreksi belum ketemu di peta: pin tadi dipakai dengan catatan alamat, ditanyakan sekali.',
            'default' => "Alamatnya kami catat untuk kurir ya kak: {alamat}\nLokasinya tetap dari pin tadi, sudah pas kak?", 'vars' => ['alamat' => 'alamat yang diketik pelanggan'], 'required' => ['alamat']],
        'address_note' => ['group' => 'Alamat', 'label' => 'Catatan alamat', 'hint' => 'Di bawah titik peta baru saat alamat koreksi jauh dari pin yang dikirim.',
            'default' => '📝 Catatan untuk kurir: {alamat}', 'vars' => ['alamat' => 'alamat yang diketik pelanggan'], 'required' => ['alamat']],
        'ask_address_detail' => ['optional' => true, 'default_on' => true, 'off' => 'Bot tidak menanyakan detail alamat setelah lokasi dikirim.', 'group' => 'Alamat', 'label' => 'Detail alamat', 'hint' => 'Setelah lokasi dikirim, sekali saja.',
            'default' => 'Boleh ditambah detail alamatnya kak? (blok/no. rumah, patokan, mis. rumah pojok warna hijau)'],
        'out_of_area' => ['group' => 'Alamat', 'label' => 'Di luar area antar', 'hint' => 'Saat lokasi melebihi radius pengantaran.',
            'default' => 'Lokasi kak sekitar {km} km dari toko kami, di luar area antar biasa. Admin akan konfirmasi dulu ya kak 🙏',
            'vars' => ['km' => 'jarak dari toko']],

        'ask_payment' => ['group' => 'Pembayaran', 'label' => 'Menanyakan pembayaran', 'hint' => 'Dengan tombol cara bayar.',
            'default' => 'Pembayarannya mau pakai apa kak?'],
        'payment_not_available' => ['group' => 'Pembayaran', 'label' => 'Cara bayar tidak tersedia', 'hint' => 'Saat pelanggan memilih cara bayar yang tidak Anda terima.',
            'default' => 'Maaf kak, untuk sekarang pembayarannya bisa {metode} 🙏', 'vars' => ['metode' => 'cara bayar yang tersedia'], 'required' => ['metode']],
        'transfer_instructions' => ['group' => 'Pembayaran', 'label' => 'Petunjuk transfer', 'hint' => 'Setelah pelanggan setuju bayar transfer.',
            'default' => "Silakan transfer *{total}* ke:\n{rekening}\n\nLalu kirim foto bukti transfernya di chat ini ya kak 🙏",
            'vars' => ['total' => 'total bayar', 'rekening' => 'rekening Anda (dari pengaturan)'], 'required' => ['total', 'rekening']],
        'ask_proof' => ['group' => 'Pembayaran', 'label' => 'Menunggu bukti transfer', 'hint' => 'Saat pelanggan menulis sebelum mengirim bukti transfer.',
            'default' => 'Ditunggu foto bukti transfernya ya kak 🙏'],
        'proof_received' => ['optional' => true, 'default_on' => true, 'off' => 'Bukti transfer diterima tanpa pesan ke pelanggan (admin tetap diberi tahu).', 'group' => 'Pembayaran', 'label' => 'Bukti transfer diterima', 'hint' => 'Setelah foto bukti transfer masuk.',
            'default' => 'Bukti transfer sudah kami terima, admin cek dulu ya kak 🙏'],
        'payment_link' => ['group' => 'Pembayaran', 'label' => 'Link pembayaran', 'hint' => 'Untuk pembayaran QRIS / e-wallet.',
            'default' => "Silakan bayar *{total}* lewat link berikut (QRIS / e-wallet):\n{link}\n\nPesanan langsung kami proses setelah pembayaran masuk ya kak 🙏",
            'vars' => ['total' => 'total bayar', 'link' => 'link pembayaran'], 'required' => ['link']],
        'order_created' => ['group' => 'Pembayaran', 'label' => 'Pesanan tercatat', 'hint' => 'Saat pesanan dibuat.',
            'default' => "Pesanan sudah dicatat ✅\nNo. {no_pesanan}\nDiantar: {hari}\n{pembayaran}\nTerima kasih kak 🙏",
            'vars' => ['no_pesanan' => 'nomor pesanan', 'hari' => 'hari antar', 'pembayaran' => 'keterangan bayar (COD atau sudah dibayar)'],
            'required' => ['no_pesanan']],

        'change_received' => ['group' => 'Setelah pesanan', 'label' => 'Permintaan perubahan', 'hint' => 'Saat pelanggan minta mengubah pesanan yang sudah dibuat.',
            'default' => IntakeReplies::DEFAULT_CHANGE_REPLY, 'legacy' => 'intake_change_reply'],
        'still_processing' => ['optional' => true, 'default_on' => true, 'off' => '"Sudah sampai mana?" sebelum driver berangkat tidak dibalas bot: menunggu admin.', 'group' => 'Setelah pesanan', 'label' => 'Pesanan masih diproses', 'hint' => '"Sudah sampai mana?" sebelum driver berangkat.',
            'default' => 'Pesanannya masih diproses ya kak, nanti kami kabari saat driver sudah berangkat 😊'],
        'on_the_way' => ['optional' => true, 'default_on' => true, 'off' => 'Bila link pelacakan tidak dikirim, pertanyaan menunggu admin.', 'group' => 'Setelah pesanan', 'label' => 'Sedang diantar', 'hint' => '"Sudah sampai mana?" saat diantar (bila link pelacakan tidak dikirim).',
            'default' => 'Pesanannya sedang dalam pengantaran ya kak, mohon ditunggu 😊'],
        'delivered' => ['optional' => true, 'default_on' => true, 'off' => '"Sudah sampai mana?" setelah pesanan sampai tidak dibalas bot: menunggu admin.', 'group' => 'Setelah pesanan', 'label' => 'Sudah diantar', 'hint' => '"Sudah sampai mana?" setelah pesanan sampai.',
            'default' => 'Pesanan {no_pesanan} sudah diantar{pukul} ya kak. Terima kasih 🙏',
            'vars' => ['no_pesanan' => 'nomor pesanan', 'pukul' => '" pukul 10:15" bila jamnya diketahui']],
    ];

    /**
     * Whether the bot sends this text: an optional text switched off (approved by Hontal) is not
     * sent, and its step is skipped or left for the admin; every other text is always on.
     */
    public static function enabled(int $merchantId, string $key): bool
    {
        $def = self::KEYS[$key] ?? null;
        if (!$def || empty($def['optional'])) {
            return true;
        }
        return self::live($merchantId)['switches'][$key] ?? (bool) ($def['default_on'] ?? true);
    }

    /** The template the bot uses for a standard text: approved, else the older setting, else the default */
    public static function template(int $merchantId, string $key, ?TenantWaSetting $settings = null): string
    {
        $live = self::live($merchantId)['standard'][$key] ?? null;
        if ($live !== null && trim($live) !== '') {
            return $live;
        }
        $legacy = self::KEYS[$key]['legacy'] ?? null;
        if ($legacy && $settings && trim((string) $settings->{$legacy}) !== '') {
            return trim((string) $settings->{$legacy});
        }
        return self::KEYS[$key]['default'];
    }

    /** @return list<array{id: int, title: ?string, phrases: list<string>, reply: string}> the merchant's live custom questions */
    public static function questions(int $merchantId): array
    {
        // Plus the approved knowledge-base entries, only when Hontal switched them on for this merchant
        return array_merge(self::live($merchantId)['questions'], \App\Services\BotTraining\KnowledgeBase::liveQuestions($merchantId));
    }

    /** The merchant's live texts (cached; forgotten when Hontal approves a change) */
    public static function live(int $merchantId): array
    {
        return Cache::remember(self::cacheKey($merchantId), 600, function () use ($merchantId) {
            $all = ChatbotReply::withoutGlobalScopes()->where('merchant_id', $merchantId)->orderBy('id')->get();
            $rows = $all->where('is_live', true);
            return [
                'standard' => $rows->where('kind', ChatbotReply::STANDARD)->mapWithKeys(fn (ChatbotReply $r) => [$r->text_key => (string) $r->reply])->all(),
                'switches' => $all->where('kind', ChatbotReply::STANDARD)->whereNotNull('enabled')
                    ->mapWithKeys(fn (ChatbotReply $r) => [$r->text_key => (bool) $r->enabled])->all(),
                'questions' => $rows->where('kind', ChatbotReply::QUESTION)->map(fn (ChatbotReply $r) => [
                    'id' => $r->id, 'title' => $r->title, 'phrases' => array_values($r->phrases ?? []), 'reply' => (string) $r->reply,
                ])->values()->all(),
            ];
        });
    }

    public static function forget(int $merchantId): void
    {
        Cache::forget(self::cacheKey($merchantId));
    }

    /** Placeholders allowed in a text: its own and the common ones */
    public static function vars(string $key): array
    {
        return (self::KEYS[$key]['vars'] ?? []) + self::COMMON_VARS;
    }

    /**
     * What is wrong with an owner's text, in Indonesian (empty when fine): unknown placeholders,
     * or a placeholder the bot needs that was removed.
     *
     * @return list<string>
     */
    public static function problems(?string $key, string $text): array
    {
        $allowed = $key ? self::vars($key) : self::COMMON_VARS;
        $errors = [];
        preg_match_all('/\{([^{}]*)\}/u', $text, $m);
        foreach (array_unique($m[1]) as $name) {
            if (!array_key_exists($name, $allowed) && $name !== 'shop') {
                $errors[] = "{{$name}} tidak dikenal. Yang bisa dipakai: " . implode(', ', array_map(fn ($v) => "{{$v}}", array_keys($allowed))) . '.';
            }
        }
        foreach ($key ? (self::KEYS[$key]['required'] ?? []) : [] as $name) {
            if (!str_contains($text, "{{$name}}")) {
                $errors[] = "{{$name}} harus tetap ada di teks ini (" . self::vars($key)[$name] . ').';
            }
        }
        return $errors;
    }

    private static function cacheKey(int $merchantId): string
    {
        return "chatbot-replies:{$merchantId}";
    }
}
