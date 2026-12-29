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
                contains("{$renamed->url}/!AutoApplySSL", $renamed->send('GET', $renamed->url)->body);
                contains($renamed->url, $renamed->admin()->body);
            }
            foreach (['admin.php', 'admin.cgi'] as $file) {
                $renamed = new Mock("$directory/index.cgi", $file);
                $page = $renamed->admin();
                same([200, '<!DOCTYPE html>'], [$page->status, $page->lines()[0]], $renamed->adminUrl);
                contains($renamed->url, $page->body);
                $order = $renamed->sectigoOrder(['product' => 488, 'csr' => csr('renamed.example.com')]);
                contains('発行済み', $renamed->press('issue', $order));
            }
        }
    },

    '本物のベースパスが付いていても受け付ける' => function (Mock $mock): void {
        same(200, $mock->digicert('GET', 'services/v2/order/certificate')->status);
        $reply = $mock->sectigo('products/!GetDCVEmailAddressList', ['domainName' => 'example.com']);
        same('0', $reply->lines()[0]);
    },

    '存在しないパスは 404 になる' => function (Mock $mock): void {
        $mock->digicert('GET', 'no/such/path')->isError(404, 'not_found|route');
        $mock->digicert('DELETE', 'order/certificate')->isError(404, 'not_found|route');
        same(404, $mock->sectigo('!NoSuchOperation', [])->status);
        same(404, $mock->sectigo('download/NoSuchOperation', [])->status);
    },

    'データとソースコードは公開されない' => function (Mock $mock): void {
        foreach (['data/mock.sqlite', 'data/.gitignore', 'lib/schema.sql', 'lib/bootstrap.php'] as $file) {
            $status = $mock->send('GET', dirname($mock->url) . "/$file")->status;
            check(in_array($status, [403, 404], true), "{$file} に接続できます（HTTP {$status}）。Web サーバーの設定で拒否してください");
        }
    },
];
