<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Model;

final class RequestLog
{
    /**
     * @param array<string, mixed> $summary
     */
    public function __construct(
        public string $queryId,
        public float $time,
        public ?string $method = null,
        public ?string $requestUrl = null,
        public ?int $statusCode = null,
        public mixed $ip = null,
        public mixed $userId = null,
        public mixed $peakMemory = null,
        public mixed $processingTime = null,
        public array $summary = [],
        public ?string $requestId = null,
        public ?string $traceId = null,
        public ?string $spanId = null,
        public ?string $serviceName = null,
        public ?string $deploymentEnvironment = null,
    ) {}

    /**
     * Документ debug_index без `tag`: ключом является `_id` (queryId).
     *
     * @return array<string, mixed>
     */
    public function toIndexDocument(): array
    {
        $document = [
            'time' => (int)$this->time,
            'method' => $this->method,
            'requestUrl' => $this->requestUrl,
            'statusCode' => $this->statusCode,
            'ip' => $this->ip,
            'userId' => $this->userId,
            'peakMemory' => $this->peakMemory,
            'processingTime' => $this->processingTime,
            'summary' => $this->summary,
        ];

        if ($this->requestId !== null) {
            $document['requestId'] = $this->requestId;
        }
        if ($this->traceId !== null) {
            $document['traceId'] = $this->traceId;
        }
        if ($this->spanId !== null) {
            $document['spanId'] = $this->spanId;
        }
        if ($this->serviceName !== null) {
            $document['serviceName'] = $this->serviceName;
        }
        if ($this->deploymentEnvironment !== null) {
            $document['deploymentEnvironment'] = $this->deploymentEnvironment;
        }

        return $document;
    }
}
