<?php

declare(strict_types=1);

namespace Magput\Debug\Logging\Storage;

use Throwable;

final class BsonSizer
{
    public static function size(array $document): int
    {
        try {
            if (function_exists('MongoDB\\BSON\\fromPHP')) {
                return strlen(\MongoDB\BSON\fromPHP($document));
            }
        } catch (Throwable) {
        }

        $encoded = serialize($document);

        return strlen($encoded);
    }
}
