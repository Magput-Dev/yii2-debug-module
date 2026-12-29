<?php

declare(strict_types=1);

namespace Magput\Debug\Tests\Support;

use Magput\Debug\Logging\Contracts\MongoCollectionInterface;
use MongoDB\BSON\ObjectId;
use RuntimeException;
use Throwable;

/**
 * Фейковая Mongo-коллекция для unit-тестов MongoLogStorage.
 * Без unique-индексов (как в проде): unique-индекса по tag нет, поэтому
 * дубликаты при записи ловятся тестами напрямую по количеству документов.
 */
final class FakeMongoCollection implements MongoCollectionInterface
{
    /** @var list<array<string, mixed>> */
    public array $documents = [];

    public int $insertCalls = 0;

    public int $updateCalls = 0;

    public int $findCalls = 0;

    public ?Throwable $throwOnUpdate = null;

    public ?Throwable $throwOnInsert = null;

    public ?Throwable $throwOnFind = null;

    private int $sequence = 0;

    public function insert(array $document): void
    {
        $this->insertCalls++;
        if ($this->throwOnInsert !== null) {
            throw $this->throwOnInsert;
        }
        if (!isset($document['_id'])) {
            $document['_id'] = $this->newId();
        }
        foreach ($this->documents as $existing) {
            if ($this->valuesEqual($existing['_id'] ?? null, $document['_id'])) {
                throw new RuntimeException('E11000 duplicate key error collection', 11000);
            }
        }
        $this->assertBson($document);
        $this->documents[] = $document;
    }

    public function update(array $filter, array $update, array $options = []): void
    {
        $this->updateCalls++;
        if ($this->throwOnUpdate !== null) {
            throw $this->throwOnUpdate;
        }

        $upsert = (bool)($options['upsert'] ?? false);
        $matched = [];
        foreach ($this->documents as $index => $doc) {
            if ($this->matches($doc, $filter)) {
                $matched[] = $index;
            }
        }

        if ($matched === []) {
            if (!$upsert) {
                return;
            }
            $doc = [];
            $this->applyFilterEquality($doc, $filter);
            if (isset($update['$setOnInsert']) && is_array($update['$setOnInsert'])) {
                $this->applySet($doc, $update['$setOnInsert']);
            }
            if (isset($update['$set']) && is_array($update['$set'])) {
                $this->applySet($doc, $update['$set']);
            }
            if (isset($update['$push']) && is_array($update['$push'])) {
                $this->applyPush($doc, $update['$push']);
            }
            if (!isset($doc['_id'])) {
                $doc['_id'] = $this->newId();
            }
            $this->assertBson($doc);
            $this->documents[] = $doc;

            return;
        }

        foreach ($matched as $index) {
            $doc = $this->documents[$index];
            if (isset($update['$set']) && is_array($update['$set'])) {
                $this->applySet($doc, $update['$set']);
            }
            if (isset($update['$push']) && is_array($update['$push'])) {
                $this->applyPush($doc, $update['$push']);
            }
            $this->assertBson($doc);
            $this->documents[$index] = $doc;
        }
    }

    public function findOne(array $filter, array $fields = []): ?array
    {
        $this->findCalls++;
        if ($this->throwOnFind !== null) {
            throw $this->throwOnFind;
        }
        foreach ($this->documents as $doc) {
            if ($this->matches($doc, $filter)) {
                return $doc;
            }
        }

        return null;
    }

    public function find(array $filter, array $fields = [], array $options = []): iterable
    {
        $this->findCalls++;
        if ($this->throwOnFind !== null) {
            throw $this->throwOnFind;
        }

        $result = [];
        foreach ($this->documents as $doc) {
            if ($this->matches($doc, $filter)) {
                $result[] = $doc;
            }
        }

        if (isset($options['sort']) && is_array($options['sort'])) {
            foreach ($options['sort'] as $field => $direction) {
                $dir = (int)$direction < 0 ? -1 : 1;
                usort($result, function (array $a, array $b) use ($field, $dir): int {
                    return $this->compare($this->getPath($a, (string)$field), $this->getPath($b, (string)$field)) * $dir;
                });
                break;
            }
        }

        if (isset($options['limit'])) {
            $result = array_slice($result, 0, max(0, (int)$options['limit']));
        }

        return $result;
    }

    public function remove(array $filter): void
    {
        $this->documents = array_values(array_filter(
            $this->documents,
            fn (array $doc): bool => !$this->matches($doc, $filter)
        ));
    }

    public function seed(array $document): void
    {
        if (!isset($document['_id'])) {
            $document['_id'] = $this->newId();
        }
        $this->documents[] = $document;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function stored(): array
    {
        return $this->documents;
    }

    private function newId(): ObjectId|string
    {
        $this->sequence++;

        if (class_exists(ObjectId::class)) {
            return new ObjectId(sprintf('%024x', $this->sequence));
        }

        return sprintf('%024x', $this->sequence);
    }

    private function assertBson(array $document): void
    {
        if (!function_exists('MongoDB\\BSON\\fromPHP')) {
            return;
        }

        // Драйвер бросает InvalidArgumentException на невалидный UTF-8 в строке.
        \MongoDB\BSON\fromPHP($document);
    }

    private function matches(array $doc, array $filter): bool
    {
        foreach ($filter as $key => $condition) {
            if ($key === '$and' && is_array($condition)) {
                foreach ($condition as $sub) {
                    if (!is_array($sub) || !$this->matches($doc, $sub)) {
                        return false;
                    }
                }
                continue;
            }
            if ($key === '$or' && is_array($condition)) {
                $any = false;
                foreach ($condition as $sub) {
                    if (is_array($sub) && $this->matches($doc, $sub)) {
                        $any = true;
                        break;
                    }
                }
                if (!$any) {
                    return false;
                }
                continue;
            }

            $value = $this->getPath($doc, (string)$key);
            if (!$this->matchValue($value, $condition)) {
                return false;
            }
        }

        return true;
    }

    private function matchValue(mixed $value, mixed $condition): bool
    {
        if (is_array($condition) && $this->isOperatorArray($condition)) {
            foreach ($condition as $operator => $operand) {
                if ($operator === '$options') {
                    continue;
                }
                if ($operator === '$regex') {
                    $pattern = '/' . str_replace('/', '\\/', (string)$operand) . '/' . (string)($condition['$options'] ?? '');
                    if (!is_string($value) && !is_numeric($value) && !is_object($value)) {
                        return false;
                    }
                    if (preg_match($pattern, (string)$value) !== 1) {
                        return false;
                    }
                    continue;
                }
                if ($operator === '$exists') {
                    if ((bool)$operand !== ($value !== null)) {
                        return false;
                    }
                    continue;
                }
                if ($operator === '$in' && is_array($operand)) {
                    $found = false;
                    foreach ($operand as $candidate) {
                        if ($this->valuesEqual($value, $candidate)) {
                            $found = true;
                            break;
                        }
                    }
                    if (!$found) {
                        return false;
                    }
                    continue;
                }
                if ($operator === '$lt' && !($this->compare($value, $operand) < 0)) {
                    return false;
                }
                if ($operator === '$lte' && !($this->compare($value, $operand) <= 0)) {
                    return false;
                }
                if ($operator === '$gt' && !($this->compare($value, $operand) > 0)) {
                    return false;
                }
                if ($operator === '$gte' && !($this->compare($value, $operand) >= 0)) {
                    return false;
                }
            }

            return true;
        }

        return $this->valuesEqual($value, $condition);
    }

    private function isOperatorArray(array $array): bool
    {
        if ($array === []) {
            return false;
        }
        foreach (array_keys($array) as $key) {
            if (!is_string($key) || !str_starts_with($key, '$')) {
                return false;
            }
        }

        return true;
    }

    private function valuesEqual(mixed $a, mixed $b): bool
    {
        if (is_object($a) && method_exists($a, '__toString')) {
            $a = (string)$a;
        }
        if (is_object($b) && method_exists($b, '__toString')) {
            $b = (string)$b;
        }
        if (is_int($a) || is_float($a)) {
            return (is_int($b) || is_float($b) || is_numeric($b)) && (float)$a === (float)$b;
        }
        if (is_int($b) || is_float($b)) {
            return is_numeric($a) && (float)$a === (float)$b;
        }
        if (is_bool($a) || is_bool($b)) {
            return $a === $b;
        }

        return $a == $b;
    }

    private function compare(mixed $a, mixed $b): int
    {
        if ($a === null && $b === null) {
            return 0;
        }
        if ($a === null) {
            return -1;
        }
        if ($b === null) {
            return 1;
        }
        if (is_object($a) && method_exists($a, '__toString')) {
            $a = (string)$a;
        }
        if (is_object($b) && method_exists($b, '__toString')) {
            $b = (string)$b;
        }
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $a <=> $b;
        }
        if (is_string($a) && is_string($b)) {
            return strcmp($a, $b);
        }

        return $a <=> $b;
    }

    private function getPath(array $doc, string $path): mixed
    {
        if (!str_contains($path, '.')) {
            return $doc[$path] ?? null;
        }
        $value = $doc;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return null;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $doc
     * @param array<string, mixed> $values
     */
    private function applySet(array &$doc, array $values): void
    {
        foreach ($values as $path => $value) {
            $this->setPath($doc, explode('.', (string)$path), $value);
        }
    }

    /**
     * @param array<string, mixed> $doc
     * @param list<string> $segments
     */
    private function setPath(array &$doc, array $segments, mixed $value): void
    {
        $segment = array_shift($segments);
        if ($segment === null) {
            return;
        }
        if ($segments === []) {
            $doc[$segment] = $value;

            return;
        }
        if (!isset($doc[$segment]) || !is_array($doc[$segment])) {
            $doc[$segment] = [];
        }
        $this->setPath($doc[$segment], $segments, $value);
    }

    /**
     * @param array<string, mixed> $doc
     * @param array<string, mixed> $push
     */
    private function applyPush(array &$doc, array $push): void
    {
        foreach ($push as $path => $value) {
            $items = [];
            if (is_array($value) && array_key_exists('$each', $value) && is_array($value['$each'])) {
                $items = array_values($value['$each']);
            } else {
                $items = [$value];
            }

            $existing = $this->getPath($doc, (string)$path);
            $list = is_array($existing) ? $existing : [];
            foreach ($items as $item) {
                $list[] = $item;
            }
            $this->setPath($doc, explode('.', (string)$path), $list);
        }
    }

    /**
     * @param array<string, mixed> $doc
     * @param array<string, mixed> $filter
     */
    private function applyFilterEquality(array &$doc, array $filter): void
    {
        foreach ($filter as $key => $value) {
            if (is_string($key) && str_starts_with($key, '$')) {
                continue;
            }
            if (is_array($value) && $this->isOperatorArray($value)) {
                continue;
            }
            $this->setPath($doc, explode('.', (string)$key), $value);
        }
    }
}
