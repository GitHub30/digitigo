<?php /** @var array{page:int, pages:int, total:int} $pager @var string $target @var array<string,mixed> $params */ ?>
<div class="pager">
  <span><?= number_format($pager['total']) ?> 件</span>
<?php if ($pager['pages'] > 1) : ?>
<?php if ($pager['page'] > 1) : ?>
  <a href="<?= $this->url($target, ['p' => $pager['page'] - 1] + $params) ?>">← 新しい</a>
<?php endif ?>
  <span><?= $pager['page'] ?> / <?= $pager['pages'] ?> ページ</span>
<?php if ($pager['page'] < $pager['pages']) : ?>
  <a href="<?= $this->url($target, ['p' => $pager['page'] + 1] + $params) ?>">古い →</a>
<?php endif ?>
<?php endif ?>
<?php if (array_key_exists('refresh', $params)) : ?>
  <a class="refresh" href="<?= $this->url($target, ['refresh' => $params['refresh'] ? '' : 5] + $params) ?>"><?= $params['refresh'] ? '自動更新を止める' : '5 秒ごとに自動更新' ?></a>
<?php endif ?>
</div>
