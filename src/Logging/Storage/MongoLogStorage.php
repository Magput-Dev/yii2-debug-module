<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Storage;

use Magput\Debug\Logging\Contracts\DebugDataStorageInterface;
use Magput\Debug\Logging\Contracts\MongoCollectionInterface;
use Magput\Debug\Logging\Contracts\RequestLogReaderInterface;
use Magput\Debug\Logging\Contracts\RequestLogWriterInterface;
use Magput\Debug\Logging\Model\ApplicationLog;
use Magput\Debug\Logging\Model\RequestLog;
use Magput\Debug\Logging\Redactor\SecretRedactor;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use Throwable;

/**
 * Framework-agnostic запись/чтение существующей схемы debug_data / debug_index.
 */
final class MongoLogStorage implements
    RequestLogWriterInterface,
    RequestLogReaderInterface,
    DebugDataStorageInterface
{
    private const RESERVED_INDEX_KEYS = ['processingTime', 'ip', 'peakMemory', 'method', 'statusCode', 'tag', 'time', 'userId'];

    public function __construct(
        private readonly MongoCollectionInterface $dataCollection,
        private readonly MongoCollectionInterface $indexCollection,
        private readonly PayloadTruncator $truncator = new PayloadTruncator(),
        private readonly bool $redactionEnabled = true,
    ) {}

    public function write(RequestLog $record): void
    {
        $this->writeIndexDocument($record->tag, $record->toIndexDocument());
    }

    public function appendApplicationLog(ApplicationLog $record): void
    {
        try {
            $tag = $record->tag ?? $record->requestId;
            if ($tag === null || $tag === '') {
                return;
            }

            $payload = $record->toArray();
            if ($this->redactionEnabled) {
                $payload = SecretRedactor::redactValue($payload);
            }

            $existing = $this->dataCollection->findOne(['tag' => $tag], ['logData' => 1, 'time' => 1]);
            $logData = is_array($existing['logData'] ?? null) ? $existing['logData'] : [];
            if (!isset($logData['applicationLogs']) || !is_array($logData['applicationLogs'])) {
                $logData['applicationLogs'] = [];
            }
            $logData['applicationLogs'][] = $payload;

            $this->writeDataDocument($tag, $logData, (int)$record->timestamp);
        } catch (Throwable $e) {
            $this->diagnose('Mongo application log write failed', $e);
        }
    }

    /**
     * @param array<string, mixed> $logData
     * @return array{truncated: bool, reason: ?string}
     */
    public function writeDataDocument(string $tag, array $logData, int $time): array
    {
        try {
            if ($this->redactionEnabled) {
                $logData = SecretRedactor::redactValue($logData);
            }

            $document = [
                'tag' => $tag,
                'logData' => $logData,
                'date' => new UTCDateTime($time * 1000),
                'time' => $time,
            ];
            $prepared = $this->truncator->prepare($document);
            $this->upsert($this->dataCollection, $tag, $prepared['document']);

            return [
                'truncated' => $prepared['truncated'],
                'reason' => $prepared['reason'],
            ];
        } catch (Throwable $e) {
            $this->diagnose('Mongo debug_data write failed', $e);

            return ['truncated' => true, 'reason' => 'write-failed'];
        }
    }

    /**
     * @param array<string, mixed> $summary
     */
    public function writeIndexFromSummary(string $tag, array $summary): void
    {
        $time = (int)($summary['time'] ?? time());
        if ($this->redactionEnabled) {
            $summary = SecretRedactor::redactValue($summary);
        }

        $document = [
            'date' => new UTCDateTime($time * 1000),
            'ip' => $summary['ip'] ?? null,
            'method' => $summary['method'] ?? null,
            'peakMemory' => $summary['peakMemory'] ?? null,
            'processingTime' => $summary['processingTime'] ?? null,
            'requestUrl' => $summary['url'] ?? ($summary['requestUrl'] ?? null),
            'statusCode' => $summary['statusCode'] ?? null,
            'summary' => array_diff_key($summary, array_flip(self::RESERVED_INDEX_KEYS)),
            'tag' => $tag,
            'time' => $time,
            'userId' => $summary['userId'] ?? null,
        ];

        foreach (['requestId', 'traceId', 'spanId', 'serviceName', 'deploymentEnvironment'] as $field) {
            if (array_key_exists($field, $summary) && $summary[$field] !== null && $summary[$field] !== '') {
                $document[$field] = $summary[$field];
            }
        }

        $this->writeIndexDocument($tag, $document);
    }

    public function findPage(array $filters, int $limit = 50, ?array $cursor = null): array
    {
        return $this->findIndexPage($filters, $limit, $cursor);
    }

    /**
     * @param array<string, mixed> $filters
     * @param array<string, mixed>|null $cursor
     * @return array{items: array, nextCursor: ?array}
     */
    public function findIndexPage(array $filters, int $limit = 50, ?array $cursor = null): array
    {
        try {
            $baseQuery = $this->buildIndexQuery($filters);
            $cursorQuery = null;
            if ($cursor && isset($cursor['id']) && $cursor['id'] !== '') {
                try {
                    $cursorQuery = ['_id' => ['$lt' => new ObjectId((string)$cursor['id'])]];
                } catch (Throwable) {
                    $cursorQuery = null;
                }
            }

            if ($baseQuery !== [] && $cursorQuery !== null) {
                $condition = ['$and' => [$baseQuery, $cursorQuery]];
            } elseif ($baseQuery !== []) {
                $condition = $baseQuery;
            } elseif ($cursorQuery !== null) {
                $condition = $cursorQuery;
            } else {
                $condition = [];
            }

            $cursorDb = $this->indexCollection->find(
                $condition,
                [
                    'tag' => 1,
                    'time' => 1,
                    'ip' => 1,
                    'method' => 1,
                    'statusCode' => 1,
                    'requestUrl' => 1,
                    'processingTime' => 1,
                    'peakMemory' => 1,
                    'summary' => 1,
                    'userId' => 1,
                    'requestId' => 1,
                    'traceId' => 1,
                    'spanId' => 1,
                    'serviceName' => 1,
                    'deploymentEnvironment' => 1,
                ],
                [
                    'sort' => ['_id' => -1],
                    'limit' => $limit,
                ],
            );

            $items = [];
            $last = null;
            foreach ($cursorDb as $doc) {
                $tag = (string)($doc['tag'] ?? '');
                if ($tag === '') {
                    continue;
                }
                $items[] = $doc;
                $lastId = isset($doc['_id']) ? (string)$doc['_id'] : '';
                if ($lastId !== '') {
                    $last = ['id' => $lastId];
                }
            }

            return [
                'items' => $items,
                'nextCursor' => $last ?: null,
            ];
        } catch (Throwable $e) {
            $this->diagnose('Mongo debug_index read failed', $e);

            return ['items' => [], 'nextCursor' => null];
        }
    }

    public function getLatestTag(): ?string
    {
        try {
            $docs = $this->indexCollection->find([], ['tag' => 1], ['sort' => ['_id' => -1], 'limit' => 1]);
            foreach ($docs as $doc) {
                $tag = (string)($doc['tag'] ?? '');
                return $tag !== '' ? $tag : null;
            }
        } catch (Throwable $e) {
            $this->diagnose('Mongo latest tag read failed', $e);
        }

        return null;
    }

    public function getRequest(string $tag): ?RequestLog
    {
        try {
            $doc = $this->indexCollection->findOne(['tag' => $tag]);
            if ($doc === null) {
                return null;
            }

            return new RequestLog(
                tag: (string)($doc['tag'] ?? $tag),
                time: (float)($doc['time'] ?? 0),
                method: isset($doc['method']) ? (string)$doc['method'] : null,
                requestUrl: isset($doc['requestUrl']) ? (string)$doc['requestUrl'] : null,
                statusCode: isset($doc['statusCode']) ? (int)$doc['statusCode'] : null,
                ip: $doc['ip'] ?? null,
                userId: $doc['userId'] ?? null,
                peakMemory: $doc['peakMemory'] ?? null,
                processingTime: $doc['processingTime'] ?? null,
                summary: is_array($doc['summary'] ?? null) ? $doc['summary'] : [],
                requestId: isset($doc['requestId']) ? (string)$doc['requestId'] : null,
                traceId: isset($doc['traceId']) ? (string)$doc['traceId'] : null,
                spanId: isset($doc['spanId']) ? (string)$doc['spanId'] : null,
                serviceName: isset($doc['serviceName']) ? (string)$doc['serviceName'] : null,
                deploymentEnvironment: isset($doc['deploymentEnvironment']) ? (string)$doc['deploymentEnvironment'] : null,
            );
        } catch (Throwable $e) {
            $this->diagnose('Mongo request log read failed', $e);

            return null;
        }
    }

    public function getData(string $tag): array
    {
        try {
            $doc = $this->dataCollection->findOne(['tag' => $tag], ['logData' => 1]);
            if ($doc === null || !isset($doc['logData']) || !is_array($doc['logData'])) {
                return [];
            }

            return $doc['logData'];
        } catch (Throwable $e) {
            $this->diagnose('Mongo debug_data read failed', $e);

            return [];
        }
    }

    public function deleteRequest(string $tag): void
    {
        try {
            $this->dataCollection->remove(['tag' => $tag]);
            $this->indexCollection->remove(['tag' => $tag]);
        } catch (Throwable $e) {
            $this->diagnose('Mongo debug delete failed', $e);
        }
    }

    /**
     * @param array<string, mixed> $document
     */
    private function writeIndexDocument(string $tag, array $document): void
    {
        try {
            if ($this->redactionEnabled) {
                $document = SecretRedactor::redactValue($document);
            }
            if (!isset($document['date'])) {
                $time = (int)($document['time'] ?? time());
                $document['date'] = new UTCDateTime($time * 1000);
            }
            $this->upsert($this->indexCollection, $tag, $document);
        } catch (Throwable $e) {
            $this->diagnose('Mongo debug_index write failed', $e);
        }
    }

    /**
     * @param array<string, mixed> $document
     */
    private function upsert(MongoCollectionInterface $collection, string $tag, array $document): void
    {
        try {
            $collection->insert($document);
        } catch (Throwable) {
            $collection->update(['tag' => $tag], ['$set' => $document], ['upsert' => true]);
        }
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private function buildIndexQuery(array $filters): array
    {
        $clauses = [];

        if (isset($filters['tag']) && trim((string)$filters['tag']) !== '') {
            $clauses[] = ['tag' => trim((string)$filters['tag'])];
        }
        if (!empty($filters['ip'])) {
            $clauses[] = ['ip' => (string)$filters['ip']];
        }
        if (isset($filters['method']) && trim((string)$filters['method']) !== '') {
            $clauses[] = ['method' => mb_strtoupper(trim((string)$filters['method']))];
        }
        if (isset($filters['statusCode']) && $filters['statusCode'] !== '') {
            $clauses[] = ['statusCode' => (int)$filters['statusCode']];
        }
        if (!empty($filters['postData'])) {
            $clauses[] = [
                'summary.postData' => [
                    '$regex' => (string)$filters['postData'],
                    '$options' => 'i',
                ],
            ];
        }
        if (!empty($filters['url'])) {
            $clauses[] = [
                'requestUrl' => [
                    '$regex' => preg_quote((string)$filters['url'], '/'),
                    '$options' => 'i',
                ],
            ];
        }
        if (!empty($filters['userId'])) {
            $clauses[] = [
                'userId' => [
                    '$regex' => $filters['userId'],
                    '$options' => 'i',
                ],
            ];
        }

        $range = [];
        if (!empty($filters['timeFrom'])) {
            $range['$gte'] = (int)$filters['timeFrom'];
        }
        if (!empty($filters['timeTo'])) {
            $range['$lte'] = (int)$filters['timeTo'];
        }
        if ($range !== []) {
            $clauses[] = ['time' => $range];
        }

        if ($clauses === []) {
            return [];
        }
        if (count($clauses) === 1) {
            return $clauses[0];
        }

        return ['$and' => $clauses];
    }

    private function diagnose(string $message, Throwable $error): void
    {
        try {
            fwrite(STDERR, SecretRedactor::redact($message . ': ' . $error->getMessage()) . PHP_EOL);
        } catch (Throwable) {
            fwrite(STDERR, 'debug storage diagnostic failed' . PHP_EOL);
        }
    }
}
