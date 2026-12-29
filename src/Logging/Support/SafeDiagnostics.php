<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Support;

use Magput\Debug\Logging\Redactor\SecretRedactor;
use Throwable;

/**
 * Диагностика ошибок хранилища: пишет в php://stderr (доступен во всех SAPI),
 * с fallback на error_log(), после redaction. Ошибки диагностики не пробрасываются.
 */
final class SafeDiagnostics
{
    /** Предел запоминаемых сообщений: ключи — хеши, чтобы память не росла в долгоживущих процессах. */
    private const MAX_REPORTED = 256;

    /** @var array<string, true> */
    private static array $reported = [];

    public static function write(string $message, ?Throwable $error = null): void
    {
        try {
            $text = $message;
            if ($error !== null && $error->getMessage() !== '') {
                $text .= ': ' . $error->getMessage();
            }
            $text = SecretRedactor::redact($text);

            $key = md5($text);
            if (isset(self::$reported[$key])) {
                return;
            }
            if (count(self::$reported) >= self::MAX_REPORTED) {
                // История переполнена — сбрасываем её, чтобы не расти бесконечно.
                self::$reported = [];
            }
            self::$reported[$key] = true;

            $line = $text . PHP_EOL;
            if (@file_put_contents('php://stderr', $line, FILE_APPEND) === false) {
                @error_log(trim($line));
            }
        } catch (Throwable) {
            // диагностика не должна ломать запрос и не должна пробрасывать исключения
        }
    }

    public static function reset(): void
    {
        self::$reported = [];
    }
}
