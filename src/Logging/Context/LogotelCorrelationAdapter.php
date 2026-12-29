<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Context;

use Magput\Debug\Logging\Contracts\CorrelationContextInterface;
use Magput\Debug\Logging\Model\LogContext;
use Magput\Debug\Logging\Support\QueryId;
use Throwable;

/**
 * Опциональный адаптер к logotel. OTel API напрямую не вызывает:
 * traceId/spanId берутся через logotel\Yii2\LogotelContext.
 */
final class LogotelCorrelationAdapter implements CorrelationContextInterface
{
    private ?string $memoRequestId = null;

    private ?string $memoQueryId = null;

    public function __construct(
        private readonly ?CorrelationContextInterface $fallback = null,
    ) {}

    public function current(): ?LogContext
    {
        $fallback = $this->fallback?->current();

        $requestId = $fallback?->requestId;
        $traceId = $fallback?->traceId;
        $spanId = $fallback?->spanId;
        $serviceName = $fallback?->serviceName;
        $deploymentEnvironment = $fallback?->deploymentEnvironment;
        $queryId = $fallback?->queryId;
        $startedAt = $fallback?->startedAt;

        $yiiContextClass = 'Magput\\Logotel\\Yii2\\LogotelContext';
        if (class_exists($yiiContextClass)) {
            try {
                $yiiRequestId = $yiiContextClass::requestId();
                if (is_string($yiiRequestId) && $yiiRequestId !== '') {
                    $requestId = $yiiRequestId;
                }
                $yiiTraceId = $yiiContextClass::traceId();
                if (is_string($yiiTraceId) && $yiiTraceId !== '') {
                    $traceId = $yiiTraceId;
                }
                $yiiSpanId = $yiiContextClass::spanId();
                if (is_string($yiiSpanId) && $yiiSpanId !== '') {
                    $spanId = $yiiSpanId;
                }
                $yiiServiceName = $yiiContextClass::get()->serviceName;
                if (is_string($yiiServiceName) && $yiiServiceName !== '') {
                    $serviceName = $yiiServiceName;
                }
            } catch (Throwable) {
                // logotel недоступен/не инициализирован — остаёмся на fallback
            }
        }

        if ($deploymentEnvironment === null || $deploymentEnvironment === '') {
            $env = $_ENV['DEPLOYMENT_ENVIRONMENT'] ?? ($_SERVER['DEPLOYMENT_ENVIRONMENT'] ?? ($_ENV['APP_ENV'] ?? null));
            if (is_string($env) && $env !== '') {
                $deploymentEnvironment = $env;
            }
        }

        if ($requestId === null && $queryId === null && $fallback === null) {
            return null;
        }

        $resolvedRequestId = $requestId ?? $queryId ?? '';
        if ($resolvedRequestId === '') {
            return $fallback;
        }

        if ($queryId === null || $queryId === '') {
            if ($this->memoRequestId === $resolvedRequestId && $this->memoQueryId !== null) {
                $queryId = $this->memoQueryId;
            } else {
                $queryId = QueryId::generate();
                $this->memoRequestId = $resolvedRequestId;
                $this->memoQueryId = $queryId;
            }
        }

        return new LogContext(
            queryId: $queryId,
            requestId: $resolvedRequestId,
            traceId: $traceId,
            spanId: $spanId,
            serviceName: $serviceName,
            startedAt: $startedAt,
            deploymentEnvironment: $deploymentEnvironment,
        );
    }
}
