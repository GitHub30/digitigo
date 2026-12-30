<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Http\Response;
use CertMock\Log;
use CertMock\Util\Names;

/**
 * ドメイン認証の確認と、認証方法の変更。注文単位とドメイン単位の両方がある。
 *
 * モックは DNS や Web サーバーを実際には調べない。確認が成功するかどうかは設定（digicert_check_dcv_ok）で決まる。
 */
final class Validation extends Handler
{
    private const WRONG_METHOD = "This domain's DCV method is set incorrectly for this action.";
    /** 認証方法 => 確認できなかったときのエラー */
    private const FAILURES = [
        'dns-txt-token' => ['invalid_dns_txt', 'Could not find a valid TXT record for one or more domains.'],
        'dns-cname-token' => ['invalid_dns_cname', 'Requested domain does not have a valid cname.'],
        'http-token' => [
            'file_random_value_not_found',
            'Could not find the random value at the expected file location for one or more domains.',
        ],
        'http-token-dynamic' => [
            'file_random_value_not_found',
            'Could not find the random value at the expected file location for one or more domains.',
        ],
        'token-based' => ['invalid_dns_txt', 'Could not find a valid TXT record for one or more domains.'],
    ];

    // ---- 注文単位 ----

    public function checkOrder(string $orderId): Response
    {
        $order = $this->order($orderId);
        $certificate = $this->pendingCertificate($order);
        $rows = $this->orders->dcv($certificate['id']);
        $input = Input::fromRequest($this->request, false);
        $only = [];
        foreach ($input->objects('dns_name_validations') as $entry) {
            $name = strtolower($entry->string('dns_name', true));
            if (!in_array($name, $certificate['dns_names'], true)) {
                $entry->invalid('dns_name', "$name is not on the order.");
            }
            $only[] = $name;
        }
        $input->check();
        if ($only !== []) {
            $rows = array_values(array_filter($rows, static fn (array $row): bool => in_array($row['dns_name'], $only, true)));
        }
        $this->check($rows);
        return Response::json([
            'order_status' => $this->orders->find($order['id'])['status'],
            'certificate_id' => $certificate['id'],
            'dcv_status' => 'valid',
            'dns_name_validations' => array_map(static fn (array $row): array => [
                'dns_name' => $row['dns_name'], 'status' => 'approved',
            ], $rows),
        ]);
    }

    public function changeOrderMethod(string $orderId): Response
    {
        $order = $this->order($orderId);
        $certificate = $this->pendingCertificate($order);
        $input = Input::fromRequest($this->request);
        $method = self::dcvMethod($input, $order['validation'], $certificate['dns_names']);
        $input->check();
        $rows = $this->orders->dcv($certificate['id']);
        $token = $this->change($rows, $method, false);
        $this->app->db->update('certificates', $certificate['id'], [
            'params' => Log::json(['dcv_method' => $method] + $certificate['params']),
        ]);
        return $token === [] ? self::noContent() : self::orderToken($token);
    }

    /** 注文の乱数を返す。期限が切れていれば作り直す。 */
    public function orderRandomValue(string $orderId): Response
    {
        $certificate = $this->pendingCertificate($this->order($orderId));
        $rows = $this->orders->dcv($certificate['id']);
        self::requireToken($rows);
        return self::orderToken($this->change($rows, self::current($rows)['method'], false));
    }

    public function resendOrderEmails(string $orderId): Response
    {
        $certificate = $this->pendingCertificate($this->order($orderId));
        $rows = $this->orders->dcv($certificate['id']);
        $input = Input::fromRequest($this->request, false);
        self::requireEmail($rows);
        foreach ($input->objects('domain_approval_emails') as $entry) {
            $domain = strtolower($entry->string('domain', true));
            $email = strtolower($entry->email('email', true));
            $matched = array_filter($rows, static fn (array $row): bool => in_array(
                $domain,
                [$row['dns_name'], Names::withoutWildcard($row['dns_name']), $row['domain_name']],
                true
            ));
            if ($matched === []) {
                $entry->invalid('domain', "$domain is not on the order.");
            }
            foreach ($matched as $row) {
                $this->orders->changeDcv($row['id'], ['method' => 'email', 'email' => $email]);
            }
        }
        $input->check();
        $this->auditResend($certificate, $this->orders->dcv($certificate['id']));
        return self::noContent();
    }

    // ---- ドメイン単位 ----

    public function domain(string $domainId): Response
    {
        $rows = $this->domainRows($domainId);
        $latest = $rows[0];
        $isPending = $latest['status'] !== 'approved';
        $order = $this->orders->find($latest['order_id']);
        $query = $this->request->query;
        $result = [
            'id' => $latest['domain_id'],
            'is_active' => true,
            'status' => $isPending ? 'pending' : 'active',
            'is_pending_validation' => $isPending,
            'name' => $latest['domain_name'],
            'date_created' => self::iso($rows[count($rows) - 1]['created_at']),
        ];
        $organizations = new Organizations($this->app, $this->request, $this->account);
        if ($order['organization_id'] !== null) {
            $summary = $organizations->summary($order['organization_id']);
            $result['organization'] = ['id' => $summary['id'], 'status' => 'active', 'name' => $summary['name'],
                'display_name' => $summary['display_name'], 'is_active' => '1'];
            if (($query['include_validation'] ?? '') === 'true') {
                $result['validations'] = array_map(static function (array $row) use ($isPending): array {
                    unset($row['verified_users']);
                    return $row + ['dcv_status' => $isPending ? 'pending' : 'complete'];
                }, $organizations->validations($order['organization_id']));
            }
        }
        if (($query['include_dcv'] ?? '') === 'true') {
            $result['dcv_method'] = $latest['method'];
            if ($latest['method'] !== 'email') {
                $result['dcv_token'] = self::token($latest);
            }
            if (!$isPending) {
                $expires = $latest['approved_at'] + 199 * self::DAY;
                $result['dcv_approval_datetime'] = self::iso($latest['approved_at']);
                $result['dcv_expiration_datetime'] = self::iso($expires);
                $result['dcv_expiration'] = ['ev' => gmdate('Y-m-d', $expires), 'ov' => gmdate('Y-m-d', $expires)];
                $result['dcv_approval_method'] = $latest['method'];
            }
        }
        $result['container'] = ['id' => OrderInfo::container($order)['id'], 'name' => self::CONTAINER['name']];
        $result['base_domain'] = Names::isIp($latest['domain_name'])
            ? $latest['domain_name']
            : Names::registeredDomain($latest['domain_name']);
        return Response::json($result);
    }

    public function checkDomain(string $domainId): Response
    {
        $this->check($this->domainRows($domainId, true));
        return Response::json(['status' => 'active']);
    }

    public function changeDomainMethod(string $domainId): Response
    {
        $rows = $this->domainRows($domainId, true);
        $input = Input::fromRequest($this->request);
        $method = self::dcvMethod($input, 'ov', array_column($rows, 'dns_name'));
        $input->check();
        if (self::current($rows)['method'] === $method) {
            return Response::json(new \stdClass());
        }
        $this->change($rows, $method, false);
        $row = self::current($this->domainRows($domainId, true));
        return Response::json($method === 'email'
            ? ['validation_emails' => ['name_scope' => $row['domain_name'], 'base_emails' => self::baseEmails($row)]]
            : ['dcv_token' => self::token($row)]);
    }

    /** ドメインの乱数を作り直す。 */
    public function newDomainToken(string $domainId): Response
    {
        $rows = $this->domainRows($domainId, true);
        self::requireToken($rows);
        $this->change($rows, self::current($rows)['method'], true);
        $token = self::token(self::current($this->domainRows($domainId, true)));
        unset($token['status']);
        if (isset($token['http_token_url'])) {
            $token['verification_value'] = $token['http_token_url'];
        }
        return Response::json($token);
    }

    public function domainEmails(string $domainId): Response
    {
        $row = $this->domainRows($domainId)[0];
        return Response::json([
            'name_scope' => $row['domain_name'],
            'base_emails' => self::baseEmails($row),
            'dns_txt_emails' => [],
        ]);
    }

    public function resendDomainEmails(string $domainId): Response
    {
        $rows = $this->domainRows($domainId, true);
        self::requireEmail($rows);
        $this->auditResend($this->orders->certificate($rows[0]['certificate_id']), $rows);
        return self::noContent();
    }

    // ---- 共通の処理 ----

    /** @param array<int,array<string,mixed>> $rows 確認するドメイン認証 */
    private function check(array $rows): void
    {
        $certificateIds = array_unique(array_column($rows, 'certificate_id'));
        $rows = array_filter($rows, static fn (array $row): bool => $row['status'] !== 'approved');
        foreach ($rows as $row) {
            if ($row['method'] === 'email') {
                throw new ApiError(400, 'invalid_dns_method');
            }
            if (!$this->app->settings->enabled('digicert_check_dcv_ok') || $row['token_expires_at'] < time()) {
                throw new ApiError(400, ...self::FAILURES[$row['method']]);
            }
        }
        foreach ($rows as $row) {
            $this->orders->approveDomain($row['id']);
        }
        // 再発行では、以前の認証を引き継いで、確認するドメインが 1 つも残っていないことがある
        foreach ($certificateIds as $certificateId) {
            $this->orders->issueIfValidated($certificateId);
        }
    }

    /**
     * 未完了のドメイン認証の方法を変える。
     *
     * @param array<int,array<string,mixed>> $rows
     * @param bool $renew 使える乱数が残っていても作り直す
     * @return array<string,mixed> token と token_expires_at。メール認証なら空
     */
    private function change(array $rows, string $method, bool $renew): array
    {
        $token = [];
        if ($method !== 'email') {
            $current = self::current($rows);
            $isUsable = !$renew && $current['token'] !== '' && $current['token_expires_at'] > time();
            $token = $isUsable
                ? ['token' => $current['token'], 'token_expires_at' => $current['token_expires_at']]
                : self::randomValue();
        }
        foreach ($rows as $row) {
            $isSame = $row['method'] === $method && ($token === [] || $row['token'] === $token['token']);
            if ($row['status'] !== 'approved' && !$isSame) {
                $this->orders->changeDcv($row['id'], ['method' => $method] + $token);
            }
        }
        return $token;
    }

    /**
     * 状態を代表する 1 件。未完了のものがあれば、それを優先する。
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<string,mixed>
     */
    private static function current(array $rows): array
    {
        foreach ($rows as $row) {
            if ($row['status'] !== 'approved') {
                return $row;
            }
        }
        return $rows[0];
    }

    /**
     * ドメイン ID に対応するドメイン認証（新しい順）。
     *
     * @param bool $pendingOnly 審査中の証明書のものだけに絞る
     * @return array<int,array<string,mixed>> 1 件以上
     */
    private function domainRows(string $domainId, bool $pendingOnly = false): array
    {
        $rows = $this->app->db->all(
            "SELECT dcv.*, domains.name AS domain_name, certificates.order_id, certificates.created_at,
                 certificates.status AS certificate_status
             FROM dcv JOIN domains ON domains.id = dcv.domain_id
             JOIN certificates ON certificates.id = dcv.certificate_id
             JOIN orders ON orders.id = certificates.order_id
             WHERE dcv.domain_id = ? AND orders.provider = 'digicert' ORDER BY dcv.id DESC",
            [self::id($domainId)]
        );
        if ($rows === []) {
            throw ApiError::notFound('domain');
        }
        $pending = array_values(array_filter($rows, static fn (array $r): bool => $r['certificate_status'] === 'pending'));
        if ($pendingOnly && $pending === []) {
            throw new ApiError(400, 'domain_not_pending', 'The domain is not pending validation.');
        }
        $this->app->operation->orderId = ($pending[0] ?? $rows[0])['order_id'];
        return $pendingOnly ? $pending : $rows;
    }

    /** @param array<int,array<string,mixed>> $rows */
    private static function requireToken(array $rows): void
    {
        if (self::current($rows)['method'] === 'email') {
            throw new ApiError(400, 'invalid_dcv_method', self::WRONG_METHOD);
        }
    }

    /** @param array<int,array<string,mixed>> $rows */
    private static function requireEmail(array $rows): void
    {
        if (self::current($rows)['method'] !== 'email') {
            throw new ApiError(400, 'invalid_dcv_method', self::WRONG_METHOD);
        }
    }

    /** @param array<string,mixed> $row @return array<int,string> */
    private static function baseEmails(array $row): array
    {
        return array_map(
            static fn (string $mailbox): string => "$mailbox@{$row['domain_name']}",
            Names::DCV_MAILBOXES
        );
    }

    /** @param array<string,mixed> $token */
    private static function orderToken(array $token): Response
    {
        return Response::json([
            'dcv_random_value' => $token['token'],
            'expiration_date' => self::iso($token['token_expires_at']),
        ]);
    }

    /**
     * 実際のメールは送らず、送ったことだけを記録する。
     *
     * @param array<string,mixed> $certificate
     * @param array<int,array<string,mixed>> $rows
     */
    private function auditResend(array $certificate, array $rows): void
    {
        $recipients = [];
        foreach ($rows as $row) {
            if ($row['status'] !== 'approved') {
                $recipients[$row['dns_name']] = $row['email'] !== '' ? [$row['email']] : self::baseEmails($row);
            }
        }
        $this->orders->audit(
            'domain.resend_email',
            'ドメイン認証メールを再送しました（実際には送信しません）',
            $certificate['order_id'],
            $certificate['id'],
            ['recipients' => $recipients]
        );
    }
}
