<?php /** @var array<int,array<string,mixed>> $logs */ ?>
<?php if ($logs === []) : ?>
<p class="empty">該当するログはありません。</p>
<?php else : ?>
<div class="scroll">
<table class="list">
<thead><tr><th>時刻</th><th>API</th><th>操作</th><th>リクエスト</th><th>結果</th><th>注文</th><th class="number">所要時間</th></tr></thead>
<tbody>
<?php foreach ($logs as $log) : ?>
<tr>
  <td class="nowrap"><a href="<?= $this->url('http_detail', ['id' => $log['id']]) ?>"><?= $this->timeHtml($log['created_at'], true) ?></a></td>
  <td><?= $this->provider($log['provider']) ?></td>
  <td><code><?= $this->e($log['action']) ?></code></td>
  <td class="uri"><code title="<?= $this->e($log['uri']) ?>"><b><?= $this->e($log['method']) ?></b> <?= str_replace('/', '/<wbr>', $this->e($log['uri'])) ?></code></td>
  <td><?= $this->resultHtml($log) ?></td>
  <td><?= $this->orderHtml($log['order_id']) ?></td>
  <td class="number"><?= $log['duration_ms'] === null ? '—' : $log['duration_ms'] . ' ms' ?></td>
</tr>
<?php endforeach ?>
</tbody>
</table>
</div>
<?php endif ?>
