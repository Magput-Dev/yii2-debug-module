<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Model;

final class ApplicationLog
{
    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $extra
     * @param array<string, mixed>|null $exception
     */
    public function __construct(
        public float $timestamp,
        public string $level,
        public string $message,
        public string $channel = 'app',
        public array $context = [],
        public array $extra = [],
        public ?array $exception = null,
        public ?string $requestId = null,
        public ?string $traceId = null,
        public ?string $spanId = null,
        public ?string $queryId = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'timestamp' => $this->timestamp,
            'level' => $this->level,
            'channel' => $this->channel,
            'category' => $this->channel,
            'message' => $this->message,
            'context' => $this->context,
            'extra' => $this->extra,
            'exception' => $this->exception,
            'requestId' => $this->requestId,
            'traceId' => $this->traceId,
            'spanId' => $this->spanId,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload, ?string $queryId = null): self
    {
        $context = is_array($payload['context'] ?? null) ? $payload['context'] : [];
        $extra = is_array($payload['extra'] ?? null) ? $payload['extra'] : [];
        $exception = is_array($payload['exception'] ?? null) ? $payload['exception'] : null;

        return new self(
            timestamp: (float)($payload['timestamp'] ?? 0),
            level: (string)($payload['level'] ?? 'info'),
            message: (string)($payload['message'] ?? ''),
            channel: (string)($payload['channel'] ?? ($payload['category'] ?? 'app')),
            context: $context,
            extra: $extra,
            exception: $exception,
            requestId: isset($payload['requestId']) ? (string)$payload['requestId'] : null,
            traceId: isset($payload['traceId']) ? (string)$payload['traceId'] : null,
            spanId: isset($payload['spanId']) ? (string)$payload['spanId'] : null,
            queryId: $queryId,
        );
    }
}
