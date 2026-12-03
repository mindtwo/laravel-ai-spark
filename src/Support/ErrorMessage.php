<?php

namespace mindtwo\LaravelAiSpark\Support;

use Illuminate\Http\Client\Response;

/**
 * Read provider errors from JSON validation payloads or reverse-proxy error pages.
 */
class ErrorMessage
{
    public static function fromResponse(Response $response): string
    {
        $data = $response->json();
        $message = is_array($data) ? self::fromData($data) : null;

        if ($message !== null) {
            return $message;
        }

        $plain = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $response->body()) ?? '';
        $plain = preg_replace('/<[^>]+>/', ' ', $plain) ?? '';
        $plain = html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = trim(preg_replace('/\s+/u', ' ', $plain) ?? '');

        return $plain === '' ? ($response->reason() ?: 'Unknown error') : mb_strimwidth($plain, 0, 240, '...');
    }

    public static function fromData(array $data): ?string
    {
        $message = data_get($data, 'error.message') ?? $data['message'] ?? $data['detail'] ?? $data['error'] ?? null;
        $message = self::format($message);

        return $message === '' ? null : $message;
    }

    protected static function format(mixed $value): string
    {
        if (is_scalar($value)) {
            return trim((string) $value);
        }

        if (! is_array($value)) {
            return '';
        }

        if (isset($value['msg'])) {
            return self::format($value['msg']);
        }

        if (array_is_list($value)) {
            return implode(', ', array_filter(array_map(self::format(...), $value), fn (string $message): bool => $message !== ''));
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '';
    }
}
