<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Integration;

use Magput\Debug\Logging\Contracts\CorrelationContextInterface;
use Magput\Debug\Logging\Contracts\DebugDataStorageInterface;
use Magput\Debug\Logging\Contracts\RequestLogWriterInterface;
use Magput\Debug\Logging\Context\LogContextHolder;
use Magput\Debug\Logging\Context\LogotelCorrelationAdapter;
use Magput\Debug\Logging\Model\LogContext;
use Magput\Debug\Logging\Model\RequestLog;
use Magput\Debug\Logging\Redactor\SecretRedactor;
use Magput\Debug\Logging\Storage\PayloadTruncator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * PSR-15 request log. По умолчанию выключен (`enabled=false`).
 *
 * Порядок с logotel: сначала TracingMiddleware, затем RequestLogMiddleware.
 * В Slim последний `$app->add()` становится внешним, поэтому RequestLogMiddleware
 * добавляют раньше TracingMiddleware.
 */
final class RequestLogMiddleware implements MiddlewareInterface
{
    public const HEADER_REQUEST_ID = 'X-Request-Id';

    public function __construct(
        private readonly RequestLogWriterInterface $requestLogWriter,
        private readonly DebugDataStorageInterface $debugDataStorage,
        private readonly bool $enabled = false,
        private readonly ?CorrelationContextInterface $correlation = null,
        private readonly ?MonologHandler $monologHandler = null,
        private readonly bool $redactionEnabled = true,
        private readonly int $maxStringBytes = PayloadTruncator::DEFAULT_MAX_STRING_BYTES,
        private readonly ?string $serviceName = null,
        private readonly ?string $deploymentEnvironment = null,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->enabled) {
            return $handler->handle($request);
        }

        $startedAt = microtime(true);
        $incoming = trim($request->getHeaderLine(self::HEADER_REQUEST_ID));
        $requestId = $incoming !== '' ? $incoming : Uuid::uuid4()->toString();

        $holder = new LogContextHolder();
        $correlation = $this->correlation ?? new LogotelCorrelationAdapter($holder);
        $logotel = $correlation->current();
        if ($logotel?->requestId) {
            $requestId = $logotel->requestId;
        }

        $context = new LogContext(
            tag: $requestId,
            requestId: $requestId,
            traceId: $logotel?->traceId,
            spanId: $logotel?->spanId,
            serviceName: $this->serviceName ?? $logotel?->serviceName,
            startedAt: $startedAt,
            deploymentEnvironment: $this->deploymentEnvironment ?? $logotel?->deploymentEnvironment,
        );
        LogContextHolder::set($context);

        $request = $request->withHeader(self::HEADER_REQUEST_ID, $requestId);
        $response = null;
        $error = null;

        try {
            $response = $handler->handle($request);

            return $response->withHeader(self::HEADER_REQUEST_ID, $requestId);
        } catch (Throwable $e) {
            $error = $e;
            throw $e;
        } finally {
            $fresh = $correlation->current();
            if ($fresh !== null) {
                $context = new LogContext(
                    tag: $context->tag,
                    requestId: $fresh->requestId ?? $context->requestId,
                    traceId: $fresh->traceId ?? $context->traceId,
                    spanId: $fresh->spanId ?? $context->spanId,
                    serviceName: $fresh->serviceName ?? $context->serviceName,
                    startedAt: $context->startedAt,
                    deploymentEnvironment: $fresh->deploymentEnvironment ?? $context->deploymentEnvironment,
                );
                LogContextHolder::set($context);
            }
            $this->monologHandler?->flushBuffer();
            $this->writeRequestLog($request, $response, $error, $context, $startedAt);
            LogContextHolder::clear();
        }
    }

    private function writeRequestLog(
        ServerRequestInterface $request,
        ?ResponseInterface $response,
        ?Throwable $error,
        LogContext $context,
        float $startedAt,
    ): void {
        try {
            $query = $request->getUri()->getQuery();
            $body = '';
            $stream = $request->getBody();
            if ($stream->isSeekable()) {
                $position = $stream->tell();
                $stream->rewind();
                $body = $stream->getContents();
                $stream->seek($position);
            }

            if ($this->redactionEnabled) {
                $query = SecretRedactor::redact($query);
                $body = SecretRedactor::redact($body);
            }
            if (strlen($body) > $this->maxStringBytes) {
                $body = substr($body, 0, $this->maxStringBytes) . '...[truncated]';
            }

            $status = $response?->getStatusCode() ?? ($error !== null ? 500 : 0);
            $summary = [
                'url' => (string)$request->getUri(),
                'getParams' => $query,
                'postData' => $body,
                'error' => $error !== null ? SecretRedactor::redact($error->getMessage()) : null,
            ];

            $resolved = $context;

            $record = new RequestLog(
                tag: $context->tag,
                time: $startedAt,
                method: $request->getMethod(),
                requestUrl: SecretRedactor::redact((string)$request->getUri()),
                statusCode: $status,
                ip: $request->getServerParams()['REMOTE_ADDR'] ?? null,
                userId: null,
                peakMemory: memory_get_peak_usage(true),
                processingTime: max(0, microtime(true) - $startedAt),
                summary: $summary,
                requestId: $resolved->requestId,
                traceId: $resolved->traceId,
                spanId: $resolved->spanId,
                serviceName: $resolved->serviceName,
                deploymentEnvironment: $resolved->deploymentEnvironment,
            );
            $this->requestLogWriter->write($record);

            $logData = $this->debugDataStorage->getData($context->tag);
            if ($logData === []) {
                // payload пишется application writer'ом; пустой документ допустим
            }
        } catch (Throwable $e) {
            try {
                fwrite(STDERR, SecretRedactor::redact('Request log middleware write failed: ' . $e->getMessage()) . PHP_EOL);
            } catch (Throwable) {
                fwrite(STDERR, 'Request log middleware diagnostic failed' . PHP_EOL);
            }
        }
    }
}
