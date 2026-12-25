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

    public function __construct(
        private readonly int $maxDocumentBytes = self::DEFAULT_MAX_DOCUMENT_BYTES,
        private readonly int $maxStringBytes = self::DEFAULT_MAX_STRING_BYTES,
    ) {}

    /**
     * @param array<string, mixed> $document
     * @return array{document: array<string, mixed>, truncated: bool, reason: ?string}
     */
    public function prepare(array $document): array
    {
        try {
            $normalized = $this->normalize($document);
            $beforeStrings = $normalized;
            $normalized = $this->truncateStrings($normalized);
            $stringsTruncated = $normalized !== $beforeStrings;
            $size = BsonSizer::size($normalized);
            $limit = min($this->maxDocumentBytes, self::HARD_LIMIT_BYTES);

            if ($size <= $limit) {
                return [
                    'document' => $normalized,
                    'truncated' => $stringsTruncated,
                    'reason' => $stringsTruncated ? 'max-string-bytes' : null,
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
                $normalized['truncated'] = true;

                return [
                    'document' => $normalized,
                    'truncated' => true,
                    'reason' => 'payload-exceeds-max-document-bytes',
                ];
            }

            $normalized['truncated'] = true;

            return [
                'document' => $normalized,
                'truncated' => true,
                'reason' => 'truncated',
            ];
        } catch (Throwable) {
            return [
                'document' => [
                    'tag' => (string)($document['tag'] ?? ''),
                    'logData' => [
                        'truncated' => true,
                        'reason' => 'unsupported-payload',
                    ],
                    'date' => $document['date'] ?? null,
                    'time' => $document['time'] ?? time(),
                    'truncated' => true,
                ],
                'truncated' => true,
                'reason' => 'unsupported-payload',
            ];
        }
    }

    public function truncateString(string $value): string
    {
        if ($this->maxStringBytes <= 0 || strlen($value) <= $this->maxStringBytes) {
            return $value;
        }

        $cut = substr($value, 0, $this->maxStringBytes);
        if (function_exists('mb_check_encoding')) {
            while ($cut !== '' && !mb_check_encoding($cut, 'UTF-8')) {
                $cut = substr($cut, 0, -1);
            }
        }

        return $cut . '...[truncated]';
    }

    private function normalize(mixed $value, array &$seen = [], int $depth = 0): mixed
    {
        if ($depth > 32) {
            return ['truncated' => true, 'reason' => 'cyclic-or-too-deep'];
        }

        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = $this->normalize($item, $seen, $depth + 1);
            }

            return $out;
        }

        if (is_object($value)) {
            $id = spl_object_id($value);
            if (isset($seen[$id])) {
                return ['truncated' => true, 'reason' => 'cyclic-or-too-deep'];
            }
            $seen[$id] = true;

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
            }

            return ['truncated' => true, 'reason' => 'unsupported-type', 'type' => $value::class];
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
            return $this->truncateString($value);
        }

        return $value;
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
            $half = max(64, intdiv(strlen($current[$last]), 2));
            $current[$last] = $this->truncateString(substr($current[$last], 0, $half) . '...[truncated]');
        }
        unset($current);

        return $document;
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
