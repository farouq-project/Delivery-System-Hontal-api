<?php

namespace Tests\Feature\ChatData;

use App\Services\ChatData\ChatImportParser;
use Tests\TestCase;

/** WhatsApp "Export chat" files: Android and iOS, Indonesian and English, with and without media */
class ChatImportParserTest extends TestCase
{
    private function only(array $parsed): array
    {
        return $parsed['threads'][0]['messages'];
    }

    public function test_android_indonesian(): void
    {
        $txt = "31/12/23 21.15 - Pesan dan panggilan dienkripsi secara end-to-end. Tidak seorang pun di luar chat ini yang dapat membacanya.\n"
             . "31/12/23 21.16 - Bu Sari: Kak mau pesan telur 2 kg\n"
             . "untuk besok pagi ya\n"
             . "31/12/23 21.17 - TelurKu: Siap kak 🙏\n"
             . "31/12/23 21.18 - Bu Sari: <Media tidak disertakan>\n"
             . "01/01/24 07.05 - Bu Sari: Pesan ini telah dihapus\n"
             . "01/01/24 07.06 - TelurKu: IMG-20240101-WA0003.jpg (file terlampir)\n"
             . "ini fotonya kak\n";
        $p = (new ChatImportParser())->parse(['Chat WhatsApp dengan Bu Sari.txt' => $txt]);
        $m = $this->only($p);
        $this->assertSame(['dmy', false], [$p['date_order'], $p['ambiguous']]);
        $this->assertSame('Bu Sari', $p['threads'][0]['title']);
        $this->assertSame(['system', null], [$m[0]['type'], $m[0]['sender']]);
        $this->assertSame(['2023-12-31 21:16:00', 'Bu Sari', 'text', "Kak mau pesan telur 2 kg\nuntuk besok pagi ya"], [$m[1]['sent_at'], $m[1]['sender'], $m[1]['type'], $m[1]['body']]);
        $this->assertSame(['TelurKu', 'Siap kak 🙏'], [$m[2]['sender'], $m[2]['body']]);
        $this->assertSame(['media', '[media tidak disertakan]'], [$m[3]['type'], $m[3]['body']]);
        $this->assertSame(['deleted', '2024-01-01 07:05:00'], [$m[4]['type'], $m[4]['sent_at']]);
        $this->assertSame(['media', 'IMG-20240101-WA0003.jpg', '[media] IMG-20240101-WA0003.jpg ini fotonya kak'], [$m[5]['type'], $m[5]['media'], $m[5]['body']]);
        $this->assertSame(['TelurKu'], ChatImportParser::suggestBusiness($p));
    }

    public function test_android_english_us_dates_with_am_pm(): void
    {
        $txt = "12/31/23, 9:15 PM - Messages and calls are end-to-end encrypted. No one outside of this chat, not even WhatsApp, can read or listen to them.\n"
             . "12/31/23, 9:16 PM - Sari: Hi, 2 trays please\n"
             . "1/1/24, 12:05 AM - Egg Shop: Sure! <This message was edited>\n"
             . "1/1/24, 12:30 PM - Sari: <Media omitted>\n";
        $p = (new ChatImportParser())->parse(['WhatsApp Chat with Sari.txt' => $txt]);
        $m = $this->only($p);
        $this->assertSame('mdy', $p['date_order']);
        $this->assertSame(['2023-12-31 21:16:00', 'Hi, 2 trays please'], [$m[1]['sent_at'], $m[1]['body']]);
        $this->assertSame(['2024-01-01 00:05:00', 'Sure!'], [$m[2]['sent_at'], $m[2]['body']]);
        $this->assertSame(['2024-01-01 12:30:00', 'media'], [$m[3]['sent_at'], $m[3]['type']]);
    }

    public function test_ios_indonesian_and_english_with_attachments(): void
    {
        $id = "[31/12/23 21.15.04] Bu Sari: \u{200E}Pesan dan panggilan dienkripsi secara end-to-end.\n"
            . "[31/12/23 21.16.10] Bu Sari: Kak stok telur omega ada?\n"
            . "[31/12/23 21.17.00] TelurKu: \u{200E}<terlampir: 00000005-PHOTO-2023-12-31-21-17-00.jpg>\n"
            . "[31/12/23 21.18.00] Bu Sari: \u{200E}gambar tidak disertakan\n";
        $p = (new ChatImportParser())->parse(['_chat.txt' => $id]);
        $m = $this->only($p);
        $this->assertSame('system', $m[0]['type']);
        $this->assertSame(['2023-12-31 21:16:10', 'Bu Sari', 'Kak stok telur omega ada?'], [$m[1]['sent_at'], $m[1]['sender'], $m[1]['body']]);
        $this->assertSame(['media', '00000005-PHOTO-2023-12-31-21-17-00.jpg'], [$m[2]['type'], $m[2]['media']]);
        $this->assertSame('media', $m[3]['type']);

        $en = "[12/31/23, 9:16:10\u{202F}PM] Sari: Hello\n[1/2/24, 8:00:00\u{202F}AM] Egg Shop: \u{200E}image omitted\n";
        $p2 = (new ChatImportParser())->parse(['WhatsApp Chat - Sari.txt' => $en]);
        $m2 = $this->only($p2);
        $this->assertSame(['mdy', 'Sari'], [$p2['date_order'], $p2['threads'][0]['title']]);
        $this->assertSame(['2023-12-31 21:16:10', '2024-01-02 08:00:00', 'media'], [$m2[0]['sent_at'], $m2[1]['sent_at'], $m2[1]['type']]);
    }

    public function test_ambiguous_dates_can_be_forced_and_zip_files_are_read(): void
    {
        $txt = "02/03/24 10.00 - Ani: pesan 1 tray\n02/03/24 10.05 - Toko: siap\n";
        $parser = new ChatImportParser();
        $p = $parser->parse(['Chat WhatsApp dengan Ani.txt' => $txt]);
        $this->assertSame(['dmy', true], [$p['date_order'], $p['ambiguous']]);
        $this->assertSame('2024-03-02 10:00:00', $this->only($p)[0]['sent_at']);
        $this->assertSame('2024-02-03 10:00:00', $this->only($parser->parse(['x.txt' => $txt], 'mdy'))[0]['sent_at']);

        $zipPath = tempnam(sys_get_temp_dir(), 'z');
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::OVERWRITE);
        $zip->addFromString('_chat.txt', $txt);
        $zip->addFromString('00000001-PHOTO-2024-03-02-10-00-00.jpg', 'binary');
        $zip->close();
        $p = $parser->parse(['WhatsApp Chat - Ani.zip' => file_get_contents($zipPath)]);
        @unlink($zipPath);
        $this->assertSame(['Ani', 2], [$p['threads'][0]['title'], count($this->only($p))]);
    }

    public function test_several_chats_find_the_business_as_the_sender_in_every_chat(): void
    {
        $p = (new ChatImportParser())->parse([
            'Chat WhatsApp dengan Ani.txt' => "05/03/24 10.00 - Ani: halo\n05/03/24 10.01 - TelurKu: halo kak\n",
            'Chat WhatsApp dengan Budi.txt' => "05/03/24 11.00 - Budi: pesan\n05/03/24 11.02 - TelurKu: siap\n",
        ]);
        $this->assertSame(['TelurKu'], ChatImportParser::suggestBusiness($p));
        $this->assertSame(['TelurKu' => 2, 'Ani' => 1, 'Budi' => 1], $p['senders']);
    }
}
