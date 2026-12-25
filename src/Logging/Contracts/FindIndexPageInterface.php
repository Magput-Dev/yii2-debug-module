<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Contracts;

interface FindIndexPageInterface
{
    /**
     * @param array<string, mixed> $filters
     * @param array<string, mixed>|null $cursor
     * @return array{items: array, nextCursor: ?array}
     */
    public function findIndexPage(array $filters, int $limit = 50, ?array $cursor = null): array;

    public function getLatestTag(): ?string;
}
