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
        public ?string $tag = null,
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
}
