<?php

namespace App\Services\Intake;

/**
 * Questions about the merchant's products, answered from Hontal's own data without the model:
 * "ada barang apa saja?" / "yang ready produk apa?" (the list), "harga telur berapa?" (prices),
 * "galon ready?" / "stok telur masih ada?" (stock). Products are recognised by the words of
 * their names in the catalogue. A message with numbers (an order) or a word that is not a
 * product of the shop ("harga beras?" where there is no beras) is not answered here.
 */
final class CatalogueQuestions
{
    public const LIST = 'list';
    public const PRICE = 'price';
    public const STOCK = 'stock';

    private const ALIASES = [
        'brp' => 'berapa', 'brapa' => 'berapa', 'brpa' => 'berapa', 'hrg' => 'harga', 'hrga' => 'harga', 'harganya' => 'harga',
        'stock' => 'stok', 'stoknya' => 'stok', 'stocknya' => 'stok', 'rdy' => 'ready', 'redy' => 'ready', 'redi' => 'ready', 'readi' => 'ready',
        'aja' => 'saja', 'aj' => 'saja', 'ap' => 'apa', 'brg' => 'barang', 'brang' => 'barang', 'barangnya' => 'barang',
        'prduk' => 'produk', 'produknya' => 'produk', 'jualan' => 'jual', 'dijual' => 'jual', 'jualannya' => 'jual',
        'emag' => 'emang', 'emg' => 'emang', 'mang' => 'emang',
        'pricelist' => 'katalog', 'katalognya' => 'katalog', 'menunya' => 'menu', 'msh' => 'masih', 'tersedia' => 'ready',
    ];

    /** Words around a product question that are not a product (also used by CustomQuestions) */
    public const FILLERS = [
        'harga', 'berapa', 'stok', 'ready', 'ada', 'masih', 'apa', 'saja', 'yang', 'ya', 'yah', 'kak', 'ka', 'kk', 'min', 'admin', 'sis', 'gan',
        'pak', 'bu', 'mas', 'mba', 'mbak', 'teh', 'aa', 'sih', 'dong', 'deh', 'nih', 'ini', 'itu', 'tuh', 'nya', 'kah', 'untuk', 'buat',
        'per', 'satu', 'sekarang', 'skrg', 'hari', 'gak', 'ga', 'nggak', 'tidak', 'belum', 'sudah', 'udah', 'mau', 'tanya', 'nanya', 'boleh',
        'bisa', 'kalau', 'kalo', 'klo', 'di', 'ke', 'toko', 'sini', 'situ', 'barang', 'produk', 'jual', 'semua', 'semuanya', 'list', 'daftar',
        'katalog', 'menu', 'lagi', 'lg', 'kosong', 'habis', 'masi', 'apakah', 'gimana', 'gmn', 'info', 'infonya', 'mohon', 'tolong', 'dan', 'sama',
        'atau', 'nih', 'halo', 'hai', 'permisi', 'p', 'pagi', 'siang', 'sore', 'malam',
        'minta', 'mintak', 'kasih', 'kasi', 'liat', 'lihat', 'tau', 'tahu', 'cek', 'share', 'kirimin', 'infoin', 'dulu', 'dl', 'aku', 'saya', 'sy',
        // acknowledgements before the question: "ooh baik kak, adanya apa aja?"
        'oh', 'ooh', 'oo', 'ohh', 'baik', 'oke', 'ok', 'okay', 'okey', 'sip', 'siap', 'wah', 'hmm', 'terus', 'trus', 'jadi', 'emang', 'memang',
        'gitu', 'begitu', 'kakak', 'makasih', 'terima', 'yaudah', 'yasudah',
    ];

    private const UNIT_WORDS = ['kg', 'gr', 'g', 'ml', 'l', 'liter', 'pcs', 'pc', 'tray', 'galon', 'tabung', 'dus', 'pack', 'karung', 'bungkus', 'pouch', 'botol'];

    /**
     * @param list<array{id: int, product: string, name: string}> $entries the catalogue
     * @return array{kind: string, ids: list<int>}|null ids empty = the whole catalogue
     */
    public static function detect(string $text, array $entries): ?array
    {
        $words = self::words($text);
        if (!$words || count($words) > 16 || preg_match('/\d/', $text)) {
            return null;
        }
        $has = fn (string ...$w) => (bool) array_intersect($w, $words);
        $phrase = fn (string $p) => str_contains(' ' . implode(' ', $words) . ' ', " {$p} ");
        [$ids, $unknown] = self::products($words, $entries);

        $asksList = $phrase('apa saja') && $has('barang', 'produk', 'jual', 'ready', 'ada', 'stok', 'menu', 'harga')
            || $phrase('jual apa') || $phrase('produk apa') || $phrase('barang apa') || $phrase('ready apa') || $phrase('apa saja yang ready')
            || $has('katalog', 'menu') || $phrase('daftar harga') || $phrase('list harga') || $phrase('price list');
        if ($asksList && !$ids && !$unknown) {
            return ['kind' => self::LIST, 'ids' => []];
        }
        if ($unknown) {
            return null; // a product the shop does not have (or a word we do not know): the admin answers
        }
        if ($has('harga') || ($has('berapa') && $ids)) {
            return ['kind' => self::PRICE, 'ids' => $ids];
        }
        if ($ids && ($has('stok', 'ready') || ($has('ada') && $has('masih', 'ready', 'apa', 'kah', 'gak', 'ga', 'nggak', 'tidak'))
            || ($has('ada') && str_contains($text, '?')))) {
            return ['kind' => self::STOCK, 'ids' => $ids];
        }
        if ($has('stok') && !$ids) {
            return ['kind' => self::STOCK, 'ids' => []];
        }
        return $asksList ? ['kind' => self::LIST, 'ids' => []] : null;
    }

    /** Catalogue entries named in the message, and whether a word was left that is no product of the shop */
    private static function products(array $words, array $entries): array
    {
        $scores = [];
        $used = [];
        foreach ($entries as $e) {
            foreach (self::nameWords($e['product']) as $token) {
                if (in_array($token, $words, true)) {
                    $scores[$e['id']] = ($scores[$e['id']] ?? 0) + 1;
                    $used[$token] = true;
                }
            }
        }
        // "telur omega": the products matching the most words (not every "telur")
        $best = $scores ? max($scores) : 0;
        $ids = array_keys(array_filter($scores, fn ($n) => $n === $best));
        $left = array_filter($words, fn ($w) => !isset($used[$w]) && !in_array($w, self::FILLERS, true)
            && !in_array($w, self::UNIT_WORDS, true) && mb_strlen($w) > 2);
        return [array_values(array_unique($ids)), (bool) $left];
    }

    /** A product of the shop is named in the message ("galon 2", "telurnya 3 kg") */
    public static function mentionsProduct(string $text, array $entries): bool
    {
        $words = self::words($text);
        foreach ($entries as $e) {
            if (array_intersect(self::nameWords($e['product']), $words)) {
                return true;
            }
        }
        return false;
    }

    /** "Telur Omega (tray)" → telur, omega; "Aqua Galon 19L" → aqua, galon */
    private static function nameWords(string $product): array
    {
        $tokens = preg_split('/[^\p{L}]+/u', mb_strtolower($product), -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_filter($tokens, fn ($t) => mb_strlen($t) >= 3 && !in_array($t, ['kg', 'ml', 'pcs', 'isi', 'ulang'], true)));
    }

    /** Lower-case words, with common short forms spelled out and "telurnya" → telur */
    public static function words(string $text): array
    {
        $out = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) as $w) {
            $w = self::ALIASES[$w] ?? $w;
            if (mb_strlen($w) > 4 && str_ends_with($w, 'nya')) { // "telurnya" → telur
                $w = self::ALIASES[mb_substr($w, 0, -3)] ?? mb_substr($w, 0, -3);
            }
            $out[] = $w;
        }
        return $out;
    }
}
