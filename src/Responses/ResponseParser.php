<?php

declare(strict_types=1);

namespace IvoWmg\Borica\Responses;

/**
 * Read a server-to-server reply.
 *
 * The gateway has been observed answering the same endpoint with JSON, with
 * JSON wrapped in HTML, and with a query string. The specification promises
 * JSON only, so that is tried first and the other two after it.
 */
final class ResponseParser
{
    /** @return array<string, string> */
    public static function parse(string $body): array
    {
        $body = trim($body);

        if ($body === '') {
            return [];
        }

        return self::asJson($body)
            ?? self::asEmbeddedJson($body)
            ?? self::asQueryString($body)
            ?? self::asKeyValueLines($body);
    }

    /** @return array<string, string>|null */
    private static function asJson(string $body): ?array
    {
        $decoded = json_decode($body, true);

        return is_array($decoded) ? self::stringify($decoded) : null;
    }

    /** Some replies arrive as a JSON blob inside an HTML page. */
    private static function asEmbeddedJson(string $body): ?array
    {
        // The flat object with our fields first: a page may have styles or
        // scripts, and those have braces too.
        foreach (['/\{[^{}]*"(?:ACTION|RC)"[^{}]*\}/s', '/\{.*\}/s'] as $pattern) {
            $decoded = preg_match($pattern, $body, $m) === 1 ? json_decode($m[0], true) : null;

            if (is_array($decoded)) {
                return self::stringify($decoded);
            }
        }

        return null;
    }

    /** @return array<string, string>|null */
    private static function asQueryString(string $body): ?array
    {
        if (! str_contains($body, '=')) {
            return null;
        }

        parse_str($body, $parsed);

        // parse_str never fails; it just yields nonsense. A reply that is
        // really a query string carries the fields we expect to see.
        if (! isset($parsed['ACTION']) && ! isset($parsed['RC'])) {
            return null;
        }

        return self::stringify($parsed);
    }

    /** @return array<string, string> */
    private static function asKeyValueLines(string $body): array
    {
        $out = [];

        foreach (preg_split('/\r\n|\r|\n/', $body) ?: [] as $line) {
            if (str_contains($line, '=')) {
                [$key, $value] = explode('=', $line, 2);
                $out[trim($key)] = trim($value);
            }
        }

        // Any page has "=" in it. Without these it is not an answer.
        return isset($out['ACTION']) || isset($out['RC']) ? $out : [];
    }

    /**
     * @param  array<mixed>  $values
     * @return array<string, string>
     */
    private static function stringify(array $values): array
    {
        $out = [];

        foreach ($values as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $out[(string) $key] = (string) $value;
            }
        }

        return $out;
    }
}
