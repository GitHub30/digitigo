<?php
/*
 * モックサーバーの結合テスト。
 *
 *   php tests/run.php
 *       一時ディレクトリに複製したモックを、PHP の内蔵サーバーで動かしてテストする
 *   php tests/run.php build/index.cgi
 *       同じテストを、1 つのファイルにまとめた build/index.cgi に対して実行する
 *   php tests/run.php <URL>
 *       動作中のモックをテストする。例: http://localhost/foo/bar/index.cgi
 *       設定を初期値に戻し、テスト用の注文を追加するので、専用の環境で実行すること
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (error_reporting() & $severity) { // @ で抑制されたものは無視する
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
    return false;
});

require __DIR__ . '/support.php';

$target = $argv[1] ?? '';
$server = preg_match('#^https?://#i', $target) === 1 ? null : new Server($target);
$mock = new Mock($server !== null ? $server->url . '/foo/bar/index.cgi' : $target);

$tests = [];
foreach (array_merge(['routing', 'sectigo', 'digicert', 'admin'], $server !== null ? ['build'] : []) as $group) {
    foreach (require __DIR__ . "/$group.php" as $name => $test) {
        $tests["$group: $name"] = $test;
    }
}

$errors = static fn (): string => $server === null ? '' : $server->errors();
$passed = $failures = $skipped = 0;
$startedAt = microtime(true);
foreach ($tests as $name => $test) {
    try {
        $mock->settings();
        $test($mock, $server);
        same('', $errors(), 'サーバーで PHP の警告やエラーが発生しました');
        $passed++;
        echo "OK  $name\n";
    } catch (Skipped $e) {
        $skipped++;
        echo "--  {$name}（省略: {$e->getMessage()}）\n";
    } catch (Throwable $e) {
        $failures++;
        $message = rtrim("{$e->getMessage()}\n{$errors()}"); // 失敗の原因は、サーバーのエラーに表れていることが多い
        echo "NG  $name\n      ", str_replace("\n", "\n      ", $message), "\n";
        foreach (array_merge([['file' => $e->getFile(), 'line' => $e->getLine()]], $e->getTrace()) as $frame) {
            if (isset($frame['file'], $frame['line']) && !in_array(basename($frame['file']), ['run.php', 'support.php'], true)) {
                echo '      ', basename($frame['file']), ':', $frame['line'], "\n";
            }
        }
    }
}
if ($server === null) {
    $mock->settings();
}
printf("\n成功 %d 件、失敗 %d 件、省略 %d 件（%.1f 秒）\n", $passed, $failures, $skipped, microtime(true) - $startedAt);
exit($failures > 0 ? 1 : 0);
