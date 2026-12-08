<?php

namespace Tests\Unit;

use App\Services\Intake\Openers;
use PHPUnit\Framework\TestCase;

/** Greetings and order openers go on with the order; anything with content goes to the model */
class IntakeOpenersTest extends TestCase
{
    public function test_greetings_and_order_openers_with_typos(): void
    {
        foreach ([
            'Halo kak mau pesan bisa?', 'halo kak mau pesan', 'bisa pesan?', 'mau order dong', 'kak masih buka?', 'P', 'p', 'PP', 'permisi kak',
            'Haloooo kakk', 'hlo kk mo psn bsa?', 'permsi kak', 'assalamualaikum kak', 'Assalamu\'alaikum wr wb', 'misi kak mau pesen',
            'kak bisa order skrg ga?', 'selamat pagi kak', 'met siang min', 'kak ready?', 'pagi kak 🙏', 'Halo kak?', 'halo', 'punten teh',
            'Halo kak mau pesan lagi', 'ordr dong kak', 'masih buka ga kak?', 'mau beli dong kak', 'halo kak, mau pesan ya 😊',
        ] as $text) {
            $this->assertTrue(Openers::only($text), $text);
        }
    }

    public function test_messages_with_content_go_to_the_model(): void
    {
        foreach ([
            'mau pesan galon 2', 'halo kak, galon 1 ya', 'harga galon berapa kak?', 'kak ada promo?', 'ya', 'iya kak', 'bisa', 'kak', 'kak?',
            'ok kak', 'makasih kak', 'kak mau tanya dong', 'buka jam berapa kak?', 'besok pagi bisa kirim?', 'mau beli buku', 'kalau belum diantar besok aja',
            'kak sampai mana ya?', 'halo kak saya Rina', '🙏', '', 'mau pesan 2', 'kak pesanan saya kapan dikirim?', 'gak jadi kak',
        ] as $text) {
            $this->assertFalse(Openers::only($text), $text);
        }
    }
}
