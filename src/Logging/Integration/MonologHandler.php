<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Integration;

use Magput\Debug\Logging\Contracts\ApplicationLogWriterInterface;
use Magput\Debug\Logging\Contracts\CorrelationContextInterface;
use Magput\Debug\Logging\Context\LogContextHolder;
use Magput\Debug\Logging\Model\ApplicationLog;
use Magput\Debug\Logging\Redactor\SecretRedactor;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Пишет application logs в debug_data.logData. Не создаёт OTel LogRecords.
 */
final class MonologHandler extends AbstractProcessingHandler
{
    /** @var list<ApplicationLog> */
    private array $buffer = [];

    /**
     * @param list<string> $channels
     */
    public function __construct(
        private readonly ApplicationLogWriterInterface $writer,
        private readonly CorrelationContextInterface $correlation = new LogContextHolder(),
        int|string|Level $level = Level::Debug,
        bool $bubble = true,
        private readonly array $channels = [],
        private readonly int $batchSize = 50,
        private readonly int $maxBuffer = 500,
        private readonly bool $redactionEnabled = true,
    ) {
        parent::__construct($level, $bubble);
    }

    protected function write(LogRecord $record): void
    {
        try {
            if ($this->channels !== [] && !in_array($record->channel, $this->channels, true)) {
                return;
            }
            if (count($this->buffer) >= $this->maxBuffer) {
                return;
            }

            $context = $this->correlation->current();
            $tag = $context?->tag ?? Uuid::uuid4()->toString();
            $exception = null;
            if (isset($record->context['exception']) && $record->context['exception'] instanceof Throwable) {
                $exception = SecretRedactor::redactValue($record->context['exception']);
            }

            $payloadContext = $record->context;
            $payloadExtra = $record->extra;
            $message = $record->message;
            if ($this->redactionEnabled) {
                $message = SecretRedactor::redact($message);
                $payloadContext = SecretRedactor::redactValue($payloadContext);
                $payloadExtra = SecretRedactor::redactValue($payloadExtra);
            }

            $this->buffer[] = new ApplicationLog(
                timestamp: $record->datetime->format('U.u') + 0,
                level: $record->level->toPsrLogLevel(),
                message: $message,
                channel: $record->channel,
                context: is_array($payloadContext) ? $payloadContext : [],
                extra: is_array($payloadExtra) ? $payloadExtra : [],
                exception: is_array($exception) ? $exception : null,
                requestId: $context?->requestId,
                traceId: $context?->traceId,
                spanId: $context?->spanId,
                tag: $tag,
            );

            if (count($this->buffer) >= $this->batchSize) {
                $this->flushBuffer();
            }
        } catch (Throwable $e) {
            $this->diagnose($e);
        }
    }

    public function close(): void
    {
        $this->flushBuffer();
        parent::close();
    }

    public function flushBuffer(): void
    {
        if ($this->buffer === []) {
            return;
        }

        try {
            $this->writer->writeBatch($this->buffer);
        } catch (Throwable $e) {
            $this->diagnose($e);
        } finally {
            $this->buffer = [];
        }
    }

    private function diagnose(Throwable $error): void
    {
        try {
            fwrite(STDERR, SecretRedactor::redact('Monolog debug handler failed: ' . $error->getMessage()) . PHP_EOL);
        } catch (Throwable) {
            fwrite(STDERR, 'Monolog debug handler diagnostic failed' . PHP_EOL);
        }
    }
}
