#!/usr/bin/env php
<?php
/*
 * DigiCert CertCentral Services API / Sectigo (trust-provider.com) モックサーバーのエントリーポイント。
 * URL の末尾に /admin を付けると（index.cgi/admin）、管理画面になる。
 *
 * ファイル名も設置場所も自由に変えてよい（index.php, mock.php, dummy.cgi など）。
 * ただし lib/ と同じ階層に置くこと。1 つのファイルだけで設置するときは、build/index.cgi を使う。
 *
 * 管理画面に認証はない。関係者だけが接続できる場所に置くこと。
 */

// mod_php と PHP-FPM は 1 行目の shebang を本文として出力するため、出力バッファごと捨てる。
while (ob_get_level() > 0 && ob_end_clean()) {
}

require __DIR__ . '/lib/bootstrap.php';

CertMock\App::run();
