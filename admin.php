<?php
/*
 * モックサーバーの管理画面。リクエストとレスポンスのログ、監査ログの表示と、審査や失効などの操作を行う。
 *
 * 認証機能はない。外部から届く場所に置く場合は、Web サーバー側で接続元の制限や Basic 認証をかけること。
 */

require __DIR__ . '/lib/bootstrap.php';

CertMock\Admin\App::run();
