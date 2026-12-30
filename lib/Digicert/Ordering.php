<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Http\Response;
use CertMock\Pki\Csr;
use CertMock\Pki\CsrException;
use CertMock\Util\Names;

/** 証明書の注文と再発行、CSR の差し替え。 */
final class Ordering extends Handler
{
    private const MAX_ORDER_YEARS = 3;
    private const DCV_SCOPES = ['base_domain', 'fqdn'];

    public function create(string $productId): Response
    {
        $input = Input::fromRequest($this->request);
        $product = Products::find($productId === 'ssl' ? self::hintedProduct($input) : $productId);
        if ($product === null) {
            throw ApiError::notFound('product');
        }
        $validation = $product['validation'];
        $certificate = $this->certificate($input, $product);
        [$termDays, $termEnd] = $this->orderValidity($input->object('order_validity'), $input);
        $scope = $input->choice('certificate_dcv_scope', self::DCV_SCOPES, 'base_domain');
        $params = ['certificate_dcv_scope' => $scope] + $this->orderParams($input, $validation);
        $alternativeId = $input->string('alternative_order_id', false, 64);
        $comments = $input->string('comments', false, 65535);
        $skipsApproval = $input->bool('skip_approval');
        $dcv = $this->dcv($input, $certificate['dns_names'], $validation, $scope);
        $usesAuthKey = $validation === 'dv' && $input->bool('use_auth_key');
        if ($usesAuthKey) {
            $input->string('auth_key_id', true); // 再発行の仕様書には、この項目がない
        }
        $certificate['params'] += self::dcvParams($dcv[0]['method'], $usesAuthKey);
        $organizations = new Organizations($this->app, $this->request, $this->account);
        [$organization, $isNewOrganization] = $validation === 'dv'
            ? [null, false]
            : $organizations->forOrder($input, $validation);
        $input->check();

        $certificate['csr'] = self::csr($certificate['csr']);
        $renewalOf = $this->renewedOrder($input);
        if ($organization !== null) {
            $certificate['subject'] = self::subject($organization, $validation);
            foreach (['organization_contact', 'technical_contact'] as $type) {
                $params[$type] = $params[$type] ?? $organizations->contacts($organization['id'])[$type] ?? null;
            }
        }

        $isApproved = $skipsApproval || $this->app->settings->enabled('digicert_auto_approve');
        $order = $this->orders->create([
            'provider' => 'digicert',
            'account' => $this->account,
            'product' => $product['id'],
            'product_name' => $product['name'],
            'validation' => $validation,
            'kind' => $product['kind'],
            'organization_id' => $organization['id'] ?? null,
            'term_days' => $termDays,
            'term_end' => $termEnd,
            'price' => number_format($product['price'] * (int) ceil($termDays / 366), 2, '.', ''),
            'external_number' => $alternativeId !== '' ? $alternativeId : null,
            'renewal_of' => $renewalOf,
            'params' => array_filter($params, static fn ($value): bool => $value !== null),
        ], $certificate, $dcv, $isApproved, $organization !== null && Organizations::isValidated($organization, $validation));
        $this->app->operation->orderId = $order['id'];
        $certificateId = (int) $order['certificate_id'];

        $response = ['id' => $order['id']];
        if ($isNewOrganization) {
            $response['organization'] = ['id' => $organization['id']];
        }
        $approvals = new Approvals($this->app);
        if (!$skipsApproval) {
            $requestId = $approvals->open('new_request', $order['id'], $certificateId, $isApproved, $comments);
            $response['requests'] = [['id' => $requestId, 'status' => $isApproved ? 'approved' : 'pending']];
        }
        if ($isApproved) {
            $approvals->proceed($certificateId);
            $response += $this->approvedFields($certificateId, $validation);
        }
        return Response::json($response, 201);
    }

    public function reissue(string $orderId): Response
    {
        $order = $this->order($orderId);
        if ($order['status'] === 'reissue_pending') {
            throw new ApiError(400, 'pending_reissue', 'A previous reissue request is still pending for the order.');
        }
        if ($order['status'] !== 'issued') {
            throw new ApiError(400, 'order_not_eligible_for_reissue', "The order status is {$order['status']}.");
        }
        $input = Input::fromRequest($this->request);
        $product = Products::find($order['product']);
        $certificate = $this->certificate($input, $product, true);
        $scope = $input->choice('certificate_dcv_scope', self::DCV_SCOPES, $order['params']['certificate_dcv_scope']);
        $dcv = $this->dcv($input, $certificate['dns_names'], $order['validation'], $scope);
        $usesAuthKey = $order['validation'] === 'dv' && $input->bool('use_auth_key');
        $randomValue = $dcv[0]['token'] ?? null;
        $certificate['params'] += self::dcvParams($dcv[0]['method'], $usesAuthKey);
        $skipsApproval = $input->bool('skip_approval');
        $comments = $input->string('comments', false, 65535);
        $input->check();
        $certificate['csr'] = self::csr($certificate['csr']);
        $dcv = $this->reuseDcv($order['id'], $dcv);

        $certificate['subject'] = $this->orders->latestCertificate($order['id'])['subject'];
        $isApproved = $skipsApproval || $this->app->settings->enabled('digicert_auto_approve');
        $certificateId = $this->orders->reissue($order['id'], $certificate, $dcv, $isApproved);

        $response = ['id' => $order['id']];
        $approvals = new Approvals($this->app);
        if ($skipsApproval) {
            $response['certificate_id'] = $certificateId;
        } else {
            $requestId = $approvals->open('reissue', $order['id'], $certificateId, $isApproved, $comments);
            $response['requests'] = [['id' => $requestId]];
        }
        if ($isApproved) {
            $approvals->proceed($certificateId);
            if ($randomValue !== null) {
                $response['dcv_random_value'] = $randomValue;
            }
        }
        return Response::json($response, 201);
    }

    public function updateCsr(string $orderId): Response
    {
        $certificate = $this->pendingCertificate($this->order($orderId));
        $input = Input::fromRequest($this->request);
        $csr = $input->string('csr', true, 65535);
        $input->check();
        $dcv = array_map(static fn (array $row): array => [
            'base' => $row['domain_name'],
            'approved' => $row['status'] === 'approved',
        ] + $row, $this->orders->dcv($certificate['id']));
        $this->orders->amend($certificate['id'], ['csr' => self::csr($csr)] + $certificate, $dcv);
        return self::noContent();
    }

    /** 承認済みの注文の応答に加わる項目。 @return array<string,mixed> */
    private function approvedFields(int $certificateId, string $validation): array
    {
        $certificate = $this->orders->certificate($certificateId);
        $dcv = $this->orders->dcv($certificateId);
        $fields = [];
        if ($validation !== 'dv') {
            foreach ($dcv as $row) {
                $domain = ['id' => $row['domain_id'], 'name' => $row['domain_name'], 'dns_name' => $row['dns_name']];
                $fields['domains'][] = $domain + ($row['method'] === 'email' ? [] : ['dcv_token' => self::token($row)]);
            }
        }
        $fields['certificate_id'] = $certificateId;
        if ($certificate['status'] === 'issued') {
            $fields['certificate_chain'] = (new Certificates($this->app, $this->request, $this->account))
                ->chainOf($certificate);
        } elseif ($dcv[0]['method'] !== 'email') {
            $fields['dcv_random_value'] = $dcv[0]['token'];
        }
        return $fields;
    }

    /** order/certificate/ssl で使う製品。 */
    private static function hintedProduct(Input $input): string
    {
        $products = ['' => 'ssl_basic', 'ov' => 'ssl_basic', 'ev' => 'ssl_ev_basic'];
        $hint = $input->object('product')->string('type_hint');
        if (!isset($products[$hint])) {
            throw new ApiError(400, 'ambiguous_product', 'The product.type_hint value could not be used to determine a product.');
        }
        return $products[$hint];
    }

    /**
     * certificate オブジェクトを読む。
     *
     * @param array{id:string, validation:string, kind:string} $product
     * @return array<string,mixed> Orders に渡す証明書の内容（csr は文字列のまま）
     */
    private function certificate(Input $input, array $product, bool $isReissue = false): array
    {
        $object = $input->object('certificate');
        $commonName = strtolower($object->string('common_name', true));
        $names = array_map('strtolower', $object->strings('dns_names'));
        $csr = $object->string('csr', true, 65535);
        // GeoTrust DV SSL 以外の DV（RapidSSL など）の注文では、仕様書にこの項目がない
        $isGeoTrustDv = $product['id'] === 'ssl_dv_geotrust_flex';
        $hash = $object->choice(
            'signature_hash',
            $isGeoTrustDv ? ['sha256'] : ['sha256', 'sha384', 'sha512'],
            'sha256',
            $isReissue || $isGeoTrustDv || $product['validation'] !== 'dv'
        );
        $platform = $object->object('server_platform')->int('id', $object->has('server_platform')) ?? -1;
        if (!Formats::isPlatform($platform)) {
            $object->object('server_platform')->invalid('id', 'Unknown server platform ID.');
        }
        $params = ['server_platform' => $platform] + $this->certificateValidity($object->object('cert_validity'));
        $names = array_values(array_unique(array_merge([$commonName], $names)));
        if ($commonName !== '') {
            self::checkNames($object, $input, $names, $product);
        }
        return [
            'common_name' => $commonName, 'dns_names' => $names, 'csr' => $csr,
            'signature_hash' => $hash, 'params' => $params,
        ];
    }

    /** 名前などの値は CSR からは読み取らず、鍵だけを使う。 */
    private static function csr(string $text): Csr
    {
        try {
            $csr = Csr::parse($text);
        } catch (CsrException $e) {
            throw new ApiError(400, 'csr_invalid_cannot_parse', $e->getMessage());
        }
        $isSupported = $csr->keyType === 'RSA'
            ? $csr->keySize >= 2048 && $csr->keySize <= 8192
            : in_array($csr->keySize, [256, 384], true);
        if (!$isSupported) {
            throw new ApiError(400, 'csr_unsupported_key_size', 'The CSR uses an unsupported key size.');
        }
        return $csr;
    }

    /**
     * @param array<int,string> $names 先頭が common_name
     * @param array{validation:string, kind:string} $product
     */
    private static function checkNames(Input $certificate, Input $input, array $names, array $product): void
    {
        $isEv = $product['validation'] === 'ev';
        $allowsWildcard = !$isEv && in_array($product['kind'], ['flex', 'wildcard'], true);
        if (strlen($names[0]) > 64) {
            $input->fail('rfc5280_common_name_too_long', 'The common name must not exceed 64 characters.');
        }
        foreach ($names as $i => $name) {
            $param = $i === 0 ? 'common_name' : 'dns_names';
            if (Names::isIp($name)) {
                if ($isEv) {
                    $certificate->invalid($param, "$name: IP addresses are not allowed on EV certificates.");
                } elseif (!Names::isPublicIp($name)) {
                    $input->fail('internal_names_not_allowed', "$name is a reserved IP address.");
                }
            } elseif (strpos($name, '.') === false) {
                $input->fail('internal_names_not_allowed', "$name is an internal name.");
            } elseif (!Names::isFqdn(Names::withoutWildcard($name))) {
                if ($i === 0) {
                    $input->fail('rfc5280_common_name_invalid', "$name is not a valid domain name.");
                } else {
                    $certificate->invalid($param, "$name is not a valid domain name.");
                }
            } elseif (Names::isWildcard($name) && !$allowsWildcard) {
                $certificate->invalid($param, "$name: wildcard domain names are not allowed on this product.");
            }
        }

        if ($product['kind'] === 'single') {
            // example.com と www.example.com の組だけは追加料金なしで 1 枚にできる
            $other = strncmp($names[0], 'www.', 4) === 0 ? substr($names[0], 4) : 'www.' . $names[0];
            if (array_diff($names, [$names[0], $other]) !== []) {
                $input->fail('product_name_limit_exceeded', 'You have exceeded the number of names allowed on this product.');
            }
        } elseif ($product['kind'] === 'wildcard') {
            $base = Names::withoutWildcard($names[0]);
            if (!Names::isWildcard($names[0])) {
                $certificate->invalid('common_name', 'The common name must be a wildcard domain name.');
            }
            foreach ($names as $name) {
                if (Names::withoutWildcard($name) !== $base && substr($name, -strlen(".$base")) !== ".$base") {
                    $input->fail('other_domain_on_wildcard', "$name does not match the common name.");
                }
            }
        }
    }

    /**
     * 注文の有効期間。
     *
     * @return array{0:int, 1:int|null} [日数, 終了時刻（日付で指定された場合のみ）]
     */
    private function orderValidity(Input $object, Input $input): array
    {
        $today = intdiv(time(), self::DAY) * self::DAY;
        // 同じ日付までを含めるので 1 日加える（2026-01-10 から 1 年なら 2027-01-10 の終わりまで）
        $limit = intdiv(strtotime('+' . self::MAX_ORDER_YEARS . ' years', $today) - $today, self::DAY) + 1;
        if ($object->has('custom_expiration_date')) {
            $date = $object->date('custom_expiration_date') ?? $today;
            $days = intdiv($date - $today, self::DAY) + 1;
            if ($days < 1 || $days > $limit) {
                $object->invalid('custom_expiration_date', 'The date must be within three years from today.');
            }
            return [$days, $date + self::DAY - 1];
        }
        if ($object->has('days')) {
            $days = (int) $object->int('days');
            if ($days < 1 || $days > 1095) {
                $object->invalid('days', 'The value must be between 1 and 1095.');
            }
            return [$days, null];
        }
        if (!$object->has('years')) {
            $input->missing('order_validity');
            return [1, null];
        }
        $years = (int) $object->int('years');
        if ($years < 1 || $years > self::MAX_ORDER_YEARS) {
            $object->invalid('years', 'The value must be between 1 and ' . self::MAX_ORDER_YEARS . '.');
            $years = 1;
        }
        return [intdiv(strtotime("+$years years", $today) - $today, self::DAY) + 1, null];
    }

    /**
     * 証明書の有効期間。注文の有効期間より長い指定は、発行時に注文の終わりで打ち切られる。
     *
     * @return array<string,mixed> 証明書の params に加える項目
     */
    private function certificateValidity(Input $object): array
    {
        $limit = $this->app->settings->int('max_cert_days');
        if ($object->has('custom_expiration_date')) {
            $date = $object->date('custom_expiration_date') ?? time();
            $days = intdiv($date - intdiv(time(), self::DAY) * self::DAY, self::DAY) + 1;
            if ($days < 1 || $days > $limit) {
                $object->invalid('custom_expiration_date', "The date must be within $limit days.");
            }
            return [
                'valid_till' => $date + self::DAY - 1,
                'cert_validity' => ['custom_expiration_date' => gmdate('Y-m-d', $date)],
            ];
        }
        if ($object->has('days')) {
            $days = (int) $object->int('days');
            if ($days < 1 || $days > $limit) {
                $object->invalid('days', "The value must be between 1 and $limit.");
            }
            return ['validity_days' => $days, 'cert_validity' => ['days' => $days]];
        }
        if ($object->has('years')) {
            // 業界の上限が 1 年より短くなったため、指定できても上限の日数で発行される
            return ['cert_validity' => ['years' => $object->int('years')]];
        }
        return [];
    }

    /**
     * 注文情報でそのまま返すだけの項目。
     *
     * @return array<string,mixed>
     */
    private function orderParams(Input $input, string $validation): array
    {
        $validity = $input->object('order_validity');
        $params = [
            'order_validity' => [],
            'container_id' => $input->object('container')->int('id', $input->has('container')),
            'auto_renew' => $input->bool('auto_renew') ? 1 : 0,
            'auto_reissue' => $input->bool('auto_reissue') ? 1 : 0,
            'custom_renewal_message' => $input->string('custom_renewal_message', false, 65535) ?: null,
            'disable_renewal_notifications' => $input->bool('disable_renewal_notifications'),
            'enable_guest_access' => $input->bool('enable_guest_access'),
            'server_licenses' => $input->int('server_licenses'),
        ];
        foreach (['custom_expiration_date', 'days', 'years'] as $unit) {
            if ($validity->has($unit)) {
                $params['order_validity'] = [$unit => $unit === 'custom_expiration_date' ? $validity->string($unit) : $validity->int($unit)];
                break;
            }
        }

        $payment = $input->string('payment_method') ?: 'balance';
        if (!in_array($payment, ['balance', 'profile', 'card'], true)) {
            $input->fail('invalid_payment_method', 'The specified payment method is not enabled.');
        }
        if ($payment === 'card') {
            foreach (['number', 'expiration_month', 'expiration_year', 'cvv', 'cardholder_name'] as $name) {
                $input->object('credit_card')->string($name, true);
            }
            foreach (['address', 'city', 'country'] as $name) {
                $input->object('billing_address')->string($name, true);
            }
        }
        $params['payment_method'] = $payment === 'profile' ? 'card' : $payment;

        foreach ($input->strings('additional_emails') as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $input->fail('email_not_valid_email_format', "The email address $email is not valid.");
            }
            $params['additional_emails'][] = $email;
        }
        foreach ($input->objects('custom_fields') as $field) {
            $id = (int) $field->int('metadata_id', true);
            $value = $field->string('value', true, 65535);
            $params['custom_fields'][] = ['metadata_id' => $id, 'label' => "Custom field $id", 'value' => $value];
        }
        $required = array_merge(['first_name', 'last_name'], $validation === 'dv' ? ['telephone'] : []);
        foreach (['organization_contact', 'technical_contact'] as $type) {
            if ($input->has($type)) {
                $params[$type] = Organizations::contact($input->object($type), $required);
            }
        }
        return $params;
    }

    /** 更新元の注文 ID。新規の注文なら null。 */
    private function renewedOrder(Input $input): ?int
    {
        // 仕様書では、拇印の指定はルートにも certificate にも現れる
        $thumbprint = $input->string('renewed_thumbprint') ?: $input->object('certificate')->string('renewed_thumbprint');
        $id = $input->int('renewal_of_order_id');
        if ($id === null && $thumbprint === '') {
            return null;
        }
        $order = $this->order($id !== null ? (string) $id : str_replace([':', ' '], '', $thumbprint));
        $renewedBy = $this->app->db->value(
            "SELECT id FROM orders WHERE renewal_of = ? AND status NOT IN ('rejected', 'canceled')",
            [$order['id']]
        );
        if ($renewedBy !== null) {
            throw new ApiError(400, 'order_renewed_already', "The order has already been renewed by order $renewedBy.");
        }
        if (!in_array($order['status'], ['issued', 'reissue_pending', 'expired'], true)) {
            throw new ApiError(400, 'order_not_eligible_for_renewal', "The order status is {$order['status']}.");
        }
        return $order['id'];
    }

    /**
     * ドメイン認証の一覧を作る。
     *
     * @param array<int,string> $names
     * @return array<int,array<string,mixed>>
     */
    private function dcv(Input $input, array $names, string $validation, string $scope): array
    {
        $method = self::dcvMethod($input, $validation, $names, 'email');
        $emails = [];
        foreach ($input->objects('dcv_emails') as $entry) {
            $name = strtolower($entry->string('dns_name', true));
            $domain = strtolower($entry->string('email_domain', true));
            $emails[$name] = strtolower($entry->email('email')); // 省略すると 5 つのアドレスすべてに送る
            if ($name !== '' && !in_array($name, $names, true)) {
                $entry->invalid('dns_name', "$name is not on the order.");
            } elseif ($domain !== '' && substr('.' . Names::withoutWildcard($name), -strlen(".$domain")) !== ".$domain") {
                $entry->invalid('email_domain', "The value must be the base domain of $name.");
            }
        }
        $isHttp = in_array($method, self::HTTP_METHODS, true);
        $token = $method === 'email' ? [] : self::randomValue();
        $rows = [];
        foreach ($names as $name) {
            $host = Names::withoutWildcard($name);
            // ファイルによる認証は FQDN ごとに行う。それ以外は上位ドメインの認証で足りる
            $isExact = $isHttp || $scope === 'fqdn' || Names::isIp($name);
            $rows[] = [
                'base' => $isExact ? $host : Names::registeredDomain($host),
                'dns_name' => $name,
                'method' => $method,
                'email' => $method === 'email' ? $emails[$name] ?? '' : '',
            ] + $token;
        }
        return $rows;
    }

    /**
     * この注文で認証したことのあるドメインは、もう一度認証しなくてよい。以前の認証を、その方法と一緒に引き継ぐ。
     *
     * @param array<int,array<string,mixed>> $dcv
     * @return array<int,array<string,mixed>>
     */
    private function reuseDcv(int $orderId, array $dcv): array
    {
        $approved = $this->app->db->all(
            "SELECT domains.name AS base, dcv.dns_name, dcv.method, dcv.email, dcv.token, dcv.token_expires_at
             FROM dcv JOIN domains ON domains.id = dcv.domain_id
             JOIN certificates ON certificates.id = dcv.certificate_id
             WHERE certificates.order_id = ? AND dcv.status = 'approved' ORDER BY dcv.id",
            [$orderId]
        );
        $names = [];
        $domains = [];
        foreach ($approved as $row) {
            $names[$row['dns_name']] = $row;
            if (!in_array($row['method'], self::HTTP_METHODS, true)) {
                $domains[$row['base']] = $row; // ファイルによる認証だけは、確認した FQDN にしか通用しない
            }
        }
        foreach ($dcv as $i => $row) {
            $previous = $domains[$row['base']] ?? $names[$row['dns_name']] ?? null;
            if ($previous !== null) {
                $dcv[$i] = ['approved' => true, 'dns_name' => $row['dns_name']] + $previous;
            }
        }
        return $dcv;
    }

    /**
     * 認証方法と、AuthKey を使うか。AuthKey はメール以外の方法を指定したときだけ働き、認証を待たずに発行される。
     *
     * @return array<string,mixed> 証明書の params に加える項目
     */
    private static function dcvParams(string $method, bool $usesAuthKey): array
    {
        return ['dcv_method' => $method] + ($usesAuthKey && $method !== 'email' ? ['use_auth_key' => true] : []);
    }

    /**
     * 証明書の件名に載せる組織情報。
     *
     * @param array<string,mixed> $organization
     * @return array<string,string>
     */
    private static function subject(array $organization, string $validation): array
    {
        $country = strtoupper($organization['country']);
        $subject = [
            'C' => $country, 'ST' => $organization['state'], 'L' => $organization['city'],
            'O' => $organization['name'] . ($organization['assumed_name'] !== '' ? " ({$organization['assumed_name']})" : ''),
        ];
        if ($validation === 'ev') {
            // 本物では DigiCert の審査担当者が登記情報から補う項目
            $subject += [
                'businessCategory' => 'Private Organization', 'jurisdictionC' => $country,
                'serialNumber' => 'MOCK-' . $organization['id'],
            ];
        }
        return $subject;
    }
}
