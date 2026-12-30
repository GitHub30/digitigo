<?php
declare(strict_types=1);

/** CollectSSL で証明書を受け取り、サーバー証明書、中間、ルートの順に並べる。 */
$collect = static function (Mock $mock, string $order): array {
    $reply = $mock->sectigo('download/CollectSSL', ['orderNumber' => $order, 'queryType' => 1]);
    same('2', $reply->lines()[0], $reply->body);
    return array_reverse(pems($reply->body));
};

/** CollectSSL で分かる状態。0 = 審査中、1 = 発行済み、-20 = 却下、-21 = 失効 @param array<string,string> $certificate */
$status = static fn (Mock $mock, array $certificate): string
    => $mock->sectigo('download/CollectSSL', $certificate + ['queryType' => 0])->lines()[0];

/** 発行したあと、別の鍵での再発行を申請した注文 @return array{0:string, 1:string, 2:string} [注文番号, 発行済みの証明書 ID, 審査中の証明書 ID] */
$reissuing = static function (Mock $mock, string $name): array {
    $show = ['showCertificateID' => 'Y', 'responseFormat' => 1];
    $order = $mock->sectigo('!AutoApplySSL', ['product' => 488, 'csr' => csr($name)] + $show + Mock::sectigoDefaults())->form();
    $mock->press('issue', $order['orderNumber']);
    $csr = csr($name, [], 'new');
    $reissue = $mock->sectigo('!AutoReplaceSSL', ['orderNumber' => $order['orderNumber'], 'csr' => $csr] + $show)->form();
    return [$order['orderNumber'], $order['certificateID'], $reissue['certificateID']];
};

return [
    'DV を注文し、審査中から発行済みになるまで' => function (Mock $mock): void {
        $reply = $mock->sectigo('!AutoApplySSL', [
            'product' => 488, 'csr' => csr('www.example.com', [], 'rsa'), 'dcvMethod' => 'CNAME_CSR_HASH',
        ] + Mock::sectigoDefaults());
        [$code, $order, $cost, $hours] = $reply->lines();
        same(['0', '50.00', '1', 'text/plain; charset=UTF-8'], [$code, $cost, $hours, $reply->headers['content-type']]);

        $query = ['orderNumber' => $order, 'showExtStatus' => 'Y'];
        same(['0', 'Awaiting Validation', 'Complete'], $mock->sectigo('download/CollectSSL', $query + ['queryType' => 0])->lines());
        $mock->press('issue', $order);
        same('1', $mock->sectigo('download/CollectSSL', $query + ['queryType' => 0])->lines()[0]);

        $reply = $mock->sectigo('download/CollectSSL', $query + ['queryType' => 1]);
        $certificate = verify(array_reverse(pems($reply->body)), ['www.example.com', 'example.com'], 'rsa');
        same('/CN=www.example.com', $certificate['name']);
        same(199 * 86400 - 1, $certificate['validTo_time_t'] - $certificate['validFrom_time_t']);
        $lines = $reply->lines();
        same(['2', 'Issued', 'Complete', 'Authorized'], array_merge([$lines[0]], array_slice($lines, -3)));
    },

    '認証が済むと、待たずに発行される' => function (Mock $mock): void {
        $order = $mock->sectigoOrder(['product' => 488, 'csr' => csr('dcv.example.com')]);
        contains('2 件中 1 件完了', $mock->press('approve_domain', $order));
        contains('発行済み', $mock->press('approve_domain', $order));
    },

    '設定した時間がたつと、自動で発行される' => function (Mock $mock): void {
        $mock->settings(['issue_delay_dv' => '2']); // 1 秒だと、注文の直後に秒が変わったとき、次の行で発行済みになる
        $order = $mock->sectigoOrder(['product' => 488, 'csr' => csr('auto.example.com')]);
        $collect = ['orderNumber' => $order, 'queryType' => 0];
        same(['0'], $mock->sectigo('download/CollectSSL', $collect)->lines());
        usleep(2100000);
        same('1', $mock->sectigo('download/CollectSSL', $collect)->lines()[0]);
    },

    'responseFormat=1 では URL エンコード形式で返す' => function (Mock $mock): void {
        $reply = $mock->sectigo('!AutoApplySSL', [
            'product' => 488, 'csr' => csr('form.example.com'), 'responseFormat' => 1, 'uniqueValue' => 'abc123',
            'showCertificateID' => 'Y', 'showCertificateState' => 'Y',
        ] + Mock::sectigoDefaults());
        same('application/x-www-form-urlencoded', $reply->headers['content-type']);
        $fields = $reply->form();
        same(
            ['errorCode', 'orderNumber', 'totalCost', 'expectedDeliveryTime', 'certificateID', 'certificateStatus', 'uniqueValue'],
            array_keys($fields)
        );
        same(['0', 'Awaiting Validation', 'abc123'], [$fields['errorCode'], $fields['certificateStatus'], $fields['uniqueValue']]);
        $mock->press('issue', $fields['orderNumber']);

        $issued = $mock->sectigo('download/CollectSSL', [
            'certificateID' => $fields['certificateID'], 'queryType' => 2, 'responseFormat' => 1,
            'showValidityPeriod' => 'Y', 'showFQDN' => 'Y',
        ])->form();
        same(['2', '199', 'form.example.com', '365', 'Authorized'], [
            $issued['errorCode'], $issued['certificateDuration'], $issued['fqdn'], $issued['productTermDuration'], $issued['caaStatus'],
        ]);
        $pem = "-----BEGIN CERTIFICATE-----\n{$issued['certificate']}\n-----END CERTIFICATE-----\n";
        same((int) $issued['notAfter'], openssl_x509_parse($pem)['validTo_time_t']);
    },

    'ワイルドカードには元のドメインも含まれる' => function (Mock $mock) use ($collect): void {
        $order = $mock->sectigoOrder(['product' => 489, 'csr' => csr('*.example.com'), 'servers' => 3]);
        $mock->press('issue', $order);
        verify($collect($mock, $order), ['*.example.com', 'example.com']);
    },

    'OV には組織情報が載る' => function (Mock $mock) use ($collect): void {
        $order = $mock->sectigoOrder(['product' => 24, 'csr' => csr('ov.example.com')]);
        $mock->press('approve_organization', $order);
        $mock->press('issue', $order);
        $certificate = verify($collect($mock, $order), ['ov.example.com', 'www.ov.example.com']);
        same(
            ['C' => 'JP', 'ST' => 'Tokyo', 'L' => 'Chiyoda-ku', 'O' => 'Example K.K.', 'CN' => 'ov.example.com'],
            $certificate['subject']
        );
        contains('2.23.140.1.2.2', $certificate['extensions']['certificatePolicies']);
    },

    'EV には登記情報が必要で、証明書にも載る' => function (Mock $mock) use ($collect): void {
        $params = ['product' => 337, 'csr' => csr('ev.example.com')] + Mock::sectigoDefaults();
        $mock->sectigoFails('-3', '!AutoApplySSL', $params);
        $order = $mock->sectigoOrder(['joiCountryName' => 'JP', 'companyNumber' => '0100-01-000000'] + $params);
        $mock->press('issue', $order);
        $certificate = verify($collect($mock, $order), ['ev.example.com', 'www.ev.example.com']);
        same(['Private Organization', '0100-01-000000'], [
            $certificate['subject']['businessCategory'], $certificate['subject']['serialNumber'],
        ]);
        contains('2.23.140.1.1', $certificate['extensions']['certificatePolicies']);

        $order = $mock->sectigoOrder(['joiCountryName' => 'JP', 'companyNumber' => '東京 第123号'] + $params);
        $mock->press('issue', $order);
        same('東京 第123号', openssl_x509_parse($collect($mock, $order)[0])['subject']['serialNumber']);
    },

    'マルチドメインの注文と再発行' => function (Mock $mock) use ($collect): void {
        $names = ['a.example.com', 'b.example.com', '*.example.net'];
        $order = $mock->sectigoOrder([
            'product' => 335, 'csr' => csr('ignored.example.com'), 'domainNames' => implode(',', $names),
            'primaryDomainName' => 'a.example.com',
            'dcvEmailAddresses' => 'admin@example.com,HTTPCSRHASH,CNAMECSRHASH',
        ]);
        $details = $mock->sectigo('!GetMDCDomainDetails', ['orderNumber' => $order])->form();
        same(['a.example.com', 'admin@example.com', 'Email Sent', 'HTTP CSR Hash', 'CNAME CSR Hash'], [
            $details['1_domainName'], $details['1_dcvMethod'], $details['1_dcvStatus'], $details['2_dcvMethod'], $details['3_dcvMethod'],
        ]);
        $mock->press('issue', $order);
        verify($collect($mock, $order), $names);

        $reply = $mock->sectigo('!AutoReplaceSSL', [
            'orderNumber' => $order, 'csr' => csr('ignored.example.com', [], 'new'), 'domainNames' => 'a.example.com,c.example.com',
            'primaryDomainName' => 'a.example.com', 'showReplOrderNumber' => 'Y', 'responseFormat' => 1,
        ])->form();
        same(["{$order}repl#1", '1'], [$reply['replOrderNumber'], $reply['expectedDeliveryTime']]);
        $mock->press('issue', $order);
        verify($collect($mock, "{$order}repl#1"), ['a.example.com', 'c.example.com'], 'new');
        verify($collect($mock, $order), $names); // 枝番のない番号は最初の証明書を指す
        $latest = $mock->sectigo('download/CollectSSL', ['baseOrderNumber' => $order, 'queryType' => 1]);
        verify(array_reverse(pems($latest->body)), ['a.example.com', 'c.example.com'], 'new');
    },

    '単一ドメインを再発行すると、同じ番号で新しい証明書を取得できる' => function (Mock $mock) use ($collect): void {
        $order = $mock->sectigoOrder(['product' => 488, 'csr' => csr('replace.example.com')]);
        $mock->press('issue', $order);
        $names = ['replace.example.com', 'www.replace.example.com'];
        verify($collect($mock, $order), $names);
        $reply = $mock->sectigo('!AutoReplaceSSL', ['orderNumber' => $order, 'csr' => csr('replace.example.com', [], 'new')]);
        same('0', $reply->lines()[0], $reply->body);
        same(['0'], $mock->sectigo('download/CollectSSL', ['orderNumber' => $order, 'queryType' => 0])->lines());
        $mock->press('issue', $order);
        verify($collect($mock, $order), $names, 'new');
    },

    '再発行を申請し直しても、同じ鍵で認証したドメインは認証済みのまま' => function (Mock $mock): void {
        $csr = csr('again.example.com');
        $order = $mock->sectigoOrder(['product' => 488, 'csr' => $csr]);
        $mock->press('issue', $order);
        foreach (['1 回目', '2 回目'] as $label) {
            $reply = $mock->sectigo('!AutoReplaceSSL', ['orderNumber' => $order, 'csr' => $csr]);
            same('0', $reply->lines()[0], $reply->body);
            contains('2 件中 2 件完了', $mock->admin(['page' => 'order', 'id' => $order])->body);
        }
    },

    '再発行の審査中に失効すると、発行済みの証明書が失効する' => function (Mock $mock) use ($status, $reissuing): void {
        [$order, $first, $second] = $reissuing($mock, 'during.example.com');
        same(['0'], $mock->sectigo('!AutoRevokeSSL', ['orderNumber' => $order])->lines());
        same(['-21', '0'], [$status($mock, ['certificateID' => $first]), $status($mock, ['certificateID' => $second])]);
        same('再発行の審査中', $mock->status($order));
        $mock->press('issue', $order);
        same(['1', '発行済み'], [$status($mock, ['orderNumber' => $order]), $mock->status($order)]);

        // 発行済みの証明書がもうなければ、再発行を取り下げる。有効な証明書はなくなるので、注文も終わる
        [$order, $first, $second] = $reissuing($mock, 'during2.example.com');
        $mock->sectigo('!AutoRevokeSSL', ['orderNumber' => $order]);
        same(['0'], $mock->sectigo('!AutoRevokeSSL', ['orderNumber' => $order])->lines());
        same(['-21', '-20'], [$status($mock, ['certificateID' => $first]), $status($mock, ['certificateID' => $second])]);
        same(['-21', '失効'], [$status($mock, ['orderNumber' => $order]), $mock->status($order)]);
        $mock->sectigoFails('-21', '!AutoRevokeSSL', ['orderNumber' => $order]);
        $mock->sectigoFails('-4', '!AutoReplaceSSL', ['orderNumber' => $order, 'csr' => csr('during2.example.com')]);
    },

    '再発行が却下されても、元の証明書を受け取れて、失効もできる' => function (Mock $mock) use ($status, $reissuing): void {
        $revoke = [
            'API' => static fn (string $order): array => $mock->sectigo('!AutoRevokeSSL', ['orderNumber' => $order])->lines(),
            '管理画面' => static fn (string $order): string => $mock->press('revoke', $order),
        ];
        foreach ($revoke as $label => $run) {
            [$order] = $reissuing($mock, 'rejected.example.com');
            $mock->press('reject', $order);
            same(['1', '発行済み'], [$status($mock, ['orderNumber' => $order]), $mock->status($order)], $label);
            $run($order);
            same(['-21', '失効'], [$status($mock, ['orderNumber' => $order]), $mock->status($order)], $label);
        }
    },

    '証明書の形式（ZIP、Netscape、PKCS#7）' => function (Mock $mock): void {
        $order = $mock->sectigoOrder(['product' => 488, 'csr' => csr('types.example.com')]);
        $mock->press('issue', $order);
        $binary = ['orderNumber' => $order, 'queryType' => 1, 'responseEncoding' => 1];
        $zip = $mock->sectigo('download/CollectSSL', $binary + ['responseType' => 0, 'responseMimeType' => 'application/zip']);
        same(['application/zip', 'PK'], [$zip->headers['content-type'], substr($zip->body, 0, 2)]);
        contains('types_example_com.crt', $zip->body);
        $text = $mock->sectigo('download/CollectSSL', ['orderNumber' => $order, 'queryType' => 1, 'responseType' => 2])->body;
        check(preg_match('/-----BEGIN PKCS7-----.+?-----END PKCS7-----/s', $text, $m) === 1, $text);
        check(openssl_pkcs7_read($m[0], $certificates), 'PKCS#7 を読めません');
        same(3, count($certificates));
        contains('BEGIN CERTIFICATE', $mock->sectigo('download/CollectSSL', [
            'orderNumber' => $order, 'queryType' => 1, 'responseType' => 1,
        ])->body);
        $mock->sectigoFails('-4', 'download/CollectSSL', ['orderNumber' => $order, 'queryType' => 2, 'responseType' => 0]);

        // ブラウザーがページやスクリプトとして開く形式は受け付けない
        foreach (['text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/javascript', 'multipart/x-mixed-replace'] as $type) {
            $mock->sectigoFails('-4', 'download/CollectSSL', [
                'orderNumber' => $order, 'queryType' => 2, 'responseMimeType' => $type,
            ]);
        }
        $type = 'application/x-x509-ca-cert';
        $reply = $mock->sectigo('download/CollectSSL', ['orderNumber' => $order, 'queryType' => 2, 'responseMimeType' => $type]);
        same($type, $reply->headers['content-type']);
    },

    '失効と、発行前の取り下げ' => function (Mock $mock): void {
        $order = $mock->sectigoOrder(['product' => 488, 'csr' => csr('revoke.example.com')]);
        $mock->press('issue', $order);
        same(['0'], $mock->sectigo('!AutoRevokeSSL', ['orderNumber' => $order, 'test' => 'Y'])->lines());
        same(['0'], $mock->sectigo('!AutoRevokeSSL', ['orderNumber' => $order, 'revocationReason' => '不要になった'])->lines());
        $mock->sectigoFails('-21', '!AutoRevokeSSL', ['orderNumber' => $order]);
        $mock->sectigoFails('-21', 'download/CollectSSL', ['orderNumber' => $order, 'queryType' => 1]);

        $pending = $mock->sectigoOrder(['product' => 488, 'csr' => csr('reject.example.com')]);
        same(['0'], $mock->sectigo('!AutoRevokeSSL', ['orderNumber' => $pending])->lines());
        $mock->sectigoFails('-20', 'download/CollectSSL', ['orderNumber' => $pending, 'queryType' => 1]);
    },

    'ドメイン認証の宛先一覧' => function (Mock $mock): void {
        $lines = $mock->sectigo('!GetDCVEmailAddressList', ['domainName' => '*.www.example.co.jp'])->lines();
        same(["domain_name\texample.co.jp", "level3_email\tadmin@example.co.jp"], array_slice($lines, 1, 2));
        same(12, count($lines));
        $json = $mock->sectigo('!GetDCVEmailAddressList', ['domainName' => 'example.com', 'responseFormat' => 2])->json();
        same([0, 5], [$json['error']['code'], count($json['data']['level2_email'])]);
        $mock->sectigoFails('-37', '!GetDCVEmailAddressList', ['domainName' => 'localhost']);
    },

    'ドメイン認証の方法の変更とメールの再送' => function (Mock $mock): void {
        $order = $mock->sectigoOrder([
            'product' => 488, 'csr' => csr('mail.example.com'), 'dcvEmailAddress' => 'admin@mail.example.com',
        ]);
        same('0', $mock->sectigo('!ResendDCVEmail', ['orderNumber' => $order])->form()['errorCode']);
        $update = ['orderNumber' => $order, 'newMethod' => 'EMAIL', 'newDCVEmailAddress' => 'nobody@example.com'];
        $mock->sectigoFails('-4', '!AutoUpdateDCV', $update);
        $reply = $mock->sectigo('!AutoUpdateDCV', ['orderNumber' => $order, 'newMethod' => 'HTTP_CSR_HASH'])->form();
        same(['errorCode' => '0', 'errorMessage' => 'Successful'], $reply);
        contains('http://mail.example.com/.well-known/pki-validation/', $mock->admin(['page' => 'order', 'id' => $order])->body);
    },

    '認証方法を変更できるのは、認証が済んでいない名前だけ' => function (Mock $mock): void {
        $order = $mock->sectigoOrder(['product' => 24, 'csr' => csr('partly.example.com')]); // www.partly.example.com も含まれる
        $mock->press('approve_domain', $order);
        $update = ['orderNumber' => $order, 'newMethod' => 'CNAME_CSR_HASH'];
        same('0', $mock->sectigo('!AutoUpdateDCV', $update)->form()['errorCode']);
        same(1, substr_count($mock->admin(['page' => 'order', 'id' => $order])->body, '<code>CNAME_CSR_HASH</code>'));
        $mock->press('approve_domain', $order);
        $mock->sectigoFails('-47', '!AutoUpdateDCV', $update);
    },

    'パラメーターのエラー' => function (Mock $mock): void {
        $valid = ['product' => 488, 'csr' => csr('error.example.com')] + Mock::sectigoDefaults();
        $cases = [
            '引数の不足' => ['-3', ['csr' => '']],
            '未知の引数' => ['-2', ['unknownArgument' => 'x']],
            '製品コード' => ['-4', ['product' => 99999]],
            '期間' => ['-4', ['days' => 100]],
            '組織情報の不足' => ['-3', ['organizationName' => '']],
            '国コード' => ['-7', ['countryName' => 'XX']],
            'Base64' => ['-9', ['csr' => '-----BEGIN CERTIFICATE REQUEST-----\n!!!\n-----END CERTIFICATE REQUEST-----']],
            '解釈できない CSR' => ['-10', ['csr' => base64_encode('not a csr')]],
            '短い鍵' => ['-13', ['csr' => csr('error.example.com', [], 'weak')]],
            '単一ドメイン製品のワイルドカード' => ['-5', ['csr' => csr('*.example.com')]],
            'ワイルドカード製品の単一ドメイン' => ['-6', ['product' => 489]],
            '認証方法' => ['-4', ['dcvMethod' => 'FAX']],
        ];
        foreach ($cases as $label => [$code, $params]) {
            $reply = $mock->sectigo('!AutoApplySSL', $params + $valid);
            same($code, $reply->lines()[0], $label);
        }
        same(-17, (int) $mock->send('GET', "{$mock->url}/!AutoApplySSL")->body);
        same('-3', $mock->sectigo('!AutoApplySSL', ['loginName' => ''] + $valid)->lines()[0]);
        $mock->sectigoOrder(['uniqueValue' => 'unique1'] + $valid);
        $mock->sectigoFails('-55', '!AutoApplySSL', ['uniqueValue' => 'unique1'] + $valid);
        $mock->sectigoFails('-4', 'download/CollectSSL', ['orderNumber' => 1, 'queryType' => 0]);
        $mock->sectigoFails('-4', '!AutoApplySSL', ['product' => 335, 'csr' => csr('error.example.com', ["error.example.com\n"])] + $valid);
    },

    '社内用の証明書に使えるのは、ホスト名とプライベート IP アドレスだけ' => function (Mock $mock): void {
        $params = ['product' => 44, 'csr' => csr('ignored')] + Mock::sectigoDefaults();
        foreach (['server01', 'file_server', '192.168.1.10'] as $name) {
            $mock->sectigoOrder(['commonName' => $name] + $params);
        }
        $cases = ["\xFFhost" => '-4', '<b>host</b>' => '-4', 'my host' => '-4', '*' => '-5', 'www.example.com' => '-18', '8.8.8.8' => '-19'];
        foreach ($cases as $name => $code) {
            same($code, $mock->sectigo('!AutoApplySSL', ['commonName' => $name] + $params)->lines()[0], bin2hex($name));
        }
    },

    'CSR はファイルとしても送れる' => function (Mock $mock, ?Server $server): void {
        $body = '';
        foreach (['product' => 488, 'csr' => csr('upload.example.com')] + Mock::LOGIN + Mock::sectigoDefaults() as $name => $value) {
            $file = $name === 'csr' ? '; filename="server.csr"' : '';
            $body .= "--boundary\r\nContent-Disposition: form-data; name=\"$name\"$file\r\n\r\n$value\r\n";
        }
        $body .= "--boundary--\r\n";
        $type = 'multipart/form-data; boundary=boundary';
        same('0', $mock->send('POST', "{$mock->url}/!AutoApplySSL", $body, ["Content-Type: $type"])->lines()[0]);
        if ($server !== null) {
            same('0', $server->cgi('POST', '/!AutoApplySSL', $type, $body)->lines()[0]);
        }
    },

    '他の loginName の注文は見えない' => function (Mock $mock): void {
        $order = $mock->sectigoOrder(['product' => 488, 'csr' => csr('owner.example.com')]);
        $mock->sectigoFails('-4', 'download/CollectSSL', ['orderNumber' => $order, 'queryType' => 0, 'loginName' => 'someone-else']);
    },

    'saspSessionID で出した注文は、loginName でも扱える' => function (Mock $mock) use ($status): void {
        $number = 'FON-' . bin2hex(random_bytes(4));
        $session = ['loginName' => '', 'loginPassword' => '', 'saspSessionID' => 'session-id-0001'];
        $params = ['product' => 488, 'csr' => csr('session.example.com'), 'foreignOrderNumber' => $number];
        $order = $mock->sectigoOrder($session + $params);
        $mock->press('issue', $order);
        same('1', $status($mock, ['orderNumber' => $order]));
        $mock->sectigoFails('-4', '!AutoApplySSL', ['checkFONIsUnique' => 'Y'] + $params + Mock::sectigoDefaults());
        same(['0'], $mock->sectigo('!AutoRevokeSSL', ['orderNumber' => $order, 'saspSessionID' => 'session-id-0002'] + $session)->lines());
        $mock->sectigoFails('-21', '!AutoRevokeSSL', ['orderNumber' => $order]);

        $order = $mock->sectigoOrder(['foreignOrderNumber' => ''] + $params);
        same(['0'], $mock->sectigo('!AutoRevokeSSL', ['orderNumber' => $order] + $session)->lines());
        same('-20', $status($mock, ['orderNumber' => $order]));
    },

    '設定: 認証情報の限定、HTTPS の強制、DV の組織情報' => function (Mock $mock): void {
        $list = ['domainName' => 'example.com'];
        $mock->settings(['sectigo_login' => 'reseller', 'sectigo_password' => 'top-secret-password']);
        same('0', $mock->sectigo('!GetDCVEmailAddressList', $list)->lines()[0]);
        $mock->sectigoFails('-16', '!GetDCVEmailAddressList', ['loginPassword' => 'wrong'] + $list);
        if (strncmp($mock->url, 'https:', 6) !== 0) {
            $mock->settings(['sectigo_require_https' => '1']);
            $mock->sectigoFails('-1', '!GetDCVEmailAddressList', $list);
        }
        $mock->settings(['sectigo_dv_requires_org' => '0']);
        $mock->sectigoOrder(['product' => 488, 'csr' => csr('noorg.example.com'), 'organizationName' => '', 'streetAddress1' => '']);
    },
];
