<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Storage;

use Magput\Debug\Logging\Contracts\MongoCollectionInterface;
use MongoDB\Collection;
use MongoDB\Model\BSONArray;
use MongoDB\Model\BSONDocument;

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

        $normalized = self::toArray($doc);

        return is_array($normalized) ? $normalized : null;
    }

    public function find(array $filter, array $fields = [], array $options = []): iterable
    {
        if ($fields !== []) {
            $options['projection'] = $fields;
        }
        foreach ($this->collection->find($filter, $options) as $doc) {
            $normalized = self::toArray($doc);
            if (is_array($normalized)) {
                yield $normalized;
            }
        }
    }

    public function remove(array $filter): void
    {
        $this->collection->deleteMany($filter);
    }

    /**
     * Рекурсивно приводит BSONDocument/BSONArray к обычным массивам:
     * без этого `is_array($doc['logData'])` ложно для вложенных документов.
     */
    private static function toArray(mixed $value): mixed
    {
        if ($value instanceof BSONDocument || $value instanceof BSONArray) {
            $value = $value->getArrayCopy();
        }

        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[$key] = self::toArray($item);
            }

            return $result;
        }

        if ($value instanceof \stdClass) {
            $result = [];
            foreach (get_object_vars($value) as $key => $item) {
                $result[$key] = self::toArray($item);
            }

            return $result;
        }

        return $value;
    }
}
