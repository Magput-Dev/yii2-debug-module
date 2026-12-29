<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Integration;

use Magput\Debug\Logging\Contracts\ApplicationLogWriterInterface;
use Magput\Debug\Logging\Contracts\CorrelationContextInterface;
use Magput\Debug\Logging\Context\LogContextHolder;
use Magput\Debug\Logging\Model\ApplicationLog;
use Magput\Debug\Logging\Redactor\SecretRedactor;
use Magput\Debug\Logging\Support\QueryId;
use Magput\Debug\Logging\Support\SafeDiagnostics;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Throwable;

/**
 * Пишет application logs в debug_data.logData.applicationLogs. Не создаёт OTel LogRecords.
 */
final class MonologHandler extends AbstractProcessingHandler
{
    /** @var list<ApplicationLog> */
    private array $buffer = [];

    private ?string $fallbackQueryId = null;

    private int $dropped = 0;

    private bool $shutdownRegistered = false;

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

        if (!$this->shutdownRegistered) {
            $this->shutdownRegistered = true;
            register_shutdown_function(function (): void {
                $this->close();
            });
        }
    }

    protected function write(LogRecord $record): void
    {
        try {
            if ($this->channels !== [] && !in_array($record->channel, $this->channels, true)) {
                return;
            }
            if (count($this->buffer) >= $this->maxBuffer) {
                $this->dropped++;
                if ($this->dropped === 1 || $this->dropped % 100 === 0) {
                    SafeDiagnostics::write(
                        'Monolog debug handler buffer overflow: dropped ' . $this->dropped . ' records'
                    );
                }

                return;
            }

            $context = $this->correlation->current();
            // Вне HTTP-запроса queryId один на запуск процесса, а не новый на каждую запись.
            $queryId = $context?->queryId;
            if ($queryId === null || $queryId === '') {
                $queryId = $this->fallbackQueryId ??= QueryId::generate();
            }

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
                queryId: $queryId,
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

        $batch = $this->buffer;
        $this->buffer = [];

        try {
            $this->writer->writeBatch($batch);
        } catch (Throwable $e) {
            // Одна диагностика на сбой: и факт ошибки, и сколько записей потеряно.
            SafeDiagnostics::write(
                'Monolog debug handler failed, ' . count($batch) . ' records lost on flush',
                $e
            );
        }
    }

    private function diagnose(Throwable $error): void
    {
        SafeDiagnostics::write('Monolog debug handler failed', $error);
    }
}
