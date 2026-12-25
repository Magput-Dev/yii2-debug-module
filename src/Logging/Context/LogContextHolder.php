<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Context;

use Magput\Debug\Logging\Contracts\CorrelationContextInterface;
use Magput\Debug\Logging\Model\LogContext;

final class LogContextHolder implements CorrelationContextInterface
{
    private static ?LogContext $current = null;

    public static function set(LogContext $context): void
    {
        self::$current = $context;
    }

    public static function clear(): void
    {
        self::$current = null;
    }

    public function current(): ?LogContext
    {
        return self::$current;
    }
}
