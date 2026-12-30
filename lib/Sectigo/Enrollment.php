<?php
declare(strict_types=1);

namespace CertMock\Sectigo;

use CertMock\Http\Response;
use CertMock\Orders;
use CertMock\Pki\Csr;
use CertMock\Pki\CsrException;
use CertMock\Util\Names;

/** 証明書の注文（AutoApplySSL）と再発行（AutoReplaceSSL）。 */
final class Enrollment extends Handler
{
    private const PARAMS = self::LOGIN + [
        'saspSessionID' => 16, 'responseFormat' => Params::INT,
        'serverSoftware' => Params::INT, 'csr' => 32767, 'uniqueValue' => 20, 'signatureHash' => 64,
        'commonName' => 64, 'domainNames' => 32767, 'primaryDomainName' => 253, 'maxSubjectCNs' => Params::INT,
        'omitAdditionalFQDN' => Params::FLAG, 'caCertificateID' => Params::INT,
        // 組織情報
        'prioritiseCSRValues' => 1, 'organizationName' => -64, 'organizationalUnitName' => -64, 'postOfficeBox' => -40,
        'streetAddress1' => -128, 'streetAddress2' => -128, 'streetAddress3' => -128, 'localityName' => -128,
        'stateOrProvinceName' => -128, 'postalCode' => -40, 'countryName' => -2, 'dunsNumber' => -20,
        'companyNumber' => -64, 'joiLocalityName' => -128, 'joiStateOrProvinceName' => -128, 'joiCountryName' => -2,
        'assumedName' => -64, 'dateOfIncorporation' => 10,
        // ドメイン認証
        'dcvMethod' => 32, 'dcvEmailAddress' => -255, 'dcvEmailAddresses' => 32767, 'validationTokens' => 32767,
        'dcvTemplateID' => Params::INT,
        // 申請責任者と電話確認
        'appRepForename' => -64, 'appRepSurname' => -64, 'appRepEmailAddress' => -255, 'appRepTelephone' => -32,
        'appRepTitle' => -64, 'appRepFax' => -32, 'appRepOrganizationName' => -255,
        'appRepOrganizationalUnitName' => -64, 'appRepStreetAddress1' => -128, 'appRepStreetAddress2' => -128,
        'appRepStreetAddress3' => -128, 'appRepPostOfficeBox' => -128, 'appRepLocalityName' => -128,
        'appRepStateOrProvinceName' => -128, 'appRepPostalCode' => -40, 'appRepCountryName' => -2,
        'callbackMethod' => -1, 'isAppRepValidated' => Params::FLAG, 'isCallbackCompleted' => Params::FLAG,
        'callBackTemplateID' => Params::INT, 'languageName' => 32, 'IgnoreMasterAccount' => Params::FLAG,
        // 管理用
        'isCustomerValidated' => Params::FLAG, 'foreignOrderNumber' => -64, 'checkFONIsUnique' => Params::FLAG,
        'showCertificateID' => Params::FLAG, 'showCertificateState' => Params::FLAG,
        // eIDAS 証明書用（モックでは使わない）
        'organizationIdentifier' => 100, 'personalIdentifier' => 100, 'semanticsIdentifier' => 100,
        'ncaIdentifier' => 100, 'ncaName' => 100, 'accountServicingRole' => Params::FLAG,
        'paymentInitiationRole' => Params::FLAG, 'accountInformationRole' => Params::FLAG,
        'paymentServiceRole' => Params::FLAG,
    ];

    public const APPLY_PARAMS = self::PARAMS + [
        'product' => 64, 'years' => Params::INT, 'days' => Params::INT, 'servers' => Params::INT,
        'businessCategory' => -1, 'emailAddress' => -255, 'validationEmailAddress' => -255, 'contactEmailAddress' => -255,
        'maCreationTemplateID' => Params::INT, 'doAutoOV' => Params::FLAG, 'disableSWP' => Params::FLAG,
        'test' => Params::FLAG, 'idaEmailAddress' => -255, 'idaTelephoneNumber' => -32, 'idaFaxNumber' => -32,
    ];

    public const REPLACE_PARAMS = self::PARAMS + [
        'orderNumber' => 128, 'ignoreLateOrgDetailsChanges' => Params::FLAG, 'showValidityPeriod' => Params::FLAG,
        'showReplOrderNumber' => Params::FLAG,
        'exactOrder' => 32767, // 廃止済み。指定されても無視される
    ];

    private const SERVER_SOFTWARE_MAX = 36;
    private const SIGNATURE_HASHES = ['NO_PREFERENCE', 'INFER_FROM_CSR', 'PREFER_SHA2', 'PREFER_SHA1', 'REQUIRE_SHA2'];
    /** dcvEmailAddresses / validationTokens での表記 => 認証方法 */
    private const DCV_TOKENS = [
        'HTTPCSRHASH' => 'HTTP_CSR_HASH', 'HTTPSCSRHASH' => 'HTTPS_CSR_HASH',
        'CNAMECSRHASH' => 'CNAME_CSR_HASH', 'DNSTXTRNDVAL' => 'DNSTXT_RANDOM_VALUE',
    ];
    private const BUSINESS_CATEGORIES = ['b' => 'Private Organization', 'c' => 'Government Entity', 'd' => 'Business Entity'];

    /** 件名の属性 => [引数, CSR での属性名] */
    private const ORGANIZATION = [
        'O' => ['organizationName', 'O'], 'OU' => ['organizationalUnitName', 'OU'],
        'POBox' => ['postOfficeBox', 'postOfficeBox'], 'street' => ['streetAddress1', 'STREET'],
        'L' => ['localityName', 'L'], 'ST' => ['stateOrProvinceName', 'ST'],
        'postalCode' => ['postalCode', 'postalCode'], 'C' => ['countryName', 'C'],
    ];

    public function apply(): Response
    {
        $product = Products::parse($this->params->need('product'));
        $termDays = $this->termDays($product);
        $this->serverSoftware(true);
        if ($product['kind'] === 'wildcard' && !in_array((int) $this->params->need('servers'), range(1, 100), true)) {
            throw new ApiError(-4, 'servers');
        }
        $this->params->need('csr');
        $csr = $this->csr();
        [$commonName, $names] = $this->names($product['kind'], $product['validation'], $product['id'], $csr, null);
        $subject = $this->subject($csr, $product['validation'], null);
        $dcv = $this->dcv($product['kind'], $names, $commonName);
        $uniqueValue = $this->uniqueValue($csr, null);
        $this->checkForeignOrderNumber(null);
        $this->checkCallback();

        $years = (int) ceil($termDays / 366);
        $cost = $this->params->flag('test') ? 0 : $product['price'] * $years;
        $order = $this->orders->create([
            'provider' => 'sectigo',
            'account' => $this->account,
            'product' => (string) $product['id'],
            'product_name' => $product['name'],
            'validation' => $product['validation'],
            'kind' => $product['kind'],
            'term_days' => $termDays,
            'price' => number_format($cost, 2, '.', ''),
            'external_number' => $this->params->get('foreignOrderNumber'),
            'params' => $this->params->toArray(),
        ], [
            'common_name' => $commonName, 'dns_names' => $names, 'csr' => $csr,
            'unique_value' => $uniqueValue, 'subject' => $subject,
        ], $dcv, true);
        $this->app->operation->orderId = $order['id'];

        return $this->success([
            'orderNumber' => $order['id'],
            'totalCost' => $order['price'],
            'expectedDeliveryTime' => $this->expectedDeliveryTime($product['validation']),
        ] + $this->certificateFields((int) $order['certificate_id']));
    }

    public function replace(): Response
    {
        $this->params->need('orderNumber');
        // 枝番（1234repl#1）が付いていても、再発行の対象は注文全体
        [$order] = $this->locate('orderNumber');
        $previous = $this->orders->latestCertificate($order['id']);
        if ($order['status'] === 'expired') {
            throw new ApiError(-36);
        }
        if (!in_array($order['status'], ['pending', 'issued', 'reissue_pending'], true)) {
            throw new ApiError(-4, 'orderNumber');
        }
        $this->serverSoftware(false);

        $validation = $order['validation'];
        $csr = $this->params->has('csr') ? $this->csr() : Csr::parse($previous['csr']);
        [$commonName, $names] = $this->names($order['kind'], $validation, (int) $order['product'], $csr, $previous);
        $subject = $this->subject($csr, $validation, $previous['subject']);
        $certificate = [
            'common_name' => $commonName, 'dns_names' => $names, 'csr' => $csr,
            'unique_value' => $this->uniqueValue($csr, $previous), 'subject' => $subject,
        ];
        $dcv = $this->reuseDcv($order['id'], $csr, $this->dcv($order['kind'], $names, $commonName));
        $this->checkForeignOrderNumber($order);
        $this->checkCallback();

        if (in_array($previous['status'], Orders::OPEN, true)) {
            $this->orders->amend($previous['id'], $certificate, $dcv);
            $certificateId = $previous['id'];
        } else {
            $certificateId = $this->orders->reissue($order['id'], $certificate, $dcv, true);
        }
        if ($this->params->has('foreignOrderNumber')) {
            $this->app->db->update('orders', $order['id'], ['external_number' => $this->params->get('foreignOrderNumber')]);
        }

        // 組織認証が済んでいれば、残るのはドメイン認証だけ
        $hours = $this->expectedDeliveryTime($order['org_status'] === 'pending' ? $validation : 'dv');
        $fields = ['expectedDeliveryTime' => $hours] + $this->certificateFields($certificateId);
        if ($this->params->flag('showValidityPeriod')) {
            $fields += $this->productTerm($order);
        }
        if ($this->params->flag('showReplOrderNumber')) {
            $sequence = $this->orders->certificate($certificateId)['sequence'];
            $isNumbered = $order['kind'] === 'multi' && $sequence > 0;
            $fields['replOrderNumber'] = $order['id'] . ($isNumbered ? "repl#$sequence" : '');
        }
        return $this->success($fields);
    }

    /** @param array{id:int, name:string, validation:string, kind:string, price:int} $product */
    private function termDays(array $product): int
    {
        if ($product['id'] === Products::TRIAL) {
            return 90;
        }
        if ($this->params->has('days')) {
            return (int) $this->params->choice('days', ['365', '730', '1095', '1461', '1826'], '');
        }
        $this->params->need('years');
        return 365 * (int) $this->params->choice('years', ['1', '2', '3'], '');
    }

    private function serverSoftware(bool $required): void
    {
        if ($required) {
            $this->params->need('serverSoftware');
        }
        $value = (int) $this->params->get('serverSoftware');
        if ($this->params->has('serverSoftware') && $value !== -1 && ($value < 1 || $value > self::SERVER_SOFTWARE_MAX)) {
            throw new ApiError(-4, 'serverSoftware');
        }
        $this->params->choice('signatureHash', self::SIGNATURE_HASHES, 'NO_PREFERENCE');
    }

    private function csr(): Csr
    {
        try {
            $csr = Csr::parse($this->params->get('csr'));
        } catch (CsrException $e) {
            $codes = [
                CsrException::BASE64 => -9, CsrException::DECODE => -10,
                CsrException::ALGORITHM => -11, CsrException::SIGNATURE => -12,
            ];
            throw new ApiError($codes[$e->reason] ?? -10);
        }
        $supported = $csr->keyType === 'RSA'
            ? $csr->keySize >= 2048 && $csr->keySize <= 8192
            : in_array($csr->keySize, [256, 384], true);
        if (!$supported) {
            throw new ApiError(-13);
        }
        return $csr;
    }

    /**
     * 証明書の CN と SAN を決める。
     *
     * @param array<string,mixed>|null $previous 再発行なら直前の証明書
     * @return array{0:string, 1:array<int,string>} [CN（入れない場合は空）, SAN]
     */
    private function names(string $kind, string $validation, int $product, Csr $csr, ?array $previous): array
    {
        if ($kind === 'multi') {
            return $this->multiDomainNames($validation, $product, $csr, $previous);
        }
        $name = $csr->attribute('CN');
        if ($this->params->has('commonName')) {
            $name = $this->params->get('commonName');
        } elseif ($previous !== null && !$this->params->has('csr')) {
            $name = $previous['common_name'];
        }
        $name = strtolower($name);
        if ($name === '') {
            throw new ApiError(-8);
        }
        if ($kind === 'wildcard' && !Names::isWildcard($name)) {
            throw new ApiError(-6);
        }
        if ($kind === 'single' && strpos($name, '*') !== false) {
            throw new ApiError(-5);
        }
        $source = $this->params->has('commonName') ? 'commonName' : 'csr';
        if ($product === Products::INTRANET) {
            if (Names::isFqdn($name)) {
                throw new ApiError(-18);
            }
            if (Names::isPublicIp($name)) {
                throw new ApiError(-19);
            }
            if (!Names::isIp($name) && !Names::isHostName($name)) {
                throw new ApiError(-4, $source);
            }
            return [$name, [$name]];
        }
        if (Names::isIp($name)) {
            throw new ApiError(-35);
        }
        if (!Names::isFqdn(Names::withoutWildcard($name))) {
            throw new ApiError(-4, $source);
        }
        if ($this->params->flag('omitAdditionalFQDN')) {
            return [$name, [$name]];
        }
        if ($kind === 'wildcard') {
            return [$name, [$name, Names::withoutWildcard($name)]];
        }
        // example.com には www.example.com を、www.example.com には example.com を追加する
        $additional = strncmp($name, 'www.', 4) === 0 ? substr($name, 4) : 'www.' . $name;
        return [$name, Names::isFqdn($additional) ? [$name, $additional] : [$name]];
    }

    /**
     * @param array<string,mixed>|null $previous
     * @return array{0:string, 1:array<int,string>}
     */
    private function multiDomainNames(string $validation, int $product, Csr $csr, ?array $previous): array
    {
        $isUcc = in_array($product, Products::UCC, true);
        $names = $this->params->has('domainNames') ? $this->params->list('domainNames') : $csr->names;
        if ($names === [] && $previous !== null && !$this->params->has('csr')) {
            $names = $previous['dns_names'];
        }
        if ($names === []) {
            throw new ApiError(-3, 'domainNames');
        }
        $names = array_map('strtolower', $names);
        $source = $this->params->has('domainNames') ? 'domainNames' : 'csr';
        foreach ($names as $name) {
            if ($validation === 'ev' && Names::isWildcard($name)) {
                throw new ApiError(-5);
            }
            if ($validation === 'ev' && Names::isIp($name)) {
                throw new ApiError(-35);
            }
            if (!Names::isIp($name) && !Names::isFqdn(Names::withoutWildcard($name))) {
                throw new ApiError(-4, $source);
            }
        }

        $primary = strtolower($this->params->get('primaryDomainName'));
        if ($primary !== '' && !in_array($primary, $names, true)) {
            throw new ApiError(-4, 'primaryDomainName');
        }
        if ($primary === '' && $isUcc) {
            $primary = strtolower($csr->attribute('CN'));
            if ($primary !== '' && !Names::isFqdn(Names::withoutWildcard($primary))) {
                throw new ApiError(-4, 'csr');
            }
            // dcvEmailAddresses と domainNames の対応を崩さないよう、足りなければ末尾に加える
            $names[] = $primary;
        }
        $count = $this->params->choice('maxSubjectCNs', ['0', '1'], strlen($primary) > 64 ? '0' : '1');
        if ($count === '1' && $primary === '' && $this->params->has('maxSubjectCNs')) {
            throw new ApiError(-3, 'primaryDomainName');
        }
        return [$count === '1' ? $primary : '', array_values(array_unique(array_filter($names, 'strlen')))];
    }

    /**
     * 証明書の件名に載せる組織情報。CSR と引数のどちらを使うかは prioritiseCSRValues に従う。
     *
     * @param array<string,string>|null $previous 再発行なら直前の証明書の件名
     * @return array<string,string> DV では常に空
     */
    private function subject(Csr $csr, string $validation, ?array $previous): array
    {
        // 再発行では Y と N だけが有効
        $priority = strtoupper($this->params->has('prioritiseCSRValues') ? $this->params->get('prioritiseCSRValues') : 'Y');
        if (!in_array($priority, $previous === null ? ['Y', 'N', 'P', 'C'] : ['Y', 'N'], true)) {
            throw new ApiError(-4, 'prioritiseCSRValues');
        }
        $values = [];
        foreach (self::ORGANIZATION as $attribute => [$name, $csrName]) {
            $fromParam = $priority === 'C' ? '' : $this->params->get($name);
            $fromCsr = $priority === 'P' ? '' : $csr->attribute($csrName);
            $values[$attribute] = $priority === 'Y'
                ? ($fromCsr !== '' ? $fromCsr : $fromParam)
                : ($fromParam !== '' ? $fromParam : $fromCsr);
        }

        if ($previous === null) {
            $this->requireOrganization($values, $validation, $priority);
        }
        $countries = ['C' => $values['C'], 'joiCountryName' => $validation === 'ev' ? $this->params->get('joiCountryName') : ''];
        foreach ($countries as $country) {
            if ($country !== '' && !Names::isCountry($country)) {
                throw new ApiError(-7, $country);
            }
        }
        if ($validation === 'dv') {
            return [];
        }

        $subject = ['C' => strtoupper($values['C']), 'ST' => $values['ST'], 'L' => $values['L'], 'O' => $values['O']];
        if ($validation === 'ev') {
            $category = strtolower($this->params->get('businessCategory'));
            if ($category !== '' && !isset(self::BUSINESS_CATEGORIES[$category])) {
                throw new ApiError(-4, 'businessCategory');
            }
            $subject += [
                'businessCategory' => self::BUSINESS_CATEGORIES[$category] ?? ($previous === null ? self::BUSINESS_CATEGORIES['b'] : ''),
                'jurisdictionC' => strtoupper($this->params->get('joiCountryName')),
                'jurisdictionST' => $this->params->get('joiStateOrProvinceName'),
                'jurisdictionL' => $this->params->get('joiLocalityName'),
                'serialNumber' => $this->params->get('companyNumber'),
            ];
        }
        if ($previous !== null) {
            // 指定のない項目は直前の証明書の値を引き継ぐ
            $subject = $this->params->flag('ignoreLateOrgDetailsChanges')
                ? $previous
                : array_filter($subject, 'strlen') + $previous;
        }
        return array_filter($subject, 'strlen');
    }

    /** @param array<string,string> $values */
    private function requireOrganization(array $values, string $validation, string $priority): void
    {
        if ($validation === 'dv' && !$this->app->settings->enabled('sectigo_dv_requires_org')) {
            return;
        }
        foreach (['O', 'street', 'L', 'postalCode', 'C'] as $attribute) {
            // localityName と stateOrProvinceName はどちらか一方があればよい
            if ($values[$attribute] === '' && !($attribute === 'L' && $values['ST'] !== '')) {
                throw $priority === 'C' ? new ApiError(-8) : new ApiError(-3, self::ORGANIZATION[$attribute][0]);
            }
        }
        if ($validation === 'ev') {
            $this->params->need('joiCountryName');
            $this->params->need('companyNumber');
            $date = $this->params->get('dateOfIncorporation');
            if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
                throw new ApiError(-4, 'dateOfIncorporation');
            }
        }
    }

    /**
     * ドメイン認証の一覧を作る。
     *
     * @param array<int,string> $names
     * @return array<int,array<string,mixed>>
     */
    private function dcv(string $kind, array $names, string $commonName): array
    {
        $method = $this->params->choice('dcvMethod', self::DCV_METHODS, 'EMAIL');
        $param = 'dcvMethod';
        if ($kind === 'multi') {
            $param = $this->params->has('validationTokens') ? 'validationTokens' : 'dcvEmailAddresses';
            $choices = $this->multiDomainDcv($param, $names, $method);
        } else {
            $email = $method === 'EMAIL' ? strtolower($this->params->get('dcvEmailAddress')) : '';
            if ($email !== '' && !Names::isDcvEmail($email, $commonName)) {
                throw new ApiError(-4, 'dcvEmailAddress');
            }
            $choices = array_fill_keys($names, [$method, $email]);
        }
        $random = self::randomValue(); // 1 回の申請に含まれるすべてのドメインで共通
        $rows = [];
        foreach ($choices as $name => [$method, $email]) {
            $name = (string) $name; // 数字だけのホスト名は配列のキーで int になる
            if (Names::isWildcard($name) && strncmp($method, 'HTTP', 4) === 0) {
                throw new ApiError(-4, $param);
            }
            $rows[] = [
                'base' => Names::withoutWildcard($name), // *.example.com は example.com と一緒に認証される
                'dns_name' => $name, 'method' => $method, 'email' => $email,
            ] + ($method === 'DNSTXT_RANDOM_VALUE' ? $random : []);
        }
        return $rows;
    }

    /**
     * domainNames と同じ順に並んだ dcvEmailAddresses（または validationTokens）を読む。
     *
     * @param array<int,string> $names
     * @return array<string,array{0:string, 1:string}> ドメイン名 => [認証方法, メールアドレス]
     */
    private function multiDomainDcv(string $param, array $names, string $default): array
    {
        if ($this->params->has('dcvEmailAddresses') && $this->params->has('validationTokens')) {
            throw new ApiError(-4, 'validationTokens');
        }
        $choices = array_fill_keys($names, [$default, '']);
        $values = $this->params->list($param);
        if ($values === []) {
            return $choices;
        }
        // 全ドメインをまとめて指定する値。例: ALLHTTPCSRHASH
        $token = strtoupper($values[0]);
        if (count($values) === 1 && strncmp($token, 'ALL', 3) === 0 && isset(self::DCV_TOKENS[substr($token, 3)])) {
            return array_fill_keys($names, [self::DCV_TOKENS[substr($token, 3)], '']);
        }
        $requested = array_map('strtolower', $this->params->list('domainNames')) ?: $names;
        if (count($values) !== count($requested)) {
            throw new ApiError(-4, $param);
        }
        foreach ($requested as $i => $name) {
            // 単一ドメインの注文と違い、宛先に使えないアドレスでも注文は受け付けられる（メールが送られないだけ）
            $method = self::DCV_TOKENS[strtoupper($values[$i])] ?? null;
            $choices[$name] = $method !== null ? [$method, ''] : ['EMAIL', strtolower($values[$i])];
        }
        return $choices;
    }

    /**
     * 同じ鍵による再発行では、認証済みのドメインをもう一度認証しなくてよい。
     *
     * @param array<int,array<string,mixed>> $dcv
     * @return array<int,array<string,mixed>>
     */
    private function reuseDcv(int $orderId, Csr $csr, array $dcv): array
    {
        $approved = array_column($this->app->db->all(
            "SELECT dns_name FROM dcv JOIN certificates ON certificates.id = dcv.certificate_id
             WHERE order_id = ? AND key_hash = ? AND dcv.status = 'approved'",
            [$orderId, $csr->keyHash()]
        ), 'dns_name');
        foreach ($dcv as $i => $row) {
            $dcv[$i]['approved'] = in_array($row['dns_name'], $approved, true);
        }
        return $dcv;
    }

    /**
     * 認証トークンを一意にするための値。以前と同じ CSR が使われたのに指定がなければ生成して返す。
     *
     * @param array<string,mixed>|null $previous
     */
    private function uniqueValue(Csr $csr, ?array $previous): string
    {
        $value = $this->params->get('uniqueValue');
        if (!preg_match('/^[A-Za-z0-9]*$/D', $value)) {
            throw new ApiError(-4, 'uniqueValue');
        }
        $used = array_column($this->app->db->all(
            "SELECT unique_value FROM certificates JOIN orders ON orders.id = certificates.order_id
             WHERE provider = 'sectigo' AND csr_hash = ?",
            [$csr->hash('sha256')]
        ), 'unique_value');
        if ($value !== '') {
            if (in_array($value, $used, true)) {
                throw new ApiError(-55);
            }
            return $value;
        }
        return $used === [] ? '' : bin2hex(random_bytes(10));
    }

    /** @param array<string,mixed>|null $order 再発行ならその注文 */
    private function checkForeignOrderNumber(?array $order): void
    {
        $number = $this->params->get('foreignOrderNumber');
        if ($number === '' || !$this->params->flag('checkFONIsUnique')) {
            return;
        }
        $accounts = array_column($this->app->db->all(
            "SELECT DISTINCT account FROM orders WHERE provider = 'sectigo' AND external_number = ? AND id <> ?",
            [$number, $order['id'] ?? 0]
        ), 'account');
        if (array_filter($accounts, [$this, 'owns']) !== []) {
            throw new ApiError(-4, 'foreignOrderNumber');
        }
    }

    private function checkCallback(): void
    {
        if ($this->params->has('callbackMethod') && !preg_match('/^[TL]$/iD', $this->params->get('callbackMethod'))) {
            throw new ApiError(-4, 'callbackMethod');
        }
        if ($this->params->flag('isCallbackCompleted') && !$this->params->flag('isAppRepValidated')) {
            throw new ApiError(-4, 'isAppRepValidated');
        }
        $country = $this->params->get('appRepCountryName');
        if ($country !== '' && !Names::isCountry($country)) {
            throw new ApiError(-7, $country);
        }
    }

    /** 発行までの見込み時間（時間）。実際の待ち時間は admin.php の設定で決まる。 */
    private function expectedDeliveryTime(string $validation): int
    {
        if ($validation === 'dv') {
            return 1;
        }
        return $validation === 'ev' ? 240 : ($this->params->flag('isCustomerValidated') ? 24 : 48);
    }

    /** @return array<string,string|int> */
    private function certificateFields(int $certificateId): array
    {
        $certificate = $this->orders->certificate($certificateId);
        $fields = [];
        if ($this->params->flag('showCertificateID')) {
            $fields['certificateID'] = $certificateId;
        }
        if ($this->params->flag('showCertificateState')) {
            $fields['certificateStatus'] = self::certificateStatus($certificate);
        }
        if ($certificate['unique_value'] !== '') {
            $fields['uniqueValue'] = $certificate['unique_value'];
        }
        return $fields;
    }
}
