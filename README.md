# magput-dev/yii2-debug-module

Mongo-хранилище request/debug-логов Magput и Yii2 Debugger UI.

Пакет владеет коллекциями `debug_data` / `debug_index`. OpenTelemetry SDK не инициализирует и `magput/logotel` не требует. Связь с трассировкой — только через `request_id` / `trace_id`.

## Ключ записи

Ключом записи является `_id` документа `debug_index` (ObjectId, 24 hex-символа). Он же хранится в `debug_data` в поле `query_id`:

```
debug_index._id  ==  debug_data.query_id  ==  queryId в коде / X-Debug-Tag / ?tag=
```

Поле `tag` в новые документы не пишется вообще (ни в `debug_data`, ни в `debug_index`, ни в summary). Старые записи с `tag` читаются через fallback: сначала поиск по `query_id`/`_id`, затем по `tag` (включая поиск старого `tag` в `debug_index` по `_id`). `tagPrefix` в конфиге `DebugModule` больше не влияет на идентификатор и оставлен только для совместимости конфигураций.

### Индекс для `debug_data.query_id` (обязательно до деплоя)

Пакет индексы сам не создаёт. Перед включением новой версии эксплуатация создаёт уникальный частичный индекс, иначе повторная запись `query_id` может дать дубликаты:

```js
// для каждой коллекции debug_data (auth_api_debug_data, core_api_debug_data, ...)
db.core_api_debug_data.createIndex(
  { query_id: 1 },
  { unique: true, partialFilterExpression: { query_id: { $exists: true } }, name: 'query_id_unique' }
)
```

`partialFilterExpression` (или `sparse: true`) обязателен: на коллекции со старыми документами без `query_id` обычный unique-индекс не создастся. Индекс по `tag` не нужен и не вводится.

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
                // Запись и слияние applicationLogs: документ до maxDocumentBytes
                'socketTimeoutMS' => 3000,
            ],
            // Отдельное соединение для чтения UI (страница списка, деталка, API)
            'mongoReadTimeouts' => [
                'serverSelectionTimeoutMS' => 300,
                'connectTimeoutMS' => 300,
                'socketTimeoutMS' => 15000,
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

File/Cache/Redis storage сохраняются. Список читается только из `debug_index`, детали — `getData($queryId)` из `debug_data`.

Таймауты применяются к отдельным выделенным соединениям внутри `MongoDataStorage` (запись и чтение UI разделены): опции общего компонента `mongodbForLogs` (которым пользуются остальные потребители) не мутируются, а таймауты debug-соединений их переопределяют. Короткие `serverSelectionTimeoutMS`/`connectTimeoutMS` защищают от зависания при недоступной Mongo:

- запись (`mongoTimeouts`, `socketTimeoutMS` 3000): `setData`/`setIndexData`/`appendHttpPayload`/`deleteRequest` и слияние applicationLogs (читает документ до `maxDocumentBytes`);
- чтение UI (`mongoReadTimeouts`, `socketTimeoutMS` 15000): `getData`, `getRequest`, `findIndexPage`, `findApplicationLogs`, `getLatestId` — большой документ debug_data читается по медленному каналу и не должен падать по таймауту записи. Соединение ленивое: подключается только при первом чтении из Debugger.

### Усечение и `debugPartial`

Перед записью payload проверяется размер после BSON-encode. Строки (включая JSON-панели) усекаются **только если документ превышает `maxDocumentBytes`** (default 8 MiB, жёсткий предел < 16 MiB); документы в пределах лимита не изменяются. JSON-панели усекаются по значению с сохранением валидного JSON. Усечение строк валидно для UTF-8 и линейно по времени (`mb_strcut`/scrub).

При частичной записи признак пишется в `debug_data` и в `debug_index.summary`:

```json
{ "summary": { "debugPartial": 1, "debugPartialReason": "max-string-bytes" } }
```

`debugPartial` показывается в списке записей (бейдж) и в деталке (`DebugModule::partialWarning()`).

## PSR-15 / PSR-3

Запись request log и application logs для не-Yii приложений включается явно:

```php
use Magput\Debug\Logging\Integration\MonologHandler;
use Magput\Debug\Logging\Integration\RequestLogMiddleware;
use Magput\Debug\Logging\Storage\MongoLogStorage;
use Magput\Debug\Logging\Storage\NativeMongoCollectionAdapter;
use MongoDB\Client;

$client = new Client($dsn, [
    'serverSelectionTimeoutMS' => 300,
    'connectTimeoutMS' => 300,
    'socketTimeoutMS' => 3000,
]);
$storage = new MongoLogStorage(
    new NativeMongoCollectionAdapter($client->selectCollection($db, 'debug_data')),
    new NativeMongoCollectionAdapter($client->selectCollection($db, 'debug_index')),
);
$handler = new MonologHandler($storage);
$logger->pushHandler($handler);

$app->add(new RequestLogMiddleware($storage, $storage, enabled: true, monologHandler: $handler));
```

`MongoLogStorage` сам реализует `ApplicationLogWriterInterface` (`appendApplicationLog()`/`writeBatch()`) и `ApplicationLogReaderInterface` (`findApplicationLogs()`). `ApplicationLogStorageWriter` удалён; `MongoDataStorageAdapter` удалён как неиспользуемый.

Особенности не-Yii записи:

- `queryId` (hex ObjectId) генерируется в `RequestLogMiddleware` и кладётся в `LogContext`; вне HTTP-запроса (консоль/queue) `MonologHandler` использует один queryId на процесс, а не новый на каждую запись.
- В Yii2 `LogTarget::queryId()` генерируется лениво на запрос/команду: `DebugModule` вызывает `beginRequestCycle()` на `Application::EVENT_BEFORE_REQUEST`, а `export()` выдаёт новый id, если предыдущий уже использовался для записи. В долгоживущем процессе (очередь, RoadRunner) все задачи больше не перезаписывают один документ.
- `MonologHandler` пишет батчи атомарно через `$push` в `logData.applicationLogs` (один update на батч), но перед записью размер считается по уже накопленному документу. Если вместе с новыми записями он превышает `maxDocumentBytes`, документ усекается и выставляется `debugPartial`; ошибка Mongo «document too large» (10334) обрабатывается так же и не роняет запрос. При переполнении буфера и потере записей при сбросе пишется диагностика в `php://stderr` (с fallback `error_log()`); буфер сбрасывается и на shutdown процесса.
- `RequestLogMiddleware` читает тело запроса/ответа не больше `maxStringBytes + 1` байт, не сдвигая seekable-потоки; не-seekable тело ответа не читается (`bodySkipped: not-seekable`). Тело ответа пишется по умолчанию только для ошибок (`status >= 400` или исключение); для 2xx — при `includeResponseBody: true`.
- Заголовки пишутся по whitelist (`content-type`, `content-length`, `accept`, `user-agent`, `x-request-id`, `x-real-ip`). `Authorization`, `Proxy-Authorization`, `Cookie`, `Set-Cookie`, `X-Api-Key` не пишутся никогда — только их имена в `redactedHeaders`.
- HTTP-данные (заголовки, тела request/response) хранятся в `debug_data.logData.http`; полная запись payload (`setData`/`writeDataDocument`) не затирает ни `applicationLogs`, ни `http`, если они уже записаны. В `debug_index.summary` остаются `getParams` (после redaction), `error` и превью `postData` (≤ 300 байт); URL хранится один раз — в поле `requestUrl` (дубль `summary.url` больше не пишется).
- Application logs видны в деталке Debugger (`view-mongo.php`) и через JSON API `debug/default/application-logs?tag=<queryId>` (фильтры `level`, `channel`, `requestId`, `traceId`, `timeFrom`, `timeTo`, пагинация `limit`/`cursorOffset`); доступ — через `checkAccessCallback` модуля, как для остальных action'ов.

Порядок middleware при совместном использовании с `logotel`:

1. `Magput\Logotel\Http\TracingMiddleware`
2. `Magput\Debug\Logging\Integration\RequestLogMiddleware`

В Slim последний `$app->add()` выполняется первым, поэтому сначала добавляют `RequestLogMiddleware`, затем `TracingMiddleware`.

## Redaction

Правила совпадают с `Magput\Logotel\Logging\SecretRedactor` (`exception.type` / `exception.message` / `exception.stacktrace`, маскирование ENV-значений > 4 символов по границам слов). Дополнительные чувствительные ключи задаются только здесь — через `redaction.extraKeys` в конфиге хранилища (внутри — `SecretRedactor::setExtraKeys()`); в `logotel` такого списка нет.

Значения переменных окружения с чувствительными именами (`password`, `secret`, `token`, `cookie`, `api_key` и т.п.) маскируются в тексте только если длина значения > 4 символов и по границам слова. Короткие значения (`SMS_CODE=1`, `API_KEY=dev`, `APP_SECRET=prod`, `HTTP_COOKIE=s=1`) не заменяются — раньше они портили обычный текст логов.

## Корреляция

- Yii2 `queryId` (hex ObjectId) передаётся в `X-Debug-Tag` и URL Debugger (`?tag=`; имя параметра оставлено для совместимости)
- `requestId` может отличаться от `queryId` и хранится аддитивно в `debug_index`
- без активного span `traceId` не генерируется
- `LogTarget` и `LogotelCorrelationAdapter` не вызывают OTel API напрямую: `traceId`/`spanId` берутся через `magput/logotel` (`LogotelContext`)
- `deploymentEnvironment` заполняется из `LogContext`/`DEPLOYMENT_ENVIRONMENT`/`APP_ENV`, если доступно

## Совместимость

- PHP `>=8.1`, `ext-mongodb`, `ext-mbstring`
- Yii2 `~2.0.13`, yii2-debug `~2.1.0`
- схема `debug_data`/`debug_index` без миграций; старые записи читаются через fallback по `tag`
- `DataStorage::getData($key)` / `setData($key, $data)` — строковый ключ, теперь hex `_id` (query_id)

Приложения не отправляют OTLP напрямую в Loki/Tempo/иные backend'ы.

## Тесты

```bash
composer install
vendor/bin/phpunit
```

Unit-тесты покрывают `MongoLogStorage` (на фейковой коллекции без unique-индексов: upsert без дубликатов, батчи application logs, debugPartial, изоляция ошибок, legacy fallback, фильтры/курсор), `InMemoryLogStorage`, `PayloadTruncator` (лимит документа, бинарный UTF-8, JSON-панели, общие ссылки), `SecretRedactor` (короткие ENV-значения), `RequestLogMiddleware` (усечение, заголовки, non-seekable response, исключения handler'а), `MonologHandler` и адаптер корреляции. Интеграционный тест с реальной MongoDB в набор не входит.
