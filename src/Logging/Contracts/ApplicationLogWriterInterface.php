<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Contracts;

use Magput\Debug\Logging\Model\ApplicationLog;

interface ApplicationLogWriterInterface
{
    public function write(ApplicationLog $record): void;

    /**
     * @param list<ApplicationLog> $records
     */
    public function writeBatch(array $records): void;
}
