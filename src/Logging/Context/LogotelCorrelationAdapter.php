<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Context;

use Magput\Debug\Logging\Contracts\CorrelationContextInterface;
use Magput\Debug\Logging\Model\LogContext;

/**
 * Опциональный адаптер к logotel. Не вызывает OTel API напрямую.
 */
final class LogotelCorrelationAdapter implements CorrelationContextInterface
{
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
        $tag = $fallback?->tag;
        $startedAt = $fallback?->startedAt;

        if (class_exists(\Magput\Logotel\Yii2\LogotelContext::class)) {
            $yiiRequestId = \Magput\Logotel\Yii2\LogotelContext::requestId();
            if (is_string($yiiRequestId) && $yiiRequestId !== '') {
                $requestId = $yiiRequestId;
            }
            $yiiServiceName = \Magput\Logotel\Yii2\LogotelContext::get()->serviceName;
            if (is_string($yiiServiceName) && $yiiServiceName !== '') {
                $serviceName = $yiiServiceName;
            }
        }

        if (class_exists(\Magput\Logotel\Logging\CorrelationIds::class)) {
            $traceId = \Magput\Logotel\Logging\CorrelationIds::traceId() ?? $traceId;
            $spanId = \Magput\Logotel\Logging\CorrelationIds::spanId() ?? $spanId;
        }

        if ($requestId === null && $tag === null && $fallback === null) {
            return null;
        }

        $resolvedRequestId = $requestId ?? $tag ?? '';
        if ($resolvedRequestId === '') {
            return $fallback;
        }

        return new LogContext(
            tag: $tag ?? $resolvedRequestId,
            requestId: $resolvedRequestId,
            traceId: $traceId,
            spanId: $spanId,
            serviceName: $serviceName,
            startedAt: $startedAt,
            deploymentEnvironment: $deploymentEnvironment,
        );
    }
}
