<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Http\Response;
use CertMock\Orders;
use CertMock\Pki\CertificateAuthority;
use CertMock\Util\Names;

/** 注文の参照。 */
final class OrderInfo extends Handler
{
    /** status-changes で一度に調べられる期間 */
    private const MAX_SECONDS = 7 * self::DAY;

    public function show(string $orderId): Response
    {
        return Response::json($this->details($this->order($orderId)));
    }

    /** 注文が増えても待たされないよう、絞り込みと並べ替えを先に済ませ、詳細は応答に載せる分だけを調べる。 */
    public function index(): Response
    {
        $rows = $this->app->db->all(
            "SELECT orders.*, certificates.common_name, certificates.dns_names
             FROM orders JOIN certificates ON certificates.id = orders.certificate_id
             WHERE orders.provider = 'digicert' ORDER BY orders.id"
        );
        $orders = array_values(array_filter(array_map([Orders::class, 'decode'], $rows), [$this, 'matchesFilters']));
        $sort = $this->request->query['sort'] ?? '';
        $key = is_string($sort) ? ltrim($sort, '-') : '';
        $column = ['id' => 'id', 'date_created' => 'created_at', 'status' => 'status'][$key] ?? null;
        if ($column !== null) {
            usort($orders, static fn (array $a, array $b): int => [$a[$column], $a['id']] <=> [$b[$column], $b['id']]);
            $orders = $sort === $key ? $orders : array_reverse($orders);
        }
        [$orders, $page] = $this->paginate($orders, 5000);
        $renewed = array_column($this->app->db->all(
            "SELECT renewal_of FROM orders WHERE renewal_of IS NOT NULL AND status NOT IN ('rejected', 'canceled')"
        ), 'renewal_of');
        $renewed = array_fill_keys($renewed, true);
        return Response::json([
            'orders' => array_map(fn (array $order): array => $this->listItem($order, isset($renewed[$order['id']])), $orders),
            'page' => $page,
        ]);
    }

    /** 指定した期間に状態が変わった注文。 */
    public function statusChanges(): Response
    {
        $query = $this->request->query;
        $range = $this->filters()['status_last_updated'] ?? '';
        if ($range !== '') {
            // 本物は MDT、モックは UTC として解釈する
            [$start, $end] = array_pad(explode('...', $range, 2), 2, '');
            $from = strtotime(trim($start) . ' UTC');
            $to = $end === '' ? time() : strtotime(trim($end) . (strlen(trim($end)) <= 10 ? ' 23:59:59 UTC' : ' UTC'));
            if ($from === false || $to === false) {
                throw new ApiError(400, 'invalid_value:status_last_updated', 'Use the format yyyy-MM-dd...yyyy-MM-dd.');
            }
        } elseif (isset($query['minutes']) || isset($query['seconds'])) {
            $to = time();
            $from = $to - 60 * (int) ($query['minutes'] ?? 0) - (int) ($query['seconds'] ?? 0);
        } else {
            throw new ApiError(400, 'required_param:minutes', 'Specify minutes, seconds or filters[status_last_updated].');
        }
        if ($to - $from > self::MAX_SECONDS) {
            throw new ApiError(400, 'time_frame_too_long');
        }
        $rows = $this->app->db->all(
            "SELECT id AS order_id, certificate_id, status FROM orders
             WHERE provider = 'digicert' AND status_changed_at BETWEEN ? AND ? ORDER BY status_changed_at DESC, id DESC",
            [$from, $to]
        );
        return Response::json($rows === [] ? new \stdClass() : ['orders' => $rows]);
    }

    public function reissues(string $orderId): Response
    {
        $order = $this->order($orderId);
        $list = [];
        foreach (array_reverse($this->orders->certificates($order['id'])) as $certificate) {
            if ($certificate['kind'] !== 'reissue') {
                continue;
            }
            $statuses = ['needs_approval' => 'pending', 'canceled' => 'rejected'];
            $item = ['id' => $certificate['id']];
            if ($certificate['pem'] !== null) {
                $item['thumbprint'] = $certificate['thumbprint'];
                $item['serial_number'] = strtolower($certificate['serial']);
            }
            $item['common_name'] = $certificate['common_name'];
            $item['dns_names'] = $certificate['dns_names'];
            $item['status'] = $statuses[$certificate['status']] ?? $certificate['status'];
            $item['date_created'] = self::iso($certificate['created_at']);
            if ($certificate['pem'] !== null) {
                $item['date_issued'] = self::iso($certificate['issued_at']);
                $item['valid_till'] = gmdate('Y-m-d', $certificate['valid_till']);
                $item['days_remaining'] = self::daysRemaining($certificate);
            }
            $item += [
                'csr' => self::crlf($certificate['csr']),
                'key_size' => $certificate['key_size'],
                'archived' => 0,
                'user_id' => self::USER['id'],
                'email' => self::USER['email'],
                'firstname' => self::USER['first_name'],
                'lastname' => self::USER['last_name'],
            ];
            if ($certificate['pem'] !== null) {
                $item += self::purchase($order, $certificate);
            }
            $list[] = $item;
        }
        return Response::json(['certificates' => $list]);
    }

    /** 組織認証とドメイン認証の進み具合。 */
    public function validation(string $orderId): Response
    {
        $order = $this->order($orderId);
        $certificate = $this->orders->latestCertificate($order['id']);
        $isDv = $order['validation'] === 'dv';
        $result = [
            'order_id' => (string) $order['id'],
            'order_status' => $order['status'],
            'order_name_scope' => $order['params']['certificate_dcv_scope'],
            'order_dcv_method' => $certificate['params']['dcv_method'],
        ];
        if (!$isDv) {
            $organizations = new Organizations($this->app, $this->request, $this->account);
            $organization = $organizations->summary($order['organization_id']);
            $result['organization_id'] = (string) $organization['id'];
            $result['organization_name'] = $organization['name'];
            $result['organization_validations'] = [$this->organizationValidation($order, $organizations)];
        }
        foreach ($this->orders->dcv($certificate['id']) as $dcv) {
            $isApproved = $dcv['status'] === 'approved';
            $item = $isDv ? [] : ['domain_id' => (string) $dcv['domain_id']];
            $item['status'] = $isApproved ? 'approved' : 'unapproved';
            if ($isDv || ($this->request->query['include_risk_check'] ?? '') === 'true') {
                $item['risk_status'] = 'pass';
            }
            if (!$isApproved) {
                // OV と EV では、注文と異なる方法がドメインに設定されているときだけ method を返す
                $hasMethod = $isDv || $dcv['method'] !== $certificate['params']['dcv_method'];
                $item += ($hasMethod ? ['method' => $dcv['method']] : []) + ['name_scope' => $dcv['domain_name']];
            }
            $host = Names::withoutWildcard($dcv['dns_name']);
            $result['dns_name_validations'][] = $item + [
                'dns_names' => [$dcv['dns_name']],
                'base_domain' => Names::isIp($host) ? $host : Names::registeredDomain($host),
            ];
        }
        return Response::json($result);
    }

    /**
     * 注文情報（GET order/certificate/{order_id}）。リクエスト情報にも含まれる。
     *
     * @param array<string,mixed> $order
     * @return array<string,mixed>
     */
    public function details(array $order): array
    {
        $params = $order['params'];
        $product = Products::find($order['product']);
        $certificate = $this->orders->certificate((int) $order['certificate_id']);
        $renewedBy = $this->renewedBy($order['id']);
        $reissues = array_filter(
            $this->orders->certificates($order['id']),
            static fn (array $row): bool => $row['kind'] === 'reissue' && $row['issued_at'] !== null
        );

        $info = [
            'id' => $order['id'],
            'certificate' => $this->certificate($order, $certificate),
            'status' => $order['status'],
            'is_renewal' => $order['renewal_of'] !== null,
            'is_renewed' => $renewedBy !== null,
        ];
        if ($order['renewal_of'] !== null) {
            $info['renewed_order_id'] = $order['renewal_of'];
        }
        if ($renewedBy !== null) {
            $info['was_renewed_by_order_id'] = $renewedBy;
        }
        $info['date_created'] = self::iso($order['created_at']);
        if ($order['organization_id'] !== null) {
            $info['organization'] = (new Organizations($this->app, $this->request, $this->account))
                ->summary($order['organization_id']);
        }
        $info['validity_years'] = $params['order_validity']['years'] ?? (int) ceil($order['term_days'] / 366);
        $info['order_validity'] = $params['order_validity'];
        if ($order['term_start'] !== null) {
            $info['order_valid_from'] = gmdate('Y-m-d', $order['term_start']);
            $info['order_valid_till'] = gmdate('Y-m-d', $order['term_end']);
        }
        $info += [
            'disable_renewal_notifications' => $params['disable_renewal_notifications'],
            'auto_renew' => $params['auto_renew'],
            'auto_reissue' => $params['auto_reissue'],
            'container' => self::container($order),
            'product' => ['name_id' => $product['id'], 'name' => $product['name'], 'type' => $product['type']]
                + ($order['validation'] === 'dv' ? [] : [
                    'validation_type' => $order['validation'],
                    'validation_name' => Products::VALIDATIONS[$order['validation']][0],
                    'validation_description' => Products::VALIDATIONS[$order['validation']][1],
                ])
                + ['csr_required' => true],
        ];
        foreach (['organization_contact', 'technical_contact'] as $type) {
            if (isset($params[$type])) {
                $contact = $params[$type];
                unset($contact['id']);
                $info[$type] = $contact + ['name' => "{$contact['first_name']} {$contact['last_name']}"];
            }
        }
        $info['user'] = self::USER;
        $info['purchased_dns_names'] = (int) self::purchase($order, $certificate)['purchased_dns_names'];
        $requests = $this->requests($order['id']);
        if ($requests !== []) {
            $info['requests'] = $requests;
        }
        $info += [
            'receipt_id' => (int) self::purchase($order, $certificate)['receipt_id'],
            'allow_duplicates' => $order['validation'] !== 'dv',
            'duplicates_count' => 0,
            'reissues_count' => count($reissues),
            'price' => (float) $order['price'],
            'currency' => 'USD',
            'user_assignments' => [self::USER_DETAILS],
            'is_out_of_contract' => false,
            'payment_method' => $params['payment_method'],
            'product_name_id' => $order['product'],
            'disable_issuance_email' => false,
            'dcv_method' => $certificate['params']['dcv_method'],
        ];
        foreach (['custom_fields', 'additional_emails', 'custom_renewal_message'] as $name) {
            if (isset($params[$name])) {
                $info[$name] = $params[$name];
            }
        }
        if ($order['external_number'] !== null) {
            $info['alternative_order_id'] = $order['external_number'];
        }
        $info += [
            'server_licenses' => $params['server_licenses'] ?? 1,
            'is_guest_access_enabled' => $params['enable_guest_access'],
            'is_multi_year_plan' => '1',
            'has_pending_request' => in_array('pending', array_column($requests, 'status'), true),
        ];
        if ($order['validation'] === 'ev') {
            $info['order_approval_complete'] = $order['org_status'] === 'approved';
        }
        $info['approver'] = $certificate['status'] === 'needs_approval' ? new \stdClass() : self::USER;
        $isPending = in_array($order['status'], ['needs_approval', 'pending', 'reissue_pending'], true);
        if ($isPending && ($this->request->query['include_caa_status'] ?? '') === 'true') {
            $names = $this->orders->latestCertificate($order['id'])['dns_names'];
            $info['caa_status_message'] = array_fill_keys($names, 'CAA check is not called yet');
        }
        return $info;
    }

    /** @param array<string,mixed> $order @return array{id:int, name:string, is_active:bool} */
    public static function container(array $order): array
    {
        return ['id' => $order['params']['container_id'] ?? self::CONTAINER['id']] + self::CONTAINER;
    }

    /**
     * 未発行なら ID や有効期間などは含まれない。
     *
     * @param array<string,mixed> $order
     * @param array<string,mixed> $certificate
     * @return array<string,mixed>
     */
    private function certificate(array $order, array $certificate): array
    {
        $isIssued = $certificate['pem'] !== null;
        $result = $certificate['status'] === 'needs_approval' ? [] : ['id' => $certificate['id']];
        if ($isIssued) {
            $result['thumbprint'] = $certificate['thumbprint'];
            $result['serial_number'] = strtolower($certificate['serial']);
        }
        $result += [
            'common_name' => $certificate['common_name'],
            'dns_names' => $certificate['dns_names'],
            'date_created' => self::iso($order['created_at']),
        ];
        if ($isIssued) {
            $result += [
                'date_issued' => self::iso($certificate['issued_at']),
                'valid_from' => gmdate('Y-m-d', $certificate['valid_from']),
                'valid_till' => gmdate('Y-m-d', $certificate['valid_till']),
                'days_remaining' => self::daysRemaining($certificate),
            ];
        }
        if (isset($certificate['params']['cert_validity'])) {
            $result['cert_validity'] = $certificate['params']['cert_validity'];
        }
        $result['csr'] = self::crlf($certificate['csr']);
        if ($order['organization_id'] !== null) {
            $result['organization'] = ['id' => $order['organization_id']];
        }
        $platform = $certificate['params']['server_platform'];
        if ($order['validation'] !== 'dv' || $platform !== -1) {
            $result['server_platform'] = Formats::platform($platform);
        }
        $issuer = "digicert-{$order['validation']}";
        $result += [
            'signature_hash' => $certificate['signature_hash'],
            'key_size' => $certificate['key_size'],
            'ca_cert' => [
                'id' => strtoupper(substr(sha1($issuer), 0, 16)),
                'name' => CertificateAuthority::names()[$issuer],
            ],
        ];
        return $isIssued ? $result + ['user_id' => self::USER['id']] + self::purchase($order, $certificate) : $result;
    }

    /** @return array<int,array<string,mixed>> */
    private function requests(int $orderId): array
    {
        $rows = $this->app->db->all('SELECT * FROM requests WHERE order_id = ? ORDER BY id', [$orderId]);
        return array_map(static fn (array $row): array => [
            'id' => $row['id'],
            'date' => self::iso($row['created_at']),
            'type' => $row['type'],
            'status' => $row['status'],
        ] + ($row['comments'] !== '' ? ['comments' => $row['comments']] : []), $rows);
    }

    private function renewedBy(int $orderId): ?int
    {
        $id = $this->app->db->value(
            "SELECT id FROM orders WHERE renewal_of = ? AND status NOT IN ('rejected', 'canceled')",
            [$orderId]
        );
        return $id === null ? null : (int) $id;
    }

    /** @param array<string,mixed> $order @return array<string,mixed> */
    private function listItem(array $order, bool $isRenewed): array
    {
        $certificate = $this->orders->certificate((int) $order['certificate_id']);
        $product = Products::find($order['product']);
        $organization = $order['organization_id'] === null
            ? []
            : (new Organizations($this->app, $this->request, $this->account))->summary($order['organization_id']);
        $reissues = (int) $this->app->db->value(
            "SELECT COUNT(*) FROM certificates WHERE order_id = ? AND kind = 'reissue' AND issued_at IS NOT NULL",
            [$order['id']]
        );
        $isIssued = $certificate['pem'] !== null;
        return [
            'id' => $order['id'],
            'certificate' => [
                'id' => $certificate['id'],
                'common_name' => $certificate['common_name'],
                'dns_names' => $certificate['dns_names'],
            ] + ($isIssued ? [
                'valid_till' => gmdate('Y-m-d', $certificate['valid_till']),
                'days_remaining' => self::daysRemaining($certificate),
            ] : []) + ['signature_hash' => $certificate['signature_hash']],
            'status' => $order['status'],
            'is_renewed' => $isRenewed,
            'date_created' => self::iso($order['created_at']),
            'organization' => array_intersect_key($organization, ['id' => 1, 'name' => 1]),
            'validity_years' => $order['params']['order_validity']['years'] ?? (int) ceil($order['term_days'] / 366),
            'disable_renewal_notifications' => $order['params']['disable_renewal_notifications'],
            'container' => array_intersect_key(self::container($order), ['id' => 1, 'name' => 1]),
            'product' => ['name_id' => $product['id'], 'name' => $product['name'], 'type' => $product['type']],
            'has_duplicates' => false,
            'has_reissues' => $reissues > 0,
            'reissues_count' => $reissues,
            'product_name_id' => $order['product'],
        ];
    }

    /** filters[...] に指定された値。 @return array<string,string> */
    private function filters(): array
    {
        $filters = $this->request->query['filters'] ?? [];
        return is_array($filters) ? array_filter($filters, 'is_string') : [];
    }

    /** filters[...] による絞り込み。対応していない項目は無視する。 @param array<string,mixed> $order index() で取り出した行 */
    private function matchesFilters(array $order): bool
    {
        $values = [
            'id' => [$order['id']],
            'status' => [$order['status']],
            'common_name' => [$order['common_name']],
            'domain_name' => array_merge([$order['common_name']], $order['dns_names']),
            'search' => [$order['common_name']],
            'product_name_id' => [$order['product']],
            'organization_id' => [$order['organization_id'] ?? ''],
            'certificate_id' => [$order['certificate_id']],
        ];
        foreach (array_intersect_key($this->filters(), $values) as $name => $filter) {
            $filter = strtolower($filter);
            $isPartial = strncmp($filter, '%', 1) === 0; // 先頭に % を付けると部分一致になる
            foreach ($values[$name] as $value) {
                $value = strtolower((string) $value);
                if ($isPartial ? strpos($value, substr($filter, 1)) !== false : $value === $filter) {
                    continue 2;
                }
            }
            return false;
        }
        return true;
    }

    /** @param array<string,mixed> $order @return array<string,mixed> */
    private function organizationValidation(array $order, Organizations $organizations): array
    {
        $isActive = $order['org_status'] === 'approved';
        $isEv = $order['validation'] === 'ev';
        [$name, $description] = Products::VALIDATIONS[$order['validation']];
        $validation = ['type' => $order['validation'], 'name' => $name, 'description' => $description];
        if ($isActive) {
            foreach ($organizations->validations($order['organization_id']) as $row) {
                if ($row['type'] === $order['validation'] && $row['status'] === 'active') {
                    $validation += ['date_created' => $row['date_created'], 'validated_until' => $row['validated_until']];
                }
            }
        }
        $validation['status'] = $isActive ? 'active' : 'pending';
        if ($isEv) {
            foreach ($organizations->contacts($order['organization_id'])['verified_contacts'] ?? [] as $contact) {
                $validation['verified_contacts'][] = [
                    'user_id' => (string) ($contact['id'] ?? 0),
                    'name' => "{$contact['first_name']} {$contact['last_name']}",
                ] + array_diff_key($contact, ['id' => 1]) + ['status' => $validation['status']];
            }
        }
        $steps = $isEv
            ? ['blacklist_fraud', 'operational_existence', 'place_of_business_verification', 'phone_number_verification',
                'approver_verification', 'approver_blacklist']
            : ['organization_type', 'organization_status', 'address_verification', 'blacklist_fraud', 'request_authenticity'];
        return $validation + ['verification_details' => array_fill_keys($steps, $isActive ? 'complete' : 'pending')];
    }

    /** 購入内容。 @return array{receipt_id:string, purchased_dns_names:string, purchased_wildcard_names:string} */
    private static function purchase(array $order, array $certificate): array
    {
        $wildcards = count(array_filter($certificate['dns_names'], [Names::class, 'isWildcard']));
        return [
            'receipt_id' => (string) ($order['id'] % 100000000 + 10000000),
            'purchased_dns_names' => (string) (count($certificate['dns_names']) - $wildcards),
            'purchased_wildcard_names' => (string) $wildcards,
        ];
    }

    /** @param array<string,mixed> $certificate */
    private static function daysRemaining(array $certificate): int
    {
        return max(0, intdiv($certificate['valid_till'] - time(), self::DAY));
    }

    private static function crlf(string $pem): string
    {
        return str_replace("\n", "\r\n", trim($pem));
    }
}
