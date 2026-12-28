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
use Magput\Debug\Logging\Support\QueryId;
use Magput\Debug\Logging\Support\SafeDiagnostics;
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

    private const HEADER_WHITELIST = [
        'content-type',
        'content-length',
        'accept',
        'user-agent',
        'x-request-id',
        'x-real-ip',
    ];

    private const HEADER_NEVER = [
        'authorization',
        'proxy-authorization',
        'cookie',
        'set-cookie',
        'x-api-key',
    ];

    private const POST_DATA_PREVIEW_BYTES = 300;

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
        private readonly bool $includeResponseBody = false,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->enabled) {
            return $handler->handle($request);
        }

        $startedAt = microtime(true);
        $incoming = trim($request->getHeaderLine(self::HEADER_REQUEST_ID));
        $requestId = $incoming !== '' ? $incoming : Uuid::uuid4()->toString();
        $queryId = QueryId::generate();

        $holder = new LogContextHolder();
        $correlation = $this->correlation ?? new LogotelCorrelationAdapter($holder);
        $logotel = $correlation->current();
        if ($logotel?->requestId) {
            $requestId = $logotel->requestId;
        }

        $context = new LogContext(
            queryId: $queryId,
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
                    queryId: $context->queryId,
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
            $truncator = new PayloadTruncator(PayloadTruncator::DEFAULT_MAX_DOCUMENT_BYTES, $this->maxStringBytes);

            $status = $response?->getStatusCode() ?? ($error !== null ? 500 : 0);

            $requestBodyTruncated = false;
            $requestBodyBytes = null;
            $responseBodyBytes = null;
            $requestBody = $this->readStream($request->getBody(), $requestBodyTruncated, $requestBodyBytes);
            $requestBody = $this->prepareBody($requestBody, $requestBodyTruncated, $truncator);

            $responseBody = null;
            $responseBodyTruncated = false;
            $responseBodySkipped = null;
            if ($response !== null && ($this->includeResponseBody || $status >= 400 || $error !== null)) {
                $stream = $response->getBody();
                if ($stream->isSeekable()) {
                    $responseBody = $this->readStream($stream, $responseBodyTruncated, $responseBodyBytes);
                    $responseBody = $this->prepareBody($responseBody, $responseBodyTruncated, $truncator);
                } else {
                    $responseBodySkipped = 'not-seekable';
                }
            }

            $requestHeaders = $this->extractHeaders($request->getHeaders());
            $responseHeaders = $response !== null ? $this->extractHeaders($response->getHeaders()) : [];
            $redactedRequestHeaders = $this->presentNeverHeaders($request->getHeaders());
            $redactedResponseHeaders = $response !== null
                ? $this->presentNeverHeaders($response->getHeaders())
                : [];

            $query = $request->getUri()->getQuery();
            if ($this->redactionEnabled) {
                $query = SecretRedactor::redact($query);
            }

            $bodyPreview = $this->preview($requestBody, self::POST_DATA_PREVIEW_BYTES);

            $summary = [
                'url' => (string)$request->getUri(),
                'getParams' => $query,
                'postData' => $bodyPreview,
                'error' => $error !== null ? SecretRedactor::redact($error->getMessage()) : null,
            ];

            $record = new RequestLog(
                queryId: $context->queryId,
                time: $startedAt,
                method: $request->getMethod(),
                requestUrl: SecretRedactor::redact((string)$request->getUri()),
                statusCode: $status,
                ip: $request->getServerParams()['REMOTE_ADDR'] ?? null,
                userId: null,
                peakMemory: memory_get_peak_usage(true),
                processingTime: max(0, microtime(true) - $startedAt),
                summary: $summary,
                requestId: $context->requestId,
                traceId: $context->traceId,
                spanId: $context->spanId,
                serviceName: $context->serviceName,
                deploymentEnvironment: $context->deploymentEnvironment,
            );
            $this->requestLogWriter->write($record);

            $http = [
                'request' => [
                    'method' => $request->getMethod(),
                    'uri' => SecretRedactor::redact((string)$request->getUri()),
                    'headers' => $requestHeaders,
                    'redactedHeaders' => $redactedRequestHeaders,
                    'body' => $requestBody,
                    'bodyTruncated' => $requestBodyTruncated,
                    'bodyBytes' => $requestBodyBytes,
                ],
                'response' => [
                    'status' => $status,
                    'headers' => $responseHeaders,
                    'redactedHeaders' => $redactedResponseHeaders,
                    'body' => $responseBody,
                    'bodyTruncated' => $responseBodyTruncated,
                    'bodyBytes' => $responseBodyBytes ?? null,
                    'bodySkipped' => $responseBodySkipped,
                ],
            ];
            $this->debugDataStorage->appendHttpPayload($context->queryId, $http);
        } catch (Throwable $e) {
            SafeDiagnostics::write('Request log middleware write failed', $e);
        }
    }

    /**
     * Превью summary.postData не длиннее $max байт, включая маркер.
     */
    private function preview(string $value, int $max): string
    {
        if ($value === '' || $max <= 0) {
            return '';
        }
        if (strlen($value) <= $max) {
            return $value;
        }

        $marker = '…';
        $budget = $max - strlen($marker);
        if ($budget <= 0) {
            return mb_strcut($value, 0, $max, 'UTF-8');
        }

        return mb_strcut($value, 0, $budget, 'UTF-8') . $marker;
    }

    private function prepareBody(string $body, bool &$truncated, PayloadTruncator $truncator): string
    {
        if ($truncated) {
            $body = $truncator->truncateString($body);
        }
        if ($this->redactionEnabled) {
            $body = SecretRedactor::redact($body);
        }
        if (strlen($body) > $this->maxStringBytes) {
            $body = $truncator->truncateString($body);
            $truncated = true;
        }

        return $body;
    }

    /**
     * Читает не больше maxStringBytes + 1 байт, не сдвигая позицию seekable-потока.
     */
    private function readStream(\Psr\Http\Message\StreamInterface $stream, bool &$truncated, ?int &$bytes): string
    {
        if (!$stream->isSeekable()) {
            $truncated = true;
            $bytes = null;

            return '';
        }

        $position = $stream->tell();
        $stream->rewind();
        $raw = $stream->read($this->maxStringBytes + 1);
        $stream->seek($position);

        $bytes = $stream->getSize();
        if ($bytes === null) {
            $bytes = strlen($raw);
        }
        $truncated = strlen($raw) > $this->maxStringBytes || ($bytes !== null && $bytes > $this->maxStringBytes);

        return $raw;
    }

    /**
     * @param array<string, list<string>> $headers
     * @return array<string, string>
     */
    private function extractHeaders(array $headers): array
    {
        $result = [];
        foreach ($headers as $name => $values) {
            $lower = strtolower((string)$name);
            if (!in_array($lower, self::HEADER_WHITELIST, true)) {
                continue;
            }
            $value = implode(', ', array_map('strval', is_array($values) ? $values : [$values]));
            $result[$lower] = $this->redactionEnabled ? SecretRedactor::redact($value) : $value;
        }

        return $result;
    }

    /**
     * @param array<string, list<string>> $headers
     * @return list<string>
     */
    private function presentNeverHeaders(array $headers): array
    {
        $present = [];
        foreach ($headers as $name => $values) {
            $lower = strtolower((string)$name);
            if (in_array($lower, self::HEADER_NEVER, true)) {
                $present[] = $lower;
            }
        }

        return array_values(array_unique($present));
    }
}
