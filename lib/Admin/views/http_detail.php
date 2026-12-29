<?php
/**
 * @var array<string,mixed> $log @var string|null $previous @var string|null $next
 * @var array<int,array<string,mixed>> $auditLogs
 */
$headers = function (array $headers): string {
    $rows = '';
    foreach ($headers as $name => $value) {
        $rows .= "<tr><th scope=\"row\">{$this->e($name)}</th><td>{$this->e($value)}</td></tr>";
    }
    return "<details><summary>ヘッダー（" . count($headers) . " 件）</summary><table class=\"fields\">$rows</table></details>";
};
$responseType = array_change_key_case($log['response_headers'])['content-type'] ?? '';
?>
<p class="siblings">
<?php if ($next !== null) : ?><a href="<?= $this->url('http_detail', ['id' => $next]) ?>">← 次のログ</a><?php endif ?>
<?php if ($previous !== null) : ?><a href="<?= $this->url('http_detail', ['id' => $previous]) ?>">前のログ →</a><?php endif ?>
</p>
<table class="fields">
  <tr><th scope="row">時刻</th><td><?= $this->timeHtml($log['created_at'], true) ?></td></tr>
  <tr><th scope="row">操作</th><td><?= $this->provider($log['provider']) ?> <code><?= $this->e($log['action']) ?></code></td></tr>
  <tr><th scope="row">結果</th><td><?= $this->resultHtml($log) ?></td></tr>
  <tr><th scope="row">注文</th><td><?= $this->orderHtml($log['order_id']) ?: '—' ?></td></tr>
  <tr><th scope="row">接続元</th><td><?= $this->e($log['remote_addr']) ?></td></tr>
  <tr><th scope="row">所要時間</th><td><?= $log['duration_ms'] === null ? '—' : $log['duration_ms'] . ' ms' ?></td></tr>
</table>

<div class="columns">
<section>
<h2>リクエスト</h2>
<p class="line"><code><b><?= $this->e($log['method']) ?></b> <?= $this->e($log['uri']) ?></code></p>
<?= $headers($log['request_headers']) ?>
<?= $this->bodyHtml(
    $log['request_body'],
    $log['request_headers']['content-type'] ?? '',
    $this->url('download', ['type' => 'request', 'id' => $log['id']])
) ?>
</section>

<section>
<h2>レスポンス</h2>
<?php if ($log['status'] === null) : ?>
<p class="empty">処理の途中で異常終了したため、レスポンスは記録されていません。PHP のエラーログを確認してください。</p>
<?php else : ?>
<p class="line"><code>HTTP <?= $log['status'] ?></code></p>
<?= $headers($log['response_headers']) ?>
<?= $this->bodyHtml($log['response_body'], $responseType, $this->url('download', ['type' => 'response', 'id' => $log['id']])) ?>
<?php endif ?>
</section>
</div>

<section>
<h2>このリクエストで行われた操作</h2>
<?= $this->render('_audit_table', ['logs' => $auditLogs]) ?>
</section>
