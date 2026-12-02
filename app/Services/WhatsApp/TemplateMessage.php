<?php

namespace App\Services\WhatsApp;

use App\Models\WaTemplate;

/**
 * Turns a template + variables into the Cloud API request and a readable copy for the log.
 */
final class TemplateMessage
{
    /** @return array{payload: array, body: string} */
    public static function build(WaTemplate $template, array $variables, string $to): array
    {
        $values = array_map(fn ($key) => self::clean($variables[$key] ?? '-'), $template->parameters ?? []);

        $components = [];
        if ($values) {
            $components[] = ['type' => 'body', 'parameters' => array_map(fn ($v) => ['type' => 'text', 'text' => $v], $values)];
        }
        if ($template->button_url_parameter) {
            $components[] = ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [
                ['type' => 'text', 'text' => self::clean($variables[$template->button_url_parameter] ?? '')],
            ]];
        }

        $body = $template->body_text
            ? preg_replace_callback('/\{\{(\d+)\}\}/', fn ($m) => $values[(int) $m[1] - 1] ?? $m[0], $template->body_text)
            : implode(' · ', $values);
        if ($template->button_url_parameter) {
            $body .= "\n[" . ($variables[$template->button_url_parameter] ?? '') . ']';
        }

        return [
            'payload' => WhatsAppClient::templatePayload($to, $template->name, $template->language, $components),
            'body'    => $body,
        ];
    }

    /** Template text parameters may not contain new lines, tabs or more than 4 spaces in a row. */
    private static function clean(mixed $value): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', (string) $value));
        return mb_substr($text === '' ? '-' : $text, 0, 500);
    }
}
