<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Contracts;

use Magput\Debug\Logging\Model\RequestLog;

interface DebugDataStorageInterface
{
    public function getRequest(string $tag): ?RequestLog;

    /**
     * @return array<string, mixed>
     */
    public function getData(string $tag): array;

    public function deleteRequest(string $tag): void;
}
