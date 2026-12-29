#!/usr/bin/env php
<?php
/*
 * モックサーバーの管理画面。リクエストとレスポンスのログ、監査ログの表示と、審査や失効などの操作を行う。
 *
 * index.cgi と同じく、lib/ と同じ階層にあれば、ファイル名は自由に変えてよい（admin.cgi など）。
 * 認証機能はない。外部から届く場所に置く場合は、Web サーバー側で接続元の制限や Basic 認証をかけること。
 */

// mod_php と PHP-FPM は 1 行目の shebang を本文として出力するため、出力バッファごと捨てる。
while (ob_get_level() > 0 && ob_end_clean()) {
}

require __DIR__ . '/lib/bootstrap.php';

CertMock\Admin\App::run();
