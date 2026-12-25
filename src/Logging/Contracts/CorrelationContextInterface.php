<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Contracts;

use Magput\Debug\Logging\Model\LogContext;

interface CorrelationContextInterface
{
    public function current(): ?LogContext;
}
