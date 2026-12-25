<?php

declare(strict_types=1);

namespace Magput\Debug\data;

use Magput\Debug\DebugModule;
use Magput\Debug\Logging\Contracts\FindIndexPageInterface;
use Magput\Debug\Logging\Model\RequestLog;
use Magput\Debug\Logging\Storage\MongoLogStorage;
use Magput\Debug\Logging\Storage\PayloadTruncator;
use Magput\Debug\Logging\Storage\YiiMongoCollectionAdapter;
use Exception;
use yii\base\Component;
use yii\di\Instance;
use yii\mongodb\Collection;
use yii\mongodb\Connection as MongoConnection;

class MongoDataStorage extends Component implements DataStorage, FindIndexPageInterface
{
    /** @var string Mongo connection component id */
    public string $mongoComponent = 'mongodbForLogs';

    /** @var string Collection with full debug payload */
    public string $dataCollectionName = 'debug_data';

    /** @var string Collection with manifest/index (tag + summary) */
    public string $indexCollectionName = 'debug_index';

    /**
     * @var int the maximum number of mail data files to keep. If there are more files generated,
     * the oldest ones will be removed.
     */
    public int $historySize = 50;

    public int $maxDocumentBytes = PayloadTruncator::DEFAULT_MAX_DOCUMENT_BYTES;

    public int $maxStringBytes = PayloadTruncator::DEFAULT_MAX_STRING_BYTES;

    /** @var array{serverSelectionTimeoutMS?: int, connectTimeoutMS?: int, socketTimeoutMS?: int, maxPoolSize?: int, w?: mixed} */
    public array $mongoTimeouts = [
        'serverSelectionTimeoutMS' => 300,
        'connectTimeoutMS' => 300,
        'socketTimeoutMS' => 500,
    ];

    /** @var array{enabled?: bool, extraKeys?: list<string>} */
    public array $redaction = [
        'enabled' => true,
        'extraKeys' => [],
    ];

    /** @var DebugModule */
    private DebugModule $module;

    /** @var MongoConnection */
    private MongoConnection $mongo;

    /** @var Collection */
    private Collection $dataCollection;

    /** @var Collection */
    private Collection $indexCollection;

    private ?MongoLogStorage $logStorage = null;

    public function init(): void
    {
        parent::init();

        try {
            $this->mongo = Instance::ensure($this->mongoComponent, MongoConnection::class);
            $this->applyTimeouts();
            $this->dataCollection = $this->mongo->getCollection($this->dataCollectionName);
            $this->indexCollection = $this->mongo->getCollection($this->indexCollectionName);
            $extraKeys = $this->redaction['extraKeys'] ?? [];
            \Magput\Debug\Logging\Redactor\SecretRedactor::setExtraKeys(is_array($extraKeys) ? $extraKeys : []);
            $this->logStorage = new MongoLogStorage(
                new YiiMongoCollectionAdapter($this->dataCollection),
                new YiiMongoCollectionAdapter($this->indexCollection),
                new PayloadTruncator($this->maxDocumentBytes, $this->maxStringBytes),
                (bool)($this->redaction['enabled'] ?? true),
            );
        } catch (Exception $e) {
            return;
        }
    }

    /**
     * @param DebugModule $module
     */
    public function setModule($module): void
    {
        $this->module = $module;
    }

    /**
     * @param string $tag
     */
    public function getData($tag): array
    {
        if ($this->logStorage === null || empty($tag)) {
            return [];
        }

        return $this->logStorage->getData((string)$tag);
    }

    /**
     * @param string $tag
     * @param array $data
     */
    public function setData($tag, $data): void
    {
        if ($this->logStorage === null || !is_array($data)) {
            return;
        }

        $time = (int)($data['summary']['time'] ?? time());
        $prepared = $this->logStorage->writeDataDocument((string)$tag, $data, $time);
        $summary = $data['summary'] ?? [];
        if (!is_array($summary)) {
            $summary = [];
        }
        if ($prepared['truncated']) {
            $summary['debugPartial'] = 1;
            $summary['debugPartialReason'] = $prepared['reason'] ?? 'truncated';
        }

        $this->logStorage->writeIndexFromSummary((string)$tag, $summary);
    }

    /**
     * Writes only index document without full payload.
     *
     * @param string $tag
     * @param array $summary
     */
    public function setIndexData(string $tag, array $summary): void
    {
        if ($this->logStorage === null) {
            return;
        }

        $this->logStorage->writeIndexFromSummary($tag, $summary);
    }

    public function getDataManifest($forceReload = false): array
    {
        return [];
    }

    public function findIndexPage(array $filters, int $limit = 50, ?array $cursor = null): array
    {
        if ($this->logStorage === null) {
            return ['items' => [], 'nextCursor' => null];
        }

        return $this->logStorage->findIndexPage($filters, $limit, $cursor);
    }

    public function getLatestTag(): ?string
    {
        return $this->logStorage?->getLatestTag();
    }

    public function getRequest(string $tag): ?RequestLog
    {
        return $this->logStorage?->getRequest($tag);
    }

    public function deleteRequest(string $tag): void
    {
        $this->logStorage?->deleteRequest($tag);
    }

    private function applyTimeouts(): void
    {
        if (!isset($this->mongo)) {
            return;
        }

        $options = is_array($this->mongo->options ?? null) ? $this->mongo->options : [];
        foreach ($this->mongoTimeouts as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $options[$key] = $value;
        }
        $this->mongo->options = $options;
    }
}
