<?php

declare(strict_types=1);

namespace Magput\Debug\Tests\Logging;

use Magput\Debug\Logging\Model\ApplicationLog;
use Magput\Debug\Logging\Model\RequestLog;
use Magput\Debug\Logging\Storage\ApplicationLogStorageWriter;
use Magput\Debug\Logging\Storage\InMemoryLogStorage;
use PHPUnit\Framework\TestCase;

final class InMemoryLogStorageTest extends TestCase
{
    public function testWritesRequestAndApplicationLogsWithSameTag(): void
    {
        $storage = new InMemoryLogStorage();
        $storage->write(new RequestLog(
            tag: 'req-1',
            time: 100.0,
            method: 'GET',
            requestUrl: '/health',
            statusCode: 200,
            requestId: 'req-1',
            traceId: 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
        ));

        $writer = new ApplicationLogStorageWriter($storage);
        $writer->write(new ApplicationLog(
            timestamp: 100.1,
            level: 'info',
            message: 'password=secret-value',
            context: ['token' => 'abc'],
            requestId: 'req-1',
            tag: 'req-1',
        ));

        $request = $storage->getRequest('req-1');
        self::assertNotNull($request);
        self::assertSame('req-1', $request->requestId);

        $data = $storage->getData('req-1');
        self::assertArrayHasKey('applicationLogs', $data);
        self::assertSame('[REDACTED]', $data['applicationLogs'][0]['context']['token']);
        self::assertStringNotContainsString('secret-value', $data['applicationLogs'][0]['message']);
    }
}
