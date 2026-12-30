<?php
/** @var string $title @var string $current @var string $content @var int $refresh @var bool $isDone */
$menu = ['home' => 'ダッシュボード', 'http' => 'HTTP ログ', 'audit' => '監査ログ', 'orders' => '注文', 'settings' => '設定'];
$parent = ['http_detail' => 'http', 'order' => 'orders'][$current] ?? $current;
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<?php if ($refresh > 0) : ?>
<meta http-equiv="refresh" content="<?= $refresh ?>">
<?php endif ?>
<title><?= $this->e($title) ?> - 証明書 API モック</title>
<link rel="icon" href="data:,">
<style nonce="<?= $this->nonce ?>">
<?php readfile(dirname(__DIR__) . '/admin.css') ?>
</style>
</head>
<body>
<header>
  <a class="brand" href="?">証明書 API モック</a>
  <nav>
<?php foreach ($menu as $page => $label) : ?>
    <a href="<?= $this->url($page) ?>"<?= $page === $parent ? ' aria-current="page"' : '' ?>><?= $label ?></a>
<?php endforeach ?>
  </nav>
</header>
<main>
<h1><?= $this->e($title) ?></h1>
<?php if ($isDone) : ?>
<p class="notice good" role="status">操作を実行しました。</p>
<?php endif ?>
<?= $content ?>
</main>
<footer>時刻のタイムゾーンは <?= $this->e(CERTMOCK_LOCAL_TIMEZONE) ?> です。証明書と契約の期間は、UTC の日付で表示しています。</footer>
<script nonce="<?= $this->nonce ?>">
<?php readfile(dirname(__DIR__) . '/admin.js') ?>
</script>
</body>
</html>
