#!/usr/bin/env php
<?php
/*
 * DigiCert CertCentral Services API / Sectigo (trust-provider.com) モックサーバーのエントリーポイント。
 * URL の末尾に /admin を付けると（index.cgi/admin）、管理画面になる。
 *
 * ファイル名も設置場所も自由に変えてよい（index.php, mock.php, dummy.cgi など）。
 * 必要なのは lib/ と同じ階層に置くことだけ。シンボリックリンクでもよい。
 *
 * 管理画面に認証機能はない。外部から届く場所に置く場合は、Web サーバーの設定で制限すること（README.md を参照）。
 */

// mod_php と PHP-FPM は 1 行目の shebang を本文として出力するため、出力バッファごと捨てる。
while (ob_get_level() > 0 && ob_end_clean()) {
}

require __DIR__ . '/lib/bootstrap.php';

CertMock\App::run();
