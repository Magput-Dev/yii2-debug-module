<?php

declare(strict_types=1);

namespace Magput\Debug\Tests\Logging;

use Magput\Debug\Logging\Context\LogContextHolder;
use Magput\Debug\Logging\Context\LogotelCorrelationAdapter;
use Magput\Debug\Logging\Model\LogContext;
use PHPUnit\Framework\TestCase;

final class LogotelCorrelationAdapterTest extends TestCase
{
    protected function tearDown(): void
    {
        LogContextHolder::clear();
    }

    public function testFallbackContextIsReturnedWithoutInventedTraceId(): void
    {
        LogContextHolder::set(new LogContext(tag: 'rid-1', requestId: 'rid-1'));
        $adapter = new LogotelCorrelationAdapter(new LogContextHolder());

        $current = $adapter->current();

        self::assertNotNull($current);
        self::assertSame('rid-1', $current->requestId);
        self::assertNull($current->traceId);
        self::assertNull($current->spanId);
    }
}
