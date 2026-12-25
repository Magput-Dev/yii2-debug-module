<?php

declare(strict_types=1);

namespace Magput\Debug\Tests\Logging;

use Magput\Debug\Logging\Integration\RequestLogMiddleware;
use Magput\Debug\Logging\Storage\InMemoryLogStorage;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class RequestLogMiddlewareTest extends TestCase
{
    public function testDisabledMiddlewareDoesNotWrite(): void
    {
        $storage = new InMemoryLogStorage();
        $middleware = new RequestLogMiddleware($storage, $storage, enabled: false);
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn((new ResponseFactory())->createResponse(200));

        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://test/health');
        $response = $middleware->process($request, $handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertNull($storage->getRequest('missing'));
        self::assertSame(['items' => [], 'nextCursor' => null], $storage->findPage([]));
    }

    public function testEnabledMiddlewareWritesRequestLog(): void
    {
        $storage = new InMemoryLogStorage();
        $middleware = new RequestLogMiddleware($storage, $storage, enabled: true);
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn((new ResponseFactory())->createResponse(201));

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', 'http://test/items?token=secret')
            ->withHeader('X-Request-Id', 'rid-1');
        $response = $middleware->process($request, $handler);

        self::assertSame('rid-1', $response->getHeaderLine('X-Request-Id'));
        $record = $storage->getRequest('rid-1');
        self::assertNotNull($record);
        self::assertSame(201, $record->statusCode);
        self::assertSame('rid-1', $record->requestId);
        self::assertNull($record->traceId);
    }
}
