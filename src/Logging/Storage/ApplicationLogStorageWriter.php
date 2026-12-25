<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Storage;

use Magput\Debug\Logging\Contracts\ApplicationLogWriterInterface;
use Magput\Debug\Logging\Model\ApplicationLog;

final class ApplicationLogStorageWriter implements ApplicationLogWriterInterface
{
    public function __construct(
        private readonly MongoLogStorage|InMemoryLogStorage $storage,
    ) {}

    public function write(ApplicationLog $record): void
    {
        $this->storage->appendApplicationLog($record);
    }

    public function writeBatch(array $records): void
    {
        foreach ($records as $record) {
            if ($record instanceof ApplicationLog) {
                $this->storage->appendApplicationLog($record);
            }
        }
    }
}
