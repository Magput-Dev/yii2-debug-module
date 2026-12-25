<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Storage;

use Magput\Debug\Logging\Contracts\MongoCollectionInterface;
use MongoDB\Collection;

final class NativeMongoCollectionAdapter implements MongoCollectionInterface
{
    public function __construct(
        private readonly Collection $collection,
    ) {}

    public function insert(array $document): void
    {
        $this->collection->insertOne($document);
    }

    public function update(array $filter, array $update, array $options = []): void
    {
        $this->collection->updateOne($filter, $update, $options);
    }

    public function findOne(array $filter, array $fields = []): ?array
    {
        $options = [];
        if ($fields !== []) {
            $options['projection'] = $fields;
        }
        $doc = $this->collection->findOne($filter, $options);
        if ($doc === null) {
            return null;
        }

        return $doc instanceof \MongoDB\Model\BSONDocument || is_array($doc)
            ? (array)$doc
            : null;
    }

    public function find(array $filter, array $fields = [], array $options = []): iterable
    {
        if ($fields !== []) {
            $options['projection'] = $fields;
        }
        foreach ($this->collection->find($filter, $options) as $doc) {
            yield (array)$doc;
        }
    }

    public function remove(array $filter): void
    {
        $this->collection->deleteMany($filter);
    }
}
