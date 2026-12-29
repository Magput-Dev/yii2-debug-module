<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Contracts;

use Magput\Debug\Logging\Model\ApplicationLog;

interface ApplicationLogWriterInterface
{
    /**
     * Метод назван appendApplicationLog, чтобы не конфликтовать с RequestLogWriterInterface::write().
     */
    public function appendApplicationLog(ApplicationLog $record): void;

    /**
     * @param list<ApplicationLog> $records
     */
    public function writeBatch(array $records): void;
}
