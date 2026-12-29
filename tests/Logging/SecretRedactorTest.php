<?php

declare(strict_types=1);

namespace Magput\Debug\Tests\Logging;

use Magput\Debug\Logging\Redactor\SecretRedactor;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SecretRedactorTest extends TestCase
{
    public function testMasksNestedSecretsAndBearer(): void
    {
        $redacted = SecretRedactor::redactValue([
            'password' => 'p@ss',
            'nested' => ['authorization' => 'Bearer abc.def'],
            'url' => 'https://example.test?token=secret-token',
        ]);

        self::assertSame('[REDACTED]', $redacted['password']);
        self::assertSame('[REDACTED]', $redacted['nested']['authorization']);
        self::assertStringNotContainsString('secret-token', $redacted['url']);
    }

    public function testExtraKeysAreMasked(): void
    {
        SecretRedactor::setExtraKeys(['one_c_secret']);
        $redacted = SecretRedactor::redactValue(['one_c_secret' => 'abc']);
        SecretRedactor::setExtraKeys([]);

        self::assertSame('[REDACTED]', $redacted['one_c_secret']);
    }

    public function testDoesNotMaskSpanId(): void
    {
        $redacted = SecretRedactor::redactValue([
            'span_id' => '980d84994a4e5497',
            'pass' => 'secret-pass',
        ]);

        self::assertSame('980d84994a4e5497', $redacted['span_id']);
        self::assertSame('[REDACTED]', $redacted['pass']);
    }

    public function testShortEnvSecretsAreNotReplaced(): void
    {
        $restore = $this->setEnv([
            'SMS_CODE' => '1',
            'API_KEY' => 'dev',
            'APP_SECRET' => 'prod',
            'HTTP_COOKIE' => 's=1',
        ]);

        try {
            $text = 'order 12345 processed at 2026-12-28 10:11:12 by user dev@magput.ru, product production /api/v1/products, response s=1 received';
            self::assertSame($text, SecretRedactor::redact($text));
        } finally {
            $restore();
        }
    }

    public function testLongEnvSecretsAreMaskedByWordBoundary(): void
    {
        $secret = 'super-secret-value-XYZ123';
        $restore = $this->setEnv([
            'API_KEY' => $secret,
            'APP_SECRET' => 'production-secret-key',
        ]);

        try {
            $redacted = SecretRedactor::redact('value ' . $secret . ' end, production-secret-key;');
            self::assertStringNotContainsString($secret, $redacted);
            self::assertStringNotContainsString('production-secret-key', $redacted);
            self::assertStringContainsString('[REDACTED]', $redacted);

            // Часть другого слова не вырезается.
            $notReplaced = SecretRedactor::redact('prefix' . $secret . 'suffix');
            self::assertStringContainsString($secret, $notReplaced);
        } finally {
            $restore();
        }
    }

    public function testThrowableFormatMatchesLogotel(): void
    {
        $redacted = SecretRedactor::redactValue(new RuntimeException('boom token=abc'));

        self::assertSame(RuntimeException::class, $redacted['exception.type']);
        self::assertArrayHasKey('exception.message', $redacted);
        self::assertArrayHasKey('exception.stacktrace', $redacted);
        self::assertStringNotContainsString('token=abc', $redacted['exception.message']);
    }

    /**
     * @param array<string, string> $values
     * @return \Closure(): void
     */
    private function setEnv(array $values): \Closure
    {
        $backup = [];
        foreach ($values as $key => $value) {
            $backup[$key] = [
                'envExists' => array_key_exists($key, $_ENV),
                'envValue' => $_ENV[$key] ?? null,
                'serverExists' => array_key_exists($key, $_SERVER),
                'serverValue' => $_SERVER[$key] ?? null,
            ];
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        return static function () use ($backup): void {
            foreach ($backup as $key => $state) {
                if ($state['envExists']) {
                    $_ENV[$key] = $state['envValue'];
                } else {
                    unset($_ENV[$key]);
                }
                if ($state['serverExists']) {
                    $_SERVER[$key] = $state['serverValue'];
                } else {
                    unset($_SERVER[$key]);
                }
            }
        };
    }
}
