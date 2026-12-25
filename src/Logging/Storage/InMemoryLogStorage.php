<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Storage;

use Magput\Debug\Logging\Contracts\DebugDataStorageInterface;
use Magput\Debug\Logging\Contracts\RequestLogReaderInterface;
use Magput\Debug\Logging\Contracts\RequestLogWriterInterface;
use Magput\Debug\Logging\Model\ApplicationLog;
use Magput\Debug\Logging\Model\RequestLog;
use Magput\Debug\Logging\Redactor\SecretRedactor;

final class InMemoryLogStorage implements
    RequestLogWriterInterface,
    RequestLogReaderInterface,
    DebugDataStorageInterface
{
    /** @var array<string, array<string, mixed>> */
    private array $index = [];

    /** @var array<string, array<string, mixed>> */
    private array $data = [];

    public function __construct(
        private readonly PayloadTruncator $truncator = new PayloadTruncator(),
        private readonly bool $redactionEnabled = true,
    ) {}

    public function write(RequestLog $record): void
    {
        $document = $record->toIndexDocument();
        if ($this->redactionEnabled) {
            $document = SecretRedactor::redactValue($document);
        }
        $this->index[$record->tag] = $document;
    }

    public function appendApplicationLog(ApplicationLog $record): void
    {
        $tag = $record->tag ?? $record->requestId ?? 'unknown';
        $payload = $record->toArray();
        if ($this->redactionEnabled) {
            $payload = SecretRedactor::redactValue($payload);
        }

        $existing = $this->data[$tag]['logData'] ?? [];
        if (!isset($existing['applicationLogs']) || !is_array($existing['applicationLogs'])) {
            $existing['applicationLogs'] = [];
        }
        $existing['applicationLogs'][] = $payload;

        $document = [
            'tag' => $tag,
            'logData' => $existing,
            'time' => (int)$record->timestamp,
        ];
        $prepared = $this->truncator->prepare($document);
        $this->data[$tag] = $prepared['document'];

        if ($prepared['truncated'] && isset($this->index[$tag])) {
            $this->index[$tag]['summary']['debugPartial'] = 1;
            $this->index[$tag]['summary']['debugPartialReason'] = $prepared['reason'];
        }
    }

    public function writeDebugData(string $tag, array $logData, int $time): array
    {
        $document = [
            'tag' => $tag,
            'logData' => $this->redactionEnabled ? SecretRedactor::redactValue($logData) : $logData,
            'time' => $time,
        ];
        $prepared = $this->truncator->prepare($document);
        $this->data[$tag] = $prepared['document'];

        return $prepared;
    }

    public function findPage(array $filters, int $limit = 50, ?array $cursor = null): array
    {
        $items = array_values($this->index);
        usort($items, static fn (array $a, array $b): int => ($b['time'] ?? 0) <=> ($a['time'] ?? 0));

        return [
            'items' => array_slice($items, 0, $limit),
            'nextCursor' => null,
        ];
    }

    public function getRequest(string $tag): ?RequestLog
    {
        if (!isset($this->index[$tag])) {
            return null;
        }
        $doc = $this->index[$tag];

        return new RequestLog(
            tag: (string)$doc['tag'],
            time: (float)($doc['time'] ?? 0),
            method: $doc['method'] ?? null,
            requestUrl: $doc['requestUrl'] ?? null,
            statusCode: isset($doc['statusCode']) ? (int)$doc['statusCode'] : null,
            ip: $doc['ip'] ?? null,
            userId: $doc['userId'] ?? null,
            peakMemory: $doc['peakMemory'] ?? null,
            processingTime: $doc['processingTime'] ?? null,
            summary: is_array($doc['summary'] ?? null) ? $doc['summary'] : [],
            requestId: $doc['requestId'] ?? null,
            traceId: $doc['traceId'] ?? null,
            spanId: $doc['spanId'] ?? null,
            serviceName: $doc['serviceName'] ?? null,
            deploymentEnvironment: $doc['deploymentEnvironment'] ?? null,
        );
    }

    public function getData(string $tag): array
    {
        $logData = $this->data[$tag]['logData'] ?? [];

        return is_array($logData) ? $logData : [];
    }

    public function deleteRequest(string $tag): void
    {
        unset($this->index[$tag], $this->data[$tag]);
    }
}
