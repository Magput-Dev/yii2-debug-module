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
            'query_id' => '000000000000000000000001',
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
            'query_id' => '000000000000000000000002',
            'logData' => ['summary' => ['url' => '/health']],
            'time' => time(),
        ];

        $prepared = $truncator->prepare($document);

        self::assertFalse($prepared['truncated']);
        self::assertNull($prepared['reason']);
        self::assertSame('/health', $prepared['document']['logData']['summary']['url']);
    }

    public function testLargeStringIsNotTruncatedWhenDocumentFitsLimit(): void
    {
        $truncator = new PayloadTruncator();
        $panel = json_encode(['entries' => array_fill(0, 10000, str_repeat('x', 30))]);
        self::assertGreaterThan(PayloadTruncator::DEFAULT_MAX_STRING_BYTES, strlen($panel));

        $prepared = $truncator->prepare([
            'query_id' => '000000000000000000000003',
            'logData' => ['log' => $panel, 'summary' => ['url' => '/big-panel']],
            'time' => time(),
        ]);

        self::assertFalse($prepared['truncated']);
        self::assertSame($panel, $prepared['document']['logData']['log']);
        self::assertIsArray(json_decode($prepared['document']['logData']['log'], true));
    }

    public function testTruncatedJsonPanelStaysDecodable(): void
    {
        $truncator = new PayloadTruncator(4096, 512);
        $panel = json_encode(['items' => array_map(
            static fn (int $i): array => ['id' => $i, 'payload' => str_repeat('z', 200)],
            range(1, 200)
        )]);

        $prepared = $truncator->prepare([
            'query_id' => '000000000000000000000004',
            'logData' => ['db' => $panel, 'log' => $panel],
            'time' => time(),
        ]);

        self::assertTrue($prepared['truncated']);
        self::assertLessThanOrEqual(4096, BsonSizer::size($prepared['document']));
        $decoded = json_decode($prepared['document']['logData']['db'], true);
        self::assertIsArray($decoded);
    }

    public function testTruncateStringKeepsValidUtf8AndRespectsLimit(): void
    {
        $truncator = new PayloadTruncator(1024, 100);
        $value = str_repeat('ж', 500); // 1000 байт в UTF-8

        $result = $truncator->truncateString($value);

        self::assertLessThanOrEqual(100, strlen($result));
        self::assertStringEndsWith(PayloadTruncator::TRUNCATION_MARKER, $result);
        self::assertTrue(mb_check_encoding($result, 'UTF-8'));
    }

    public function testBinaryStringTruncationIsFastAndProducesValidUtf8(): void
    {
        $truncator = new PayloadTruncator(PayloadTruncator::DEFAULT_MAX_DOCUMENT_BYTES, 262144);
        $binary = str_repeat('a', 200000) . "\xFF\xFE" . str_repeat('b', 250000);

        $started = microtime(true);
        $result = $truncator->truncateString($binary);
        $elapsed = microtime(true) - $started;

        self::assertTrue(mb_check_encoding($result, 'UTF-8'));
        self::assertLessThanOrEqual(262144, strlen($result));
        self::assertLessThan(2.0, $elapsed);
        // Данные после невалидного байта не теряются целиком.
        self::assertStringContainsString('bbbb', $result);
    }

    public function testInvalidUtf8StringsAreSanitizedDuringNormalization(): void
    {
        $truncator = new PayloadTruncator();

        $prepared = $truncator->prepare([
            'query_id' => '000000000000000000000005',
            'logData' => ['body' => "prefix\xFF\xFE suffix"],
            'time' => time(),
        ]);

        self::assertTrue(mb_check_encoding($prepared['document']['logData']['body'], 'UTF-8'));
    }

    public function testSharedObjectReferenceIsNotTreatedAsCycle(): void
    {
        $truncator = new PayloadTruncator();
        $shared = (object)['a' => 1];

        $prepared = $truncator->prepare([
            'query_id' => '000000000000000000000006',
            'logData' => ['one' => $shared, 'two' => $shared],
            'time' => time(),
        ]);

        self::assertSame(['a' => 1], $prepared['document']['logData']['one']);
        self::assertSame(['a' => 1], $prepared['document']['logData']['two']);
    }

    public function testCyclicObjectBecomesSafeStub(): void
    {
        $truncator = new PayloadTruncator();
        $node = new \stdClass();
        $node->self = $node;

        $prepared = $truncator->prepare([
            'query_id' => '000000000000000000000007',
            'logData' => ['node' => $node],
            'time' => time(),
        ]);

        self::assertIsArray($prepared['document']['logData']['node']);
        self::assertSame('cyclic-or-too-deep', $prepared['document']['logData']['node']['reason'] ?? null);
    }

    public function testPrepareDoesNotAddRootTruncatedKey(): void
    {
        $truncator = new PayloadTruncator(2048, 256);
        $prepared = $truncator->prepare([
            'query_id' => '000000000000000000000008',
            'logData' => ['panel' => str_repeat('a', 8000)],
            'time' => time(),
        ]);

        self::assertArrayNotHasKey('truncated', $prepared['document']);
    }
}
