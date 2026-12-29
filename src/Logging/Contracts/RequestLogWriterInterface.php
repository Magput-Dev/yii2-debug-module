<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Contracts;

use Magput\Debug\Logging\Model\RequestLog;

interface RequestLogWriterInterface
{
    public function write(RequestLog $record): void;
}
