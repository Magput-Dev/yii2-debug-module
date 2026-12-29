<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Storage;

use Magput\Debug\Logging\Redactor\SecretRedactor;
use Throwable;

final class PayloadTruncator
{
    public const DEFAULT_MAX_DOCUMENT_BYTES = 8388608;
    public const DEFAULT_MAX_STRING_BYTES = 262144;
    public const HARD_LIMIT_BYTES = 16777215;

    public const TRUNCATION_MARKER = '...[truncated]';

    private const JSON_MARKER_KEY = '__truncated';

    public function __construct(
        private readonly int $maxDocumentBytes = self::DEFAULT_MAX_DOCUMENT_BYTES,
        private readonly int $maxStringBytes = self::DEFAULT_MAX_STRING_BYTES,
    ) {}

    /**
     * Строки усекаются только если документ превышает лимит (ТЗ §4.4).
     *
     * @param array<string, mixed> $document
     * @return array{document: array<string, mixed>, truncated: bool, reason: ?string}
     */
    public function prepare(array $document): array
    {
        try {
            $normalized = $this->normalize($document);
            $limit = min($this->maxDocumentBytes, self::HARD_LIMIT_BYTES);
            $size = BsonSizer::size($normalized);

            if ($size <= $limit) {
                return [
                    'document' => $normalized,
                    'truncated' => false,
                    'reason' => null,
                ];
            }

            // Документ превышает лимит: сначала усекаем отдельные слишком крупные строки.
            $beforeStrings = $normalized;
            $normalized = $this->truncateStrings($normalized);
            $stringsTruncated = $normalized !== $beforeStrings;
            $size = BsonSizer::size($normalized);

            if ($size <= $limit) {
                return [
                    'document' => $normalized,
                    'truncated' => true,
                    'reason' => $stringsTruncated ? 'max-string-bytes' : 'max-document-bytes',
                ];
            }

            $guard = 0;
            while ($size > $limit && $guard < 32) {
                $normalized = $this->shrinkLargest($normalized);
                $size = BsonSizer::size($normalized);
                $guard++;
            }

            if ($size > $limit) {
                $normalized['logData'] = [
                    'truncated' => true,
                    'reason' => 'payload-exceeds-max-document-bytes',
                ];

                return [
                    'document' => $normalized,
                    'truncated' => true,
                    'reason' => 'payload-exceeds-max-document-bytes',
                ];
            }

            return [
                'document' => $normalized,
                'truncated' => true,
                'reason' => 'truncated',
            ];
        } catch (Throwable) {
            return [
                'document' => [
                    'query_id' => is_string($document['query_id'] ?? null) ? $document['query_id'] : '',
                    'logData' => [
                        'truncated' => true,
                        'reason' => 'unsupported-payload',
                    ],
                    'date' => $document['date'] ?? null,
                    'time' => $document['time'] ?? time(),
                ],
                'truncated' => true,
                'reason' => 'unsupported-payload',
            ];
        }
    }

    /**
     * Обрезает строку до maxStringBytes (включая маркер), не разрывая UTF-8.
     */
    public function truncateString(string $value): string
    {
        return $this->truncateStringTo($value, $this->maxStringBytes);
    }

    public function truncateStringTo(string $value, int $limit): string
    {
        if ($limit <= 0 || strlen($value) <= $limit) {
            return $value;
        }

        $marker = self::TRUNCATION_MARKER;
        $budget = $limit - strlen($marker);
        if ($budget <= 0) {
            return self::cutUtf8($value, max(0, $limit));
        }

        return self::cutUtf8($value, $budget) . $marker;
    }

    /**
     * O(n) обрезка валидной UTF-8 строки: не оставляет оборванных многобайтовых
     * последовательностей и не даёт невалидный UTF-8 для BSON.
     */
    public static function cutUtf8(string $value, int $bytes): string
    {
        if ($bytes <= 0) {
            return '';
        }
        if (strlen($value) <= $bytes) {
            return self::ensureValidUtf8($value);
        }

        if (function_exists('mb_strcut')) {
            $cut = mb_strcut($value, 0, $bytes, 'UTF-8');
            if ($cut === false) {
                $cut = substr($value, 0, $bytes);
            }
        } else {
            $cut = substr($value, 0, $bytes);
        }

        return self::ensureValidUtf8($cut);
    }

    public static function ensureValidUtf8(string $value): string
    {
        if ($value === '') {
            return $value;
        }

        if (function_exists('mb_check_encoding') && mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        if (function_exists('mb_scrub')) {
            $scrubbed = mb_scrub($value, 'UTF-8');
            if (is_string($scrubbed)) {
                return $scrubbed;
            }
        }

        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'UTF-8//IGNORE', $value);
            if (is_string($converted)) {
                return $converted;
            }
        }

        // Крайний fallback: валидация через PCRE и удаление некорректных байтов.
        $converted = preg_replace('/[\x80-\xFF]/', '', $value);

        return is_string($converted) ? $converted : '';
    }

    private function normalize(mixed $value, array &$seen = [], int $depth = 0): mixed
    {
        if ($depth > 32) {
            return ['truncated' => true, 'reason' => 'cyclic-or-too-deep'];
        }

        if (is_string($value)) {
            return self::ensureValidUtf8($value);
        }

        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $normalizedKey = is_string($key) ? self::ensureValidUtf8($key) : $key;
                $out[$normalizedKey] = $this->normalize($item, $seen, $depth + 1);
            }

            return $out;
        }

        if (is_object($value)) {
            $id = spl_object_id($value);
            if (isset($seen[$id])) {
                return ['truncated' => true, 'reason' => 'cyclic-or-too-deep'];
            }
            $seen[$id] = true;

            try {
                if ($value instanceof \MongoDB\BSON\UTCDateTime || $value instanceof \MongoDB\BSON\ObjectId) {
                    return $value;
                }
                if ($value instanceof \JsonSerializable) {
                    return $this->normalize($value->jsonSerialize(), $seen, $depth + 1);
                }
                if ($value instanceof Throwable) {
                    return SecretRedactor::redactValue($value);
                }

                $encoded = json_encode($value);
                if (is_string($encoded)) {
                    $decoded = json_decode($encoded, true);
                    if (is_array($decoded) || is_scalar($decoded) || $decoded === null) {
                        return $this->normalize($decoded, $seen, $depth + 1);
                    }
                } elseif (json_last_error() === JSON_ERROR_RECURSION) {
                    return ['truncated' => true, 'reason' => 'cyclic-or-too-deep'];
                }

                return ['truncated' => true, 'reason' => 'unsupported-type', 'type' => $value::class];
            } finally {
                // $seen отражает стек рекурсии, а не все встреченные объекты:
                // повторная ссылка на тот же экземпляр не является циклом.
                unset($seen[$id]);
            }
        }

        if (is_resource($value)) {
            return ['truncated' => true, 'reason' => 'unsupported-type', 'type' => 'resource'];
        }

        return $value;
    }

    private function truncateStrings(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = $this->truncateStrings($item);
            }

            return $out;
        }

        if (is_string($value)) {
            if ($this->maxStringBytes <= 0 || strlen($value) <= $this->maxStringBytes) {
                return $value;
            }

            $json = $this->truncateJsonStringToLimit($value, $this->maxStringBytes);
            if ($json !== null) {
                return $json;
            }

            return $this->truncateString($value);
        }

        return $value;
    }

    /**
     * Урезает JSON-строку до лимита, сохраняя валидный JSON.
     */
    private function truncateJsonStringToLimit(string $value, int $limit): ?string
    {
        $trimmed = ltrim($value);
        if ($trimmed === '' || ($trimmed[0] !== '{' && $trimmed[0] !== '[')) {
            return null;
        }

        $data = json_decode($value, true);
        if (!is_array($data)) {
            return null;
        }

        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
        $itemsLimit = 1000;
        $stringLimit = max(64, $limit);
        for ($i = 0; $i < 32; $i++) {
            $itemsLimit = max(1, intdiv($itemsLimit, 2));
            $shrunk = $this->shrinkJsonValue($data, 0, $stringLimit, $itemsLimit);
            $encoded = json_encode($shrunk, $flags);
            if (!is_string($encoded)) {
                return null;
            }
            if (strlen($encoded) <= $limit) {
                return $encoded;
            }
            $stringLimit = max(8, intdiv($stringLimit, 2));
        }

        return null;
    }

    private function shrinkLargest(array $document): array
    {
        $path = [];
        $max = 0;
        $this->findLargestString($document, [], $path, $max);
        if ($path === [] || $max <= 64) {
            if (isset($document['logData']) && is_array($document['logData'])) {
                $document['logData'] = [
                    'truncated' => true,
                    'reason' => 'payload-exceeds-max-document-bytes',
                ];
            }

            return $document;
        }

        $current = &$document;
        $last = array_pop($path);
        foreach ($path as $segment) {
            $current = &$current[$segment];
        }
        if (is_string($current[$last])) {
            $current[$last] = $this->shrinkString($current[$last]);
        }
        unset($current);

        return $document;
    }

    private function shrinkString(string $value): string
    {
        $jsonShrunk = $this->shrinkJsonString($value);
        if ($jsonShrunk !== null) {
            return $jsonShrunk;
        }

        $half = max(64, intdiv(strlen($value), 2));

        return $this->truncateStringTo($value, $half);
    }

    /**
     * Режет JSON-строки (панели Yii Debugger) по значению, сохраняя валидный JSON.
     */
    private function shrinkJsonString(string $value): ?string
    {
        $trimmed = ltrim($value);
        if ($trimmed === '' || ($trimmed[0] !== '{' && $trimmed[0] !== '[')) {
            return null;
        }

        $decoded = json_decode($value, true);
        if (!is_array($decoded)) {
            return null;
        }

        $target = max(64, intdiv(strlen($value), 2));
        $encoded = $this->truncateJsonStringToLimit($value, $target);
        if ($encoded !== null) {
            return $encoded;
        }

        return $this->truncateJsonByBytes($value, $target);
    }

    private function truncateJsonByBytes(string $value, int $limit): string
    {
        $budget = $limit - strlen(self::TRUNCATION_MARKER);

        return self::cutUtf8($value, max(0, $budget)) . self::TRUNCATION_MARKER;
    }

    private function shrinkJsonValue(mixed $value, int $depth, int $stringLimit, int $itemsLimit): mixed
    {
        if ($depth > 32) {
            return self::TRUNCATION_MARKER;
        }

        if (is_array($value)) {
            $items = [];
            foreach ($value as $key => $item) {
                if ($depth === 0 && is_string($key) && $key === self::JSON_MARKER_KEY) {
                    continue;
                }
                $items[$key] = $this->shrinkJsonValue($item, $depth + 1, $stringLimit, $itemsLimit);
            }

            if (count($items) > $itemsLimit) {
                $isList = array_is_list($items);
                $items = array_slice($items, 0, $itemsLimit, !$isList);
                if (!$isList) {
                    $items[self::JSON_MARKER_KEY] = 'payload truncated';
                }
            }

            return $items;
        }

        if (is_string($value)) {
            return $this->truncateStringTo($value, $stringLimit);
        }

        return $value;
    }

    /**
     * @param list<int|string> $currentPath
     * @param list<int|string> $bestPath
     */
    private function findLargestString(mixed $value, array $currentPath, array &$bestPath, int &$max): void
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $this->findLargestString($item, [...$currentPath, $key], $bestPath, $max);
            }

            return;
        }

        if (is_string($value) && strlen($value) > $max) {
            $max = strlen($value);
            $bestPath = $currentPath;
        }
    }
}
