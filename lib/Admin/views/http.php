<?php
/**
 * @var array<int,array<string,mixed>> $logs @var array{page:int, pages:int, total:int} $pager
 * @var array<string,string> $filter @var int $refresh
 */
$pagerHtml = $this->render('_pager', ['pager' => $pager, 'target' => 'http', 'params' => $filter + ['refresh' => $refresh ?: '']]);
?>
<form class="filter" method="get" action="?">
<input type="hidden" name="page" value="http">
<?= $this->render('_select', ['label' => 'API', 'name' => 'provider', 'selected' => $filter['provider'],
    'options' => ['sectigo' => 'Sectigo', 'digicert' => 'DigiCert']]) ?>
<?= $this->render('_select', ['label' => '結果', 'name' => 'result', 'selected' => $filter['result'],
    'options' => ['ok' => '成功', 'error' => 'エラー']]) ?>
<label>注文番号 <input type="text" name="order" inputmode="numeric" size="11" value="<?= $this->e($filter['order']) ?>"></label>
<label>キーワード <input type="search" name="q" placeholder="URL、本文、エラーコードなど" value="<?= $this->e($filter['q']) ?>"></label>
<button class="primary">絞り込む</button>
<a href="<?= $this->url('http') ?>">条件を消す</a>
</form>
<?= $pagerHtml ?>
<?= $this->render('_http_table', ['logs' => $logs]) ?>
<?= $logs !== [] ? $pagerHtml : '' ?>
