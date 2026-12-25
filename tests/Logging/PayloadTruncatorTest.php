<?php

declare(strict_types=1);

namespace Magput\Debug\Tests\Logging;

use Magput\Debug\Logging\Storage\BsonSizer;
use Magput\Debug\Logging\Storage\PayloadTruncator;
use PHPUnit\Framework\TestCase;

final class PayloadTruncatorTest extends TestCase
{
    public function testTruncatesOversizedDocumentBelowLimit(): void
    {
        $truncator = new PayloadTruncator(2048, 256);
        $document = [
            'tag' => 't1',
            'logData' => [
                'panel' => str_repeat('a', 8000),
            ],
            'time' => time(),
        ];

        $prepared = $truncator->prepare($document);

        self::assertTrue($prepared['truncated']);
        self::assertLessThanOrEqual(2048, BsonSizer::size($prepared['document']));
        self::assertLessThan(16 * 1024 * 1024, BsonSizer::size($prepared['document']));
    }

    public function testKeepsSmallDocumentIntact(): void
    {
        $truncator = new PayloadTruncator();
        $document = [
            'tag' => 't2',
            'logData' => ['summary' => ['url' => '/health']],
            'time' => time(),
        ];

        $prepared = $truncator->prepare($document);

        self::assertFalse($prepared['truncated']);
        self::assertSame('/health', $prepared['document']['logData']['summary']['url']);
    }

    public function testCyclicObjectBecomesSafeStub(): void
    {
        $truncator = new PayloadTruncator();
        $node = new \stdClass();
        $node->self = $node;

        $prepared = $truncator->prepare([
            'tag' => 't3',
            'logData' => ['node' => $node],
            'time' => time(),
        ]);

        self::assertIsArray($prepared['document']['logData']['node']);
    }
}
