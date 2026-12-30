<?php
/**
 * @var string $baseUrl @var array<string,int> $counts @var string $dataFile @var bool $isTemporary
 * @var array<int,array<string,mixed>> $httpLogs @var array<int,array<string,mixed>> $auditLogs
 */
?>
<?php if ($isTemporary) : ?>
<p class="notice wait">data/ に書き込めないため、一時ディレクトリに保存しています（<code><?= $this->e($dataFile) ?></code>）。サーバーの再起動などで消えることがあります。Web サーバーの実行ユーザーが書き込める <code><?= $this->e(CERTMOCK_DIR . '/data') ?></code> を用意してください。</p>
<?php endif ?>

<section>
<h2>接続先</h2>
<p>クライアントに設定している次の URL を、どちらも下のモックの URL に置き換えてください。</p>
<ul>
  <li>DigiCert: <code>https://www.digicert.com/services/v2</code></li>
  <li>Sectigo: <code>https://secure.trust-provider.com/products</code></li>
</ul>
<p class="copyable"><?= $this->copyHtml($baseUrl) ?></p>
</section>

<section>
<h2>注文の状況</h2>
<?php if ($counts === []) : ?>
<p class="empty">注文はまだありません。</p>
<?php else : ?>
<ul class="counts">
<?php foreach (array_intersect_key($this->statuses(), $counts) as $status => $label) : ?>
  <li><a href="<?= $this->url('orders', ['status' => $status]) ?>"><?= $this->statusHtml($status) ?> <strong><?= $counts[$status] ?></strong> 件</a></li>
<?php endforeach ?>
</ul>
<?php endif ?>
</section>

<section>
<h2>最近の HTTP ログ</h2>
<?= $this->render('_http_table', ['logs' => $httpLogs]) ?>
<p><a href="<?= $this->url('http') ?>">HTTP ログをすべて見る</a></p>
</section>

<section>
<h2>最近の監査ログ</h2>
<?= $this->render('_audit_table', ['logs' => $auditLogs]) ?>
<p><a href="<?= $this->url('audit') ?>">監査ログをすべて見る</a></p>
</section>
