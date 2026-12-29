<?php
/** @var array<int,array<string,mixed>> $logs */
$actors = ['api' => 'API', 'admin' => '管理画面', 'system' => 'モック'];
?>
<?php if ($logs === []) : ?>
<p class="empty">該当するログはありません。</p>
<?php else : ?>
<div class="scroll">
<table class="list">
<thead><tr><th>時刻</th><th>操作元</th><th>操作</th><th>内容</th><th>注文</th><th>HTTP ログ</th></tr></thead>
<tbody>
<?php foreach ($logs as $log) : ?>
<tr>
  <td class="nowrap"><?= $this->timeHtml($log['created_at'], true) ?></td>
  <td><?= $actors[$log['actor']] ?><br><small><?= $this->e($log['actor_name']) ?></small></td>
  <td><code><?= $this->e($log['action']) ?></code></td>
  <td><?= $this->e($log['message']) ?>
<?php foreach ((array) json_decode($log['detail'], true) as $name => $value) : ?>
    <div class="detail"><?= $this->e($name) ?>: <?= $this->e(is_array($value) ? json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $value) ?></div>
<?php endforeach ?>
  </td>
  <td><?= $this->orderHtml($log['order_id']) ?></td>
  <td><?php if ($log['http_log_id'] !== null) : ?><a href="<?= $this->url('http_detail', ['id' => $log['http_log_id']]) ?>">#<?= $log['http_log_id'] ?></a><?php endif ?></td>
</tr>
<?php endforeach ?>
</tbody>
</table>
</div>
<?php endif ?>
