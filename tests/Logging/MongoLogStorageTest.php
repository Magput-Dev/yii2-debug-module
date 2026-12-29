<?php

declare(strict_types=1);

namespace Magput\Debug\Tests\Logging;

use Magput\Debug\Logging\Model\ApplicationLog;
use Magput\Debug\Logging\Model\RequestLog;
use Magput\Debug\Logging\Storage\BsonSizer;
use Magput\Debug\Logging\Storage\MongoLogStorage;
use Magput\Debug\Logging\Storage\PayloadTruncator;
use Magput\Debug\Tests\Support\FakeMongoCollection;
use MongoDB\BSON\ObjectId;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MongoLogStorageTest extends TestCase
{
    private static function id(int $n): string
    {
        return sprintf('%024x', $n);
    }

    public function testRepeatedWritesOfSameQueryIdKeepOneDocumentAndApplicationLogs(): void
    {
        $data = new FakeMongoCollection();
        $index = new FakeMongoCollection();
        $storage = new MongoLogStorage($data, $index);
        $id = self::id(1);

        $storage->write(new RequestLog(
            queryId: $id,
            time: 100.0,
            method: 'GET',
            requestUrl: '/items',
            statusCode: 200,
            requestId: 'rid-1',
        ));
        $storage->write(new RequestLog(
            queryId: $id,
            time: 101.0,
            method: 'GET',
            requestUrl: '/items',
            statusCode: 200,
            requestId: 'rid-1',
        ));

        self::assertCount(1, $index->documents);
        $indexDoc = $index->documents[0];
        self::assertArrayNotHasKey('tag', $indexDoc);
        self::assertSame($id, (string)$indexDoc['_id']);
        self::assertSame('rid-1', $indexDoc['requestId']);

        $storage->writeBatch([
            new ApplicationLog(timestamp: 100.1, level: 'info', message: 'msg 1', queryId: $id),
            new ApplicationLog(timestamp: 100.2, level: 'error', message: 'msg 2', queryId: $id),
        ]);

        self::assertCount(1, $data->documents);
        $updatesAfterBatch = $data->updateCalls;

        $storage->writeBatch([
            new ApplicationLog(timestamp: 100.3, level: 'warning', message: 'msg 3', queryId: $id),
        ]);

        // Один батч = один update (без read-modify-write на каждую запись).
        self::assertSame($updatesAfterBatch + 1, $data->updateCalls);
        self::assertCount(1, $data->documents);

        // Полная запись payload из Yii-пути не затирает уже накопленные applicationLogs.
        $storage->writeDataDocument($id, ['log' => '{"ok":true}', 'summary' => ['url' => '/items']], 110);
        self::assertCount(1, $data->documents);

        $logData = $storage->getData($id);
        self::assertSame('{"ok":true}', $logData['log']);
        self::assertCount(3, $logData['applicationLogs']);
        self::assertSame(['msg 1', 'msg 2', 'msg 3'], array_column($logData['applicationLogs'], 'message'));
        self::assertArrayNotHasKey('tag', $data->documents[0]);

        $request = $storage->getRequest($id);
        self::assertNotNull($request);
        self::assertSame($id, $request->queryId);
        self::assertSame('rid-1', $request->requestId);
    }

    public function testApplicationLogTruncationSetsDebugPartial(): void
    {
        $data = new FakeMongoCollection();
        $index = new FakeMongoCollection();
        $storage = new MongoLogStorage($data, $index, new PayloadTruncator(512, 64));
        $id = self::id(2);

        // application logs пишутся раньше request log (Monolog flush в middleware).
        $storage->writeBatch([
            new ApplicationLog(timestamp: 1.0, level: 'info', message: str_repeat('x', 500), queryId: $id),
        ]);
        $storage->write(new RequestLog(queryId: $id, time: 100.0, requestId: 'rid-2'));

        $summary = $index->documents[0]['summary'] ?? [];
        self::assertSame(1, $summary['debugPartial'] ?? null);
        self::assertNotEmpty($summary['debugPartialReason'] ?? null);
        self::assertSame(1, $data->documents[0]['debugPartial'] ?? null);
        self::assertArrayHasKey('applicationLogs', $storage->getData($id));
    }

    public function testHttpPayloadSurvivesFullPayloadWrite(): void
    {
        $data = new FakeMongoCollection();
        $index = new FakeMongoCollection();
        $storage = new MongoLogStorage($data, $index);
        $id = self::id(4);

        // middleware пишет http-секцию до того, как LogTarget запишет панели
        $storage->appendHttpPayload($id, [
            'request' => ['method' => 'GET', 'body' => 'q=1'],
            'response' => ['status' => 200, 'body' => 'ok'],
        ]);
        $storage->writeBatch([
            new ApplicationLog(timestamp: 1.0, level: 'info', message: 'msg', queryId: $id),
        ]);
        $storage->writeDataDocument($id, ['summary' => ['url' => '/items'], 'panels' => ['{"a":1}']], 100);

        $logData = $storage->getData($id);
        self::assertSame('GET', $logData['http']['request']['method'] ?? null);
        self::assertSame('ok', $logData['http']['response']['body'] ?? null);
        self::assertCount(1, $logData['applicationLogs'] ?? []);
        self::assertSame(['{"a":1}'], $logData['panels'] ?? []);
        self::assertCount(1, $data->documents);
    }

    public function testIndexSummaryHasNoUrlDuplicate(): void
    {
        $data = new FakeMongoCollection();
        $index = new FakeMongoCollection();
        $storage = new MongoLogStorage($data, $index);
        $id = self::id(5);

        $storage->writeIndexFromSummary($id, [
            'time' => 100,
            'url' => '/items?page=2',
            'method' => 'GET',
            'requestId' => 'rid-5',
        ]);

        $doc = $index->documents[0];
        self::assertSame('/items?page=2', $doc['requestUrl']);
        self::assertArrayNotHasKey('url', $doc['summary']);
        self::assertSame('rid-5', $doc['requestId']);

        $request = $storage->getRequest($id);
        self::assertNotNull($request);
        self::assertSame('/items?page=2', $request->requestUrl);
    }

    public function testStorageFailuresAreIsolated(): void
    {
        $data = new FakeMongoCollection();
        $index = new FakeMongoCollection();
        $storage = new MongoLogStorage($data, $index);
        $id = self::id(3);

        $index->throwOnUpdate = new RuntimeException('mongo index down');
        $data->throwOnUpdate = new RuntimeException('mongo data down');

        // Ни один метод записи не должен бросать исключение наружу.
        $storage->writeIndexFromSummary($id, ['time' => 123, 'url' => '/x']);
        $storage->write(new RequestLog(queryId: $id, time: 123.0, requestId: 'rid-3'));
        $result = $storage->writeDataDocument($id, ['panel' => str_repeat('a', 100)], 123);
        $storage->writeBatch([new ApplicationLog(timestamp: 1.0, level: 'info', message: 'x', queryId: $id)]);
        $storage->appendHttpPayload($id, ['request' => ['body' => 'x']]);

        self::assertTrue($result['truncated']);
        self::assertSame('write-failed', $result['reason']);
        self::assertSame([], $storage->getData($id));
    }

    public function testReadsOldRecordsWithTagFallback(): void
    {
        $data = new FakeMongoCollection();
        $index = new FakeMongoCollection();
        $storage = new MongoLogStorage($data, $index);

        $oldId = self::id(9);
        $data->seed([
            'tag' => 'old-tag',
            'logData' => ['summary' => ['url' => '/old'], 'panel' => '{"a":1}'],
            'time' => 5,
        ]);
        $index->seed([
            '_id' => new ObjectId($oldId),
            'tag' => 'old-tag',
            'time' => 5,
            'statusCode' => 200,
            'summary' => ['url' => '/old'],
        ]);

        self::assertSame('/old', $storage->getData('old-tag')['summary']['url']);
        self::assertSame('/old', $storage->getData($oldId)['summary']['url']);

        $request = $storage->getRequest($oldId);
        self::assertNotNull($request);
        self::assertSame($oldId, $request->queryId);

        $legacyRequest = $storage->getRequest('old-tag');
        self::assertNotNull($legacyRequest);
        self::assertSame($oldId, $legacyRequest->queryId);
    }

    public function testFindIndexPageFiltersSortingAndCursor(): void
    {
        $data = new FakeMongoCollection();
        $index = new FakeMongoCollection();
        $storage = new MongoLogStorage($data, $index);

        $storage->write(new RequestLog(
            queryId: self::id(1),
            time: 100.0,
            method: 'GET',
            requestUrl: '/alpha',
            statusCode: 200,
            userId: 'a+b',
        ));
        $storage->write(new RequestLog(
            queryId: self::id(2),
            time: 200.0,
            method: 'POST',
            requestUrl: '/beta',
            statusCode: 500,
            userId: 'user.1',
        ));
        $storage->write(new RequestLog(
            queryId: self::id(3),
            time: 300.0,
            method: 'GET',
            requestUrl: '/gamma',
            statusCode: 200,
            userId: 'user.2',
        ));

        $page = $storage->findIndexPage([], 2);
        self::assertSame([self::id(3), self::id(2)], array_map(
            static fn (array $doc): string => (string)$doc['_id'],
            $page['items']
        ));
        self::assertSame(['id' => self::id(2)], $page['nextCursor']);

        $next = $storage->findIndexPage([], 2, $page['nextCursor']);
        self::assertSame([self::id(1)], array_map(
            static fn (array $doc): string => (string)$doc['_id'],
            $next['items']
        ));

        $byMethod = $storage->findIndexPage(['method' => 'post']);
        self::assertCount(1, $byMethod['items']);
        self::assertSame('POST', $byMethod['items'][0]['method']);
        // Последняя страница — курсора нет (как в InMemoryLogStorage).
        self::assertNull($byMethod['nextCursor']);
        self::assertNull($next['nextCursor']);

        $byStatus = $storage->findIndexPage(['statusCode' => '500']);
        self::assertCount(1, $byStatus['items']);

        $byUrl = $storage->findIndexPage(['url' => 'gam']);
        self::assertCount(1, $byUrl['items']);

        // userId экранируется (раньше подставлялся в $regex как есть).
        $literal = $storage->findIndexPage(['userId' => 'a+b']);
        self::assertCount(1, $literal['items']);
        $injection = $storage->findIndexPage(['userId' => '.*']);
        self::assertCount(0, $injection['items']);

        $byQueryId = $storage->findIndexPage(['tag' => self::id(2)]);
        self::assertCount(1, $byQueryId['items']);

        $range = $storage->findIndexPage(['timeFrom' => 150, 'timeTo' => 250]);
        self::assertCount(1, $range['items']);

        self::assertSame(self::id(3), $storage->getLatestId());
    }

    public function testDeleteRequestRemovesDataAndIndex(): void
    {
        $data = new FakeMongoCollection();
        $index = new FakeMongoCollection();
        $storage = new MongoLogStorage($data, $index);
        $id = self::id(7);

        $storage->write(new RequestLog(queryId: $id, time: 10.0, requestId: 'r'));
        $storage->writeDataDocument($id, ['panel' => 'x'], 10);

        self::assertCount(1, $data->documents);
        self::assertCount(1, $index->documents);

        $storage->deleteRequest($id);

        self::assertCount(0, $data->documents);
        self::assertCount(0, $index->documents);
        self::assertSame([], $storage->getData($id));
        self::assertNull($storage->getRequest($id));
    }

    public function testHttpPayloadIsStoredInLogData(): void
    {
        $data = new FakeMongoCollection();
        $index = new FakeMongoCollection();
        $storage = new MongoLogStorage($data, $index);
        $id = self::id(8);

        $storage->write(new RequestLog(queryId: $id, time: 10.0, requestId: 'r'));
        $storage->appendHttpPayload($id, [
            'request' => ['method' => 'POST', 'body' => '{"a":1}', 'bodyTruncated' => false],
            'response' => ['status' => 201, 'body' => null],
        ]);

        self::assertCount(1, $data->documents);
        $logData = $storage->getData($id);
        self::assertSame('POST', $logData['http']['request']['method']);
        self::assertSame('{"a":1}', $logData['http']['request']['body']);
        self::assertSame(201, $logData['http']['response']['status']);
    }

    public function testApplicationLogReaderFiltersAndPaginates(): void
    {
        $data = new FakeMongoCollection();
        $index = new FakeMongoCollection();
        $storage = new MongoLogStorage($data, $index);
        $id = self::id(10);

        $storage->writeBatch([
            new ApplicationLog(timestamp: 3.0, level: 'error', message: 'third', channel: 'api', requestId: 'r1', traceId: 't1', queryId: $id),
            new ApplicationLog(timestamp: 1.0, level: 'info', message: 'first', channel: 'api', requestId: 'r1', traceId: 't1', queryId: $id),
            new ApplicationLog(timestamp: 2.0, level: 'info', message: 'second', channel: 'db', requestId: 'r2', traceId: 't2', queryId: $id),
        ]);

        $all = $storage->findApplicationLogs($id, [], 2);
        self::assertCount(2, $all['items']);
        self::assertSame('first', $all['items'][0]->message);
        self::assertSame('second', $all['items'][1]->message);
        self::assertSame(['offset' => 2], $all['nextCursor']);

        $next = $storage->findApplicationLogs($id, [], 2, $all['nextCursor']);
        self::assertCount(1, $next['items']);
        self::assertSame('third', $next['items'][0]->message);
        self::assertNull($next['nextCursor']);

        $errors = $storage->findApplicationLogs($id, ['level' => 'error']);
        self::assertCount(1, $errors['items']);
        self::assertSame('third', $errors['items'][0]->message);

        $channel = $storage->findApplicationLogs($id, ['channel' => 'db']);
        self::assertCount(1, $channel['items']);
        self::assertSame('second', $channel['items'][0]->message);

        $byRequest = $storage->findApplicationLogs($id, ['requestId' => 'r1']);
        self::assertCount(2, $byRequest['items']);

        $byTrace = $storage->findApplicationLogs($id, ['traceId' => 't2']);
        self::assertCount(1, $byTrace['items']);

        $period = $storage->findApplicationLogs($id, ['timeFrom' => 1.5, 'timeTo' => 2.5]);
        self::assertCount(1, $period['items']);

        self::assertSame([], $storage->findApplicationLogs(self::id(999))['items']);
    }

    public function testAccumulatedApplicationLogsStayWithinDocumentLimit(): void
    {
        $data = new FakeMongoCollection();
        $index = new FakeMongoCollection();
        $limit = 900;
        $storage = new MongoLogStorage($data, $index, new PayloadTruncator($limit, 180));
        $id = self::id(11);

        $storage->writeDataDocument($id, ['panel' => str_repeat('p', 120)], 1);
        for ($i = 0; $i < 8; $i++) {
            $storage->appendApplicationLog(new ApplicationLog(
                timestamp: (float)$i,
                level: 'info',
                message: str_repeat('m', 160),
                queryId: $id,
            ));
        }

        self::assertCount(1, $data->documents);
        self::assertLessThanOrEqual($limit + 256, BsonSizer::size($data->documents[0]));
        self::assertSame(1, $data->documents[0]['debugPartial'] ?? null);
        self::assertNotSame('', (string)($data->documents[0]['debugPartialReason'] ?? ''));
        $logData = $storage->getData($id);
        self::assertNotSame([], $logData);
        self::assertTrue(
            isset($logData['panel']) || isset($logData['applicationLogs']) || isset($logData['truncated']),
            'Partial document must keep panels, application logs, or an explicit truncation marker'
        );
    }
}
