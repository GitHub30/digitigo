<?php
declare(strict_types=1);

/** 最新の HTTP ログの詳細画面 */
$latestLog = static function (Mock $mock, array $filter = []): string {
    $list = $mock->admin(['page' => 'http'] + $filter)->body;
    check(preg_match('/page=http_detail&amp;id=(\d+)/', $list, $m) === 1, 'HTTP ログがありません');
    return $mock->admin(['page' => 'http_detail', 'id' => $m[1]])->body;
};

/** 最新の HTTP ログに残っている本文 @param string $type request または response */
$loggedBody = static function (Mock $mock, string $type): string {
    preg_match('/page=http_detail&amp;id=(\d+)/', $mock->admin(['page' => 'http'])->body, $m);
    return $mock->admin(['page' => 'download', 'type' => $type, 'id' => $m[1]])->body;
};

return [
    'すべてのページが開く' => function (Mock $mock): void {
        foreach (['', 'home', 'http', 'audit', 'orders', 'settings'] as $page) {
            $reply = $mock->admin($page === '' ? [] : ['page' => $page]);
            same([200, 'text/html; charset=UTF-8'], [$reply->status, $reply->headers['content-type']], $page);
            contains('</html>', $reply->body);
        }
        foreach ([['page' => 'nothing'], ['page' => 'order', 'id' => 1], ['page' => 'http_detail', 'id' => 0]] as $query) {
            same(404, $mock->admin($query)->status);
        }
    },

    'リクエストとレスポンスが記録され、秘密の値は伏せられる' => function (Mock $mock) use ($latestLog): void {
        $order = $mock->sectigoOrder(['product' => 488, 'csr' => csr('log.example.com'), 'foreignOrderNumber' => 'FON-1']);
        $page = $latestLog($mock, ['provider' => 'sectigo']);
        foreach (['AutoApplySSL', 'FON-1', 'BEGIN CERTIFICATE REQUEST', "0\n$order\n50.00\n1\n", '注文を受け付けました'] as $text) {
            contains($text, $page);
        }
        check(strpos($page, Mock::LOGIN['loginPassword']) === false, 'loginPassword が残っています');

        $mock->digicert('GET', "order/certificate/$order");
        $page = $latestLog($mock, ['provider' => 'digicert']);
        contains('not_found|order', $page);
        contains(substr(Mock::API_KEY, 0, 4) . '********', $page);
        check(strpos($page, Mock::API_KEY) === false, 'API キーが残っています');
    },

    '秘密の値は、書き方や送り方が違っても伏せられる' => function (Mock $mock, ?Server $server) use ($latestLog): void {
        $secret = 'S3cr3t' . bin2hex(random_bytes(4));
        $form = 'application/x-www-form-urlencoded';
        $json = 'application/json';
        $requests = [
            'フォーム' => [$form, "loginName=visible&loginPassword=$secret&product=488"],
            '空白や記号を含む値' => [$form, "loginName=visible&loginPassword=a $secret\n;$secret=$secret&product=488"],
            '符号化した名前' => [$form, "loginName=visible&login%50assword=$secret"],
            '書き間違えた名前' => [$form, "loginName=visible&loginPasswd=$secret&Password=$secret&login_pass=$secret"],
            'セッション' => [$form, "loginName=visible&saspSessionID=$secret&SID=$secret"],
            'JSON' => [$json, json_encode(['comments' => 'visible', 'login' => [['password' => $secret, 'client_secret' => [$secret]]]])],
            'カード番号' => [$json, '{"comments":"visible","credit_card":{"cvv":"' . $secret . '","a":{"b":1},"number":"' . $secret . '"}}'],
            '途中で切れた JSON' => [$json, '{"comments":"visible","credit_card":{"number":"' . $secret . '"},"p\u0061ssword":"' . $secret],
            'XML' => ['text/xml', "<order><name>visible</name><loginPassword>$secret</loginPassword></order>"],
        ];
        foreach ($requests as $label => [$type, $body]) {
            $headers = ["Content-Type: $type", "X-Api-Key: $secret", "Referer: http://localhost/?loginPassword=$secret"];
            $mock->send('POST', "{$mock->url}/!AutoApplySSL?name=visible&apiKey=$secret", $body, $headers);
            $page = $latestLog($mock);
            lacks($secret, $page, $label);
            same(true, substr_count($page, 'visible') >= 2, "{$label}: 関係のない値まで消えています");
        }
        if ($server !== null) {
            // CGI でだけ、multipart の本文をそのまま記録する
            foreach (["\r\n", "\n"] as $eol) {
                $body = "--x{$eol}Content-Disposition: form-data; name=loginName{$eol}{$eol}visible{$eol}"
                    . "--x{$eol}Content-Disposition: form-data; name=loginPassword{$eol}{$eol}$secret{$eol}--x--$eol";
                $server->cgi('POST', '/!AutoApplySSL', 'multipart/form-data; boundary=x', $body);
                lacks($secret, $latestLog($mock));
                contains('visible', $latestLog($mock));
            }
        }
    },

    '大きすぎる本文は、先頭だけを記録する' => function (Mock $mock, ?Server $server) use ($loggedBody): void {
        $size = 1536 * 1024;
        $body = json_encode(['note' => str_repeat('あ', intdiv($size, 3))], JSON_UNESCAPED_UNICODE);
        $headers = ['X-DC-DEVKEY: x', 'Content-Type: application/json'];
        if ($mock->send('POST', "{$mock->url}/order/certificate/ssl_basic", $body, $headers)->status === 413) {
            throw new Skipped('Web サーバーの設定で、大きな本文は受け付けない');
        }
        $logged = $loggedBody($mock, 'request');
        check(strlen($logged) < 1100 * 1024, strlen($logged) . ' バイトも記録しています');
        same([1, substr($body, 0, 1024)], [preg_match('//u', $logged), substr($logged, 0, 1024)]);
        contains(number_format(strlen($body)) . ' バイト', substr($logged, -200));

        // 消去すると、データベースのファイルも小さくなる
        if ($server !== null) {
            $before = filesize($server->databaseFile());
            $mock->adminPost('clear_logs');
            clearstatcache();
            check(filesize($server->databaseFile()) < $before - 1024 * 1024, 'ファイルが小さくなっていません');
        }
    },

    'ログを保存できなくても、処理の結果は返る' => function (Mock $mock, ?Server $server): void {
        if ($server === null) {
            throw new Skipped('動作中のサーバーのデータベースは変更しない');
        }
        $server->sql("CREATE TRIGGER disk_full BEFORE UPDATE ON http_log BEGIN SELECT RAISE(ABORT, 'disk is full'); END");
        try {
            $order = $mock->sectigoOrder(['product' => 488, 'csr' => csr('disk.example.com')]);
        } finally {
            $server->sql('DROP TRIGGER disk_full');
        }
        contains('disk is full', $server->errors());
        same('審査中', $mock->status($order));
    },

    'ログを絞り込める' => function (Mock $mock): void {
        $order = $mock->sectigoOrder(['product' => 488, 'csr' => csr('filter.example.com')]);
        $mock->sectigo('!AutoApplySSL', ['product' => 488]);
        $count = static function (array $query) use ($mock): int {
            preg_match('/<span>([\d,]+) 件/', $mock->admin($query)->body, $m);
            return (int) str_replace(',', '', $m[1]);
        };
        same(1, $count(['page' => 'http', 'order' => $order]));
        same(0, $count(['page' => 'http', 'order' => $order, 'result' => 'error']));
        same(0, $count(['page' => 'http', 'q' => bin2hex(random_bytes(8))]));
        same(1, $count(['page' => 'audit', 'order' => $order, 'actor' => 'api', 'operation' => 'order.create']));
        same(0, $count(['page' => 'audit', 'order' => $order, 'actor' => 'admin']));
        same(1, $count(['page' => 'orders', 'q' => $order, 'status' => 'pending', 'validation' => 'dv', 'provider' => 'sectigo']));
    },

    '画面の操作は監査ログに残る' => function (Mock $mock): void {
        $order = $mock->digicertOrder('ssl_basic', ['audit.example.com'])['id'];
        contains('審査中', $mock->press('approve_request', $order));
        $mock->press('approve_organization', $order);
        contains('発行済み', $mock->press('approve_domain', $order));
        contains('（鍵の漏えい）', $mock->press('revoke', $order, ['comment' => '鍵の漏えい']));
        contains('期限切れ', $mock->press('expire', $order));
        contains('失効', $mock->press('revoke_order', $order));
        $page = $mock->admin(['page' => 'audit', 'order' => $order, 'actor' => 'admin'])->body;
        foreach (['request.approve', 'organization.approve', 'domain.approve', 'certificate.issue', 'certificate.revoke', 'order.expire'] as $name) {
            contains("<code>$name</code>", $page);
        }

        $rejected = $mock->digicertOrder('ssl_basic', ['audit2.example.com'])['id'];
        contains('却下', $mock->press('reject_request', $rejected, ['comment' => '理由']));
        $canceled = $mock->digicertOrder('ssl_basic', ['audit3.example.com'], ['skip_approval' => true])['id'];
        contains('キャンセル', $mock->press('cancel', $canceled));
        $failed = $mock->sectigoOrder(['product' => 24, 'csr' => csr('audit4.example.com')]);
        contains('却下', $mock->press('reject', $failed));
        $mock->sectigoFails('-20', 'download/CollectSSL', ['orderNumber' => $failed, 'queryType' => 0]);
    },

    '証明書と CSR をダウンロードできる' => function (Mock $mock): void {
        $order = $mock->digicertOrder('ssl_dv_geotrust_flex', ['file.example.com'], ['skip_approval' => true]);
        $query = ['page' => 'download', 'id' => $order['certificate_id']];
        same(404, $mock->admin($query + ['type' => 'certificate'])->status);
        $mock->press('issue', $order['id']);
        verify(pems($mock->admin($query + ['type' => 'chain'])->body), ['file.example.com']);
        same(1, count(pems($mock->admin($query + ['type' => 'certificate'])->body)));
        contains('BEGIN CERTIFICATE REQUEST', $mock->admin($query + ['type' => 'csr'])->body);
        $root = openssl_x509_parse($mock->admin(['page' => 'download', 'type' => 'ca', 'name' => 'digicert-root'])->body);
        contains('MOCK', $root['subject']['CN']);
    },

    '届いた文字列は HTML として解釈されない' => function (Mock $mock) use ($latestLog): void {
        $script = '<script>alert(1)</script>';
        $order = $mock->sectigoOrder(['product' => 488, 'csr' => csr('xss.example.com'), 'foreignOrderNumber' => $script]);
        $mock->send('GET', "{$mock->url}/order/" . rawurlencode($script), '', ["X-DC-DEVKEY: $script"]);
        $pages = [
            $latestLog($mock), $mock->admin(['page' => 'http', 'q' => $script])->body,
            $mock->admin(['page' => 'order', 'id' => $order])->body, $mock->admin(['page' => 'audit', 'q' => $script])->body,
        ];
        foreach ($pages as $page) {
            check(strpos($page, $script) === false, 'エスケープされていません');
        }
        contains("default-src 'none'", $mock->admin()->headers['content-security-policy']);
    },

    '状態に合わない操作は、理由を示して断る' => function (Mock $mock): void {
        same(400, $mock->adminPost('no_such_action')->status);
        same(400, $mock->adminPost('issue', ['id' => 1])->status);
        $order = $mock->digicertOrder('ssl_dv_geotrust_flex', ['twice.example.com'], ['skip_approval' => true]);
        $mock->press('issue', $order['id']);
        $reply = $mock->adminPost('issue', ['id' => $order['certificate_id']]);
        same(400, $reply->status);
        contains('未発行の証明書ではありません', $reply->body);
    },

    '発行できない注文があっても、ほかの注文と管理画面には影響しない' => function (Mock $mock, ?Server $server): void {
        if ($server === null) {
            throw new Skipped('動作中のサーバーのデータは壊さない');
        }
        $broken = $mock->sectigoOrder(['product' => 488, 'csr' => csr('broken.example.com')]);
        $order = $mock->sectigoOrder(['product' => 488, 'csr' => csr('fine.example.com')]);
        $server->sql("UPDATE certificates SET common_name = '', dns_names = '0' WHERE order_id = ?", [$broken]);
        $server->sql('UPDATE certificates SET auto_issue_at = 1 WHERE order_id IN (?, ?)', [$broken, $order]);
        same(['発行済み', '審査中'], [$mock->status($order), $mock->status($broken)]);
        contains('ドメイン名を読み取れません', $server->errors());
        same(200, $mock->admin(['page' => 'orders'])->status);
        contains('certificate.issue_failed', $mock->admin(['page' => 'audit', 'order' => $broken])->body);
        same('0', $mock->sectigo('!GetDCVEmailAddressList', ['domainName' => 'example.com'])->lines()[0]);
        same(303, $mock->adminPost('clear_orders')->status);
        same(404, $mock->admin(['page' => 'order', 'id' => $broken])->status);
    },

    '管理画面のフォームから送られた操作だけを実行する' => function (Mock $mock, ?Server $server): void {
        // 別の場所に設置したモックの値
        $other = $server === null ? str_repeat('0', 32) : (new Mock("{$server->url}/index.cgi"))->adminToken();
        $press = static function (string $csrf) use ($mock, $other): int {
            // Cookie はポート番号を区別しないので、同じホストの別のポートで動くページは、好きな値の Cookie を送らせられる
            $headers = ['Content-Type: application/x-www-form-urlencoded', "Cookie: certmock_csrf=$other"];
            return $mock->send('POST', $mock->adminUrl, "action=no_such_action$csrf", $headers)->status;
        };
        foreach (['', '&csrf=', '&csrf[]=x', "&csrf=$other"] as $csrf) {
            same(403, $press($csrf), $csrf);
        }
        same(400, $press("&csrf={$mock->adminToken()}")); // 不明な操作として断られる
    },

    '限定した認証情報は、長い値でも最後まで確かめる' => function (Mock $mock, ?Server $server): void {
        $long = str_repeat('a', 72);
        $mock->settings([
            'digicert_any_key' => '0', 'digicert_api_key' => "{$long}1",
            'sectigo_login' => 'reseller', 'sectigo_password' => "{$long}1",
        ]);
        $list = static fn (string $password): string
            => $mock->sectigo('!GetDCVEmailAddressList', ['domainName' => 'example.com', 'loginPassword' => $password])->lines()[0];
        same([200, 401, 401], array_map(
            static fn (string $key): int => $mock->digicert('GET', 'product', null, $key)->status,
            ["{$long}1", "{$long}2", $long]
        ));
        same(['0', '-16', '-16'], array_map($list, ["{$long}1", "{$long}2", $long]));

        // 以前の版で保存した設定も、そのまま使える
        if ($server !== null) {
            $server->sql(
                "UPDATE settings SET value = ? WHERE name IN ('digicert_api_key_hash', 'sectigo_password_hash')",
                [password_hash('saved-before', PASSWORD_DEFAULT)]
            );
            same([200, 401], [
                $mock->digicert('GET', 'product', null, 'saved-before')->status, $mock->digicert('GET', 'product', null, 'wrong')->status,
            ]);
            same(['0', '-16'], [$list('saved-before'), $list('wrong')]);
        }
    },

    '初期設定では、管理画面で操作するまで発行されない' => function (Mock $mock, ?Server $server): void {
        if ($server === null) {
            throw new Skipped('動作中のサーバーの設定は変えられている可能性がある');
        }
        $fresh = new Mock("{$server->url}/index.cgi"); // ほかのテストは foo/bar を使うので、設定を保存したことがない
        $orders = [$fresh->sectigoOrder(['product' => 488, 'csr' => csr('manual.example.com')])];
        foreach (['ssl_dv_geotrust', 'ssl_basic', 'ssl_ev_basic'] as $product) {
            $orders[] = $fresh->digicertOrder($product, ['manual.example.com'], ['skip_approval' => true])['id'];
        }
        foreach ($orders as $order) {
            $page = $fresh->admin(['page' => 'order', 'id' => $order])->body;
            contains('下のボタンを押すと発行します', $page);
            check(strpos($page, '自動で発行します') === false, "注文 {$order} は自動で発行される");
            contains('発行済み', $fresh->press('issue', $order));
        }
    },

    '設定の誤りは保存されない' => function (Mock $mock): void {
        $reply = $mock->adminPost('save_settings', ['issue_delay_dv' => 'abc', 'max_cert_days' => '10', 'log_limit' => '10']);
        same(400, $reply->status);
        contains('0 以上の整数', $reply->body);
        contains('name="max_cert_days" value="199"', $mock->admin(['page' => 'settings'])->body);
        $mock->settings(['max_cert_days' => '47']);
        $order = $mock->digicertOrder('ssl_dv_geotrust', ['short.example.com'], ['skip_approval' => true]);
        $mock->press('issue', $order['id']);
        $certificate = $mock->digicert('GET', "order/certificate/{$order['id']}")->json()['certificate'];
        same(46 * 86400, strtotime($certificate['valid_till']) - strtotime($certificate['valid_from']));
        $mock->digicert('POST', 'order/certificate/ssl_dv_geotrust', [
            'certificate' => [
                'common_name' => 'short.example.com', 'signature_hash' => 'sha256', 'csr' => csr('short.example.com'),
                'cert_validity' => ['days' => 48],
            ],
            'order_validity' => ['years' => 1],
        ])->isError(400, 'invalid_value:certificate.cert_validity.days');
    },

    'ログと注文を削除できる' => function (Mock $mock, ?Server $server): void {
        if ($server === null) {
            throw new Skipped('動作中のサーバーのデータは消さない');
        }
        $order = $mock->sectigoOrder(['product' => 488, 'csr' => csr('clear.example.com')]);
        same(303, $mock->adminPost('clear_logs')->status);
        contains('該当するログはありません', $mock->admin(['page' => 'http'])->body);
        same(200, $mock->admin(['page' => 'order', 'id' => $order])->status);
        same(303, $mock->adminPost('clear_orders')->status);
        same(404, $mock->admin(['page' => 'order', 'id' => $order])->status);
        $next = $mock->sectigoOrder(['product' => 488, 'csr' => csr('clear.example.com')]);
        same((int) $order + 1, (int) $next, '番号は続きから振られる');
    },
];
