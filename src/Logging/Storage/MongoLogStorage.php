<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Storage;

use Magput\Debug\Logging\Contracts\ApplicationLogReaderInterface;
use Magput\Debug\Logging\Contracts\ApplicationLogWriterInterface;
use Magput\Debug\Logging\Contracts\DebugDataStorageInterface;
use Magput\Debug\Logging\Contracts\MongoCollectionInterface;
use Magput\Debug\Logging\Contracts\RequestLogReaderInterface;
use Magput\Debug\Logging\Contracts\RequestLogWriterInterface;
use Magput\Debug\Logging\Model\ApplicationLog;
use Magput\Debug\Logging\Model\RequestLog;
use Magput\Debug\Logging\Redactor\SecretRedactor;
use Magput\Debug\Logging\Support\QueryId;
use Magput\Debug\Logging\Support\SafeDiagnostics;
use MongoDB\BSON\UTCDateTime;
use Throwable;

/**
 * Framework-agnostic запись/чтение схемы debug_data / debug_index.
 *
 * Ключ записи — `_id` документа debug_index (ObjectId, hex в queryId).
 * В debug_data тот же идентификатор хранится в поле `query_id`
 * (unique sparse index — создаётся эксплуатацией, пакет индексы не создаёт).
 * Поле `tag` не пишется; старые записи читаются через fallback по `tag`.
 */
final class MongoLogStorage implements
    RequestLogWriterInterface,
    RequestLogReaderInterface,
    DebugDataStorageInterface,
    ApplicationLogWriterInterface,
    ApplicationLogReaderInterface
{
    public const RESERVED_INDEX_KEYS = [
        'processingTime',
        'ip',
        'peakMemory',
        'method',
        'statusCode',
        'tag',
        'url',
        'query_id',
        'queryId',
        'time',
        'userId',
        'requestId',
        'traceId',
        'spanId',
        'serviceName',
        'deploymentEnvironment',
    ];

    public function __construct(
        private readonly MongoCollectionInterface $dataCollection,
        private readonly MongoCollectionInterface $indexCollection,
        private readonly PayloadTruncator $truncator = new PayloadTruncator(),
        private readonly bool $redactionEnabled = true,
    ) {}

    public function write(RequestLog $record): void
    {
        $queryId = trim($record->queryId);
        if ($queryId === '') {
            return;
        }

        try {
            $time = (int)$record->time;
            $document = $record->toIndexDocument();
            if ($this->redactionEnabled) {
                $document = SecretRedactor::redactValue($document);
            }
            $document['time'] = $time;
            $document['date'] = new UTCDateTime($time * 1000);

            // application logs могли быть усечены до записи request log:
            // переносим debugPartial из debug_data в summary.
            $partial = $this->dataCollection->findOne(
                ['query_id' => $queryId],
                ['debugPartial' => 1, 'debugPartialReason' => 1]
            );
            if (is_array($partial) && !empty($partial['debugPartial'])) {
                $summary = is_array($document['summary'] ?? null) ? $document['summary'] : [];
                $summary['debugPartial'] = $partial['debugPartial'];
                $summary['debugPartialReason'] = $partial['debugPartialReason'] ?? 'truncated';
                $document['summary'] = $summary;
            }

            $this->writeIndexDocument($queryId, $document);
        } catch (Throwable $e) {
            $this->diagnose('Mongo debug_index write failed', $e);
        }
    }

    public function appendApplicationLog(ApplicationLog $record): void
    {
        $this->writeBatch([$record]);
    }

    /**
     * @param list<ApplicationLog> $records
     */
    public function writeBatch(array $records): void
    {
        /** @var array<string, list<array<string, mixed>>> $groups */
        $groups = [];
        /** @var array<string, int> $times */
        $times = [];

        foreach ($records as $record) {
            if (!$record instanceof ApplicationLog) {
                continue;
            }
            $queryId = trim((string)($record->queryId ?? $record->requestId ?? ''));
            if ($queryId === '') {
                continue;
            }

            $payload = $record->toArray();
            if ($this->redactionEnabled) {
                $payload = SecretRedactor::redactValue($payload);
            }

            $groups[$queryId][] = $payload;
            $time = (int)$record->timestamp;
            if (!isset($times[$queryId]) || $time > $times[$queryId]) {
                $times[$queryId] = $time;
            }
        }

        foreach ($groups as $queryId => $payloads) {
            $this->pushApplicationLogs($queryId, $payloads, $times[$queryId] ?? time());
        }
    }

    /**
     * @param array<string, mixed> $logData
     * @return array{truncated: bool, reason: ?string}
     */
    public function writeDataDocument(string $queryId, array $logData, int $time): array
    {
        $queryId = trim($queryId);
        if ($queryId === '') {
            return ['truncated' => true, 'reason' => 'empty-query-id'];
        }

        try {
            if ($this->redactionEnabled) {
                $logData = SecretRedactor::redactValue($logData);
            }

            // Не перезаписываем данные, уже накопленные в debug_data: applicationLogs
            // (MonologHandler/writeBatch) и http (RequestLogMiddleware/appendHttpPayload).
            $needLogs = !array_key_exists('applicationLogs', $logData);
            $needHttp = !array_key_exists('http', $logData);
            if ($needLogs || $needHttp) {
                $existing = $this->fetchStoredLogData($queryId);
                if ($needLogs) {
                    $logs = is_array($existing['applicationLogs'] ?? null)
                        ? array_values(array_filter($existing['applicationLogs'], 'is_array'))
                        : [];
                    if ($logs !== []) {
                        $logData['applicationLogs'] = $logs;
                    }
                }
                if ($needHttp && is_array($existing['http'] ?? null)) {
                    $logData['http'] = $existing['http'];
                }
            }

            $document = [
                'query_id' => $queryId,
                'logData' => $logData,
                'date' => new UTCDateTime($time * 1000),
                'time' => $time,
            ];
            $prepared = $this->truncator->prepare($document);
            $documentToStore = $prepared['document'];
            unset($documentToStore['_id']);

            $this->upsertDataDocument($queryId, $documentToStore);

            if ($prepared['truncated']) {
                $this->markPartial($queryId, $prepared['reason'] ?? 'truncated');
            }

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
    public function writeIndexFromSummary(string $queryId, array $summary): void
    {
        $queryId = trim($queryId);
        if ($queryId === '') {
            return;
        }

        try {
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
                'time' => $time,
                'userId' => $summary['userId'] ?? null,
            ];

            foreach (['requestId', 'traceId', 'spanId', 'serviceName', 'deploymentEnvironment'] as $field) {
                if (array_key_exists($field, $summary) && $summary[$field] !== null && $summary[$field] !== '') {
                    $document[$field] = $summary[$field];
                }
            }

            $this->writeIndexDocument($queryId, $document);
        } catch (Throwable $e) {
            $this->diagnose('Mongo debug_index write failed', $e);
        }
    }

    /**
     * @param array<string, mixed> $http
     */
    public function appendHttpPayload(string $queryId, array $http): void
    {
        $queryId = trim($queryId);
        if ($queryId === '') {
            return;
        }

        try {
            if ($this->redactionEnabled) {
                $http = SecretRedactor::redactValue($http);
            }

            $time = time();
            $prepared = $this->truncator->prepare([
                'query_id' => $queryId,
                'logData' => ['http' => $http],
                'time' => $time,
            ]);
            $preparedHttp = $prepared['document']['logData']['http'] ?? [
                'truncated' => true,
                'reason' => $prepared['reason'],
            ];

            $update = [
                '$set' => ['logData.http' => $preparedHttp],
                '$setOnInsert' => [
                    'date' => new UTCDateTime($time * 1000),
                    'time' => $time,
                ],
            ];

            if ($prepared['truncated']) {
                $update['$set']['debugPartial'] = 1;
                $update['$set']['debugPartialReason'] = $prepared['reason'] ?? 'truncated';
            }

            $this->upsertUpdate($this->dataCollection, ['query_id' => $queryId], $update);

            if ($prepared['truncated']) {
                $this->markIndexPartial($queryId, $prepared['reason'] ?? 'truncated');
            }
        } catch (Throwable $e) {
            $this->diagnose('Mongo debug_data http payload write failed', $e);
        }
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
                    $cursorQuery = ['_id' => ['$lt' => QueryId::toBsonValue((string)$cursor['id'])]];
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

            $limit = max(1, min(500, $limit));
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
                    // Берём на один больше: по нему видно, есть ли следующая страница.
                    'limit' => $limit + 1,
                ],
            );

            $rows = [];
            foreach ($cursorDb as $doc) {
                $rows[] = $doc;
            }
            $hasMore = count($rows) > $limit;
            $items = $hasMore ? array_slice($rows, 0, $limit) : $rows;

            $last = null;
            if ($hasMore && $items !== []) {
                $lastItem = $items[count($items) - 1];
                $lastId = isset($lastItem['_id']) ? (string)$lastItem['_id'] : '';
                if ($lastId !== '') {
                    $last = ['id' => $lastId];
                }
            }

            return [
                'items' => $items,
                'nextCursor' => $last,
            ];
        } catch (Throwable $e) {
            $this->diagnose('Mongo debug_index read failed', $e);

            return ['items' => [], 'nextCursor' => null];
        }
    }

    public function getLatestId(): ?string
    {
        try {
            $docs = $this->indexCollection->find([], [], ['sort' => ['_id' => -1], 'limit' => 1]);
            foreach ($docs as $doc) {
                $id = (string)($doc['_id'] ?? ($doc['tag'] ?? ''));

                return $id !== '' ? $id : null;
            }
        } catch (Throwable $e) {
            $this->diagnose('Mongo latest id read failed', $e);
        }

        return null;
    }

    public function getRequest(string $queryId): ?RequestLog
    {
        $queryId = trim($queryId);
        if ($queryId === '') {
            return null;
        }

        try {
            $doc = $this->indexCollection->findOne($this->indexFilter($queryId));
            if ($doc === null) {
                $doc = $this->indexCollection->findOne(['tag' => $queryId]);
            }
            if ($doc === null) {
                return null;
            }

            return new RequestLog(
                queryId: (string)($doc['_id'] ?? ($doc['tag'] ?? $queryId)),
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

    public function getData(string $queryId): array
    {
        $queryId = trim($queryId);
        if ($queryId === '') {
            return [];
        }

        try {
            $doc = $this->findDataDocument($queryId);
            if ($doc === null || !isset($doc['logData']) || !is_array($doc['logData'])) {
                return [];
            }

            return $doc['logData'];
        } catch (Throwable $e) {
            $this->diagnose('Mongo debug_data read failed', $e);

            return [];
        }
    }

    public function findApplicationLogs(
        string $queryId,
        array $filters = [],
        int $limit = 100,
        ?array $cursor = null,
    ): array {
        $logData = $this->getData($queryId);
        $raw = is_array($logData['applicationLogs'] ?? null) ? $logData['applicationLogs'] : [];

        $logs = [];
        foreach ($raw as $payload) {
            if (!is_array($payload)) {
                continue;
            }
            $log = ApplicationLog::fromArray($payload, $queryId);
            if (!$this->matchesApplicationLogFilters($log, $filters)) {
                continue;
            }
            $logs[] = $log;
        }

        usort($logs, static fn (ApplicationLog $a, ApplicationLog $b): int => $a->timestamp <=> $b->timestamp);

        $offset = max(0, (int)($cursor['offset'] ?? 0));
        $limit = max(1, min(1000, $limit));
        $slice = array_slice($logs, $offset, $limit);
        $nextOffset = $offset + count($slice);

        return [
            'items' => $slice,
            'nextCursor' => $nextOffset < count($logs) ? ['offset' => $nextOffset] : null,
        ];
    }

    public function deleteRequest(string $queryId): void
    {
        $queryId = trim($queryId);
        if ($queryId === '') {
            return;
        }

        try {
            $dataFilter = ['$or' => [['query_id' => $queryId], ['tag' => $queryId]]];
            $this->dataCollection->remove($dataFilter);
            $indexFilter = ['$or' => [$this->indexFilter($queryId), ['tag' => $queryId]]];
            $this->indexCollection->remove($indexFilter);
        } catch (Throwable $e) {
            $this->diagnose('Mongo debug delete failed', $e);
        }
    }

    /**
     * @param array<string, mixed> $document
     */
    private function writeIndexDocument(string $queryId, array $document): void
    {
        try {
            if ($this->redactionEnabled) {
                $document = SecretRedactor::redactValue($document);
            }
            if (!isset($document['date'])) {
                $time = (int)($document['time'] ?? time());
                $document['date'] = new UTCDateTime($time * 1000);
            }
            unset($document['_id'], $document['tag']);

            // summary не дублирует поля верхнего уровня (url/requestUrl, method, statusCode, ...):
            // это касается и данных от RequestLogMiddleware (RequestLog::toIndexDocument()).
            if (is_array($document['summary'] ?? null)) {
                $document['summary'] = array_diff_key(
                    $document['summary'],
                    array_flip(self::RESERVED_INDEX_KEYS)
                );
            }

            $this->upsertUpdate($this->indexCollection, $this->indexFilter($queryId), ['$set' => $document]);
        } catch (Throwable $e) {
            $this->diagnose('Mongo debug_index write failed', $e);
        }
    }

    /**
     * @param array<string, mixed> $document
     */
    private function upsertDataDocument(string $queryId, array $document): void
    {
        unset($document['_id']);

        $this->upsertUpdate($this->dataCollection, ['query_id' => $queryId], ['$set' => $document]);
    }

    /**
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $update
     */
    private function upsertUpdate(MongoCollectionInterface $collection, array $filter, array $update): void
    {
        try {
            $collection->update($filter, $update, ['upsert' => true]);
        } catch (Throwable $e) {
            if (!$this->isDuplicateKeyError($e)) {
                throw $e;
            }
            // Гонка двух одновременных upsert: документ уже создан, повторяем без upsert.
            $collection->update($filter, $update, ['upsert' => false]);
        }
    }

    private function isDuplicateKeyError(Throwable $e): bool
    {
        if ((int)$e->getCode() === 11000) {
            return true;
        }

        $message = $e->getMessage();

        return str_contains($message, 'E11000') || stripos($message, 'duplicate key') !== false;
    }

    /**
     * @return array<string, mixed>
     */
    private function indexFilter(string $queryId): array
    {
        return ['_id' => QueryId::toBsonValue($queryId)];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findDataDocument(string $queryId): ?array
    {
        $doc = $this->dataCollection->findOne(['query_id' => $queryId], ['logData' => 1]);
        if ($doc !== null) {
            return $doc;
        }

        // Fallback для старых записей: debug_data.tag == прежний tag/id.
        $doc = $this->dataCollection->findOne(['tag' => $queryId], ['logData' => 1]);
        if ($doc !== null) {
            return $doc;
        }

        // Fallback для старых не-Yii записей: tag лежит в debug_index и отличается от _id.
        $indexDoc = $this->indexCollection->findOne($this->indexFilter($queryId), ['tag' => 1]);
        if ($indexDoc === null) {
            $indexDoc = $this->indexCollection->findOne(['tag' => $queryId], ['tag' => 1]);
        }
        $legacyTag = (string)($indexDoc['tag'] ?? '');
        if ($legacyTag !== '' && $legacyTag !== $queryId) {
            return $this->dataCollection->findOne(['tag' => $legacyTag], ['logData' => 1]);
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchStoredLogData(string $queryId): array
    {
        $doc = $this->findDataDocument($queryId);
        $logData = $doc['logData'] ?? null;

        return is_array($logData) ? $logData : [];
    }

    /**
     * @param list<array<string, mixed>> $payloads
     */
    private function pushApplicationLogs(string $queryId, array $payloads, int $time): void
    {
        try {
            $existing = $this->dataCollection->findOne(['query_id' => $queryId]) ?? [];
            $merged = $this->mergeApplicationLogs($queryId, $existing, $payloads, $time);
            $prepared = $merged['prepared'];
            $reason = is_string($prepared['reason'] ?? null) ? $prepared['reason'] : 'truncated';

            if ($prepared['truncated']) {
                $this->storeTruncatedLogData($queryId, $merged['logData'], $time, $reason);

                return;
            }

            $newLogs = $merged['newLogs'];
            if ($newLogs === []) {
                return;
            }

            $update = [
                '$push' => ['logData.applicationLogs' => ['$each' => $newLogs]],
                '$setOnInsert' => [
                    'date' => new UTCDateTime($time * 1000),
                    'time' => $time,
                ],
            ];
            try {
                $this->upsertUpdate($this->dataCollection, ['query_id' => $queryId], $update);
            } catch (Throwable $e) {
                if (!$this->isDocumentTooLarge($e)) {
                    throw $e;
                }
                // Гонка двух $push могла перешагнуть лимит уже после проверки.
                $this->shrinkStoredDocument($queryId, $time);
            }
        } catch (Throwable $e) {
            $this->diagnose('Mongo application log write failed', $e);
        }
    }

    /**
     * @param array<string, mixed> $existing
     * @param list<array<string, mixed>> $payloads
     * @return array{prepared: array{document: array<string, mixed>, truncated: bool, reason: ?string}, logData: array<string, mixed>, newLogs: list<array<string, mixed>>}
     */
    private function mergeApplicationLogs(string $queryId, array $existing, array $payloads, int $time): array
    {
        $logData = is_array($existing['logData'] ?? null) ? $existing['logData'] : [];
        $current = is_array($logData['applicationLogs'] ?? null)
            ? array_values(array_filter($logData['applicationLogs'], 'is_array'))
            : [];
        $logData['applicationLogs'] = array_merge($current, array_values($payloads));

        $document = $existing !== [] ? $existing : [
            'query_id' => $queryId,
            'time' => $time,
        ];
        $document['query_id'] = $queryId;
        $document['logData'] = $logData;
        $prepared = $this->truncator->prepare($document);
        $preparedLogData = is_array($prepared['document']['logData'] ?? null)
            ? $prepared['document']['logData']
            : ['applicationLogs' => []];
        $preparedLogs = is_array($preparedLogData['applicationLogs'] ?? null)
            ? array_values(array_filter($preparedLogData['applicationLogs'], 'is_array'))
            : [];

        return [
            'prepared' => $prepared,
            'logData' => $preparedLogData,
            'newLogs' => array_slice($preparedLogs, count($current)),
        ];
    }

    /**
     * @param array<string, mixed> $logData
     */
    private function storeTruncatedLogData(string $queryId, array $logData, int $time, string $reason): void
    {
        $this->upsertUpdate($this->dataCollection, ['query_id' => $queryId], [
            '$set' => [
                'query_id' => $queryId,
                'logData' => $logData,
                'debugPartial' => 1,
                'debugPartialReason' => $reason,
            ],
            '$setOnInsert' => [
                'date' => new UTCDateTime($time * 1000),
                'time' => $time,
            ],
        ]);
        $this->markIndexPartial($queryId, $reason);
    }

    private function shrinkStoredDocument(string $queryId, int $time): void
    {
        $existing = $this->dataCollection->findOne(['query_id' => $queryId]) ?? [];
        $logData = is_array($existing['logData'] ?? null) ? $existing['logData'] : [];
        $prepared = $this->truncator->prepare([
            'query_id' => $queryId,
            'logData' => $logData,
            'time' => (int)($existing['time'] ?? $time),
        ]);
        $preparedLogData = is_array($prepared['document']['logData'] ?? null)
            ? $prepared['document']['logData']
            : ['truncated' => true, 'reason' => 'payload-exceeds-max-document-bytes'];
        $this->storeTruncatedLogData(
            $queryId,
            $preparedLogData,
            $time,
            is_string($prepared['reason'] ?? null) ? $prepared['reason'] : 'payload-exceeds-max-document-bytes',
        );
    }

    private function isDocumentTooLarge(Throwable $e): bool
    {
        if ((int)$e->getCode() === 10334) {
            return true;
        }

        $message = $e->getMessage();

        return str_contains($message, 'document is larger')
            || str_contains($message, 'BSONObj size')
            || stripos($message, 'object too large') !== false;
    }

    private function markPartial(string $queryId, string $reason): void
    {
        try {
            $this->dataCollection->update(
                ['query_id' => $queryId],
                ['$set' => ['debugPartial' => 1, 'debugPartialReason' => $reason]],
                ['upsert' => false]
            );
            $this->markIndexPartial($queryId, $reason);
        } catch (Throwable $e) {
            $this->diagnose('Mongo debugPartial update failed', $e);
        }
    }

    private function markIndexPartial(string $queryId, string $reason): void
    {
        try {
            $this->indexCollection->update(
                $this->indexFilter($queryId),
                ['$set' => ['summary.debugPartial' => 1, 'summary.debugPartialReason' => $reason]],
                ['upsert' => false]
            );
        } catch (Throwable $e) {
            $this->diagnose('Mongo debug_index partial update failed', $e);
        }
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private function buildIndexQuery(array $filters): array
    {
        $clauses = [];

        $queryIdFilter = $filters['queryId'] ?? ($filters['tag'] ?? null);
        if (is_string($queryIdFilter) && trim($queryIdFilter) !== '') {
            $queryId = trim($queryIdFilter);
            $clauses[] = [
                '$or' => [
                    $this->indexFilter($queryId),
                    ['tag' => $queryId],
                ],
            ];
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
                    '$regex' => preg_quote((string)$filters['postData'], '/'),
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
                    '$regex' => preg_quote((string)$filters['userId'], '/'),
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

    /**
     * @param array<string, mixed> $filters
     */
    private function matchesApplicationLogFilters(ApplicationLog $log, array $filters): bool
    {
        if (isset($filters['level']) && trim((string)$filters['level']) !== ''
            && strtolower($log->level) !== strtolower(trim((string)$filters['level']))) {
            return false;
        }
        if (isset($filters['channel']) && trim((string)$filters['channel']) !== ''
            && strtolower($log->channel) !== strtolower(trim((string)$filters['channel']))) {
            return false;
        }
        if (isset($filters['requestId']) && trim((string)$filters['requestId']) !== ''
            && $log->requestId !== trim((string)$filters['requestId'])) {
            return false;
        }
        if (isset($filters['traceId']) && trim((string)$filters['traceId']) !== ''
            && $log->traceId !== trim((string)$filters['traceId'])) {
            return false;
        }
        if (!empty($filters['timeFrom']) && $log->timestamp < (float)$filters['timeFrom']) {
            return false;
        }
        if (!empty($filters['timeTo']) && $log->timestamp > (float)$filters['timeTo']) {
            return false;
        }

        return true;
    }

    private function diagnose(string $message, Throwable $error): void
    {
        SafeDiagnostics::write($message, $error);
    }
}
