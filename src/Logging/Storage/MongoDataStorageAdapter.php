<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Storage;

use Magput\Debug\data\MongoDataStorage;
use Magput\Debug\Logging\Contracts\DebugDataStorageInterface;
use Magput\Debug\Logging\Contracts\RequestLogReaderInterface;
use Magput\Debug\Logging\Contracts\RequestLogWriterInterface;
use Magput\Debug\Logging\Model\RequestLog;

/**
 * Адаптер существующего Yii MongoDataStorage к framework-agnostic контрактам.
 */
final class MongoDataStorageAdapter implements
    RequestLogWriterInterface,
    RequestLogReaderInterface,
    DebugDataStorageInterface
{
    public function __construct(
        private readonly MongoDataStorage $storage,
    ) {}

    public function write(RequestLog $record): void
    {
        $this->storage->setIndexData($record->tag, array_merge($record->summary, [
            'time' => $record->time,
            'method' => $record->method,
            'url' => $record->requestUrl,
            'statusCode' => $record->statusCode,
            'ip' => $record->ip,
            'userId' => $record->userId,
            'peakMemory' => $record->peakMemory,
            'processingTime' => $record->processingTime,
            'requestId' => $record->requestId,
            'traceId' => $record->traceId,
            'spanId' => $record->spanId,
            'serviceName' => $record->serviceName,
            'deploymentEnvironment' => $record->deploymentEnvironment,
        ]));
    }

    public function findPage(array $filters, int $limit = 50, ?array $cursor = null): array
    {
        return $this->storage->findIndexPage($filters, $limit, $cursor);
    }

    public function getRequest(string $tag): ?RequestLog
    {
        return $this->storage->getRequest($tag);
    }

    public function getData(string $tag): array
    {
        return $this->storage->getData($tag);
    }

    public function deleteRequest(string $tag): void
    {
        $this->storage->deleteRequest($tag);
    }
}
