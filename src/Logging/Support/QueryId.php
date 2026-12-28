<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Support;

use MongoDB\BSON\ObjectId;
use Throwable;

/**
 * Идентификатор записи debug-лога.
 *
 * Ключ записи — `_id` документа debug_index (ObjectId, 24 hex-символа).
 * В debug_data он хранится в поле `query_id` (unique sparse index).
 */
final class QueryId
{
    public static function generate(): string
    {
        try {
            if (class_exists(ObjectId::class)) {
                return (string) new ObjectId();
            }
        } catch (Throwable) {
            // fallback ниже
        }

        return bin2hex(random_bytes(12));
    }

    public static function isValid(string $queryId): bool
    {
        return preg_match('/^[0-9a-fA-F]{24}$/', $queryId) === 1;
    }

    /**
     * Значение для фильтра/поля `_id`: ObjectId для валидного hex, иначе строка.
     */
    public static function toBsonValue(string $queryId): ObjectId|string
    {
        if (self::isValid($queryId) && class_exists(ObjectId::class)) {
            try {
                return new ObjectId($queryId);
            } catch (Throwable) {
                return $queryId;
            }
        }

        return $queryId;
    }
}
