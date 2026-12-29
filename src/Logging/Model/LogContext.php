<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Model;

final class LogContext
{
    public function __construct(
        public string $queryId,
        public string $requestId,
        public ?string $traceId = null,
        public ?string $spanId = null,
        public ?string $serviceName = null,
        public ?float $startedAt = null,
        public ?string $deploymentEnvironment = null,
    ) {}
}
