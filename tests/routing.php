<?php
declare(strict_types=1);

return [
    'ファイル名と設置場所を変えても動く' => function (Mock $mock, ?Server $server): void {
        if ($server === null) {
            throw new Skipped('動作中のサーバーにはファイルを追加しない');
        }
        foreach ([$server->url, "{$server->url}/foo/bar"] as $directory) {
            foreach (['index.cgi', 'index.php', 'mock.php', 'dummy.cgi'] as $file) {
                $renamed = new Mock("$directory/$file");
                $reply = $renamed->sectigo('!GetDCVEmailAddressList', ['domainName' => 'www.example.com']);
                same('0', $reply->lines()[0], $renamed->url);
                same(200, $renamed->digicert('GET', 'order/certificate')->status, $renamed->url);
                $help = $renamed->send('GET', $renamed->url)->body;
                contains("{$renamed->url}/!AutoApplySSL\n", $help);
                contains("{$renamed->url}/admin\n", $help);
                contains(">{$renamed->url}</code>", $renamed->admin()->body);
                $order = $renamed->sectigoOrder(['product' => 488, 'csr' => csr('renamed.example.com')]);
                contains('発行済み', $renamed->press('issue', $order));
            }
        }
    },

    '管理画面は、決まった URL でだけ開く' => function (Mock $mock, ?Server $server): void {
        foreach ([$mock->adminUrl, "{$mock->adminUrl}/", "{$mock->adminUrl}/?page=orders"] as $url) {
            $page = $mock->send('GET', $url);
            same([200, '<!DOCTYPE html>'], [$page->status, $page->lines()[0]], $url);
        }
        // Web サーバーの設定で /admin への接続を制限しても、書き方を変えてすり抜けられないようにする
        $paths = ['/services/v2/admin', '/products/admin', '/admin/orders', '/ADMIN'];
        if ($server !== null) { // Web サーバーによっては、モックに渡す前にパスを整える
            array_push($paths, '//admin', '/admin//', '/admin%0A', '/%2561dmin');
        }
        foreach ($paths as $path) {
            $reply = $mock->send('GET', $mock->url . $path, '', ['X-DC-DEVKEY: x']);
            same([404, 'application/json'], [$reply->status, $reply->headers['content-type']], $path);
        }
        if ($server !== null) {
            // 「#」から後ろは、Web サーバーが調べる URL には含まれない
            $reply = $server->cgi('GET', '', '', '', ['REQUEST_URI' => '/foo/bar/index.cgi#.cgi/admin']);
            same('text/plain; charset=UTF-8', $reply->headers['content-type']);
            // スクリプトの位置が分からず、URL だけからパスを割り出す場合
            foreach (['/admin' => 200, '/admin%0A' => 404] as $path => $status) {
                $reply = $server->cgi('GET', '', '', '', ['SCRIPT_NAME' => '', 'REQUEST_URI' => "/foo/bar/index.cgi$path"]);
                same($status, $reply->status, $path);
            }
        }
    },

    '管理画面を開いても、HTTP ログには残らない' => function (Mock $mock): void {
        $latest = static function () use ($mock): string {
            preg_match('/page=http_detail&amp;id=(\d+)/', $mock->admin(['page' => 'http'])->body, $m);
            return $m[1];
        };
        $mock->digicert('GET', 'product');
        $id = $latest();
        same(400, $mock->adminPost('no_such_action')->status);
        same($id, $latest());
    },

    '途中に lib や data という名前のディレクトリがあっても動く' => function (Mock $mock, ?Server $server): void {
        if ($server === null) {
            throw new Skipped('動作中のサーバーにはファイルを追加しない');
        }
        foreach (['/apps/tests/mock', '/apps/data/lib', '/apps/.sandbox'] as $directory) {
            $server->install($directory);
            $installed = new Mock("{$server->url}$directory/index.cgi");
            same(200, $installed->digicert('GET', 'order/certificate')->status, $installed->url);
            same(200, $installed->admin()->status, $installed->adminUrl);
            foreach (['data/.ht.mock.sqlite', 'lib/schema.sql', 'lib/Admin/views/home.php'] as $file) {
                same(404, $installed->send('GET', "{$server->url}$directory/$file")->status, "$directory/$file");
            }
        }
    },

    'CGI として起動しても動く' => function (Mock $mock, ?Server $server): void {
        if ($server === null) {
            throw new Skipped('動作中のサーバーのファイルは直接実行できない');
        }
        $reply = $server->cgi('POST', '/!AutoApplySSL', 'application/x-www-form-urlencoded', http_build_query(
            ['product' => 488, 'csr' => csr('cgi.example.com')] + Mock::LOGIN + Mock::sectigoDefaults()
        ));
        same([200, 'text/plain; charset=UTF-8', '0'], [$reply->status, $reply->headers['content-type'], $reply->lines()[0]]);
        same('審査中', $mock->status($reply->lines()[1]));
        $server->cgi('GET', '/order/certificate/1')->isError(404, 'not_found|order');
        contains(">http://localhost/foo/bar/index.cgi</code>", $server->cgi('GET', '/admin')->body);
    },

    '1 行目が応答に出てしまう環境では、直し方を示す' => function (Mock $mock, ?Server $server): void {
        if ($server === null) {
            throw new Skipped('動作中のサーバーの設定は変えない');
        }
        // 出力バッファーが無効な mod_php や PHP-FPM と同じように、1 行目が先に送られた状態にする
        $server->write('/foo/bar/unbuffered.php', <<<'PHP'
            <?php
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            echo "#!/usr/bin/env php\n";
            require __DIR__ . '/index.cgi';
            PHP);
        $reply = $mock->send('GET', "{$server->url}/foo/bar/unbuffered.php");
        contains("Mock server cannot start:\n- The first line", $reply->body);
    },

    '以前の版で作ったデータベースを、そのまま使う' => function (Mock $mock, ?Server $server): void {
        if ($server === null) {
            throw new Skipped('動作中のサーバーのファイルは変えない');
        }
        $server->install('/old');
        $old = new Mock("{$server->url}/old/index.cgi");
        $order = $old->sectigoOrder(['product' => 488, 'csr' => csr('old.example.com')]);
        rename($server->path('/old/data/.ht.mock.sqlite'), $server->path('/old/data/mock.sqlite'));
        same('審査中', $old->status($order));
        check(!is_file($server->path('/old/data/.ht.mock.sqlite')), '新しいデータベースが作られました');
    },

    'プロキシを通しても、外から見える URL を表示する' => function (Mock $mock): void {
        $url = 'https://mock.example.com' . parse_url($mock->url, PHP_URL_PATH);
        $headers = ['Host: localhost:8080', 'X-Forwarded-Host: mock.example.com, proxy.example.net', 'X-Forwarded-Proto: https, http'];
        contains(">$url</code>", $mock->send('GET', $mock->adminUrl, '', $headers)->body);
        contains("$url/admin\n", $mock->send('GET', $mock->url, '', $headers)->body);
    },

    '本物のベースパスが付いていても受け付ける' => function (Mock $mock): void {
        same(200, $mock->digicert('GET', 'services/v2/order/certificate')->status);
        $reply = $mock->sectigo('products/!GetDCVEmailAddressList', ['domainName' => 'example.com']);
        same('0', $reply->lines()[0]);
    },

    '符号化した URL でも受け付ける' => function (Mock $mock): void {
        same(200, $mock->digicert('GET', '%6Frder/certificate')->status);
        same('0', $mock->sectigo('%21GetDCVEmailAddressList', ['domainName' => 'example.com'])->lines()[0]);
    },

    '存在しないパスは 404 になる' => function (Mock $mock): void {
        $mock->digicert('GET', 'no/such/path')->isError(404, 'not_found|route');
        $mock->digicert('DELETE', 'order/certificate')->isError(404, 'not_found|route');
        same(404, $mock->sectigo('!NoSuchOperation', [])->status);
        same(404, $mock->sectigo('download/NoSuchOperation', [])->status);
    },

    'データとソースコードは公開されない' => function (Mock $mock): void {
        foreach (['data/.ht.mock.sqlite', 'data/mock.sqlite', 'lib/schema.sql', 'lib/bootstrap.php'] as $file) {
            $status = $mock->send('GET', dirname($mock->url) . "/$file")->status;
            check(in_array($status, [403, 404], true), "{$file} に接続できます（HTTP {$status}）。Web サーバーの設定で拒否してください");
        }
    },

    '内蔵サーバーでは、URL の書き方を変えても非公開のファイルを読めない' => function (Mock $mock, ?Server $server): void {
        if ($server === null || $server->singleFile !== '') {
            throw new Skipped('router.php が保護する lib/ や data/ がない');
        }
        $server->write('/foo/bar/data/file.txt', 'x');
        $paths = [
            '/%64ata/file.txt', '//data//file.txt', '/./data/file.txt', '/lib/../data/file.txt',
            '/data%5Cfile.txt', '/data%00/file.txt', '/index.cgi%00.php', '/.htaccess', '/%2ehtaccess',
        ];
        // macOS や Windows では、どれも data と同じディレクトリを指す
        foreach (['DATA', 'data.', 'data::$INDEX_ALLOCATION'] as $alias) {
            $server->write("/foo/bar/$alias/file.txt", 'x');
            $paths[] = "/$alias/file.txt";
        }
        $proxy = ['request_fulluri' => true]; // リクエスト行に URL 全体を書く、プロキシ宛ての形式
        foreach ($paths as $path) {
            $url = "{$server->url}/foo/bar$path";
            same(404, $mock->send('GET', $url)->status, $path);
            same(404, $mock->send('GET', $url, '', [], $proxy)->status, "GET $url");
        }
        same('EV', $mock->send('GET', "{$mock->url}/product/ssl_ev_basic", '', ['X-DC-DEVKEY: x'], $proxy)->json()['validation_type']);
    },

    'API の応答をブラウザーで開いても、Web ページとして動かない' => function (Mock $mock): void {
        $replies = [$mock->sectigo('!NoSuchOperation', []), $mock->digicert('GET', 'product'), $mock->send('GET', $mock->url)];
        foreach ($replies as $reply) {
            same('nosniff', $reply->headers['x-content-type-options']);
            contains('sandbox', $reply->headers['content-security-policy']);
        }
    },
];
