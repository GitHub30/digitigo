<?php
declare(strict_types=1);

$singleFile = dirname(__DIR__) . '/build/index.cgi';

return [
    'build/index.cgi は、今の lib/ から作ったものと同じ' => function () use ($singleFile): void {
        $file = (string) tempnam(sys_get_temp_dir(), 'build');
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/build.php', $file], [1 => ['pipe', 'w']], $pipes);
        $output = (string) stream_get_contents($pipes[1]);
        $exitCode = proc_close($process);
        $isCurrent = file_get_contents($file) === file_get_contents($singleFile);
        unlink($file);
        same(0, $exitCode, $output);
        check($isCurrent, 'build/index.cgi が古くなっています。php build.php で作り直してください');
        check(DIRECTORY_SEPARATOR === '\\' || is_executable($singleFile), 'build/index.cgi に実行権限がありません');
    },

    'build/index.cgi は、置くだけで動く' => function () use ($singleFile): void {
        $server = new Server($singleFile, 'index.cgi'); // php -S 127.0.0.1:8080 index.cgi
        $mock = new Mock("{$server->url}/index.cgi");
        $order = $mock->sectigoOrder(['product' => 488, 'csr' => csr('single.example.com')]);
        contains('発行済み', $mock->press('issue', $order));
        $reply = $mock->sectigo('download/CollectSSL', ['orderNumber' => $order, 'queryType' => 1]);
        verify(array_reverse(pems($reply->body)), ['single.example.com', 'www.single.example.com']);

        same(['.', '..', '.gitignore', '.ht.mock.sqlite', '.htaccess'], scandir($server->path('/data')));
        lacks('一時ディレクトリ', $mock->admin()->body);
        same(404, $mock->send('GET', "{$server->url}/data/.ht.mock.sqlite")->status);

        // どの URL でも、同じモックにつながる。ファイル名はなくてもよい
        foreach ([$server->url, "{$server->url}/any/where/mock.php"] as $url) {
            $other = new Mock($url);
            same(200, $other->digicert('GET', 'services/v2/order/certificate')->status, $url);
            contains(">$url</code>", $other->admin()->body);
            same('発行済み', $other->status($order), $url);
        }
        same('', $server->errors());
    },

    'data/ を作れない場所では、一時ディレクトリに保存して警告する' => function () use ($singleFile): void {
        $server = new Server($singleFile);
        $files = [];
        foreach (['/blocked', '/also/blocked'] as $directory) {
            $server->write("$directory/data", '同じ名前のファイルがあるので、ディレクトリを作れない');
            $server->install($directory);
            $page = (new Mock("{$server->url}$directory/index.cgi"))->admin()->body;
            check(preg_match('#一時ディレクトリに保存しています（<code>([^<]+)</code>）#', $page, $m) === 1, '警告がありません');
            contains('<code>' . $server->path("$directory/data") . '</code> を用意してください', $page);
            check(is_file($m[1]), "{$m[1]} がありません");
            unlink($m[1]);
            rmdir(dirname($m[1]));
            $files[] = $m[1];
        }
        check($files[0] !== $files[1], '設置場所が違うのに、同じデータを使っています');
        same('', $server->errors());
    },

    '利用者が用意した data/ を使う' => function () use ($singleFile): void {
        $server = new Server($singleFile);
        mkdir($server->path('/empty/data'), 0700, true);
        $server->write('/shared/data/photo.txt', 'x');
        foreach (['/empty', '/shared'] as $directory) {
            $server->install($directory);
            same(200, (new Mock("{$server->url}$directory/index.cgi"))->admin()->status);
        }
        same(['.', '..', '.gitignore', '.ht.mock.sqlite', '.htaccess'], scandir($server->path('/empty/data')));
        // ほかの用途にも使われているディレクトリの公開設定は変えない
        same(['.', '..', '.ht.mock.sqlite', 'photo.txt'], scandir($server->path('/shared/data')));
        same('', $server->errors());
    },
];
