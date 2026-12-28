<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Contracts;

use Magput\Debug\Logging\Model\RequestLog;

interface DebugDataStorageInterface
{
    public function getRequest(string $queryId): ?RequestLog;

    /**
     * @return array<string, mixed>
     */
    public function getData(string $queryId): array;

    /**
     * Дополняет/обновляет logData.http (заголовки, тела запроса/ответа).
     *
     * @param array<string, mixed> $http
     */
    public function appendHttpPayload(string $queryId, array $http): void;

    public function deleteRequest(string $queryId): void;
}
