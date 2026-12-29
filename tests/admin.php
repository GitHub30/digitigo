<?php
declare(strict_types=1);

/** 最新の HTTP ログの詳細画面 */
$latestLog = static function (Mock $mock, array $filter = []): string {
    $list = $mock->admin(['page' => 'http'] + $filter)->body;
    check(preg_match('/page=http_detail&amp;id=(\d+)/', $list, $m) === 1, 'HTTP ログがありません');
    return $mock->admin(['page' => 'http_detail', 'id' => $m[1]])->body;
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

    'CSRF トークンがなければ操作できない' => function (Mock $mock): void {
        same(403, $mock->adminPost('clear_orders', [], 'wrong')->status);
        $headers = ['Content-Type: application/x-www-form-urlencoded'];
        same(403, $mock->send('POST', dirname($mock->url) . '/admin.php', 'action=clear_orders&csrf=', $headers)->status);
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
