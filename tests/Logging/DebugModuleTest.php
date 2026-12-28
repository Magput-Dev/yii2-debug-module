<?php

declare(strict_types=1);

namespace Magput\Debug\Tests\Logging;

use Magput\Debug\DebugModule;
use PHPUnit\Framework\TestCase;

final class DebugModuleTest extends TestCase
{
    public function testPartialWarningIsUnifiedAndEscapable(): void
    {
        self::assertNull(DebugModule::partialWarning([]));
        self::assertNull(DebugModule::partialWarning(['debugPartial' => 0]));
        self::assertSame('Debug payload is partial.', DebugModule::partialWarning(['debugPartial' => 1]));
        self::assertSame(
            'Debug payload is partial: max-string-bytes.',
            DebugModule::partialWarning(['debugPartial' => 1, 'debugPartialReason' => 'max-string-bytes'])
        );
        self::assertSame(
            'Debug payload is partial: <script>alert(1)</script>.',
            DebugModule::partialWarning(['debugPartial' => 1, 'debugPartialReason' => '<script>alert(1)</script>'])
        );
    }
}
