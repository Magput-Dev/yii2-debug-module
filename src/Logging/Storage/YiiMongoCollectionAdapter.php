<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Storage;

use Magput\Debug\Logging\Contracts\MongoCollectionInterface;
use yii\mongodb\Collection;

final class YiiMongoCollectionAdapter implements MongoCollectionInterface
{
    public function __construct(
        private readonly Collection $collection,
    ) {}

    public function insert(array $document): void
    {
        $this->collection->insert($document);
    }

    public function update(array $filter, array $update, array $options = []): void
    {
        $this->collection->update($filter, $update, $options);
    }

    public function findOne(array $filter, array $fields = []): ?array
    {
        $doc = $this->collection->findOne($filter, $fields);
        if ($doc === null || $doc === false) {
            return null;
        }

        return is_array($doc) ? $doc : null;
    }

    public function find(array $filter, array $fields = [], array $options = []): iterable
    {
        return $this->collection->find($filter, $fields, $options);
    }

    public function remove(array $filter): void
    {
        $this->collection->remove($filter);
    }
}
