<?php

declare(strict_types=1);

namespace Magput\Debug\Tests\Logging;

use Magput\Debug\Logging\Redactor\SecretRedactor;
use PHPUnit\Framework\TestCase;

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
}
