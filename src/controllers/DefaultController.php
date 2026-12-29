<?php

declare(strict_types=1);

namespace Magput\Debug\controllers;

use Magput\Debug\data\Debug;
use Magput\Debug\data\MongoDataStorage;
use Magput\Debug\DebugModule;
use Magput\Debug\helpers\JsonHelper;
use Magput\Debug\Logging\Contracts\ApplicationLogReaderInterface;
use Magput\Debug\Logging\Contracts\DebugDataStorageInterface;
use Magput\Debug\Logging\Model\ApplicationLog;
use Yii;
use yii\data\ArrayDataProvider;
use yii\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Debugger controller provides browsing over available debug logs.
 *
 *
 * @see    \yii\debug\Panel
 *
 * @author Qiang Xue <qiang.xue@gmail.com>
 * @since  2.0
 */
class DefaultController extends Controller
{
    /**
     * {@inheritdoc}
     */
    public $layout = '@vendor/yiisoft/yii2-debug/src/views/layouts/main';
    /**
     * @var DebugModule owner module.
     */
    public $module;
    /**
     * @var array the summary data (e.g. URL, time)
     */
    public $summary;

    /** @var list<ApplicationLog> application logs текущей записи (для view-mongo) */
    public array $applicationLogs = [];

    /** @var array<string, mixed>|null http payload текущей записи (для view-mongo) */
    public ?array $httpPayload = null;

    /**
     * {@inheritdoc}
     */
    public function actions()
    {
        $actions = [];
        foreach ($this->module->panels as $panel) {
            $actions = array_merge($actions, $panel->actions);
        }

        return $actions;
    }

    /**
     * {@inheritdoc}
     */
    public function beforeAction($action)
    {
        Yii::$app->response->format = Response::FORMAT_HTML;
        return parent::beforeAction($action);
    }

    public function actionIndex()
    {
        ini_set('memory_limit', '512M');

        $dataStorage = $this->module->getDataStorage();

        if ($dataStorage instanceof MongoDataStorage) {
            $filters = Yii::$app->request->get('Debug') ?? [];

            $limit = 50;
            $page = $dataStorage->findIndexPage($filters, $limit, null);

            $rows = [];
            foreach ($page['items'] as $log) {
                $tag = (string)($log['_id'] ?? ($log['tag'] ?? ''));
                if ($tag === '') {
                    continue;
                }

                $summary = (isset($log['summary']) && is_array($log['summary']))
                    ? $log['summary']
                    : JsonHelper::decode(
                        json: $log['summary'] ?? '',
                        default: []
                    );
                if (!is_array($summary)) {
                    $summary = [];
                }

                // ВАЖНО: сопоставляем requestUrl -> url, чтобы работал ваш столбец 'url'
                $rows[] = array_merge($summary, [
                    'tag' => $tag,
                    'time' => $log['time'] ?? null,
                    'ip' => $log['ip'] ?? '',
                    'method' => $log['method'] ?? '',
                    'sqlCount' => $summary['sqlCount'] ?? null,
                    'statusCode' => $log['statusCode'] ?? null,
                    'url' => $log['requestUrl'] ?? ($summary['url'] ?? ''),
                    'processingTime' => $log['processingTime'] ?? ($summary['processingTime'] ?? null),
                    'peakMemory' => $log['peakMemory'] ?? ($summary['peakMemory'] ?? null),
                    'userId' => $log['userId'] ?? null,
                ]);
            }

            // Нужен, потому что view использует filterModel
            $searchModel = new Debug();
            $searchModel->load(Yii::$app->request->get());

            // Ключевой фикс: определяем $dataProvider
            $dataProvider = new ArrayDataProvider([
                'allModels' => $rows,
                'pagination' => false, // infinite scroll, пагинацию GridView выключаем
                'sort' => [
                    'defaultOrder' => ['time' => SORT_DESC],
                    'attributes' => [
                        'tag', 'time', 'processingTime', 'peakMemory', 'method', 'url', 'statusCode', 'sqlCount', 'debugPartial',
                    ],
                ],
            ]);

            return $this->render('index-mongo', [
                'panels' => $this->module->panels,
                'dataProvider' => $dataProvider,
                'searchModel' => $searchModel,

                // для статусов в фильтре вы собираете из $manifest, но можно из $rows
                'manifest' => array_column($rows, null, 'tag'),

                // для infinite scroll
                'nextCursor' => $page['nextCursor'],
            ]);
        }

        $manifest = $dataStorage->getDataManifest();

        $searchModel = new Debug();
        $dataProvider = $searchModel->search($_GET, $manifest);
        $dataProvider->sort->defaultOrder['time'] = SORT_DESC;

        // load latest request
        $tags = array_keys($manifest);
        $tag = reset($tags);
        if ($tag) {
            $this->loadData($tag);
        }

        return $this->render('index', [
            'panels' => $this->module->panels,
            'dataProvider' => $dataProvider,
            'searchModel' => $searchModel,
            'manifest' => $manifest,
        ]);
    }

    /**
     * @param string|null $tag   debug data tag.
     * @param string|null $panel debug panel ID.
     *
     * @return mixed response.
     * @throws NotFoundHttpException if debug data not found.
     * @see \yii\debug\Panel
     */
    public function actionView($tag = null, $panel = null)
    {
        ini_set('memory_limit', '512M');

        // Omitted panel query parameter is null; normalize it before using it as an array key (PHP 8.5+).
        $panel = $panel ?? '';

        $dataStorage = $this->module->getDataStorage();

        if ($dataStorage instanceof MongoDataStorage) {
            if ($tag === null) {
                $tag = $dataStorage->getLatestId();
            }
            if ($tag === null || $tag === '') {
                throw new NotFoundHttpException('Unable to find latest debug data.');
            }

            $this->loadDataDirect($tag);

            $activePanel = $this->module->panels[$panel] ?? $this->module->panels[$this->module->defaultPanel] ?? reset($this->module->panels);
            if ($activePanel === false) {
                $activePanel = null;
            }

            if ($activePanel !== null && $activePanel->hasError()) {
                Yii::$app->errorHandler->handleException($activePanel->getError());
            }

            return $this->render('view-mongo', [
                'tag' => $tag,
                'summary' => $this->summary,
                'manifest' => [],
                'panels' => $this->module->panels,
                'activePanel' => $activePanel,
                'applicationLogs' => $this->applicationLogs,
                'httpPayload' => $this->httpPayload,
            ]);
        }

        $manifest = $dataStorage->getDataManifest();

        if ($tag === null) {
            $tags = array_keys($manifest);
            $tag = reset($tags);
        }
        $this->loadData($tag);
        if (isset($this->module->panels[$panel])) {
            $activePanel = $this->module->panels[$panel];
        } else {
            $activePanel = $this->module->panels[$this->module->defaultPanel];
        }

        if ($activePanel->hasError()) {
            Yii::$app->errorHandler->handleException($activePanel->getError());
        }

        return $this->render('@api/components/Debug/views/default/view', [
            'tag' => $tag,
            'summary' => $this->summary,
            'manifest' => $manifest,
            'panels' => $this->module->panels,
            'activePanel' => $activePanel,
        ]);
    }

    public function actionToolbar($tag)
    {
        $dataStorage = $this->module->getDataStorage();
        if ($dataStorage instanceof MongoDataStorage) {
            $this->loadDataDirect($tag, 5);
        } else {
            $this->loadData($tag, 5);
        }

        return $this->renderPartial('@vendor/yiisoft/yii2-debug/src/views/default/toolbar', [
            'tag' => $tag,
            'panels' => $this->module->panels,
            'position' => 'bottom',
            'defaultHeight' => $this->module->defaultHeight,
        ]);
    }

    /**
     * Download mail action
     *
     * @param string $file
     * @return \yii\console\Response|Response
     * @throws NotFoundHttpException
     */
    public function actionDownloadMail($file)
    {
        $filePath = Yii::getAlias($this->module->panels['mail']->mailPath) . '/' . basename($file);

        if ((mb_strpos($file, '\\') !== false || mb_strpos($file, '/') !== false) || !is_file($filePath)) {
            throw new NotFoundHttpException('Mail file not found');
        }

        return Yii::$app->response->sendFile($filePath);
    }

    /**
     * @param string $tag      debug data tag.
     * @param int    $maxRetry maximum numbers of tag retrieval attempts.
     *
     * @throws NotFoundHttpException if specified tag not found.
     */
    public function loadData(string $tag, $maxRetry = 0)
    {
        // retry loading debug data because the debug data is logged in shutdown function
        // which may be delayed in some environment if xdebug is enabled.
        // See: https://github.com/yiisoft/yii2/issues/1504
        for ($retry = 0; $retry <= $maxRetry; ++$retry) {
            $manifest = $this->module->getDataStorage()->getDataManifest($retry > 0);
            if (isset($manifest[$tag])) {
                $data=$this->module->getDataStorage()->getData($tag);
                $exceptions = $data['exceptions'] ?? [];
                foreach ($this->module->panels as $id => $panel) {
                    if (isset($data[$id])) {
                        $panel->tag = $tag;
                        $panel->load(json_decode($data[$id], true));
                    }
                    if (isset($exceptions[$id])) {
                        $panel->setError($exceptions[$id]);
                    }
                }
                $this->summary = $data['summary'];

                return;
            }
            sleep(1);
        }

        throw new NotFoundHttpException("Unable to find debug data tagged with '{$tag}'.");
    }

    public function loadDataDirect(string $tag, int $maxRetry = 0): void
    {
        $dataStorage = $this->module->getDataStorage();

        for ($retry = 0; $retry <= $maxRetry; ++$retry) {
            $data = $dataStorage->getData($tag);
            $request = $dataStorage instanceof DebugDataStorageInterface
                ? $dataStorage->getRequest($tag)
                : null;

            if ((!empty($data) && isset($data['summary'])) || $request !== null) {
                $exceptions = $data['exceptions'] ?? [];

                foreach ($this->module->panels as $id => $panel) {
                    if (isset($data[$id])) {
                        $panel->tag = $tag;
                        $decoded = is_string($data[$id]) ? json_decode($data[$id], true) : $data[$id];
                        if (is_array($decoded)) {
                            $panel->load($decoded);
                        }
                    }
                    if (isset($exceptions[$id])) {
                        $panel->setError($exceptions[$id]);
                    }
                }

                $this->summary = is_array($data['summary'] ?? null)
                    ? $data['summary']
                    : ($request?->summary ?? []);
                $this->summary['tag'] = $this->summary['tag'] ?? $tag;
                if ($request !== null) {
                    $this->summary['tag'] = $this->summary['tag'] ?? $request->queryId;
                    $this->summary['method'] = $this->summary['method'] ?? $request->method;
                    $this->summary['url'] = $this->summary['url'] ?? $request->requestUrl;
                    $this->summary['statusCode'] = $this->summary['statusCode'] ?? $request->statusCode;
                    $this->summary['ip'] = $this->summary['ip'] ?? $request->ip;
                    $this->summary['time'] = $this->summary['time'] ?? $request->time;
                    if (!empty($request->summary['debugPartial'])) {
                        $this->summary['debugPartial'] = $request->summary['debugPartial'];
                        $this->summary['debugPartialReason'] = $request->summary['debugPartialReason'] ?? null;
                    }
                }

                $this->httpPayload = is_array($data['http'] ?? null) ? $data['http'] : null;
                $this->applicationLogs = $this->collectApplicationLogs($tag, $data);
                return;
            }

            sleep(1);
        }

        throw new NotFoundHttpException("Unable to find debug data tagged with '{$tag}'.");
    }

    /**
     * @param array<string, mixed> $logData
     * @return list<ApplicationLog>
     */
    private function collectApplicationLogs(string $queryId, array $logData): array
    {
        $raw = $logData['applicationLogs'] ?? null;
        if (!is_array($raw)) {
            return [];
        }

        $logs = [];
        foreach ($raw as $payload) {
            if (is_array($payload)) {
                $logs[] = ApplicationLog::fromArray($payload, $queryId);
            }
        }
        usort($logs, static fn (ApplicationLog $a, ApplicationLog $b): int => $a->timestamp <=> $b->timestamp);

        return $logs;
    }

    /**
     * JSON API application logs по query_id (доступ — через checkAccess модуля).
     *
     * @return array<string, mixed>
     */
    public function actionApplicationLogs($tag = null)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $dataStorage = $this->module->getDataStorage();
        if (!$dataStorage instanceof ApplicationLogReaderInterface || $tag === null || $tag === '') {
            return ['items' => [], 'nextCursor' => null];
        }

        $filters = [
            'level' => Yii::$app->request->get('level'),
            'channel' => Yii::$app->request->get('channel'),
            'requestId' => Yii::$app->request->get('requestId'),
            'traceId' => Yii::$app->request->get('traceId'),
            'timeFrom' => Yii::$app->request->get('timeFrom'),
            'timeTo' => Yii::$app->request->get('timeTo'),
        ];
        $limit = (int)Yii::$app->request->get('limit', 100);
        $offset = Yii::$app->request->get('cursorOffset');
        $cursor = $offset !== null && $offset !== '' ? ['offset' => (int)$offset] : null;

        $page = $dataStorage->findApplicationLogs((string)$tag, $filters, $limit, $cursor);
        $items = array_map(static function (ApplicationLog $log): array {
            return $log->toArray() + ['queryId' => $log->queryId];
        }, $page['items']);

        return [
            'items' => $items,
            'nextCursor' => $page['nextCursor'],
        ];
    }

    public function actionList()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $dataStorage = $this->module->getDataStorage();
        if (!($dataStorage instanceof MongoDataStorage)) {
            return ['html' => '', 'nextCursor' => null];
        }

        $filters = Yii::$app->request->get('Debug') ?? [];

        $limit = (int)Yii::$app->request->get('limit', 50);
        $limit = max(1, min(200, $limit));

        $cursor = null;
        $cursorId = Yii::$app->request->get('cursorId');
        if ($cursorId !== null && $cursorId !== '') {
            $cursor = ['id' => (string)$cursorId];
        }

        $page = $dataStorage->findIndexPage($filters, $limit, $cursor);

        // Приводим документы к "manifest-like" структуре, которую ожидают ваши колонки
        $rows = [];
        foreach ($page['items'] as $doc) {
            $tag = (string)($doc['_id'] ?? ($doc['tag'] ?? ''));
            if ($tag === '') {
                continue;
            }

            $summary = (isset($doc['summary']) && is_array($doc['summary'])) ? $doc['summary'] : [];

            $rows[] = array_merge($summary, [
                'tag' => $tag,
                'time' => $doc['time'] ?? null,
                'ip' => $doc['ip'] ?? '',
                'method' => $doc['method'] ?? '',
                'statusCode' => $doc['statusCode'] ?? null,
                'url' => $doc['requestUrl'] ?? ($summary['url'] ?? ''),
                'processingTime' => $doc['processingTime'] ?? ($summary['processingTime'] ?? null),
                'peakMemory' => $doc['peakMemory'] ?? ($summary['peakMemory'] ?? null),
                'userId' => $doc['userId'] ?? ($summary['userId'] ?? null),
            ]);
        }

        $html = $this->renderPartial('index-mongo-row', [
            'rows' => $rows,
            'searchModel' => new \yii\debug\models\search\Debug(),
            'panels' => $this->module->panels,
        ]);

        return [
            'html' => $html,
            'nextCursor' => $page['nextCursor'],
        ];
    }
}
