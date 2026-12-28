<?php

declare(strict_types=1);

namespace Magput\Debug\data;

use Magput\Debug\DebugModule;
use Magput\Debug\Logging\Contracts\ApplicationLogReaderInterface;
use Magput\Debug\Logging\Contracts\DebugDataStorageInterface;
use Magput\Debug\Logging\Contracts\FindIndexPageInterface;
use Magput\Debug\Logging\Model\ApplicationLog;
use Magput\Debug\Logging\Model\RequestLog;
use Magput\Debug\Logging\Storage\MongoLogStorage;
use Magput\Debug\Logging\Storage\PayloadTruncator;
use Magput\Debug\Logging\Storage\YiiMongoCollectionAdapter;
use Exception;
use Throwable;
use yii\base\Component;
use yii\di\Instance;
use yii\mongodb\Collection;
use yii\mongodb\Connection as MongoConnection;

class MongoDataStorage extends Component implements
    DataStorage,
    FindIndexPageInterface,
    DebugDataStorageInterface,
    ApplicationLogReaderInterface
{
    /** @var string Mongo connection component id */
    public string $mongoComponent = 'mongodbForLogs';

    /** @var string Collection with full debug payload */
    public string $dataCollectionName = 'debug_data';

    /** @var string Collection with manifest/index (summary) */
    public string $indexCollectionName = 'debug_index';

    /**
     * @var int the maximum number of mail data files to keep. If there are more files generated,
     * the oldest ones will be removed.
     */
    public int $historySize = 50;

    public int $maxDocumentBytes = PayloadTruncator::DEFAULT_MAX_DOCUMENT_BYTES;

    public int $maxStringBytes = PayloadTruncator::DEFAULT_MAX_STRING_BYTES;

    /**
     * Таймауты выделенного соединения debug-хранилища (не мутируют общий mongoComponent).
     * socketTimeoutMS должен позволять прочитать документ debug_data до maxDocumentBytes.
     *
     * @var array{serverSelectionTimeoutMS?: int, connectTimeoutMS?: int, socketTimeoutMS?: int, maxPoolSize?: int, w?: mixed}
     */
    public array $mongoTimeouts = [
        'serverSelectionTimeoutMS' => 300,
        'connectTimeoutMS' => 300,
        'socketTimeoutMS' => 3000,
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
            $source = Instance::ensure($this->mongoComponent, MongoConnection::class);
            $this->mongo = $this->createDedicatedConnection($source);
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
        } catch (Exception) {
            return;
        } catch (Throwable) {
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
     * @param string $queryId hex _id записи debug_index (query_id в debug_data)
     */
    public function getData($queryId): array
    {
        if ($this->logStorage === null || empty($queryId)) {
            return [];
        }

        return $this->logStorage->getData((string)$queryId);
    }

    /**
     * @param string $queryId
     * @param array $data
     */
    public function setData($queryId, $data): void
    {
        if ($this->logStorage === null || !is_array($data)) {
            return;
        }

        $queryId = (string)$queryId;
        $time = (int)($data['summary']['time'] ?? time());
        $prepared = $this->logStorage->writeDataDocument($queryId, $data, $time);
        $summary = $data['summary'] ?? [];
        if (!is_array($summary)) {
            $summary = [];
        }
        if ($prepared['truncated']) {
            $summary['debugPartial'] = 1;
            $summary['debugPartialReason'] = $prepared['reason'] ?? 'truncated';
        }

        $this->logStorage->writeIndexFromSummary($queryId, $summary);
    }

    /**
     * Writes only index document without full payload.
     *
     * @param array $summary
     */
    public function setIndexData(string $queryId, array $summary): void
    {
        if ($this->logStorage === null) {
            return;
        }

        $this->logStorage->writeIndexFromSummary($queryId, $summary);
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

    public function getLatestId(): ?string
    {
        return $this->logStorage?->getLatestId();
    }

    public function getRequest(string $queryId): ?RequestLog
    {
        return $this->logStorage?->getRequest($queryId);
    }

    public function appendHttpPayload(string $queryId, array $http): void
    {
        $this->logStorage?->appendHttpPayload($queryId, $http);
    }

    public function deleteRequest(string $queryId): void
    {
        $this->logStorage?->deleteRequest($queryId);
    }

    public function findApplicationLogs(
        string $queryId,
        array $filters = [],
        int $limit = 100,
        ?array $cursor = null,
    ): array {
        if ($this->logStorage === null) {
            return ['items' => [], 'nextCursor' => null];
        }

        return $this->logStorage->findApplicationLogs($queryId, $filters, $limit, $cursor);
    }

    /**
     * Создаёт отдельное соединение для debug-логов, чтобы не менять опции
     * общего компонента mongoComponent (которым пользуются другие потребители).
     */
    private function createDedicatedConnection(MongoConnection $source): MongoConnection
    {
        $options = is_array($source->options) ? $source->options : [];
        foreach ($this->mongoTimeouts as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            if (!array_key_exists($key, $options)) {
                $options[$key] = $value;
            }
        }

        $config = [
            'dsn' => $source->dsn,
            'options' => $options,
            'driverOptions' => $source->driverOptions,
            'enableLogging' => $source->enableLogging,
            'enableProfiling' => $source->enableProfiling,
            'globalExecOptions' => $source->globalExecOptions,
            'fileStreamProtocol' => $source->fileStreamProtocol,
            'fileStreamWrapperClass' => $source->fileStreamWrapperClass,
            'typeMap' => $source->typeMap,
        ];

        try {
            $defaultDatabase = $source->getDefaultDatabaseName();
            if (is_string($defaultDatabase) && $defaultDatabase !== '') {
                $config['defaultDatabaseName'] = $defaultDatabase;
            }
        } catch (Throwable) {
            // имя БД определится из dsn
        }

        return new MongoConnection($config);
    }
}
