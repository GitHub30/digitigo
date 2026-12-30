<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Http\Response;

/** 承認リクエストの参照と処理、注文のキャンセル、失効。 */
final class Requests extends Handler
{
    private const REVOCATION_REASONS = [
        'unspecified', 'keyCompromise', 'affiliationChanged', 'superseded', 'cessationOfOperation',
    ];

    public function index(): Response
    {
        $rows = $this->app->db->all('SELECT * FROM requests ORDER BY id');
        [$rows, $page] = $this->paginate($rows, 1000);
        $requests = [];
        foreach ($rows as $row) {
            $order = $this->orders->find($row['order_id']);
            $product = Products::find($order['product']);
            $summary = [
                'id' => $order['id'],
                'certificate' => ['common_name' => $this->orders->certificate((int) $order['certificate_id'])['common_name']],
            ];
            if ($order['organization_id'] !== null) {
                $organization = (new Organizations($this->app, $this->request, $this->account))
                    ->summary($order['organization_id']);
                $summary['organization'] = ['id' => $organization['id'], 'name' => $organization['name']];
            }
            $container = OrderInfo::container($order);
            $summary['container'] = ['id' => $container['id'], 'name' => $container['name']];
            $summary['product'] = ['name_id' => $product['id'], 'name' => $product['name'], 'type' => $product['type']];
            $requests[] = self::summary($row) + ['requester' => self::USER, 'order' => $summary];
        }
        return Response::json(['requests' => $requests, 'page' => $page]);
    }

    public function show(string $requestId): Response
    {
        $row = $this->app->db->row('SELECT * FROM requests WHERE id = ?', [self::id($requestId)]);
        if ($row === null) {
            throw ApiError::notFound('request');
        }
        $order = $this->order((string) $row['order_id']);
        $result = self::summary($row);
        if ($row['status'] !== 'pending') {
            $result['date_processed'] = self::iso($row['processed_at']);
        }
        $result['requester'] = self::USER;
        if ($row['status'] !== 'pending') {
            $result += ['reviewer' => self::USER, 'processor' => self::USER];
        }
        $result['order'] = (new OrderInfo($this->app, $this->request, $this->account))->details($order);
        $result['comments'] = $row['comments'];
        if ($row['processor_comment'] !== '') {
            $result['processor_comment'] = $row['processor_comment'];
        }
        return Response::json($result);
    }

    public function updateStatus(string $requestId): Response
    {
        $input = Input::fromRequest($this->request);
        $status = $input->choice('status', ['submitted', 'pending', 'approved', 'rejected'], '', true);
        $comment = $input->string('processor_comment', false, 65535);
        $input->check();
        $orderId = $this->app->db->value('SELECT order_id FROM requests WHERE id = ?', [self::id($requestId)]);
        $this->app->operation->orderId = $orderId === null ? null : (int) $orderId;
        $approvals = new Approvals($this->app);
        if ($status === 'approved') {
            $approvals->approve(self::id($requestId), $comment);
        } elseif ($status === 'rejected') {
            $approvals->reject(self::id($requestId), $comment);
        } elseif ($orderId === null) {
            throw ApiError::notFound('request');
        }
        return self::noContent();
    }

    /** 注文または再発行のキャンセル。 */
    public function updateOrderStatus(string $orderId): Response
    {
        $order = $this->order($orderId);
        $input = Input::fromRequest($this->request);
        $status = strtolower($input->string('status', true)); // 仕様書の例には CANCELED も canceled もある
        $note = $input->string('note', false, 65535);
        if ($status === 'canceled' && $note === '') {
            $input->missing('note');
        }
        if (strpos($note, 'PRIVATE KEY-----') !== false) {
            $input->fail('note_contains_private_key', 'Never share private keys with any third party, including DigiCert.');
        }
        if (in_array($status, ['renewed', 'not_renewed'], true)) {
            $input->invalid('status', 'This status is for migrated orders only, and this mock server has none.');
        } elseif ($status !== '' && $status !== 'canceled') {
            $input->invalid('status', 'Allowed values: canceled, renewed, not_renewed');
        }
        $input->check();
        // 再発行は承認待ちでも取り消せる。新規注文の承認待ちは、リクエストの却下で取り消す
        if (!in_array($order['status'], ['pending', 'reissue_pending'], true)) {
            throw new ApiError(400, 'order_not_pending', "The order status is {$order['status']}.");
        }
        $this->orders->close($this->orders->latestCertificate($order['id'])['id'], 'canceled', $note);
        return self::noContent();
    }

    public function revokeOrder(string $orderId): Response
    {
        $order = $this->order($orderId);
        if (!in_array($order['status'], ['issued', 'expired'], true)) {
            throw new ApiError(400, 'order_not_eligible_for_revocation', "The order status is {$order['status']}.");
        }
        return $this->revoke($order, null);
    }

    /** 証明書 ID またはシリアル番号で指定した 1 枚だけを失効する。 */
    public function revokeCertificate(string $identifier): Response
    {
        $certificate = (new Certificates($this->app, $this->request, $this->account))->find($identifier);
        $order = $this->order((string) $certificate['order_id']);
        if ($order['status'] === 'reissue_pending') {
            throw new ApiError(400, 'pending_reissue', 'Certificates with a pending reissue cannot be revoked.');
        }
        if ($certificate['status'] !== 'issued') {
            throw new ApiError(
                400,
                'certificate_not_eligible_for_revocation',
                "The certificate status is {$certificate['status']}."
            );
        }
        return $this->revoke($order, $certificate['id']);
    }

    /** @param array<string,mixed> $order @param int|null $certificateId null なら注文全体 */
    private function revoke(array $order, ?int $certificateId): Response
    {
        $input = Input::fromRequest($this->request, false);
        $reason = $input->choice('revocation_reason', self::REVOCATION_REASONS, 'unspecified');
        // 仕様書の表では comment、例では comments
        $comments = $input->string('comments', false, 65535) ?: $input->string('comment', false, 65535);
        $skipsApproval = $input->bool('skip_approval');
        $input->check();

        $approvals = new Approvals($this->app);
        if ($skipsApproval) {
            $approvals->revoke($order['id'], $certificateId, $reason);
            return self::noContent();
        }
        $isApproved = $this->app->settings->enabled('digicert_auto_approve');
        $id = $approvals->open('revoke', $order['id'], $certificateId, $isApproved, $comments, $reason);
        if ($isApproved) {
            $approvals->revoke($order['id'], $certificateId, $reason);
        }
        $row = $this->app->db->row('SELECT * FROM requests WHERE id = ?', [$id]);
        return Response::json(self::summary($row) + ['requester' => self::USER, 'comments' => $comments], 201);
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function summary(array $row): array
    {
        return [
            'id' => $row['id'], 'date' => self::iso($row['created_at']), 'type' => $row['type'], 'status' => $row['status'],
        ];
    }
}
