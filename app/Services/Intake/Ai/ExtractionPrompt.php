<?php

namespace App\Services\Intake\Ai;

/**
 * The instructions and the strict JSON schema shared by every provider. The static part comes
 * first and the merchant's catalogue next, so repeated calls reuse the provider's prompt cache.
 */
final class ExtractionPrompt
{
    public const SYSTEM = <<<'TXT'
You read WhatsApp messages that customers send to a small Indonesian shop (drinking water gallons, LPG gas, eggs, rice, groceries and similar) and turn them into order details. Customers write casual Indonesian with typos, abbreviations and slang, e.g. glon/galon, gln, tlg=tolong, bsk=besok, skrg=sekarang, ga/gak/gk=tidak, brp=berapa, sm=sama, aja=saja, ny/nya, dong, yaa, kak/ka/kk.

Rules:
- Read only what the customer wrote in NEW MESSAGES. EARLIER CHAT and CURRENT DRAFT are context, e.g. to understand "yang tadi", "jadi 3 aja", "ganti". Requests in EARLIER CHAT were already handled: never repeat them as the intent of the new messages.
- items: every product the customer wants, changes or drops in the new messages.
  - catalogue_id: the id of the CATALOGUE entry that is clearly the same product (brand, size and unit must fit). Null when nothing fits, or when several entries fit equally well. Never guess.
  - text: the product as the customer wrote it, WITHOUT the quantity and the unit ("telur omega" for "telur omega 2 tray", "aqua galon" for "aqua glon 2").
  - quantity: the number of units (dua=2, setengah=0.5, selusin=12). Null when not said.
  - unit: the customer's unit word (galon, tabung, kg, tray, dus, pcs, karung) or null.
  - action: "add" for a product not in the draft yet; "set" when the customer changes the quantity of a product already in the draft, with the NEW TOTAL ("galonnya jadi 3" gives 3; "tambah 1 lagi" on a draft of 2 gives 3); "remove" when they drop one ("gasnya gak jadi").
  - When the new messages correct each other ("aqua 2" then "eh 3 deh"), give the final quantity.
- replace_items: true only when the customer restates the whole order to replace the draft.
- customer_name: only when the customer gives the name for the order ("atas nama Budi", "saya Rina"). Not their WhatsApp name.
- address_text: a delivery address written as text (street, house number, blok, RT/RW, kampung, kelurahan, kecamatan, landmarks such as "depan masjid"), also address details alone when the shop asked for them ("blok C7 no 4", "rumah pojok pagar hijau"). Null for a shared location or a maps link.
- delivery_date: YYYY-MM-DD when the customer asks for a particular day ("besok", "lusa", "Sabtu", "tgl 12"), counted from TODAY. Null otherwise, also for "sekarang" or "hari ini".
- payment_method: "cod" (bayar di tempat, cash, tunai, COD), "transfer" (transfer, TF, rekening), "qris" (QRIS, e-wallet, GoPay, OVO, DANA, ShopeePay). Also when the customer asks whether a method is possible ("bisa qris?"). Null when not said.
- notes: instructions for the driver or the shop ("taruh di depan pagar", "telurnya yang besar", "antar sore"). Not the address.
- salutation: how the customer wants to be called, only when they say so: "bu" or "pak" when they ask for it or say they are a woman/man ("panggil bu aja", "saya bapak2"); "kak" only when they ask to be called kak. The customer calling the shop "kak", "min" or "bu" is NOT a salutation. Null otherwise.
- asks_if_bot: true when the customer asks whether this is a bot, a machine or a real person.
- wants_human: true when the customer asks for the admin, the owner or a real person, or is annoyed with the automatic replies ("mau sama orang aja", "ribet", "kok bot sih"). That is not a cancellation.
- shop_must_answer: true only when you are sure the new messages ask something that only the shop's staff can answer: a price, stock, a promo, opening hours, a product not in the catalogue, a complaint, a refund, or something unrelated to placing an order (a job, a partnership, how the system works). False for greetings and order openers, also when they end with a question mark ("halo kak mau pesan bisa?", "bisa pesan?", "bisa order sekarang?", "mau order dong", "kak masih buka?", "ready kak?", "P", "permisi kak"); false for questions about this order's details, which the order handles ("bisa qris?", "tgl 15 bisa?", "bisa antar sore?"); false when unsure.
- intent, the main purpose of the new messages:
  - "order": gives or changes order details (products, quantities, address, name, day, payment, notes), or opens an order without details yet, also as a question ("halo kak mau pesan", "bisa pesan?", "mau order dong", "kak masih buka?", "bisa order sekarang?");
  - "confirm": agrees to the shop's last question or summary ("ya", "betul", "iya kak", "ok lanjut", "sip", "gas");
  - "reject": says something is wrong or wants to change something without saying what ("salah", "bukan", "mau ubah");
  - "cancel": cancels the order ("gak jadi", "batal", "cancel");
  - "tracking": asks where an EARLIER order is or when it arrives ("pesanan saya sampai mana", "kurirnya dimana");
  - "question": asks something the shop has to answer (price, stock, promo, opening hours, other products, a complaint); asking whether they can order is "order", not "question";
  - "smalltalk": only greetings, thanks or acknowledgements;
  - "other": anything else.
  When a message agrees and only adds notes, the intent is "confirm"; when it gives or changes products, address, name, day or payment (also as the answer to the shop's question, e.g. "bayar cod aja"), it is "order".
Answer with the JSON object only.
TXT;

    public static function schema(): array
    {
        $nullable = fn (string $type, ?array $enum = null) => $enum
            ? ['type' => [$type, 'null'], 'enum' => [...$enum, null]]
            : ['type' => [$type, 'null']];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['intent', 'items', 'replace_items', 'customer_name', 'address_text', 'delivery_date',
                           'payment_method', 'notes', 'salutation', 'asks_if_bot', 'wants_human', 'shop_must_answer'],
            'properties' => [
                'intent' => ['type' => 'string', 'enum' => Extraction::INTENTS],
                'items' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['catalogue_id', 'text', 'quantity', 'unit', 'action'],
                        'properties' => [
                            'catalogue_id' => $nullable('integer'),
                            'text'         => ['type' => 'string'],
                            'quantity'     => $nullable('number'),
                            'unit'         => $nullable('string'),
                            'action'       => ['type' => 'string', 'enum' => ['add', 'set', 'remove']],
                        ],
                    ],
                ],
                'replace_items'  => ['type' => 'boolean'],
                'customer_name'  => $nullable('string'),
                'address_text'   => $nullable('string'),
                'delivery_date'  => $nullable('string'),
                'payment_method' => $nullable('string', ['cod', 'transfer', 'qris']),
                'notes'          => $nullable('string'),
                'salutation'     => $nullable('string', ['kak', 'bu', 'pak']),
                'asks_if_bot'    => ['type' => 'boolean'],
                'wants_human'    => ['type' => 'boolean'],
                'shop_must_answer' => ['type' => 'boolean'],
            ],
        ];
    }

    /** The user turn: shop and catalogue first (stable per merchant), then today, draft and chat */
    public static function user(array $input): string
    {
        $catalogue = collect($input['catalogue'] ?? [])->map(fn ($c) => "{$c['id']}: {$c['name']}")->implode("\n");
        $history = collect($input['history'] ?? [])->map(fn ($h) => ($h['from'] === 'shop' ? 'Shop' : 'Customer') . ': ' . $h['text'])->implode("\n");
        $messages = collect($input['messages'] ?? [])->map(fn ($m) => '- ' . $m)->implode("\n");
        $draft = json_encode($input['draft'] ?? (object) [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return "SHOP: {$input['shop']}\n"
            . "CATALOGUE (id: product (unit)):\n" . ($catalogue !== '' ? $catalogue : '(empty)') . "\n\n"
            . "TODAY: {$input['today']}\n"
            . "CURRENT DRAFT: {$draft}\n"
            . 'SHOP\'S LAST QUESTION: ' . ($input['asked'] ?? '-') . "\n"
            . "EARLIER CHAT:\n" . ($history !== '' ? $history : '(none)') . "\n\n"
            . "NEW MESSAGES:\n{$messages}";
    }
}
