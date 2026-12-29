<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Storage;

use Magput\Debug\Logging\Contracts\ApplicationLogReaderInterface;
use Magput\Debug\Logging\Contracts\ApplicationLogWriterInterface;
use Magput\Debug\Logging\Contracts\DebugDataStorageInterface;
use Magput\Debug\Logging\Contracts\RequestLogReaderInterface;
use Magput\Debug\Logging\Contracts\RequestLogWriterInterface;
use Magput\Debug\Logging\Model\ApplicationLog;
use Magput\Debug\Logging\Model\RequestLog;
use Magput\Debug\Logging\Redactor\SecretRedactor;

final class InMemoryLogStorage implements
    RequestLogWriterInterface,
    RequestLogReaderInterface,
    DebugDataStorageInterface,
    ApplicationLogWriterInterface,
    ApplicationLogReaderInterface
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
        $queryId = trim($record->queryId);
        if ($queryId === '') {
            return;
        }

        $document = $record->toIndexDocument();
        if ($this->redactionEnabled) {
            $document = SecretRedactor::redactValue($document);
        }
        $document['_id'] = $queryId;
        $document['time'] = (int)$record->time;

        // Как в MongoLogStorage: summary не дублирует поля верхнего уровня (url/requestUrl, method, ...).
        if (is_array($document['summary'] ?? null)) {
            $document['summary'] = array_diff_key(
                $document['summary'],
                array_flip(MongoLogStorage::RESERVED_INDEX_KEYS)
            );
        }

        $existing = $this->index[$queryId] ?? [];
        if (!empty($this->data[$queryId]['debugPartial'])) {
            $summary = is_array($document['summary'] ?? null) ? $document['summary'] : [];
            $summary['debugPartial'] = $this->data[$queryId]['debugPartial'];
            $summary['debugPartialReason'] = $this->data[$queryId]['debugPartialReason'] ?? 'truncated';
            $document['summary'] = $summary;
        }

        $this->index[$queryId] = array_merge($existing, $document);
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
        return $this->writeDebugData($queryId, $logData, $time);
    }

    /**
     * @param array<string, mixed> $logData
     * @return array{document: array<string, mixed>, truncated: bool, reason: ?string}
     */
    public function writeDebugData(string $queryId, array $logData, int $time): array
    {
        if ($this->redactionEnabled) {
            $logData = SecretRedactor::redactValue($logData);
        }

        if (!array_key_exists('applicationLogs', $logData)) {
            $existing = $this->data[$queryId]['logData']['applicationLogs'] ?? null;
            if (is_array($existing) && $existing !== []) {
                $logData['applicationLogs'] = $existing;
            }
        }

        $prepared = $this->truncator->prepare([
            'query_id' => $queryId,
            'logData' => $logData,
            'time' => $time,
        ]);
        $this->data[$queryId] = $prepared['document'];

        if ($prepared['truncated']) {
            $this->data[$queryId]['logData'] = is_array($this->data[$queryId]['logData'] ?? null)
                ? $this->data[$queryId]['logData']
                : [];
            $this->data[$queryId]['debugPartial'] = 1;
            $this->data[$queryId]['debugPartialReason'] = $prepared['reason'] ?? 'truncated';
            $this->markIndexPartial($queryId, $prepared['reason'] ?? 'truncated');
        }

        return $prepared;
    }

    /**
     * @param array<string, mixed> $http
     */
    public function appendHttpPayload(string $queryId, array $http): void
    {
        if ($this->redactionEnabled) {
            $http = SecretRedactor::redactValue($http);
        }

        $prepared = $this->truncator->prepare([
            'query_id' => $queryId,
            'logData' => ['http' => $http],
            'time' => time(),
        ]);
        $preparedHttp = $prepared['document']['logData']['http'] ?? null;

        $existing = $this->data[$queryId] ?? [];
        $logData = is_array($existing['logData'] ?? null) ? $existing['logData'] : [];
        $logData['http'] = $preparedHttp;
        $existing['query_id'] = $queryId;
        $existing['logData'] = $logData;
        if ($prepared['truncated']) {
            $existing['debugPartial'] = 1;
            $existing['debugPartialReason'] = $prepared['reason'] ?? 'truncated';
        }
        $this->data[$queryId] = $existing;

        if ($prepared['truncated']) {
            $this->markIndexPartial($queryId, $prepared['reason'] ?? 'truncated');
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
        $items = [];
        foreach ($this->index as $queryId => $doc) {
            if (!$this->matchesIndexFilters($queryId, $doc, $filters)) {
                continue;
            }
            if ($cursor !== null && isset($cursor['id']) && $cursor['id'] !== ''
                && strcmp((string)$queryId, (string)$cursor['id']) >= 0) {
                continue;
            }
            $items[] = $doc;
        }

        usort($items, static fn (array $a, array $b): int => strcmp((string)($b['_id'] ?? ''), (string)($a['_id'] ?? '')));

        $limit = max(1, min(500, $limit));
        $slice = array_slice($items, 0, $limit);
        $last = $slice !== [] ? $slice[count($slice) - 1] : null;
        $nextCursor = $last !== null && isset($last['_id']) ? ['id' => (string)$last['_id']] : null;

        return [
            'items' => $slice,
            'nextCursor' => count($items) > $limit ? $nextCursor : null,
        ];
    }

    public function getLatestId(): ?string
    {
        if ($this->index === []) {
            return null;
        }
        $ids = array_keys($this->index);
        usort($ids, static fn (string $a, string $b): int => strcmp($b, $a));

        return (string)$ids[0];
    }

    public function getRequest(string $queryId): ?RequestLog
    {
        $doc = $this->index[$queryId] ?? null;
        if ($doc === null) {
            return null;
        }

        return new RequestLog(
            queryId: (string)($doc['_id'] ?? $queryId),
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

    public function getData(string $queryId): array
    {
        $logData = $this->data[$queryId]['logData'] ?? [];

        return is_array($logData) ? $logData : [];
    }

    public function findApplicationLogs(
        string $queryId,
        array $filters = [],
        int $limit = 100,
        ?array $cursor = null,
    ): array {
        $raw = $this->data[$queryId]['logData']['applicationLogs'] ?? [];
        $logs = [];
        if (is_array($raw)) {
            foreach ($raw as $payload) {
                if (!is_array($payload)) {
                    continue;
                }
                $log = ApplicationLog::fromArray($payload, $queryId);
                if ($this->matchesApplicationLogFilters($log, $filters)) {
                    $logs[] = $log;
                }
            }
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
        unset($this->index[$queryId], $this->data[$queryId]);
    }

    /**
     * @param list<array<string, mixed>> $payloads
     */
    private function pushApplicationLogs(string $queryId, array $payloads, int $time): void
    {
        $existing = $this->data[$queryId] ?? [];
        $logData = is_array($existing['logData'] ?? null) ? $existing['logData'] : [];
        $current = is_array($logData['applicationLogs'] ?? null) ? $logData['applicationLogs'] : [];
        $logData['applicationLogs'] = array_merge($current, array_values($payloads));

        $prepared = $this->truncator->prepare([
            'query_id' => $queryId,
            'logData' => $logData,
            'time' => (int)($existing['time'] ?? $time),
        ]);
        $preparedLogData = is_array($prepared['document']['logData'] ?? null)
            ? $prepared['document']['logData']
            : $logData;

        $existing['query_id'] = $queryId;
        $existing['logData'] = $preparedLogData;
        $existing['time'] = $existing['time'] ?? $time;
        if ($prepared['truncated']) {
            $existing['debugPartial'] = 1;
            $existing['debugPartialReason'] = $prepared['reason'] ?? 'truncated';
        }
        $this->data[$queryId] = $existing;

        if ($prepared['truncated']) {
            $this->markIndexPartial($queryId, $prepared['reason'] ?? 'truncated');
        }
    }

    private function markIndexPartial(string $queryId, string $reason): void
    {
        if (!isset($this->index[$queryId])) {
            return;
        }
        $summary = is_array($this->index[$queryId]['summary'] ?? null) ? $this->index[$queryId]['summary'] : [];
        $summary['debugPartial'] = 1;
        $summary['debugPartialReason'] = $reason;
        $this->index[$queryId]['summary'] = $summary;
    }

    /**
     * @param array<string, mixed> $doc
     * @param array<string, mixed> $filters
     */
    private function matchesIndexFilters(string $queryId, array $doc, array $filters): bool
    {
        $queryFilter = $filters['queryId'] ?? ($filters['tag'] ?? null);
        if (is_string($queryFilter) && trim($queryFilter) !== ''
            && !str_starts_with($queryId, trim($queryFilter))) {
            return false;
        }
        if (!empty($filters['ip']) && (string)($doc['ip'] ?? '') !== (string)$filters['ip']) {
            return false;
        }
        if (isset($filters['method']) && trim((string)$filters['method']) !== ''
            && strtoupper((string)($doc['method'] ?? '')) !== mb_strtoupper(trim((string)$filters['method']))) {
            return false;
        }
        if (isset($filters['statusCode']) && $filters['statusCode'] !== ''
            && (int)($doc['statusCode'] ?? 0) !== (int)$filters['statusCode']) {
            return false;
        }
        if (!empty($filters['url']) && stripos((string)($doc['requestUrl'] ?? ''), (string)$filters['url']) === false) {
            return false;
        }
        if (!empty($filters['postData'])) {
            $postData = $doc['summary']['postData'] ?? '';
            if (stripos(is_string($postData) ? $postData : (string)json_encode($postData), (string)$filters['postData']) === false) {
                return false;
            }
        }
        if (!empty($filters['userId']) && stripos((string)($doc['userId'] ?? ''), (string)$filters['userId']) === false) {
            return false;
        }
        if (!empty($filters['timeFrom']) && (int)($doc['time'] ?? 0) < (int)$filters['timeFrom']) {
            return false;
        }
        if (!empty($filters['timeTo']) && (int)($doc['time'] ?? 0) > (int)$filters['timeTo']) {
            return false;
        }

        return true;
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
}
