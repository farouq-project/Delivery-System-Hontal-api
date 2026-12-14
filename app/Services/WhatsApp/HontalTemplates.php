<?php

namespace App\Services\WhatsApp;

use App\Models\WaAccount;
use App\Models\WaTemplate;
use App\Models\Scopes\MerchantScope;

/**
 * Message templates through the API: Hontal's six standard Utility templates copied to a
 * merchant's WhatsApp Business Account, a merchant's own template submitted for review, and
 * pulling text and review status back from Meta.
 *
 * The texts match the templates approved on Hontal's own account (one typo fixed); the order
 * of {{n}} matches WaTemplate::PRESETS, so a pull maps each one to its notification.
 */
class HontalTemplates
{
    /** name => [body text, sample values in {{n}} order] */
    public const STANDARD = [
        'hontal_pesanan_dikirim' => [
            "Halo kak {{1}}, pesanan nomor {{2}} sedang dalam perjalanan dan estimasi tiba dalam {{3}} menit ya kak, mohon ditunggu 😊🙏",
            ['Sari', 'ORD-20261203-0042', '40'],
        ],
        'hontal_segera_tiba' => [
            "Halo kak {{1}}, kurir kami akan tiba sekitar {{2}} menit lagi ya kak 😊",
            ['Sari', '5'],
        ],
        'hontal_pesanan_diterima' => [
            "Pesanan nomor {{1}} sudah diterima ya kak. Terima kasih sudah berbelanja di {{2}} 😊🙏",
            ['ORD-20261203-0042', 'Toko Sumber Rejeki'],
        ],
        'hontal_pengiriman_kendala' => [
            "Mohon maaf kak, pesanan nomor {{1}} belum dapat kami antar karena {{2}}. Tim kami akan segera menghubungi kakak ya 🙏",
            ['ORD-20261203-0042', 'kurir kami masih mencari alamat pengiriman'],
        ],
        'hontal_kendala_admin' => [
            "Pengiriman gagal: \n- Pesanan {{1}} oleh {{2}}. \n- Alasan dari kurir: {{3}}. \n- Telepon pelanggan: {{4}}.\nMohon ditindaklanjuti.",
            ['ORD-20261203-0042', 'Asep', 'Pelanggan tidak ada di rumah', '0812-1234-5678'],
        ],
        'hontal_pertanyaan_admin' => [
            "Ada pertanyaan pelanggan yang perlu dibalas admin. \n- Pelanggan: {{1}}. \n- Pesan: {{2}}. \nSilakan balas melalui WhatsApp toko.",
            ['Sari (0812-1234-5678)', 'Kak pesanan saya kapan sampai?'],
        ],
    ];

    public const LANGUAGE = 'id';

    // Meta: "content in this language already exists" for a template name
    private const EXISTS_SUBCODES = [2388023, 2388024];

    public function __construct(private readonly WhatsAppClient $client) {}

    /** The creation payload of one standard template */
    public static function payload(string $name): array
    {
        [$text, $samples] = self::STANDARD[$name];
        return [
            'name' => $name, 'language' => self::LANGUAGE, 'category' => 'UTILITY', 'parameter_format' => 'positional',
            'components' => [['type' => 'BODY', 'text' => $text, 'example' => ['body_text' => [$samples]]]],
        ];
    }

    /**
     * Submits the six standard templates to the account's WABA, then pulls their review status.
     * A template that already exists there is left as it is.
     *
     * @return array<int, array{name: string, result: string, status: ?string, error: ?string}>
     */
    public function copyStandard(WaAccount $account): array
    {
        $results = [];
        foreach (array_keys(self::STANDARD) as $name) {
            $results[] = $this->submit($account, self::payload($name));
        }
        $this->pullInto($account, $results);
        return array_map(fn ($r) => array_diff_key($r, ['id' => true]), $results);
    }

    /**
     * Submits a merchant's own template (saved in Hontal, not yet at Meta) for review.
     *
     * @return array{name: string, result: string, status: ?string, error: ?string}
     */
    public function submitOwn(WaAccount $account, WaTemplate $template, array $samples): array
    {
        $text = (string) $template->body_text;
        preg_match_all('/\{\{(\d+)\}\}/', $text, $m);
        $slots = $m[1] ? max(array_map('intval', $m[1])) : 0;
        $body = ['type' => 'BODY', 'text' => $text];
        if ($slots > 0) {
            $values = [];
            foreach (range(0, $slots - 1) as $i) {
                $variable = $template->parameters[$i] ?? null;
                $values[] = (string) ($variable && isset($samples[$variable]) && $samples[$variable] !== '' ? $samples[$variable] : 'contoh');
            }
            $body['example'] = ['body_text' => [$values]];
        }
        $result = $this->submit($account, [
            'name' => $template->name, 'language' => $template->language ?: self::LANGUAGE,
            'category' => strtoupper($template->category ?: 'UTILITY'), 'parameter_format' => 'positional', 'components' => [$body],
        ]);
        if ($result['id'] ?? null) {
            $template->update(['meta_template_id' => $result['id'], 'meta_status' => $result['status'], 'category' => strtoupper($template->category ?: 'UTILITY'),
                               'wa_account_id' => $template->wa_account_id ?? $account->id]);
        }
        unset($result['id']);
        return $result;
    }

    /**
     * Pulls every template from Meta: adds new ones, refreshes text and review status; Hontal's
     * standard templates get their notification when nothing is mapped to it yet.
     *
     * @throws WhatsAppApiException
     */
    public function pull(WaAccount $account): int
    {
        $remote = $this->client->templates($account);
        $merchantId = (int) $account->merchant_id;
        foreach ($remote as $t) {
            if (empty($t['name']) || empty($t['language'])) {
                continue;
            }
            $body = collect($t['components'] ?? [])->firstWhere('type', 'BODY')['text'] ?? null;
            $template = WaTemplate::withoutGlobalScope(MerchantScope::class)->updateOrCreate(
                ['merchant_id' => $merchantId, 'name' => $t['name'], 'language' => $t['language']],
                ['wa_account_id' => $account->id, 'category' => $t['category'] ?? null, 'body_text' => $body,
                 'meta_template_id' => $t['id'] ?? null, 'meta_status' => $t['status'] ?? null],
            );
            self::applyPreset($template, $merchantId);
        }
        return count($remote);
    }

    /**
     * Hontal's standard templates get their event and {{n}} values, but only when the template
     * is not mapped yet, nothing else is mapped to that event, and its {{n}} count matches.
     */
    public static function applyPreset(WaTemplate $template, int $merchantId): void
    {
        [$event, $parameters] = WaTemplate::PRESETS[$template->name] ?? [null, null];
        if (!$event || $template->event || $template->parameters) {
            return;
        }
        preg_match_all('/\{\{(\d+)\}\}/', (string) $template->body_text, $m);
        $slots = $m[1] ? max(array_map('intval', $m[1])) : 0;
        $taken = WaTemplate::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)
            ->where('event', $event)->whereKeyNot($template->id)->exists();
        if ($slots === count($parameters) && !$taken) {
            $template->update(['event' => $event, 'parameters' => $parameters]);
        }
    }

    /** @return array{name: string, result: string, status: ?string, error: ?string, id?: ?string} */
    private function submit(WaAccount $account, array $payload): array
    {
        try {
            $json = $this->client->createTemplate($account, $payload);
            return ['name' => $payload['name'], 'result' => 'submitted', 'status' => $json['status'] ?? 'PENDING', 'error' => null, 'id' => isset($json['id']) ? (string) $json['id'] : null];
        } catch (WhatsAppApiException $e) {
            $exists = in_array($e->subcode, self::EXISTS_SUBCODES, true) || str_contains(strtolower($e->getMessage()), 'already exist');
            return ['name' => $payload['name'], 'result' => $exists ? 'exists' : 'failed', 'status' => null, 'error' => $exists ? null : $e->getMessage()];
        }
    }

    /** Fills each result's review status from Meta and stores the templates in Hontal */
    private function pullInto(WaAccount $account, array &$results): void
    {
        try {
            $this->pull($account);
        } catch (WhatsAppApiException) {
            return; // the submissions stand; the status shows after the next refresh
        }
        $local = WaTemplate::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $account->merchant_id)
            ->where('language', self::LANGUAGE)->pluck('meta_status', 'name');
        foreach ($results as &$r) {
            $r['status'] = $local[$r['name']] ?? $r['status'];
        }
    }
}
