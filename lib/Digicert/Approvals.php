<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Services;

/**
 * 承認リクエスト。CertCentral の管理者による承認と却下に当たり、API と admin.php の両方から使う。
 */
final class Approvals
{
    private const LABELS = ['new_request' => '新規注文', 'reissue' => '再発行', 'revoke' => '失効'];

    private Services $app;

    public function __construct(Services $app)
    {
        $this->app = $app;
    }

    /**
     * リクエストを登録する。
     *
     * @param int|null $certificateId null なら注文全体（失効のみ）
     * @param bool $approved 登録と同時に承認済みにする（自動承認）
     */
    public function open(
        string $type,
        int $orderId,
        ?int $certificateId,
        bool $approved,
        string $comments = '',
        string $revocationReason = ''
    ): int {
        $id = $this->app->db->insert('requests', [
            'order_id' => $orderId,
            'certificate_id' => $certificateId,
            'type' => $type,
            'status' => $approved ? 'approved' : 'pending',
            'revocation_reason' => $revocationReason,
            'comments' => $comments,
            'created_at' => time(),
            'processed_at' => $approved ? time() : null,
        ]);
        $label = self::LABELS[$type];
        $this->app->orders->audit(
            'request.create',
            $approved ? "{$label}のリクエストを自動承認しました" : "{$label}のリクエストが承認待ちになりました",
            $orderId,
            $certificateId,
            ['request_id' => $id]
        );
        return $id;
    }

    public function approve(int $requestId, string $comment = ''): void
    {
        $request = $this->pending($requestId);
        $this->finish($request, 'approved', $comment);
        if ($request['type'] === 'revoke') {
            $this->revoke($request['order_id'], $request['certificate_id'], $request['revocation_reason']);
        } else {
            $this->proceed($request['certificate_id']);
        }
    }

    public function reject(int $requestId, string $comment = ''): void
    {
        $request = $this->pending($requestId);
        $this->finish($request, 'rejected', $comment);
        if ($request['type'] !== 'revoke') {
            $this->app->orders->close($request['certificate_id'], 'rejected', $comment);
        }
    }

    /** 承認が済んだ証明書を審査に進める。事前認証済みとみなせるなら、そのまま発行する。 */
    public function proceed(int $certificateId): void
    {
        $this->app->orders->startValidation($certificateId);
        $certificate = $this->app->orders->certificate($certificateId);
        $order = $this->app->orders->find($certificate['order_id']);
        $isPrevalidated = $order['validation'] === 'dv'
            ? !empty($certificate['params']['use_auth_key'])
            : $this->app->settings->enabled('digicert_prevalidated');
        if ($isPrevalidated) {
            $this->app->orders->issue($certificateId);
        }
    }

    /** @param int|null $certificateId null なら注文全体 */
    public function revoke(int $orderId, ?int $certificateId, string $reason): void
    {
        if ($certificateId === null) {
            $this->app->orders->revokeAll($orderId, $reason);
        } elseif ($this->app->orders->certificate($certificateId)['status'] === 'issued') {
            // 証明書だけを失効した場合、注文は有効なままで再発行できる
            $this->app->orders->revoke($certificateId, false, $reason);
        }
    }

    /** @return array<string,mixed> */
    private function pending(int $requestId): array
    {
        $request = $this->app->db->row('SELECT * FROM requests WHERE id = ?', [$requestId]);
        if ($request === null) {
            throw ApiError::notFound('request');
        }
        if ($request['status'] !== 'pending') {
            throw new ApiError(400, 'invalid_value:status', "The request has already been {$request['status']}.");
        }
        return $request;
    }

    /** @param array<string,mixed> $request */
    private function finish(array $request, string $status, string $comment): void
    {
        $this->app->db->update('requests', $request['id'], [
            'status' => $status, 'processor_comment' => $comment, 'processed_at' => time(),
        ]);
        $this->app->orders->audit(
            $status === 'approved' ? 'request.approve' : 'request.reject',
            self::LABELS[$request['type']] . 'のリクエストを' . ($status === 'approved' ? '承認しました' : '却下しました'),
            $request['order_id'],
            $request['certificate_id'],
            ['request_id' => $request['id']] + ($comment !== '' ? ['comment' => $comment] : [])
        );
    }
}
