<?php
declare(strict_types=1);

$info = static function (Mock $mock, $order, string $query = ''): array {
    $reply = $mock->digicert('GET', "order/certificate/$order$query");
    same(200, $reply->status, $reply->body);
    return $reply->json();
};

/** 承認と認証を済ませた DV の注文 @return array{0:int, 1:int} [注文 ID, 証明書 ID] */
$issued = static function (Mock $mock, string $name, array $params = []): array {
    $order = $mock->digicertOrder('ssl_dv_geotrust_flex', [$name], $params + ['skip_approval' => true, 'dcv_method' => 'dns-txt-token']);
    $reply = $mock->digicert('PUT', "order/certificate/{$order['id']}/check-dcv");
    same('issued', $reply->json()['order_status'], $reply->body);
    return [$order['id'], $order['certificate_id']];
};

/** 承認を省いて再発行を申請する。 @param array<int,string> $names 先頭が common_name @return array<string,mixed> 応答 */
$reissue = static function (Mock $mock, int $orderId, array $names, string $dcvMethod = 'dns-txt-token'): array {
    $reply = $mock->digicert('POST', "order/certificate/$orderId/reissue", [
        'skip_approval' => true, 'dcv_method' => $dcvMethod, 'certificate' => [
            'common_name' => $names[0], 'dns_names' => $names, 'signature_hash' => 'sha256', 'csr' => csr($names[0], [], 'new'),
        ],
    ]);
    same(201, $reply->status, $reply->body);
    return $reply->json();
};

/** 組織認証（OV）の状態。まだ提出していなければ空 @return array<int,string> */
$organizationStatus = static fn (Mock $mock, int $id): array
    => array_column($mock->digicert('GET', "organization/$id/validation")->json()['validations'], 'status');

return [
    '認証と本文のエラー' => function (Mock $mock): void {
        $mock->digicert('GET', 'order/certificate', null, '')->isError(401, 'access_denied|invalid_api_key');
        $mock->digicert('POST', 'order/certificate/ssl_basic')->isError(400, 'missing_request_data');
        $headers = ['Content-Type: application/json', 'X-DC-DEVKEY: x'];
        $mock->send('POST', "{$mock->url}/order/certificate/ssl_basic", '{', $headers)->isError(400, 'bad_request_format');
        $mock->digicert('POST', 'order/certificate/no_such_product', ['a' => 1])->isError(404, 'not_found|product');
        $mock->digicert('GET', 'order/certificate/1')->isError(404, 'not_found|order');

        $mock->settings(['digicert_api_key' => 'the-right-key', 'digicert_any_key' => '0']);
        $mock->digicert('GET', 'order/certificate')->isError(401, 'access_denied|invalid_api_key');
        same(200, $mock->digicert('GET', 'order/certificate', null, 'the-right-key')->status);
    },

    '数字で始まるだけの ID は受け付けない' => function (Mock $mock, ?Server $server) use ($info): void {
        $order = $mock->digicertOrder('ssl_basic', ['id.example.com']);
        $other = $mock->digicertOrder('ssl_basic', ['id.example.com'], ['skip_approval' => true]);
        $ids = [
            'order/certificate' => $order['id'], 'request' => $order['requests'][0]['id'],
            'domain' => $other['domains'][0]['id'], 'organization' => $info($mock, $order['id'])['organization']['id'],
        ];
        foreach ($ids as $path => $id) {
            same(200, $mock->digicert('GET', "$path/$id")->status, $path);
            same(404, $mock->digicert('GET', "$path/{$id}xyz")->status, $path);
            if ($server !== null) { // nginx の設定によっては、末尾の改行がモックに届かない
                same(404, $mock->digicert('GET', "$path/$id%0A")->status, $path);
            }
        }
        foreach ([0, -1, '12x'] as $id) {
            $mock->digicert('POST', 'order/certificate/ssl_basic', [
                'certificate' => ['common_name' => 'id.example.com', 'signature_hash' => 'sha256', 'csr' => csr('id.example.com')],
                'order_validity' => ['years' => 1], 'organization' => ['id' => $id],
            ])->isError(400, 'invalid_value:organization.id');
        }
    },

    '不足している項目はまとめて報告する' => function (Mock $mock): void {
        $reply = $mock->digicert('POST', 'order/certificate/ssl_basic', ['comments' => '空の注文']);
        same(400, $reply->status);
        same([
            'required_param:certificate.common_name', 'required_param:certificate.csr',
            'required_param:certificate.signature_hash', 'required_param:order_validity', 'required_param:organization',
        ], array_column($reply->json()['errors'], 'code'));

        // 新しい連絡先には、役職と電話番号も必要
        $reply = $mock->digicert('POST', 'order/certificate/ssl_basic', [
            'certificate' => ['common_name' => 'example.com', 'signature_hash' => 'sha256', 'csr' => csr('example.com')],
            'order_validity' => ['years' => 1],
            'organization' => ['contacts' => [
                ['contact_type' => 'technical_contact', 'first_name' => 'Taro', 'last_name' => 'Yamada', 'email' => 'taro@example.com'],
            ]] + Mock::organization(),
        ]);
        same(
            ['required_param:organization.contacts[0].job_title', 'required_param:organization.contacts[0].telephone'],
            array_column($reply->json()['errors'], 'code')
        );
    },

    '製品や項目の有無によって必須になる項目' => function (Mock $mock): void {
        $body = ['certificate' => ['common_name' => 'example.com', 'csr' => csr('example.com')], 'order_validity' => ['years' => 1]];
        same(201, $mock->digicert('POST', 'order/certificate/ssl_dv_rapidssl', $body)->status);
        $mock->digicert('POST', 'order/certificate/ssl_dv_geotrust_flex', $body)
            ->isError(400, 'required_param:certificate.signature_hash');
        $contact = ['first_name' => 'Taro', 'last_name' => 'Yamada', 'email' => 'taro@example.com'];
        $reply = $mock->digicert('POST', 'order/certificate/ssl_dv_rapidssl', [
            'container' => ['name' => 'x'], 'technical_contact' => $contact,
        ] + $body);
        same(
            ['required_param:container.id', 'required_param:technical_contact.telephone'],
            array_column($reply->json()['errors'], 'code')
        );
    },

    '製品ごとのドメイン名の制約と CSR のエラー' => function (Mock $mock): void {
        $cases = [
            ['ssl_basic', ['localhost'], [], 'internal_names_not_allowed'],
            ['ssl_ev_basic', ['*.example.com'], [], 'invalid_value:certificate.common_name'],
            ['ssl_plus', ['example.com', 'other.example.com'], [], 'product_name_limit_exceeded'],
            ['ssl_wildcard', ['*.example.com', 'example.net'], [], 'other_domain_on_wildcard'],
            ['ssl_basic', ['*.example.com'], ['dcv_method' => 'http-token'], 'invalid_wildcard_dcv_method'],
            ['ssl_basic', ['example.com'], ['certificate' => ['csr' => 'broken']], 'csr_invalid_cannot_parse'],
            ['ssl_basic', ['example.com'], ['certificate' => ['csr' => csr('a.example.com', [], 'weak')]], 'csr_unsupported_key_size'],
            ['ssl', ['example.com'], ['product' => ['type_hint' => 'dv']], 'ambiguous_product'],
        ];
        foreach ($cases as [$product, $names, $params, $code]) {
            $reply = $mock->digicert('POST', "order/certificate/$product", array_replace_recursive([
                'certificate' => [
                    'common_name' => $names[0], 'dns_names' => $names, 'signature_hash' => 'sha256', 'csr' => csr('example.com'),
                ],
                'order_validity' => ['years' => 1], 'organization' => Mock::organization(),
            ], $params));
            $reply->isError(400, $code);
        }
    },

    'OV: 注文、承認、ドメイン認証、組織認証、発行、ダウンロード' => function (Mock $mock) use ($info): void {
        $organization = Mock::organization();
        $order = $mock->digicertOrder('ssl_basic', ['www.example.com', 'example.com'], [
            'certificate' => ['csr' => csr('www.example.com', [], 'rsa')], 'organization' => $organization,
            'dcv_method' => 'dns-cname-token', 'comments' => '承認をお願いします',
        ]);
        same('pending', $order['requests'][0]['status']);
        $request = $order['requests'][0]['id'];
        same(['needs_approval', true], [$info($mock, $order['id'])['status'], $info($mock, $order['id'])['has_pending_request']]);
        $mock->digicert('PUT', "order/certificate/{$order['id']}/check-dcv")->isError(400, 'order_not_pending');

        $details = $mock->digicert('GET', "request/$request")->json();
        same(['new_request', '承認をお願いします', $order['id']], [$details['type'], $details['comments'], $details['order']['id']]);
        contains("\"id\":$request", $mock->digicert('GET', 'request')->body);
        same(204, $mock->digicert('PUT', "request/$request/status", ['status' => 'approved'])->status);
        same('pending', $info($mock, $order['id'])['status']);

        $validation = $mock->digicert('GET', "order/certificate/{$order['id']}/validation")->json();
        same(['pending', 'unapproved'], [
            $validation['organization_validations'][0]['status'], $validation['dns_name_validations'][0]['status'],
        ]);
        $check = $mock->digicert('PUT', "order/certificate/{$order['id']}/check-dcv")->json();
        same(['pending', 'valid', 2], [$check['order_status'], $check['dcv_status'], count($check['dns_name_validations'])]);
        contains('発行済み', $mock->press('approve_organization', $order['id']));

        $issued = $info($mock, $order['id']);
        same(['issued', 'ssl_basic', 'ov', 199 - 1], [
            $issued['status'], $issued['product']['name_id'], $issued['product']['validation_type'],
            (int) ((strtotime($issued['certificate']['valid_till']) - strtotime($issued['certificate']['valid_from'])) / 86400),
        ]);
        $id = $issued['certificate']['id'];
        $all = $mock->digicert('GET', "certificate/$id/download/format/pem_all");
        $certificate = verify(pems($all->body), ['www.example.com', 'example.com'], 'rsa');
        same($organization['name'], $certificate['subject']['O']);
        same(strtolower($certificate['serialNumberHex']), $issued['certificate']['serial_number']);
        same(strtoupper(openssl_x509_fingerprint(pems($all->body)[0], 'sha1')), $issued['certificate']['thumbprint']);

        same('PK', substr($mock->digicert('GET', "certificate/$id/download/platform")->body, 0, 2));
        same(2, count(pems($mock->digicert('GET', "certificate/download/order/{$order['id']}/format/pem_noroot")->body)));
        check(openssl_pkcs7_read($mock->digicert('GET', "certificate/$id/download/format/p7b")->body, $list), 'PKCS#7 を読めません');
        same(3, count($list));
        $chain = $mock->digicert('GET', "certificate/$id/chain")->json()['intermediates'];
        same('www.example.com', $chain[0]['subject_common_name']);
        $mock->digicert('GET', "certificate/$id/download/format/nothing")->isError(404, 'not_found|format');
    },

    'OV: リクエストを却下すると注文も却下される' => function (Mock $mock) use ($info): void {
        $order = $mock->digicertOrder('ssl_securesite_flex', ['reject.example.com']);
        $request = $order['requests'][0]['id'];
        $reply = $mock->digicert('PUT', "request/$request/status", ['status' => 'rejected', 'processor_comment' => '不要']);
        same(204, $reply->status);
        same('rejected', $info($mock, $order['id'])['status']);
        same('不要', $mock->digicert('GET', "request/$request")->json()['processor_comment']);
        $mock->digicert('PUT', "request/$request/status", ['status' => 'approved'])->isError(400, 'invalid_value:status');
    },

    'EV: 確認済みの連絡先が必要で、証明書には登記情報が載る' => function (Mock $mock) use ($info): void {
        $organization = Mock::organization();
        $body = [
            'certificate' => ['common_name' => 'ev.example.com', 'signature_hash' => 'sha384', 'csr' => csr('ev.example.com')],
            'order_validity' => ['years' => 1], 'skip_approval' => true, 'dcv_method' => 'http-token',
            'organization' => ['contacts' => [$organization['contacts'][0]]] + $organization,
        ];
        $mock->digicert('POST', 'order/certificate/ssl_ev_securesite_flex', $body)
            ->isError(400, 'required_param:organization.contacts');
        $reply = $mock->digicert('POST', 'order/certificate/ssl_ev_securesite_flex', ['organization' => $organization] + $body);
        same(201, $reply->status, $reply->body);
        $order = $reply->json();
        same('http://ev.example.com/.well-known/pki-validation/fileauth.txt', $order['domains'][0]['dcv_token']['http_token_url']);
        $mock->press('issue', $order['id']);
        $pem = $mock->digicert('GET', "certificate/{$order['certificate_id']}/download/format/pem_all")->body;
        $certificate = verify(pems($pem), ['ev.example.com']);
        same(['RSA-SHA384', 'Private Organization'], [
            $certificate['signatureTypeSN'], $certificate['subject']['businessCategory'],
        ]);
        same(true, $info($mock, $order['id'])['order_approval_complete']);
    },

    'DV: 乱数による認証と、認証方法の変更' => function (Mock $mock) use ($info): void {
        $order = $mock->digicertOrder('ssl_dv_geotrust', ['dv.example.com'], ['skip_approval' => true]);
        $path = "order/certificate/{$order['id']}";
        check(!isset($order['dcv_random_value']), 'メール認証では乱数を返さない');
        $mock->digicert('PUT', "$path/check-dcv")->isError(400, 'invalid_dns_method');
        same(204, $mock->digicert('PUT', "$path/resend-emails")->status);

        $token = $mock->digicert('PUT', "$path/dcv-method", ['dcv_method' => 'dns-txt-token'])->json()['dcv_random_value'];
        same($token, $mock->digicert('PUT', "$path/dcv-random-value")->json()['dcv_random_value']);
        $mock->digicert('PUT', "$path/resend-emails")->isError(400, 'invalid_dcv_method');
        contains($token, $mock->admin(['page' => 'order', 'id' => $order['id']])->body);

        $mock->settings(['digicert_check_dcv_ok' => '0']);
        $mock->digicert('PUT', "$path/check-dcv")->isError(400, 'invalid_dns_txt');
        $mock->settings();
        same('issued', $mock->digicert('PUT', "$path/check-dcv")->json()['order_status']);
        same('dns-txt-token', $info($mock, $order['id'])['dcv_method']);
    },

    'DV: ドメイン認証メールの宛先を指定する' => function (Mock $mock): void {
        $emails = [
            ['dns_name' => 'mail.example.com', 'email_domain' => 'example.com', 'email' => 'admin@example.com'],
            ['dns_name' => '*.example.net', 'email_domain' => 'example.net'], // email は省略できる
        ];
        $order = $mock->digicertOrder('ssl_dv_geotrust_flex', ['mail.example.com', '*.example.net'], [
            'skip_approval' => true, 'dcv_method' => 'email', 'dcv_emails' => $emails,
        ]);
        same(['id', 'certificate_id'], array_keys($order));
        $page = $mock->admin(['page' => 'order', 'id' => $order['id']])->body;
        contains('admin@example.com', $page);
        contains('hostmaster@example.net, postmaster@example.net', $page);
        $body = [
            'certificate' => ['common_name' => 'example.com', 'signature_hash' => 'sha256', 'csr' => csr('example.com')],
            'order_validity' => ['years' => 1],
        ];
        $cases = [
            'required_param:dcv_emails[0].email_domain' => ['dns_name' => 'example.com', 'email' => 'admin@example.com'],
            'invalid_value:dcv_emails[0].email_domain' => ['email_domain' => 'example.net', 'dns_name' => 'example.com'] + $emails[0],
            'invalid_value:dcv_emails[0].dns_name' => ['dns_name' => 'other.example.com'] + $emails[0],
        ];
        foreach ($cases as $code => $entry) {
            $mock->digicert('POST', 'order/certificate/ssl_dv_geotrust', ['dcv_emails' => [$entry]] + $body)->isError(400, $code);
        }
    },

    'DV: AuthKey を使うと、その場で発行される' => function (Mock $mock): void {
        $params = ['skip_approval' => true, 'use_auth_key' => true, 'auth_key_id' => 'key-1', 'dcv_method' => 'token-based'];
        $order = $mock->digicertOrder('ssl_dv_rapidssl', ['key.example.com'], $params);
        same('key.example.com', $order['certificate_chain'][0]['subject_common_name']);
        verify(array_column($order['certificate_chain'], 'pem'), ['key.example.com']);

        // 認証方法がメールのままでは、即時発行の条件を満たさない
        $order = $mock->digicertOrder('ssl_dv_rapidssl', ['key.example.com'], ['dcv_method' => 'email'] + $params);
        same(['id', 'certificate_id'], array_keys($order));
        $mock->digicert('POST', 'order/certificate/ssl_dv_rapidssl', ['auth_key_id' => ''] + $params + [
            'certificate' => ['common_name' => 'example.com', 'signature_hash' => 'sha256', 'csr' => csr('example.com')],
            'order_validity' => ['years' => 1],
        ])->isError(400, 'required_param:auth_key_id');
    },

    '認証方法: token-based と、http-token-dynamic の別名' => function (Mock $mock) use ($info): void {
        $order = $mock->digicertOrder('ssl_dv_geotrust_flex', ['*.token.example.com'], [
            'skip_approval' => true, 'dcv_method' => 'token-based',
        ]);
        same(32, strlen($order['dcv_random_value']));
        same('issued', $mock->digicert('PUT', "order/certificate/{$order['id']}/check-dcv")->json()['order_status']);

        $order = $mock->digicertOrder('ssl_basic', ['dynamic.example.com'], [
            'skip_approval' => true, 'dcv_method' => 'http-dynamic',
        ]);
        same('http-token-dynamic', $info($mock, $order['id'])['dcv_method']);
        check(
            preg_match('#^http://dynamic\.example\.com/\.well-known/pki-validation/\w+\.txt$#', $order['domains'][0]['dcv_token']['http_token_url']) === 1,
            json_encode($order['domains'])
        );
        $mock->digicert('PUT', "order/certificate/{$order['id']}/dcv-method", ['dcv_method' => 'persistent-txt'])
            ->isError(400, 'invalid_value:dcv_method');
    },

    '再発行: 承認、差し替え、一覧' => function (Mock $mock) use ($info, $issued): void {
        [$id, $firstCertificate] = $issued($mock, 'reissue.example.com');
        $path = "order/certificate/$id";
        $body = ['certificate' => [
            'common_name' => 'reissue.example.com', 'dns_names' => ['new.example.net'], 'signature_hash' => 'sha256',
            'csr' => csr('reissue.example.com', [], 'new'),
        ], 'dcv_method' => 'dns-txt-token'];
        $request = $mock->digicert('POST', "$path/reissue", $body);
        same([201, $id], [$request->status, $request->json()['id']], $request->body);
        same('reissue_pending', $info($mock, $id)['status']);
        $mock->digicert('POST', "$path/reissue", $body)->isError(400, 'pending_reissue');
        $mock->digicert('PUT', "certificate/$firstCertificate/revoke")->isError(400, 'pending_reissue');
        same(204, $mock->digicert('PUT', "request/{$request->json()['requests'][0]['id']}/status", ['status' => 'approved'])->status);

        // 前に認証した example.com は認証済みで、新しい example.net だけが残る
        $names = $mock->digicert('GET', "$path/validation")->json()['dns_name_validations'];
        same(['approved', 'unapproved'], array_column($names, 'status'));
        same(204, $mock->digicert('POST', "$path/csr", ['csr' => csr('reissue.example.com', [], 'newer')])->status);
        same('issued', $mock->digicert('PUT', "$path/check-dcv")->json()['order_status']);
        $certificate = $info($mock, $id)['certificate'];
        check($certificate['id'] !== $firstCertificate, '証明書 ID が変わっていません');
        $pem = $mock->digicert('GET', "certificate/download/order/$id/format/pem_all")->body;
        verify(pems($pem), ['reissue.example.com', 'new.example.net'], 'newer');
        $list = $mock->digicert('GET', "$path/reissue")->json()['certificates'];
        same([[$certificate['id'], 'issued']], array_map(static fn (array $row): array => [$row['id'], $row['status']], $list));
        same(200, $mock->digicert('GET', "certificate/$firstCertificate/download/format/pem_all")->status);
    },

    '再発行: 認証済みのドメインだけなら、check-dcv で発行される' => function (Mock $mock) use ($info, $issued, $reissue): void {
        [$id] = $issued($mock, 'same.example.com');
        $certificate = $reissue($mock, $id, ['same.example.com'])['certificate_id'];
        same(['approved'], array_column(
            $mock->digicert('GET', "order/certificate/$id/validation")->json()['dns_name_validations'],
            'status'
        ));
        same('reissue_pending', $info($mock, $id)['status']);
        same('issued', $mock->digicert('PUT', "order/certificate/$id/check-dcv")->json()['order_status']);
        same(['issued', $certificate], [$info($mock, $id)['status'], $info($mock, $id)['certificate']['id']]);
    },

    '再発行: ファイルによる認証は、確認した名前にしか引き継がれない' => function (Mock $mock) use ($issued, $reissue): void {
        $domain = 'f' . bin2hex(random_bytes(4)) . '.example';
        [$id] = $issued($mock, $domain, ['dcv_method' => 'http-token']);
        $statuses = static fn (): array => array_column(
            $mock->digicert('GET', "order/certificate/$id/validation")->json()['dns_name_validations'],
            'status'
        );
        $reissue($mock, $id, [$domain, "*.$domain", "sub.$domain"]);
        same(['approved', 'unapproved', 'unapproved'], $statuses());
        $page = $mock->admin(['page' => 'order', 'id' => $id])->body;
        same([1, 2], [substr_count($page, '<code>http-token</code>'), substr_count($page, '<code>dns-txt-token</code>')]);

        // DNS で確認したドメインの認証は、その下の新しい名前にも引き継がれる
        same('issued', $mock->digicert('PUT', "order/certificate/$id/check-dcv")->json()['order_status']);
        $reissue($mock, $id, [$domain, "new.$domain"]);
        same(['approved', 'approved'], $statuses());
    },

    '再発行の審査中でも、契約期間が過ぎれば期限切れになる' => function (Mock $mock, ?Server $server) use ($info, $issued, $reissue): void {
        if ($server === null) {
            throw new Skipped('動作中のサーバーのデータは書き換えない');
        }
        [$id] = $issued($mock, 'term.example.com');
        $reissue($mock, $id, ['term.example.com']);
        $server->sql('UPDATE orders SET term_end = ? WHERE id = ?', [time() - 1, $id]);
        same('expired', $info($mock, $id)['status']);
        contains('契約期間の終了', $mock->admin(['page' => 'order', 'id' => $id])->body);
        $mock->digicert('PUT', "order/certificate/$id/check-dcv")->isError(400, 'order_not_pending');
    },

    '再発行と新規注文のキャンセル' => function (Mock $mock) use ($info, $issued): void {
        [$id] = $issued($mock, 'cancel.example.com');
        $reply = $mock->digicert('POST', "order/certificate/$id/reissue", ['skip_approval' => true, 'certificate' => [
            'common_name' => 'cancel.example.com', 'signature_hash' => 'sha256', 'csr' => csr('cancel.example.com', [], 'new'),
        ]]);
        check(isset($reply->json()['certificate_id']), $reply->body);
        $mock->digicert('PUT', "order/certificate/$id/status", ['status' => 'canceled'])->isError(400, 'required_param:note');
        same(204, $mock->digicert('PUT', "order/certificate/$id/status", ['status' => 'CANCELED', 'note' => '中止'])->status);
        same('issued', $info($mock, $id)['status']);

        $order = $mock->digicertOrder('ssl_dv_geotrust', ['cancel2.example.com'], ['skip_approval' => true]);
        same(204, $mock->digicert('PUT', "order/certificate/{$order['id']}/status", ['status' => 'canceled', 'note' => '中止'])->status);
        same('canceled', $info($mock, $order['id'])['status']);
        $mock->digicert('PUT', "order/certificate/{$order['id']}/status", ['status' => 'canceled', 'note' => '中止'])
            ->isError(400, 'order_not_pending');
    },

    '失効: 注文全体と、証明書 1 枚' => function (Mock $mock) use ($info, $issued, $reissue): void {
        [$id, $certificate] = $issued($mock, 'revoke.example.com');
        $reply = $mock->digicert('PUT', "order/certificate/$id/revoke", ['comments' => '不要になった']);
        same([201, 'revoke', 'pending'], [$reply->status, $reply->json()['type'], $reply->json()['status']]);
        same(204, $mock->digicert('PUT', "request/{$reply->json()['id']}/status", ['status' => 'rejected'])->status);
        same('issued', $info($mock, $id)['status']);

        // 証明書だけの失効では、注文は有効なまま
        $serial = $info($mock, $id)['certificate']['serial_number'];
        $reply = $mock->digicert('PUT', "certificate/$serial/revoke");
        same(204, $mock->digicert('PUT', "request/{$reply->json()['id']}/status", ['status' => 'approved'])->status);
        same('issued', $info($mock, $id)['status']);
        $mock->digicert('PUT', "certificate/$certificate/revoke")->isError(400, 'certificate_not_eligible_for_revocation');
        $reissue($mock, $id, ['revoke.example.com']);
        $mock->press('reject', $id);
        same('issued', $info($mock, $id)['status']);

        [$other] = $issued($mock, 'revoke2.example.com');
        $body = ['skip_approval' => true, 'revocation_reason' => 'superseded'];
        same(204, $mock->digicert('PUT', "order/certificate/$other/revoke", $body)->status);
        same('revoked', $info($mock, $other)['status']);
        $mock->digicert('PUT', "order/certificate/$other/revoke", $body)->isError(400, 'order_not_eligible_for_revocation');
        $mock->digicert('PUT', "order/certificate/$id/revoke", ['revocation_reason' => 'boredom'])
            ->isError(400, 'invalid_value:revocation_reason');
    },

    '更新、拇印とシリアル番号による検索' => function (Mock $mock) use ($info, $issued): void {
        [$old] = $issued($mock, 'renew.example.com');
        $certificate = $info($mock, $old)['certificate'];
        same($old, $info($mock, $certificate['thumbprint'])['id']);
        same($old, $info($mock, $certificate['serial_number'])['id']);
        $new = $mock->digicertOrder('ssl_dv_geotrust_flex', ['renew.example.com'], ['renewal_of_order_id' => $old]);
        same([true, $old], [$info($mock, $new['id'])['is_renewal'], $info($mock, $new['id'])['renewed_order_id']]);
        same([true, $new['id']], [$info($mock, $old)['is_renewed'], $info($mock, $old)['was_renewed_by_order_id']]);
        $body = ['certificate' => [
            'common_name' => 'renew.example.com', 'csr' => csr('renew.example.com'), 'signature_hash' => 'sha256',
        ], 'order_validity' => ['years' => 1], 'renewed_thumbprint' => $certificate['thumbprint']];
        $mock->digicert('POST', 'order/certificate/ssl_dv_geotrust_flex', $body)->isError(400, 'order_renewed_already');
    },

    '注文の一覧、絞り込み、状態の変化' => function (Mock $mock) use ($issued): void {
        $name = 'list-' . bin2hex(random_bytes(4)) . '.example.com';
        [$id] = $issued($mock, $name);
        $find = static fn (string $query): array => array_column($mock->digicert('GET', "order/certificate?$query")->json()['orders'], 'id');
        same([$id], $find(http_build_query(['filters' => ['common_name' => $name, 'status' => 'issued']])));
        same([$id], $find(http_build_query(['filters' => ['search' => '%' . substr($name, 0, 13)]])));
        same([], $find(http_build_query(['filters' => ['common_name' => $name, 'status' => 'revoked']])));
        same([$id], $find('sort=-id&limit=1'));
        $order = $mock->digicertOrder('ssl_dv_geotrust_flex', [$name], ['renewal_of_order_id' => $id]);
        $renewal = $order['id'];
        same([$renewal, $id], $find('sort=-id&limit=2'));
        same([$id], $find('sort=-date_created&limit=1&offset=1'));
        same([$id, $renewal], $find("sort=id&filters[common_name]=$name"));
        same([$renewal, $id], $find("sort=-status&filters[domain_name]=$name")); // needs_approval > issued
        same(200, $mock->digicert('GET', 'order/certificate?limit=1&sort[]=id&filters[status][]=issued&filters[id][]=1')->status);

        $list = $mock->digicert('GET', "order/certificate?filters[common_name]=$name")->json();
        same([[true, false], 2], [array_column($list['orders'], 'is_renewed'), $list['page']['total']]);
        $mock->digicert('PUT', "request/{$order['requests'][0]['id']}/status", ['status' => 'rejected']);
        same([['is_renewed' => false]], array_map(
            static fn (array $row): array => ['is_renewed' => $row['is_renewed']],
            $mock->digicert('GET', "order/certificate?filters[id]=$id")->json()['orders']
        ));

        $changes = $mock->digicert('GET', 'order/certificate/status-changes?minutes=5')->json()['orders'];
        $changes = array_column($changes, 'status', 'order_id');
        same(['issued', 'rejected'], [$changes[$id], $changes[$renewal]]);
        $mock->digicert('GET', 'order/certificate/status-changes?minutes=99999')->isError(400, 'time_frame_too_long');
    },

    'ドメイン単位の認証' => function (Mock $mock) use ($info): void {
        $domain = 'd' . bin2hex(random_bytes(4)) . '.example';
        $order = $mock->digicertOrder('ssl_basic', ["a.$domain", "b.$domain"], ['skip_approval' => true]);
        same([$domain, $domain], array_column($order['domains'], 'name'));
        $id = $order['domains'][0]['id'];
        same("admin@$domain", $mock->digicert('GET', "domain/$id/dcv/emails")->json()['base_emails'][0]);
        same(204, $mock->digicert('PUT', "domain/$id/dcv/emails")->status);
        $token = $mock->digicert('PUT', "domain/$id/dcv/method", ['dcv_method' => 'dns-cname-token'])->json()['dcv_token'];
        same('dcv.digicert.com', $token['verification_value']);
        $renewed = $mock->digicert('POST', "domain/$id/dcv/token")->json()['token'];
        check($renewed !== $token['token'], '乱数が変わっていません');
        same('active', $mock->digicert('PUT', "domain/$id/dcv/validate-token")->json()['status']);
        $details = $mock->digicert('GET', "domain/$id?include_dcv=true&include_validation=true")->json();
        same(['active', 'dns-cname-token'], [$details['status'], $details['dcv_method']]);

        // certificate_dcv_scope が fqdn なら、名前ごとに認証する
        $order = $mock->digicertOrder('ssl_basic', ["a.$domain", "b.$domain"], [
            'skip_approval' => true, 'certificate_dcv_scope' => 'fqdn',
        ]);
        same(["a.$domain", "b.$domain"], array_column($order['domains'], 'name'));
        $caa = $info($mock, $order['id'], '?include_caa_status=true')['caa_status_message'];
        same(["a.$domain", "b.$domain"], array_keys($caa));
    },

    '組織の登録と認証' => function (Mock $mock): void {
        $contact = ['first_name' => 'Taro', 'last_name' => 'Yamada', 'email' => 'taro@example.com'];
        $values = ['contacts' => null, 'organization_contact' => $contact] + Mock::organization();
        $reply = $mock->digicert('POST', 'organization', $values);
        same(201, $reply->status, $reply->body);
        $id = $reply->json()['id'];
        same($id, $mock->digicert('POST', 'organization', $values)->json()['id']);
        same([$values['name'], 'Taro'], [
            $mock->digicert('GET', "organization/$id")->json()['name'],
            $mock->digicert('GET', "organization/$id")->json()['organization_contact']['first_name'],
        ]);
        same([], $mock->digicert('GET', "organization/$id/validation")->json()['validations']);
        $mock->digicert('POST', "organization/$id/validation", ['validations' => [['type' => 'ev']]])
            ->isError(400, 'required_param:validations[0].verified_users');
        same(204, $mock->digicert('POST', "organization/$id/validation", ['validations' => [['type' => 'ov']]])->status);
        same('pending', $mock->digicert('GET', "organization/$id/validation")->json()['validations'][0]['status']);

        // 注文の組織認証が済むと、次の注文では組織認証が要らない
        $params = ['skip_approval' => true, 'dcv_method' => 'dns-txt-token', 'organization' => ['id' => $id]];
        $mock->press('approve_organization', $mock->digicertOrder('ssl_basic', ['org.example.com'], $params)['id']);
        same('active', $mock->digicert('GET', "organization/$id/validation")->json()['validations'][0]['status']);
        $order = $mock->digicertOrder('ssl_basic', ['org.example.com'], $params);
        same('issued', $mock->digicert('PUT', "order/certificate/{$order['id']}/check-dcv")->json()['order_status']);
    },

    '注文と一緒に提出した組織の認証' => function (Mock $mock) use ($info, $organizationStatus): void {
        // 注文が却下されれば、自動発行の設定にかかわらず完了しない
        $mock->settings(['issue_delay_ov' => '0']);
        $order = $mock->digicertOrder('ssl_basic', ['rejected.example.com']);
        $id = $info($mock, $order['id'])['organization']['id'];
        $path = "request/{$order['requests'][0]['id']}/status";
        same(204, $mock->digicert('PUT', $path, ['status' => 'rejected'])->status);
        same(['pending'], $organizationStatus($mock, $id));

        // 組織だけで提出し直せば、注文がなくても完了する
        $body = ['validations' => [['type' => 'ov']]];
        same(204, $mock->digicert('POST', "organization/$id/validation", $body)->status);
        same(['active'], $organizationStatus($mock, $id));
    },

    '製品の一覧と情報' => function (Mock $mock): void {
        $products = array_column($mock->digicert('GET', 'product')->json()['products'], 'name_id');
        foreach (['ssl_basic', 'ssl_securesite_flex', 'ssl_ev_securesite_flex', 'ssl_dv_geotrust_flex'] as $id) {
            check(in_array($id, $products, true), "$id がありません");
        }
        same('EV', $mock->digicert('GET', 'product/ssl_ev_securesite_flex')->json()['validation_type']);
        $mock->digicert('GET', 'product/nothing')->isError(404, 'not_found|product');
    },

    '設定: 自動承認と事前認証' => function (Mock $mock): void {
        $mock->settings(['digicert_auto_approve' => '1']);
        $order = $mock->digicertOrder('ssl_basic', ['auto.example.com']);
        same('approved', $order['requests'][0]['status']);
        $mock->settings(['digicert_prevalidated' => '1']);
        $order = $mock->digicertOrder('ssl_basic', ['now.example.com'], ['skip_approval' => true]);
        verify(array_column($order['certificate_chain'], 'pem'), ['now.example.com']);
    },
];
