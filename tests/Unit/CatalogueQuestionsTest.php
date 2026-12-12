<?php

namespace Tests\Unit;

use App\Services\Intake\CatalogueQuestions;
use PHPUnit\Framework\TestCase;

/** "ada barang apa saja?", "harga telur berapa?", "galon ready?": recognised against the shop's own products */
class CatalogueQuestionsTest extends TestCase
{
    private const CATALOGUE = [
        ['id' => 1, 'product' => 'Telur Omega', 'name' => 'Telur Omega (tray)'],
        ['id' => 2, 'product' => 'Telur Omega', 'name' => 'Telur Omega (kg)'],
        ['id' => 3, 'product' => 'Telur Ayam Kampung', 'name' => 'Telur Ayam Kampung (pcs)'],
        ['id' => 4, 'product' => 'Aqua Galon 19L', 'name' => 'Aqua Galon 19L (galon)'],
        ['id' => 5, 'product' => 'Gas Elpiji 3 kg', 'name' => 'Gas Elpiji 3 kg (tabung)'],
    ];

    private function detect(string $text): ?array
    {
        return CatalogueQuestions::detect($text, self::CATALOGUE);
    }

    public function test_the_product_list(): void
    {
        foreach (['ada barang apa saja?', 'kak yang ready produk apa', 'jual apa aja kak?', 'produk apa aja yang ready?', 'minta daftar harga dong',
                  'ada apa aja kak stoknya?', 'kak katalognya ada?', 'brg apa aj yg ready', 'Ooh baik kak, adanya apa aja kak?',
                  'oke kak, terus jual apa aja?'] as $text) {
            $this->assertSame(['kind' => 'list', 'ids' => []], $this->detect($text), $text);
        }
    }

    public function test_prices(): void
    {
        $this->assertSame(['kind' => 'price', 'ids' => [1, 2, 3]], $this->detect('harga telur berapa kak?'));
        $this->assertSame(['kind' => 'price', 'ids' => [1, 2]], $this->detect('telur omega brp ya?')); // the best match, not every telur
        $this->assertSame(['kind' => 'price', 'ids' => [4]], $this->detect('hrg galon skrg brp kak'));
        $this->assertSame(['kind' => 'price', 'ids' => []], $this->detect('harganya berapa aja kak?')); // all prices
    }

    public function test_stock(): void
    {
        $this->assertSame(['kind' => 'stock', 'ids' => [4]], $this->detect('galon ready?'));
        $this->assertSame(['kind' => 'stock', 'ids' => [1, 2, 3]], $this->detect('stok telur masih ada kak?'));
        $this->assertSame(['kind' => 'stock', 'ids' => [5]], $this->detect('masih ada gas?'));
        $this->assertSame(['kind' => 'stock', 'ids' => []], $this->detect('stoknya gimana kak'));
    }

    public function test_orders_other_questions_and_unknown_products_are_not_catalogue_questions(): void
    {
        foreach (['galon 2 ya kak', 'harga galon 2 berapa?', 'harga beras berapa kak?', 'ada promo ga?', 'jam berapa tutup kak?', 'ongkirnya berapa?',
                  'pesanan saya sampai mana?', 'halo kak mau pesan', 'makasih kak', 'kak bisa minta nota?', 'berapa lama sampainya?'] as $text) {
            $this->assertNull($this->detect($text), $text);
        }
    }
}
