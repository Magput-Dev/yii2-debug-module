<?php

declare(strict_types=1);

namespace Magput\Debug\Tests\Logging;

use Magput\Debug\Logging\Context\LogContextHolder;
use Magput\Debug\Logging\Integration\MonologHandler;
use Magput\Debug\Logging\Model\LogContext;
use Magput\Debug\Logging\Storage\ApplicationLogStorageWriter;
use Magput\Debug\Logging\Storage\InMemoryLogStorage;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

final class MonologHandlerTest extends TestCase
{
    protected function tearDown(): void
    {
        LogContextHolder::clear();
    }

    public function testWritesRedactedApplicationLogWithRequestTag(): void
    {
        $storage = new InMemoryLogStorage();
        $handler = new MonologHandler(new ApplicationLogStorageWriter($storage), new LogContextHolder());
        $logger = new Logger('api');
        $logger->pushHandler($handler);

        LogContextHolder::set(new LogContext(tag: 'rid-9', requestId: 'rid-9'));
        $logger->error('login failed', ['password' => 'secret-pass']);
        $handler->flushBuffer();

        $data = $storage->getData('rid-9');
        self::assertArrayHasKey('applicationLogs', $data);
        self::assertSame('rid-9', $data['applicationLogs'][0]['requestId']);
        self::assertSame('[REDACTED]', $data['applicationLogs'][0]['context']['password']);
        self::assertNull($data['applicationLogs'][0]['traceId']);
    }
}
