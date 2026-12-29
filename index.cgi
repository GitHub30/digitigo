#!/usr/bin/env php
<?php
/*
 * DigiCert CertCentral Services API / Sectigo (trust-provider.com) モックサーバーのエントリーポイント。
 *
 * ファイル名も設置場所も自由に変えてよい（index.php, mock.php, dummy.cgi など）。
 * 必要なのは lib/ と同じ階層に置くことだけ。シンボリックリンクでもよい。
 */

// mod_php と PHP-FPM は 1 行目の shebang を本文として出力するため、出力バッファごと捨てる。
while (ob_get_level() > 0 && ob_end_clean()) {
}

require __DIR__ . '/lib/bootstrap.php';

CertMock\App::run();
