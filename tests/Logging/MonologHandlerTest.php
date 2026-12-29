<?php

declare(strict_types=1);

namespace Magput\Debug\Tests\Logging;

use Magput\Debug\Logging\Contracts\ApplicationLogWriterInterface;
use Magput\Debug\Logging\Context\LogContextHolder;
use Magput\Debug\Logging\Integration\MonologHandler;
use Magput\Debug\Logging\Model\ApplicationLog;
use Magput\Debug\Logging\Model\LogContext;
use Magput\Debug\Logging\Storage\InMemoryLogStorage;
use Magput\Debug\Logging\Support\QueryId;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MonologHandlerTest extends TestCase
{
    protected function tearDown(): void
    {
        LogContextHolder::clear();
    }

    public function testWritesRedactedApplicationLogWithRequestQueryId(): void
    {
        $storage = new InMemoryLogStorage();
        $handler = new MonologHandler($storage, new LogContextHolder());
        $logger = new Logger('api');
        $logger->pushHandler($handler);

        $queryId = QueryId::generate();
        LogContextHolder::set(new LogContext(queryId: $queryId, requestId: 'rid-9'));
        $logger->error('login failed', ['password' => 'secret-pass']);
        $handler->flushBuffer();

        $data = $storage->getData($queryId);
        self::assertArrayHasKey('applicationLogs', $data);
        self::assertSame('rid-9', $data['applicationLogs'][0]['requestId']);
        self::assertSame('[REDACTED]', $data['applicationLogs'][0]['context']['password']);
        self::assertNull($data['applicationLogs'][0]['traceId']);
    }

    public function testRecordsWithoutContextShareOneFallbackQueryId(): void
    {
        $writer = new RecordingApplicationLogWriter();
        $handler = new MonologHandler($writer, new LogContextHolder(), batchSize: 10);
        $logger = new Logger('cli');
        $logger->pushHandler($handler);

        $logger->info('first');
        $logger->info('second');
        $handler->flushBuffer();

        self::assertCount(1, $writer->batches);
        self::assertCount(2, $writer->batches[0]);
        $queryId = $writer->batches[0][0]->queryId;
        self::assertNotNull($queryId);
        self::assertSame($queryId, $writer->batches[0][1]->queryId);
        self::assertSame(24, strlen($queryId));
    }

    public function testBufferOverflowDropsOldestWithoutThrowing(): void
    {
        $writer = new RecordingApplicationLogWriter();
        $handler = new MonologHandler($writer, new LogContextHolder(), batchSize: 100, maxBuffer: 2);
        $logger = new Logger('api');
        $logger->pushHandler($handler);

        $logger->info('one');
        $logger->info('two');
        $logger->info('three');
        $handler->flushBuffer();

        self::assertCount(1, $writer->batches);
        self::assertCount(2, $writer->batches[0]);
    }

    public function testFlushFailureClearsBufferAndDoesNotThrow(): void
    {
        $writer = new class implements ApplicationLogWriterInterface {
            public int $calls = 0;

            public function appendApplicationLog(ApplicationLog $record): void
            {
                $this->calls++;
            }

            public function writeBatch(array $records): void
            {
                $this->calls++;
                throw new RuntimeException('mongo down');
            }
        };
        $handler = new MonologHandler($writer, new LogContextHolder());
        $logger = new Logger('api');
        $logger->pushHandler($handler);

        $logger->info('one');
        $handler->flushBuffer();
        $handler->flushBuffer();

        self::assertSame(1, $writer->calls);
    }
}

final class RecordingApplicationLogWriter implements ApplicationLogWriterInterface
{
    /** @var list<list<ApplicationLog>> */
    public array $batches = [];

    /** @var list<ApplicationLog> */
    public array $single = [];

    public function appendApplicationLog(ApplicationLog $record): void
    {
        $this->single[] = $record;
    }

    public function writeBatch(array $records): void
    {
        $this->batches[] = $records;
    }
}
