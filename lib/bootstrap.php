<?php
/*
 * オートローダーと実行環境の確認。
 * 古い PHP でもエラーを読める形で返せるよう、このファイルだけは古い文法で書く。
 */

error_reporting(E_ALL);
ini_set('display_errors', '0'); // 警告が API の応答本文に混ざるのを防ぐ
ini_set('log_errors', '1');
ini_set('html_errors', '0');

$certMockProblems = array();
if (PHP_VERSION_ID < 70400) {
    $certMockProblems[] = 'PHP 7.4 or later is required (running ' . PHP_VERSION . ').';
}
foreach (array('json', 'openssl', 'pdo_sqlite') as $certMockExtension) {
    if (!extension_loaded($certMockExtension)) {
        $certMockProblems[] = 'PHP extension "' . $certMockExtension . '" is not loaded.';
    }
}
if (headers_sent()) { // 出力バッファーが無効で、1 行目の shebang がすでに送られている
    $certMockProblems[] = 'The first line (#!/usr/bin/env php) was sent as output. Delete that line, or set output_buffering = 4096 in php.ini.';
}
if ($certMockProblems) {
    $certMockMessage = "Mock server cannot start:\n- " . implode("\n- ", $certMockProblems) . "\n";
    if (PHP_SAPI === 'cli') {
        echo "Status: 500 Internal Server Error\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n";
    } elseif (!headers_sent()) {
        header('Content-Type: text/plain; charset=UTF-8', true, 500);
    }
    echo $certMockMessage;
    exit(1);
}
unset($certMockProblems, $certMockExtension);

// モックの設置場所。データはこの下の data/ に保存する。build/index.cgi では、先に定義してある。
if (!defined('CERTMOCK_DIR')) {
    define('CERTMOCK_DIR', dirname(__DIR__));
}

// 時刻はすべて UTC で扱い、管理画面の表示だけ現地時刻に直す。
define('CERTMOCK_LOCAL_TIMEZONE', ini_get('date.timezone') ? date_default_timezone_get() : 'Asia/Tokyo');
date_default_timezone_set('UTC');

spl_autoload_register(function ($class) {
    if (strncmp($class, 'CertMock\\', 9) === 0) {
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, 9)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
