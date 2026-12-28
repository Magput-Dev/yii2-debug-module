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

            if (isset(self::$reported[$text])) {
                return;
            }
            self::$reported[$text] = true;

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
