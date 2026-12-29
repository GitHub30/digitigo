<?php
/**
 * @var array<string,mixed> $order @var array<int,array<string,mixed>> $certificates 新しい順
 * @var array<string,mixed> $latest @var array<int,array<string,mixed>> $dcv @var int|null $renewedBy
 * @var array<string,mixed>|null $organization @var array<int,array<string,mixed>> $requests
 * @var array<int,array<string,mixed>> $httpLogs @var array<int,array<string,mixed>> $auditLogs
 */
$isDigicert = $order['provider'] === 'digicert';
$isOpen = in_array($latest['status'], \CertMock\Orders::OPEN, true);
$requestTypes = ['new_request' => '新規注文', 'reissue' => '再発行', 'revoke' => '失効'];
$pendingRequests = array_filter($requests, static fn (array $request): bool => $request['status'] === 'pending');
$approvedDomains = count(array_filter($dcv, static fn (array $row): bool => $row['status'] === 'approved'));
$isValidated = $approvedDomains === count($dcv) && $order['org_status'] !== 'pending';
?>
<table class="fields">
  <tr><th scope="row">状態</th><td><?= $this->statusHtml($order['status']) ?></td></tr>
  <tr><th scope="row">API</th><td><?= $this->provider($order['provider']) ?>（<?= $this->e($order['account']) ?>）</td></tr>
  <tr><th scope="row">製品</th><td><?= strtoupper($order['validation']) ?> / <?= $this->e($order['product_name']) ?> <code><?= $this->e($order['product']) ?></code></td></tr>
<?php if ($organization !== null) : ?>
  <tr><th scope="row">組織</th><td><?= $this->e($organization['name']) ?>（ID: <?= $organization['id'] ?>）</td></tr>
<?php endif ?>
  <tr><th scope="row">受付日時</th><td><?= $this->timeHtml($order['created_at']) ?></td></tr>
  <tr><th scope="row">契約期間</th><td><?= $order['term_start'] === null
      ? "{$order['term_days']} 日（発行時に確定）"
      : $this->date($order['term_start']) . ' 〜 ' . $this->date($order['term_end']) ?></td></tr>
  <tr><th scope="row">料金</th><td><?= $this->e($order['price']) ?>（架空の値）</td></tr>
<?php if ((string) $order['external_number'] !== '') : ?>
  <tr><th scope="row">利用者側の番号</th><td><code><?= $this->e($order['external_number']) ?></code></td></tr>
<?php endif ?>
<?php if ($order['renewal_of'] !== null) : ?>
  <tr><th scope="row">更新元の注文</th><td><?= $this->orderHtml($order['renewal_of']) ?></td></tr>
<?php endif ?>
<?php if ($renewedBy !== null) : ?>
  <tr><th scope="row">更新後の注文</th><td><?= $this->orderHtml($renewedBy) ?></td></tr>
<?php endif ?>
</table>
<?php if (in_array($order['status'], ['issued', 'expired'], true)) : ?>
<div class="actions">
<?php if ($order['status'] === 'issued') : ?>
<?= $this->action('expire', '期限切れにする', ['id' => $order['id']], '', '契約期間を終わらせ、注文を期限切れにします。元には戻せません。よろしいですか？') ?>
<?php endif ?>
<?php if ($isDigicert) : ?>
<?= $this->action('revoke_order', '注文全体を失効する', ['id' => $order['id']], 'danger', 'この注文の証明書をすべて失効します。元には戻せません。よろしいですか？') ?>
<?php endif ?>
</div>
<?php endif ?>

<?php if ($isOpen || $pendingRequests !== []) : ?>
<section>
<h2><?= $isOpen ? '発行までの手続き' : '承認待ちのリクエスト' ?></h2>
<table class="steps">
<?php foreach ($pendingRequests as $request) : ?>
  <tr>
    <th scope="row"><?= $requestTypes[$request['type']] ?>の承認</th>
    <td><?= $this->stepHtml('pending') ?></td>
    <td>
      <?= $this->action('approve_request', '承認する', ['id' => $request['id']], 'primary') ?>
      <?= $this->action('reject_request', '却下する', ['id' => $request['id']], 'danger', '', '却下の理由（任意）') ?>
    </td>
  </tr>
<?php endforeach ?>
<?php if ($isOpen && $order['org_status'] !== 'none') : ?>
  <tr>
    <th scope="row"><?= $order['validation'] === 'ev' ? 'EV 審査' : '組織認証' ?></th>
    <td><?= $this->stepHtml($order['org_status'] === 'pending' ? $latest['status'] === 'pending' ? 'pending' : 'waiting' : 'approved') ?></td>
    <td><?= $latest['status'] === 'pending' && $order['org_status'] === 'pending'
        ? $this->action('approve_organization', '完了にする', ['id' => $order['id']]) : '' ?></td>
  </tr>
<?php endif ?>
<?php if ($isOpen) : ?>
  <tr>
    <th scope="row">ドメイン認証</th>
    <td><?= $this->stepHtml($approvedDomains < count($dcv) ? $latest['status'] === 'pending' ? 'pending' : 'waiting' : 'approved') ?></td>
    <td><?= count($dcv) ?> 件中 <?= $approvedDomains ?> 件完了</td>
  </tr>
<?php endif ?>
</table>
<?php if ($isOpen) : ?>
<p>
<?php if ($latest['status'] === 'needs_approval') : ?>
承認されると、審査が始まります。
<?php elseif ($latest['auto_issue_at'] !== null) : ?>
<?= $this->timeHtml($latest['auto_issue_at']) ?>（あと <?= max(0, $latest['auto_issue_at'] - time()) ?> 秒）を過ぎると、<?= $isValidated ? '' : '残りの手続きを完了したものとして' ?>自動で発行します。
<?php else : ?>
下のボタンを押すと発行します。<?= $isValidated ? '' : '残りの認証を 1 つずつ完了にした場合も、すべて済んだ時点で発行します。' ?>
<?php endif ?>
</p>
<div class="actions">
  <?= $this->action('issue', 'すべて完了にして発行する', ['id' => $latest['id']], $latest['status'] === 'pending' ? 'primary' : '') ?>
<?php if ($latest['status'] === 'pending') : ?>
  <?= $this->action('reject', '審査で却下する', ['id' => $latest['id']], 'danger', '', '却下の理由（任意）') ?>
<?php if ($isDigicert) : ?>
  <?= $this->action('cancel', 'キャンセルする', ['id' => $latest['id']], 'danger', '', 'キャンセルの理由（任意）') ?>
<?php endif ?>
<?php endif ?>
</div>
<?php endif ?>
</section>
<?php endif ?>

<section>
<h2>ドメイン認証</h2>
<div class="scroll">
<table class="list">
<thead><tr><th>ドメイン名</th><th>方法</th><th>認証局が確認する内容</th><th>状態</th></tr></thead>
<tbody>
<?php foreach ($dcv as $row) : ?>
<tr>
  <td><?= $this->e($row['dns_name']) ?></td>
  <td><code><?= $this->e($row['method']) ?></code></td>
  <td>
<?php foreach ($row['expected'] as $name => $value) : ?>
    <div class="expected"><span><?= $name ?></span> <code class="pre"><?= $this->e($value) ?></code></div>
<?php endforeach ?>
<?php if ($row['token_expires_at'] !== null) : ?>
    <div class="detail">値の有効期限: <?= $this->timeHtml($row['token_expires_at']) ?></div>
<?php endif ?>
  </td>
  <td><?= $this->stepHtml($row['status']) ?>
<?php if ($latest['status'] === 'pending' && $row['status'] !== 'approved') : ?>
    <?= $this->action('approve_domain', '完了にする', ['id' => $row['id']]) ?>
<?php endif ?>
  </td>
</tr>
<?php endforeach ?>
</tbody>
</table>
</div>
</section>

<section>
<h2>証明書</h2>
<?php foreach ($certificates as $certificate) : ?>
<article>
<h3>
  <?= $certificate['id'] ?> <?= $this->statusHtml($certificate['status']) ?>
  <small><?= $certificate['kind'] === 'new' ? '新規' : "再発行 {$certificate['sequence']} 回目" ?></small>
</h3>
<table class="fields">
  <tr><th scope="row">コモンネーム</th><td><?= $this->e($certificate['common_name']) ?: '（なし）' ?></td></tr>
  <tr><th scope="row">SAN</th><td><?= $this->e(implode(', ', $certificate['dns_names'])) ?></td></tr>
<?php if ($certificate['subject'] !== []) : ?>
  <tr><th scope="row">組織情報</th><td><?= $this->e(implode(', ', array_map(
      static fn (string $name, string $value): string => "$name=$value",
      array_keys($certificate['subject']),
      $certificate['subject']
  ))) ?></td></tr>
<?php endif ?>
<?php if ($certificate['pem'] !== null) : ?>
  <tr><th scope="row">有効期間</th><td><?= $this->date($certificate['valid_from']) ?> 〜 <?= $this->date($certificate['valid_till']) ?></td></tr>
  <tr><th scope="row">シリアル番号</th><td><code><?= $this->e($certificate['serial']) ?></code></td></tr>
  <tr><th scope="row">拇印（SHA-1）</th><td><code><?= $this->e($certificate['thumbprint']) ?></code></td></tr>
  <tr><th scope="row">発行日時</th><td><?= $this->timeHtml($certificate['issued_at']) ?></td></tr>
<?php endif ?>
  <tr><th scope="row">鍵と署名</th><td><?= $certificate['key_size'] ?> ビット、<?= $this->e(strtoupper($certificate['signature_hash'])) ?></td></tr>
<?php if ($certificate['closed_at'] !== null) : ?>
  <tr><th scope="row">終了</th><td><?= $this->timeHtml($certificate['closed_at']) ?><?= $certificate['close_reason'] !== '' ? "（{$this->e($certificate['close_reason'])}）" : '' ?></td></tr>
<?php endif ?>
</table>
<div class="actions">
<?php if ($certificate['pem'] !== null) : ?>
  <a href="<?= $this->url('download', ['type' => 'certificate', 'id' => $certificate['id']]) ?>">証明書（PEM）</a>
  <a href="<?= $this->url('download', ['type' => 'chain', 'id' => $certificate['id']]) ?>">中間・ルート証明書付き（PEM）</a>
<?php endif ?>
  <a href="<?= $this->url('download', ['type' => 'csr', 'id' => $certificate['id']]) ?>">CSR</a>
<?php if ($certificate['status'] === 'issued') : ?>
  <?= $this->action('revoke', '失効する', ['id' => $certificate['id']], 'danger', 'この証明書を失効します。元には戻せません。よろしいですか？', '失効の理由（任意）') ?>
<?php endif ?>
</div>
</article>
<?php endforeach ?>
</section>

<?php if ($requests !== []) : ?>
<section>
<h2>承認リクエスト</h2>
<div class="scroll">
<table class="list">
<thead><tr><th>リクエスト ID</th><th>種別</th><th>状態</th><th>受付</th><th>処理</th><th>コメント</th></tr></thead>
<tbody>
<?php foreach ($requests as $request) : ?>
<tr>
  <td><?= $request['id'] ?></td>
  <td><?= $requestTypes[$request['type']] ?></td>
  <td><?= $this->stepHtml($request['status']) ?></td>
  <td class="nowrap"><?= $this->timeHtml($request['created_at']) ?></td>
  <td class="nowrap"><?= $this->timeHtml($request['processed_at']) ?></td>
  <td><?= $this->e($request['comments']) ?><?= $request['processor_comment'] !== '' ? "<div class=\"detail\">承認者: {$this->e($request['processor_comment'])}</div>" : '' ?></td>
</tr>
<?php endforeach ?>
</tbody>
</table>
</div>
</section>
<?php endif ?>

<section>
<h2>HTTP ログ</h2>
<?= $this->render('_http_table', ['logs' => $httpLogs]) ?>
<p><a href="<?= $this->url('http', ['order' => $order['id']]) ?>">この注文の HTTP ログをすべて見る</a></p>
</section>

<section>
<h2>監査ログ</h2>
<?= $this->render('_audit_table', ['logs' => $auditLogs]) ?>
<p><a href="<?= $this->url('audit', ['order' => $order['id']]) ?>">この注文の監査ログをすべて見る</a></p>
</section>

<details>
<summary>注文時のパラメーター</summary>
<?= $this->jsonHtml(['order' => $order['params'], 'certificate' => $latest['params']]) ?>
</details>
