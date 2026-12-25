# magput-dev/yii2-debug-module

Mongo-хранилище request/debug-логов Magput и Yii2 Debugger UI.

Пакет владеет коллекциями `debug_data` / `debug_index`. OpenTelemetry SDK не инициализирует и `magput/logotel` не требует. Связь с трассировкой — только через `request_id` / `trace_id`.

Схема MongoDB не меняется: `debug_data` хранит подробный payload (`tag`, `logData`, `date`, `time`), `debug_index` — summary запроса. Новые коллекции, chunks и `schemaVersion` не используются.

## Установка

```bash
composer require magput-dev/yii2-debug-module:^2.2
```

## Yii2

```php
'modules' => [
    'debug' => [
        'class' => \Magput\Debug\DebugModule::class,
        'logTarget' => [
            'class' => \Magput\Debug\LogTarget::class,
        ],
        'dataStorageConfig' => [
            'class' => \Magput\Debug\data\MongoDataStorage::class,
            'mongoComponent' => 'mongodbForLogs',
            'dataCollectionName' => 'debug_data',
            'indexCollectionName' => 'debug_index',
            'maxDocumentBytes' => 8 * 1024 * 1024,
            'maxStringBytes' => 256 * 1024,
            'mongoTimeouts' => [
                'serverSelectionTimeoutMS' => 300,
                'connectTimeoutMS' => 300,
                'socketTimeoutMS' => 500,
            ],
            'redaction' => [
                'enabled' => true,
                'extraKeys' => [],
            ],
        ],
    ],
],
```

Существующие имена коллекций сервисов не меняются:

- `auth-api`: `auth_api_debug_data`, `auth_api_query_log`
- `core-api`: `core_api_debug_data`, `core_api_query_log`
- `manage`: `manage_debug_data`, `manage_query_log`

File/Cache/Redis storage сохраняются. Список читается только из `debug_index`, детали — `getData($tag)` из `debug_data`.

Перед записью payload проверяется размер после BSON-encode и при необходимости усекается до `maxDocumentBytes` (default 8 MiB, жёсткий предел < 16 MiB). При частичной записи в summary выставляются `debugPartial` и `debugPartialReason`.

## PSR-15 / PSR-3

Запись request log для не-Yii приложений включается явно:

```php
use Magput\Debug\Logging\Integration\MonologHandler;
use Magput\Debug\Logging\Integration\RequestLogMiddleware;
use Magput\Debug\Logging\Storage\ApplicationLogStorageWriter;
use Magput\Debug\Logging\Storage\MongoLogStorage;
use Magput\Debug\Logging\Storage\NativeMongoCollectionAdapter;
use MongoDB\Client;

$client = new Client($dsn, [
    'serverSelectionTimeoutMS' => 300,
    'connectTimeoutMS' => 300,
    'socketTimeoutMS' => 500,
]);
$storage = new MongoLogStorage(
    new NativeMongoCollectionAdapter($client->selectCollection($db, 'debug_data')),
    new NativeMongoCollectionAdapter($client->selectCollection($db, 'debug_index')),
);
$handler = new MonologHandler(new ApplicationLogStorageWriter($storage));
$logger->pushHandler($handler);

$app->add(new RequestLogMiddleware($storage, $storage, enabled: true, monologHandler: $handler));
```

Порядок middleware при совместном использовании с `logotel`:

1. `Magput\Logotel\Http\TracingMiddleware`
2. `Magput\Debug\Logging\Integration\RequestLogMiddleware`

В Slim последний `$app->add()` выполняется первым, поэтому сначала добавляют `RequestLogMiddleware`, затем `TracingMiddleware`.

`tag` не-Yii записи равен `request_id`. `trace_id`/`span_id` берутся только из активного OTel context через опциональный адаптер logotel.

## Корреляция

- Yii2 `tag` совместим с `X-Debug-Tag` и URL Debugger
- `requestId` может отличаться от `tag` и хранится аддитивно в `debug_index`
- без активного span `traceId` не генерируется

## Совместимость

- PHP `>=8.1`
- Yii2 `~2.0.13`, yii2-debug `~2.1.0`
- схема `debug_data`/`debug_index` без миграций

Приложения не отправляют OTLP напрямую в Loki/Tempo/иные backend'ы.

## Тесты

```bash
composer install
vendor/bin/phpunit
```
