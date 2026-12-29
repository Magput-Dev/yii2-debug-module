<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Redactor;

use Throwable;

/**
 * Независимый redaction для Mongo-логов. Набор правил совпадает с Magput\Logotel\Logging\SecretRedactor.
 */
final class SecretRedactor
{
    public const REDACTED = '[REDACTED]';

    public const MIN_ENV_SECRET_LENGTH = 5;

    public const SENSITIVE_KEY = '/(password|passwd|passphrase|(?:^|[^a-z0-9])pass(?:$|[^a-z0-9])|secret|token|authorization|cookie|api[_-]?key|credit[_-]?card|card[_-]?number|(?:^|[^a-z0-9])cvv(?:$|[^a-z0-9])|(?:^|[^a-z0-9])cvc(?:$|[^a-z0-9])|(?:^|[^a-z0-9])pan(?:$|[^a-z0-9])|iban|payment|sms[_-]?code)/i';

    private const QUERY_SECRET = '/(?i)(?<![A-Za-z0-9_])(?:password|passwd|secret|token|api[_-]?key|access[_-]?token|refresh[_-]?token|authorization|cookie)(?:=|%3[Dd])[^\s&"\']*/';

    private const BEARER = '/(?i)Bearer\s+[^\s"\']+/';

    /** @var list<string> */
    private static array $extraKeys = [];

    /**
     * @param list<string> $keys
     */
    public static function setExtraKeys(array $keys): void
    {
        self::$extraKeys = array_values(array_filter($keys, static fn (mixed $key): bool => is_string($key) && $key !== ''));
    }

    public static function isSensitiveKey(string $key): bool
    {
        if (preg_match(self::SENSITIVE_KEY, $key) === 1) {
            return true;
        }

        $normalized = strtolower($key);
        foreach (self::$extraKeys as $extra) {
            if ($normalized === strtolower($extra)) {
                return true;
            }
        }

        return false;
    }

    public static function redact(string $value): string
    {
        try {
            $redacted = preg_replace(self::QUERY_SECRET, self::REDACTED, $value) ?? $value;
            $redacted = preg_replace(self::BEARER, self::REDACTED, $redacted) ?? $redacted;

            foreach ([$_ENV, $_SERVER] as $bag) {
                foreach ($bag as $key => $secret) {
                    if (!is_string($key) || !is_string($secret) || $secret === '') {
                        continue;
                    }
                    // Короткие значения (≤ 4 символа) ломают обычный текст: "1", "dev", "prod", "s=1".
                    if (strlen($secret) < self::MIN_ENV_SECRET_LENGTH) {
                        continue;
                    }
                    if (self::isSensitiveKey($key)) {
                        $redacted = self::replaceToken($redacted, $secret);
                    }
                }
            }

            return $redacted;
        } catch (Throwable) {
            return self::REDACTED;
        }
    }

    /**
     * @return mixed
     */
    public static function redactValue(mixed $value): mixed
    {
        try {
            return self::redactValueUnsafe($value);
        } catch (Throwable) {
            return self::REDACTED;
        }
    }

    private static function replaceToken(string $text, string $secret): string
    {
        if ($text === '' || strpos($text, $secret) === false) {
            return $text;
        }

        $pattern = '/(?<![A-Za-z0-9_])' . preg_quote($secret, '/') . '(?![A-Za-z0-9_])/';
        $replaced = preg_replace($pattern, self::REDACTED, $text);
        if (is_string($replaced)) {
            return $replaced;
        }

        return str_replace($secret, self::REDACTED, $text);
    }

    private static function redactValueUnsafe(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                if (is_string($key) && self::isSensitiveKey($key)) {
                    $out[$key] = self::REDACTED;
                    continue;
                }
                $out[$key] = self::redactValueUnsafe($item);
            }

            return $out;
        }

        if (is_object($value)) {
            if ($value instanceof Throwable) {
                // Формат совпадает с Magput\Logotel\Logging\SecretRedactor.
                return [
                    'exception.type' => $value::class,
                    'exception.message' => self::redact($value->getMessage()),
                    'exception.stacktrace' => self::redact($value->getTraceAsString()),
                ];
            }

            $encoded = json_encode($value);
            if (is_string($encoded)) {
                $decoded = json_decode($encoded, true);
                if (is_array($decoded)) {
                    return self::redactValueUnsafe($decoded);
                }
            }

            return self::REDACTED;
        }

        if (is_string($value)) {
            return self::redact($value);
        }

        return $value;
    }
}
