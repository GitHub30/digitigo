<?php
/**
 * @var array<int,array<string,mixed>> $logs @var array{page:int, pages:int, total:int} $pager
 * @var array<string,string> $filter @var array<int,string> $operations @var int $refresh
 */
$pagerHtml = $this->render('_pager', ['pager' => $pager, 'target' => 'audit', 'params' => $filter + ['refresh' => $refresh ?: '']]);
?>
<p>注文、認証、発行、失効など、状態を変えた操作の記録です。</p>
<form class="filter" method="get" action="?">
<input type="hidden" name="page" value="audit">
<?= $this->render('_select', ['label' => '操作元', 'name' => 'actor', 'selected' => $filter['actor'],
    'options' => ['api' => 'API', 'admin' => '管理画面', 'system' => 'モック（自動処理）']]) ?>
<?= $this->render('_select', ['label' => '操作', 'name' => 'operation', 'selected' => $filter['operation'],
    'options' => array_combine($operations, $operations)]) ?>
<label>注文番号 <input type="text" name="order" inputmode="numeric" size="11" value="<?= $this->e($filter['order']) ?>"></label>
<label>キーワード <input type="search" name="q" placeholder="内容、アカウント名など" value="<?= $this->e($filter['q']) ?>"></label>
<button class="primary">絞り込む</button>
<a href="<?= $this->url('audit') ?>">条件を消す</a>
</form>
<?= $pagerHtml ?>
<?= $this->render('_audit_table', ['logs' => $logs]) ?>
<?= $logs !== [] ? $pagerHtml : '' ?>
