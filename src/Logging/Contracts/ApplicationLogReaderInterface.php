<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Contracts;

use Magput\Debug\Logging\Model\ApplicationLog;

/**
 * Читатель application logs из debug_data.logData.applicationLogs по query_id.
 */
interface ApplicationLogReaderInterface
{
    /**
     * Фильтры: level, channel, requestId, traceId, timeFrom, timeTo.
     *
     * @param array<string, mixed> $filters
     * @param array<string, mixed>|null $cursor
     * @return array{items: list<ApplicationLog>, nextCursor: ?array}
     */
    public function findApplicationLogs(
        string $queryId,
        array $filters = [],
        int $limit = 100,
        ?array $cursor = null,
    ): array;
}
