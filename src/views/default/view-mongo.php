<?php

use Magput\Debug\DebugModule;
use Magput\Debug\Logging\Model\ApplicationLog;
use yii\helpers\Html;
use yii\helpers\Url;

/* @var $this \yii\web\View */
/* @var $summary array */
/* @var $tag string */
/* @var $manifest array */
/* @var $panels \yii\debug\Panel[] */
/* @var $activePanel \yii\debug\Panel */
/* @var $applicationLogs ApplicationLog[] */
/* @var $httpPayload array|null */

$this->title = 'Yii Debugger';

$applicationLogs = is_array($applicationLogs ?? null) ? $applicationLogs : [];
$httpPayload = is_array($httpPayload ?? null) ? $httpPayload : null;
$partialWarning = DebugModule::partialWarning(is_array($summary ?? null) ? $summary : []);
?>
<div class="yii-debug-main-container default-view">
    <div id="yii-debug-toolbar" class="yii-debug-toolbar yii-debug-toolbar_position_top" style="display: none;">
        <div class="yii-debug-toolbar__bar">
            <div class="yii-debug-toolbar__block yii-debug-toolbar__title">
                <a href="<?= Url::to(['index']) ?>">
                    <img width="29" height="30" alt="" src="<?= \yii\debug\Module::getYiiLogo() ?>">
                </a>
            </div>

            <?php foreach ($panels as $panel): ?>
                <?= $panel->getSummary() ?>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="container-fluid main-container">
        <div class="row">
            <div class="col-md-2">
                <div class="list-group">
                    <?php
                    $classes = ['list-group-item', 'd-flex', 'justify-content-between', 'align-items-center'];
                    foreach ($panels as $id => $panel) {
                        $label = Html::tag('span', Html::encode($panel->getName())) . '<span class="icon"></span>';
                        echo Html::a($label, ['view', 'tag' => $tag, 'panel' => $id], [
                            'class' => $panel === $activePanel ? array_merge($classes, ['active']) : $classes,
                        ]);
                    }
                    ?>
                </div>
            </div>
            <div class="col-md-10">
                <?php
                $statusCode = $summary['statusCode'] ?? null;
                $method = $summary['method'] ?? '';
                if ($statusCode === null) {
                    $statusCode = 200;
                }
                if (($statusCode >= 200 && $statusCode < 300) || ($method == 'COMMAND' && $statusCode == 0)) {
                    $calloutClass = 'callout-success';
                } elseif ($statusCode >= 300 && $statusCode < 400) {
                    $calloutClass = 'callout-info';
                } else {
                    $calloutClass = 'callout-danger';
                }
                ?>
                <div class="callout <?= $calloutClass ?>">
                    <?php
                    echo "\n" . Html::encode($summary['tag'] ?? $tag) . ': ' . Html::encode($summary['method'] ?? '') . ' ' . Html::a(Html::encode($summary['url'] ?? ''),
                            $summary['url'] ?? '#');
                    echo ' at ' . date('Y-m-d h:i:s a', (int) ($summary['time'] ?? time())) . ' by ' . Html::encode((string)($summary['ip'] ?? ''));
                    ?>
                </div>
                <?php if ($partialWarning !== null): ?>
                    <div class="callout callout-warning">
                        <?= Html::encode($partialWarning) ?>
                    </div>
                <?php endif; ?>
                <?= $activePanel ? $activePanel->getDetail() : '' ?>

                <?php if ($httpPayload !== null): ?>
                    <div class="card" style="margin-top: 20px;">
                        <div class="card-header"><strong>HTTP request / response</strong></div>
                        <div class="card-body">
                            <?php foreach (['request', 'response'] as $side): ?>
                                <?php $part = is_array($httpPayload[$side] ?? null) ? $httpPayload[$side] : null; ?>
                                <?php if ($part === null) { continue; } ?>
                                <h5><?= $side === 'request' ? 'Request' : 'Response' ?></h5>
                                <table class="table table-sm">
                                    <?php if (isset($part['method'])): ?>
                                        <tr><th style="width: 150px;">Method</th><td><?= Html::encode((string)$part['method']) ?></td></tr>
                                    <?php endif; ?>
                                    <?php if (isset($part['status'])): ?>
                                        <tr><th style="width: 150px;">Status</th><td><?= Html::encode((string)$part['status']) ?></td></tr>
                                    <?php endif; ?>
                                    <?php if (isset($part['uri'])): ?>
                                        <tr><th>URI</th><td><?= Html::encode((string)$part['uri']) ?></td></tr>
                                    <?php endif; ?>
                                    <?php if (is_array($part['headers'] ?? null) && $part['headers'] !== []): ?>
                                        <tr>
                                            <th>Headers</th>
                                            <td>
                                                <?php foreach ($part['headers'] as $name => $value): ?>
                                                    <div><code><?= Html::encode((string)$name) ?></code>: <?= Html::encode((string)$value) ?></div>
                                                <?php endforeach; ?>
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                    <?php if (is_array($part['redactedHeaders'] ?? null) && $part['redactedHeaders'] !== []): ?>
                                        <tr>
                                            <th>Redacted headers</th>
                                            <td><?= Html::encode(implode(', ', array_map('strval', $part['redactedHeaders']))) ?></td>
                                        </tr>
                                    <?php endif; ?>
                                    <?php if (array_key_exists('body', $part)): ?>
                                        <tr>
                                            <th>Body<?= !empty($part['bodyTruncated']) ? ' (truncated)' : '' ?></th>
                                            <td>
                                                <?php if ($part['body'] === null || $part['body'] === ''): ?>
                                                    <span class="not-set">(empty)</span>
                                                <?php else: ?>
                                                    <pre style="white-space: pre-wrap; word-break: break-all; max-height: 300px; overflow: auto;"><?= Html::encode((string)$part['body']) ?></pre>
                                                <?php endif; ?>
                                                <?php if (!empty($part['bodyBytes'])): ?>
                                                    <small class="text-muted"><?= Html::encode((string)$part['bodyBytes']) ?> bytes</small>
                                                <?php endif; ?>
                                                <?php if (!empty($part['bodySkipped'])): ?>
                                                    <small class="text-muted">skipped: <?= Html::encode((string)$part['bodySkipped']) ?></small>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                </table>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($applicationLogs !== []): ?>
                    <?php
                    $counts = [];
                    foreach ($applicationLogs as $applicationLog) {
                        $counts[$applicationLog->level] = ($counts[$applicationLog->level] ?? 0) + 1;
                    }
                    ?>
                    <div class="card" style="margin-top: 20px;">
                        <div class="card-header">
                            <strong>Application logs</strong>
                            <span class="text-muted">
                                <?php foreach ($counts as $level => $count): ?>
                                    <span class="badge badge-secondary"><?= Html::encode((string)$level) ?>: <?= (int)$count ?></span>
                                <?php endforeach; ?>
                            </span>
                        </div>
                        <div class="card-body" style="max-height: 600px; overflow: auto;">
                            <?php foreach ($applicationLogs as $applicationLog): ?>
                                <div style="border-bottom: 1px solid #eee; padding: 6px 0;">
                                    <div>
                                        <code><?= Html::encode(date('Y-m-d H:i:s', (int)$applicationLog->timestamp)) ?></code>
                                        <span class="badge badge-info"><?= Html::encode($applicationLog->level) ?></span>
                                        <strong><?= Html::encode($applicationLog->channel) ?></strong>
                                        <?= Html::encode($applicationLog->message) ?>
                                    </div>
                                    <?php if ($applicationLog->context !== []): ?>
                                        <details>
                                            <summary>context</summary>
                                            <pre style="white-space: pre-wrap; word-break: break-all;"><?= Html::encode((string)json_encode($applicationLog->context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE)) ?></pre>
                                        </details>
                                    <?php endif; ?>
                                    <?php if ($applicationLog->extra !== []): ?>
                                        <details>
                                            <summary>extra</summary>
                                            <pre style="white-space: pre-wrap; word-break: break-all;"><?= Html::encode((string)json_encode($applicationLog->extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE)) ?></pre>
                                        </details>
                                    <?php endif; ?>
                                    <?php if ($applicationLog->exception !== null): ?>
                                        <details open>
                                            <summary>exception</summary>
                                            <pre style="white-space: pre-wrap; word-break: break-all;"><?= Html::encode((string)json_encode($applicationLog->exception, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE)) ?></pre>
                                        </details>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php elseif ($partialWarning !== null): ?>
                    <div class="callout callout-warning">
                        Application logs unavailable in partial payload.
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<script type="text/javascript">
    if (window.top == window) {
        document.querySelector('#yii-debug-toolbar').style.display = 'block';
    }
</script>
