<?php

declare(strict_types=1);

namespace Magput\Debug\Tests\Logging;

use Magput\Debug\Logging\Model\ApplicationLog;
use Magput\Debug\Logging\Model\RequestLog;
use Magput\Debug\Logging\Storage\InMemoryLogStorage;
use PHPUnit\Framework\TestCase;

final class InMemoryLogStorageTest extends TestCase
{
    public function testWritesRequestAndApplicationLogsWithSameQueryId(): void
    {
        $storage = new InMemoryLogStorage();
        $queryId = 'rid-1';
        $storage->write(new RequestLog(
            queryId: $queryId,
            time: 100.0,
            method: 'GET',
            requestUrl: '/health',
            statusCode: 200,
            requestId: 'rid-1',
            traceId: 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
        ));

        $storage->writeBatch([
            new ApplicationLog(
                timestamp: 100.1,
                level: 'info',
                message: 'password=secret-value',
                context: ['token' => 'abc'],
                requestId: 'rid-1',
                queryId: $queryId,
            ),
        ]);

        $request = $storage->getRequest($queryId);
        self::assertNotNull($request);
        self::assertSame('rid-1', $request->requestId);
        self::assertSame($queryId, $request->queryId);

        $data = $storage->getData($queryId);
        self::assertArrayHasKey('applicationLogs', $data);
        self::assertSame('[REDACTED]', $data['applicationLogs'][0]['context']['token']);
        self::assertStringNotContainsString('secret-value', $data['applicationLogs'][0]['message']);
    }

    public function testRepeatedWritesDoNotDuplicateDocuments(): void
    {
        $storage = new InMemoryLogStorage();
        $queryId = 'rid-2';
        $storage->write(new RequestLog(queryId: $queryId, time: 100.0, requestId: 'rid-2'));
        $storage->write(new RequestLog(queryId: $queryId, time: 101.0, requestId: 'rid-2'));
        $storage->writeBatch([
            new ApplicationLog(timestamp: 100.1, level: 'info', message: 'one', queryId: $queryId),
            new ApplicationLog(timestamp: 100.2, level: 'info', message: 'two', queryId: $queryId),
        ]);
        $storage->writeBatch([
            new ApplicationLog(timestamp: 100.3, level: 'info', message: 'three', queryId: $queryId),
        ]);

        self::assertCount(1, $storage->findPage([])['items']);
        $logs = $storage->getData($queryId)['applicationLogs'];
        self::assertCount(3, $logs);
    }

    public function testFindPageFiltersAndCursor(): void
    {
        $storage = new InMemoryLogStorage();
        $storage->write(new RequestLog(queryId: '000000000000000000000001', time: 100.0, method: 'GET', requestUrl: '/a', statusCode: 200));
        $storage->write(new RequestLog(queryId: '000000000000000000000002', time: 200.0, method: 'POST', requestUrl: '/b', statusCode: 500));
        $storage->write(new RequestLog(queryId: '000000000000000000000003', time: 300.0, method: 'GET', requestUrl: '/c', statusCode: 200));

        $page = $storage->findPage([], 2);
        self::assertCount(2, $page['items']);
        self::assertSame('000000000000000000000003', (string)$page['items'][0]['_id']);
        self::assertSame(['id' => '000000000000000000000002'], $page['nextCursor']);

        $next = $storage->findPage([], 2, $page['nextCursor']);
        self::assertCount(1, $next['items']);
        self::assertSame('000000000000000000000001', (string)$next['items'][0]['_id']);

        $byMethod = $storage->findPage(['method' => 'post']);
        self::assertCount(1, $byMethod['items']);

        $byStatus = $storage->findPage(['statusCode' => 500]);
        self::assertCount(1, $byStatus['items']);

        self::assertSame('000000000000000000000003', $storage->getLatestId());
    }

    public function testApplicationLogReaderFilters(): void
    {
        $storage = new InMemoryLogStorage();
        $queryId = '000000000000000000000010';
        $storage->writeBatch([
            new ApplicationLog(timestamp: 2.0, level: 'error', message: 'err', channel: 'api', requestId: 'r1', queryId: $queryId),
            new ApplicationLog(timestamp: 1.0, level: 'info', message: 'info', channel: 'db', requestId: 'r2', queryId: $queryId),
        ]);

        $all = $storage->findApplicationLogs($queryId);
        self::assertCount(2, $all['items']);
        self::assertSame('info', $all['items'][0]->message);

        $errors = $storage->findApplicationLogs($queryId, ['level' => 'error']);
        self::assertCount(1, $errors['items']);
    }
}
