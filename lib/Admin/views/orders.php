<?php
/**
 * @var array<int,array<string,mixed>> $orders @var array{page:int, pages:int, total:int} $pager
 * @var array<string,string> $filter
 */
$pagerHtml = $this->render('_pager', ['pager' => $pager, 'target' => 'orders', 'params' => $filter]);
?>
<form class="filter" method="get" action="?">
<input type="hidden" name="page" value="orders">
<?= $this->render('_select', ['label' => 'API', 'name' => 'provider', 'selected' => $filter['provider'],
    'options' => ['sectigo' => 'Sectigo', 'digicert' => 'DigiCert']]) ?>
<?= $this->render('_select', ['label' => '認証種別', 'name' => 'validation', 'selected' => $filter['validation'],
    'options' => ['dv' => 'DV', 'ov' => 'OV', 'ev' => 'EV']]) ?>
<?= $this->render('_select', ['label' => '状態', 'name' => 'status', 'selected' => $filter['status'], 'options' => $this->statuses()]) ?>
<label>キーワード <input type="search" name="q" placeholder="注文番号、ドメイン名など" value="<?= $this->e($filter['q']) ?>"></label>
<button class="primary">絞り込む</button>
<a href="<?= $this->url('orders') ?>">条件を消す</a>
</form>
<?= $pagerHtml ?>
<?php if ($orders === []) : ?>
<p class="empty">該当する注文はありません。</p>
<?php else : ?>
<div class="scroll">
<table class="list">
<thead><tr><th>注文番号</th><th>API</th><th>種別</th><th>製品</th><th>ドメイン名</th><th>状態</th><th>証明書の期限</th><th>受付日時</th></tr></thead>
<tbody>
<?php foreach ($orders as $order) : ?>
<?php $others = count($order['dns_names']) - 1 ?>
<tr>
  <td><?= $this->orderHtml($order['id']) ?></td>
  <td><?= $this->provider($order['provider']) ?></td>
  <td><?= strtoupper($order['validation']) ?></td>
  <td><?= $this->e($order['product_name']) ?></td>
  <td><?= $this->e($order['common_name'] !== '' ? $order['common_name'] : $order['dns_names'][0] ?? '') ?><?= $others > 0 ? " <small>他 {$others} 件</small>" : '' ?></td>
  <td><?= $this->statusHtml($order['status']) ?></td>
  <td class="nowrap"><?= $this->date($order['valid_till']) ?></td>
  <td class="nowrap"><?= $this->timeHtml($order['created_at']) ?></td>
</tr>
<?php endforeach ?>
</tbody>
</table>
</div>
<?= $pagerHtml ?>
<?php endif ?>
