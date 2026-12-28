<?php

declare(strict_types=1);

namespace Magput\Debug\Tests\Logging;

use Magput\Debug\Logging\Integration\RequestLogMiddleware;
use Magput\Debug\Logging\Storage\InMemoryLogStorage;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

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

    public function testEnabledMiddlewareWritesRequestLogAndHttpPayload(): void
    {
        $storage = new InMemoryLogStorage();
        $middleware = new RequestLogMiddleware($storage, $storage, enabled: true);
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn((new ResponseFactory())->createResponse(201));

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', 'http://test/items?token=secret')
            ->withHeader('X-Request-Id', 'rid-1')
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Authorization', 'Bearer topsecret')
            ->withHeader('Cookie', 'session=abc')
            ->withBody((new StreamFactory())->createStream('{"password":"p"}'));
        $response = $middleware->process($request, $handler);

        self::assertSame('rid-1', $response->getHeaderLine('X-Request-Id'));

        $queryId = $storage->getLatestId();
        self::assertNotNull($queryId);
        self::assertMatchesRegularExpression('/^[0-9a-f]{24}$/', $queryId);

        $record = $storage->getRequest($queryId);
        self::assertNotNull($record);
        self::assertSame(201, $record->statusCode);
        self::assertSame('rid-1', $record->requestId);
        self::assertNull($record->traceId);
        self::assertStringNotContainsString('secret', (string)$record->summary['getParams']);

        $data = $storage->getData($queryId);
        self::assertSame('{"password":"p"}', $data['http']['request']['body']);
        self::assertSame('application/json', $data['http']['request']['headers']['content-type']);
        self::assertArrayNotHasKey('authorization', $data['http']['request']['headers']);
        self::assertArrayNotHasKey('cookie', $data['http']['request']['headers']);
        self::assertContains('authorization', $data['http']['request']['redactedHeaders']);
        self::assertContains('cookie', $data['http']['request']['redactedHeaders']);

        $encoded = (string)json_encode($data);
        self::assertStringNotContainsString('topsecret', $encoded);
        self::assertStringNotContainsString('session=abc', $encoded);
    }

    public function testResponseSetCookieIsNeverStored(): void
    {
        $storage = new InMemoryLogStorage();
        $middleware = new RequestLogMiddleware($storage, $storage, enabled: true);
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn(
            (new ResponseFactory())
                ->createResponse(401)
                ->withHeader('Set-Cookie', 'sid=xyz-secret')
                ->withHeader('Content-Type', 'text/plain')
        );

        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://test/protected');
        $middleware->process($request, $handler);

        $queryId = $storage->getLatestId();
        self::assertNotNull($queryId);
        $data = $storage->getData($queryId);

        self::assertArrayNotHasKey('set-cookie', $data['http']['response']['headers']);
        self::assertContains('set-cookie', $data['http']['response']['redactedHeaders']);
        self::assertStringNotContainsString('sid=xyz-secret', (string)json_encode($data));
    }

    public function testRequestBodyIsTruncatedToValidUtf8(): void
    {
        $storage = new InMemoryLogStorage();
        $middleware = new RequestLogMiddleware($storage, $storage, enabled: true, maxStringBytes: 64);
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn((new ResponseFactory())->createResponse(200));

        $body = "start\xFF\xFE" . str_repeat('b', 100) . "\xFF";
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', 'http://test/upload')
            ->withBody((new StreamFactory())->createStream($body));
        $middleware->process($request, $handler);

        $queryId = $storage->getLatestId();
        self::assertNotNull($queryId);
        $data = $storage->getData($queryId);
        $storedBody = $data['http']['request']['body'];

        self::assertTrue($data['http']['request']['bodyTruncated']);
        self::assertLessThanOrEqual(64, strlen($storedBody));
        self::assertTrue(mb_check_encoding($storedBody, 'UTF-8'));
        self::assertSame(strlen($body), $data['http']['request']['bodyBytes']);

        $requestLog = $storage->getRequest((string)$queryId);
        self::assertNotNull($requestLog);
        self::assertLessThanOrEqual(300, strlen((string)($requestLog->summary['postData'] ?? '')));
    }

    public function testNonSeekableResponseBodyIsSkippedAndNotConsumed(): void
    {
        $storage = new InMemoryLogStorage();
        $middleware = new RequestLogMiddleware($storage, $storage, enabled: true);
        $stream = new NonSeekableStream('response-body-data');
        $response = (new ResponseFactory())->createResponse(500)->withBody($stream);

        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($response);

        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://test/fail');
        $result = $middleware->process($request, $handler);

        self::assertSame('response-body-data', (string)$result->getBody());

        $queryId = $storage->getLatestId();
        self::assertNotNull($queryId);
        $data = $storage->getData($queryId);
        self::assertNull($data['http']['response']['body']);
        self::assertSame('not-seekable', $data['http']['response']['bodySkipped']);
    }

    public function testExceptionInHandlerWrites500AndRethrows(): void
    {
        $storage = new InMemoryLogStorage();
        $middleware = new RequestLogMiddleware($storage, $storage, enabled: true);
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new RuntimeException('boom'));

        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://test/fail');

        $caught = null;
        try {
            $middleware->process($request, $handler);
        } catch (RuntimeException $e) {
            $caught = $e;
        }

        self::assertNotNull($caught);
        self::assertSame('boom', $caught->getMessage());

        $queryId = $storage->getLatestId();
        self::assertNotNull($queryId);
        $record = $storage->getRequest($queryId);
        self::assertNotNull($record);
        self::assertSame(500, $record->statusCode);
        self::assertStringContainsString('boom', (string)($record->summary['error'] ?? ''));
    }

    public function testResponseBodyIsCapturedOnlyForErrorsByDefault(): void
    {
        $storage = new InMemoryLogStorage();
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturnCallback(
            static function (): ResponseInterface {
                return (new ResponseFactory())
                    ->createResponse(200)
                    ->withBody((new StreamFactory())->createStream('ok-body'));
            }
        );

        $middleware = new RequestLogMiddleware($storage, $storage, enabled: true);
        $middleware->process((new ServerRequestFactory())->createServerRequest('GET', 'http://test/ok'), $handler);

        $firstId = $storage->getLatestId();
        self::assertNotNull($firstId);
        self::assertNull($storage->getData($firstId)['http']['response']['body']);

        $middlewareWithBody = new RequestLogMiddleware($storage, $storage, enabled: true, includeResponseBody: true);
        $response = $middlewareWithBody->process(
            (new ServerRequestFactory())->createServerRequest('GET', 'http://test/ok2'),
            $handler
        );
        self::assertSame('ok-body', (string)$response->getBody());

        $secondId = $storage->getLatestId();
        self::assertNotNull($secondId);
        self::assertNotSame($firstId, $secondId);
        self::assertSame('ok-body', $storage->getData($secondId)['http']['response']['body']);
    }
}

final class NonSeekableStream implements StreamInterface
{
    private string $content;

    private int $position = 0;

    public function __construct(string $content)
    {
        $this->content = $content;
    }

    public function __toString(): string
    {
        return $this->content;
    }

    public function close(): void {}

    public function detach()
    {
        return null;
    }

    public function getSize(): ?int
    {
        return strlen($this->content);
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return $this->position >= strlen($this->content);
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new RuntimeException('not seekable');
    }

    public function rewind(): void
    {
        throw new RuntimeException('not seekable');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        return 0;
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read(int $length): string
    {
        $chunk = substr($this->content, $this->position, $length);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function getContents(): string
    {
        $chunk = substr($this->content, $this->position);
        $this->position = strlen($this->content);

        return $chunk;
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }
}
