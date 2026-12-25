<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Contracts;

interface MongoCollectionInterface
{
    /**
     * @param array<string, mixed> $document
     */
    public function insert(array $document): void;

    /**
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $update
     * @param array<string, mixed> $options
     */
    public function update(array $filter, array $update, array $options = []): void;

    /**
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $fields
     * @return array<string, mixed>|null
     */
    public function findOne(array $filter, array $fields = []): ?array;

    /**
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $options
     * @return iterable<int, array<string, mixed>>
     */
    public function find(array $filter, array $fields = [], array $options = []): iterable;

    /**
     * @param array<string, mixed> $filter
     */
    public function remove(array $filter): void;
}
