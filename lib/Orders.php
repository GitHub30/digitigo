<?php
declare(strict_types=1);

namespace CertMock;

use CertMock\Pki\CertificateAuthority;
use CertMock\Pki\Csr;
use LogicException;
use PDOException;
use Throwable;

/**
 * 注文と証明書のライフサイクル。Sectigo / DigiCert / admin.php のすべてがここを通して状態を変える。
 *
 *   needs_approval → pending → issued → revoked / expired
 *         └──────────┴→ rejected / canceled
 *
 * 再発行中の注文は reissue_pending になり、発行・却下のどちらでも issued に戻る。
 * ただし Sectigo の注文は、元の証明書を失効したあとで再発行が却下されると revoked になる。
 * 書き込みはすべて呼び出し側のトランザクションの中で行う。
 */
final class Orders
{
    /** まだ発行されていない状態 */
    public const OPEN = ['needs_approval', 'pending'];
    /** 発行されずに終わった状態 */
    private const CLOSED = ['rejected', 'canceled'];

    private const JSON_COLUMNS = ['params', 'dns_names', 'subject'];
    private const DAY = 86400;

    private Db $db;
    private Settings $settings;
    private Log $log;
    private Operation $operation;
    private CertificateAuthority $ca;

    public function __construct(
        Db $db,
        Settings $settings,
        Log $log,
        Operation $operation,
        CertificateAuthority $ca
    ) {
        $this->db = $db;
        $this->settings = $settings;
        $this->log = $log;
        $this->operation = $operation;
        $this->ca = $ca;
    }

    // ---- 参照 ----

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return self::decode($this->db->row('SELECT * FROM orders WHERE id = ?', [$id]));
    }

    /** @return array<string,mixed>|null */
    public function certificate(int $id): ?array
    {
        return self::decode($this->db->row('SELECT * FROM certificates WHERE id = ?', [$id]));
    }

    /** 注文に属する証明書（古い順） @return array<int,array<string,mixed>> */
    public function certificates(int $orderId): array
    {
        $rows = $this->db->all('SELECT * FROM certificates WHERE order_id = ? ORDER BY sequence, id', [$orderId]);
        return array_map([self::class, 'decode'], $rows);
    }

    /**
     * もっとも新しい証明書。再発行の審査中ならその証明書。却下やキャンセルで終わった再発行は数えない。
     *
     * @return array<string,mixed>
     */
    public function latestCertificate(int $orderId): array
    {
        $certificates = $this->certificates($orderId);
        foreach (array_reverse($certificates) as $certificate) {
            if (!in_array($certificate['status'], self::CLOSED, true)) {
                return $certificate;
            }
        }
        return $certificates[0]; // 新規の注文そのものが却下やキャンセルで終わっている
    }

    /** @return array<int,array<string,mixed>> */
    public function dcv(int $certificateId): array
    {
        return $this->db->all(
            'SELECT dcv.*, domains.name AS domain_name FROM dcv JOIN domains ON domains.id = dcv.domain_id
             WHERE certificate_id = ? ORDER BY dcv.id',
            [$certificateId]
        );
    }

    /**
     * @param array<string,mixed>|null $row
     * @return array<string,mixed>|null
     */
    public static function decode(?array $row): ?array
    {
        foreach (self::JSON_COLUMNS as $column) {
            if (isset($row[$column])) {
                $values = json_decode((string) $row[$column], true);
                $row[$column] = is_array($values) ? $values : []; // 壊れた 1 件のせいで、一覧などを表示できなくならないように
            }
        }
        return $row;
    }

    // ---- 受付 ----

    /**
     * 新規注文を登録する。
     *
     * @param array<string,mixed> $order orders の列
     * @param array<string,mixed> $certificate certificates の列（csr は Csr オブジェクト）
     * @param array<int,array<string,mixed>> $dcv dcv の列（domain_id の代わりに base を渡す）
     * @return array<string,mixed> 登録した注文
     */
    public function create(array $order, array $certificate, array $dcv, bool $approved, bool $orgApproved = false): array
    {
        $now = time();
        $status = $approved ? 'pending' : 'needs_approval';
        $orderId = $this->db->insert('orders', [
            'status' => $status,
            'status_changed_at' => $now,
            'org_status' => $order['validation'] === 'dv' ? 'none' : ($orgApproved ? 'approved' : 'pending'),
            'params' => Log::json($order['params']),
            'created_at' => $now,
        ] + $order);
        $certificateId = $this->insertCertificate($orderId, 'new', 0, $status, $certificate, $dcv);
        $this->db->update('orders', $orderId, ['certificate_id' => $certificateId]);

        $name = $certificate['common_name'] !== '' ? $certificate['common_name'] : $certificate['dns_names'][0];
        $this->audit('order.create', "注文を受け付けました（{$order['product_name']} / {$name}）", $orderId, $certificateId);
        if ($approved) {
            $this->schedule($certificateId);
        }
        return $this->required($this->find($orderId));
    }

    /**
     * 発行済みの注文に再発行を登録する。
     *
     * @param array<string,mixed> $certificate
     * @param array<int,array<string,mixed>> $dcv
     */
    public function reissue(int $orderId, array $certificate, array $dcv, bool $approved): int
    {
        $sequence = 1 + (int) $this->db->value('SELECT MAX(sequence) FROM certificates WHERE order_id = ?', [$orderId]);
        $status = $approved ? 'pending' : 'needs_approval';
        $certificateId = $this->insertCertificate($orderId, 'reissue', $sequence, $status, $certificate, $dcv);
        $this->setOrderStatus($orderId, 'reissue_pending');
        $this->audit('certificate.reissue', "再発行を受け付けました（{$sequence} 回目）", $orderId, $certificateId);
        if ($approved) {
            $this->schedule($certificateId);
        }
        return $certificateId;
    }

    /**
     * 未発行の証明書の CSR や対象ドメインを差し替える（証明書 ID は変わらない）。
     *
     * @param array<string,mixed> $certificate
     * @param array<int,array<string,mixed>> $dcv
     */
    public function amend(int $certificateId, array $certificate, array $dcv): void
    {
        $current = $this->required($this->certificate($certificateId));
        $this->db->run('DELETE FROM dcv WHERE certificate_id = ?', [$certificateId]);
        $this->db->update('certificates', $certificateId, $this->certificateColumns($certificate));
        $this->insertDcv($certificateId, $dcv);
        $this->audit('certificate.amend', '未発行の証明書の内容を変更しました', $current['order_id'], $certificateId);
        if ($current['status'] === 'pending') {
            $this->schedule($certificateId);
        }
    }

    // ---- 審査 ----

    /** 承認待ちの証明書を審査（ドメイン認証・組織認証）に進める。 */
    public function startValidation(int $certificateId): void
    {
        $certificate = $this->required($this->certificate($certificateId));
        if ($certificate['status'] !== 'needs_approval') {
            return;
        }
        $this->db->update('certificates', $certificateId, ['status' => 'pending']);
        if ($certificate['kind'] === 'new') {
            $this->setOrderStatus($certificate['order_id'], 'pending');
        }
        $this->schedule($certificateId);
    }

    /**
     * ドメイン認証を完了させる。同じドメインの認証で足りる名前（example.com と www.example.com など）は、
     * まとめて認証済みになる。
     */
    public function approveDomain(int $dcvId): void
    {
        $dcv = $this->required($this->db->row('SELECT * FROM dcv WHERE id = ?', [$dcvId]));
        $certificate = $this->required($this->certificate($dcv['certificate_id']));
        $rows = $this->db->all(
            "SELECT * FROM dcv WHERE certificate_id = ? AND domain_id = ? AND status <> 'approved' ORDER BY id",
            [$certificate['id'], $dcv['domain_id']]
        );
        foreach ($rows as $row) {
            $this->db->update('dcv', $row['id'], ['status' => 'approved', 'approved_at' => time()]);
            $this->audit(
                'domain.approve',
                "ドメイン認証が完了しました（{$row['dns_name']} / {$row['method']}）",
                $certificate['order_id'],
                $certificate['id']
            );
        }
        $this->issueIfValidated($certificate['id']);
    }

    /** 未完了のドメイン認証の方法を変える。 @param array<string,mixed> $values method, email, token, token_expires_at */
    public function changeDcv(int $dcvId, array $values): void
    {
        $values += ['email' => '', 'token' => '', 'token_expires_at' => null];
        $this->db->update('dcv', $dcvId, $values);
        $dcv = $this->required($this->db->row('SELECT * FROM dcv WHERE id = ?', [$dcvId]));
        $certificate = $this->required($this->certificate($dcv['certificate_id']));
        $method = $dcv['method'] . ($dcv['email'] !== '' ? " / {$dcv['email']}" : '');
        $this->audit(
            'domain.change_method',
            "ドメイン認証の方法を変更しました（{$dcv['dns_name']} → {$method}）",
            $certificate['order_id'],
            $certificate['id']
        );
    }

    public function approveOrganization(int $orderId): void
    {
        $this->completeOrganization($this->required($this->find($orderId)));
        $this->issueIfValidated($this->latestCertificate($orderId)['id']);
    }

    /** @param array<string,mixed> $order */
    private function completeOrganization(array $order): void
    {
        if ($order['org_status'] !== 'pending') {
            return;
        }
        $this->db->update('orders', $order['id'], ['org_status' => 'approved']);
        $label = $order['validation'] === 'ev' ? 'EV 審査' : '組織認証';
        $this->audit('organization.approve', "{$label}が完了しました", $order['id']);
        if ($order['organization_id'] !== null) {
            // DigiCert の組織は、以後の注文でも認証済みとして扱われる（EV は OV を兼ねる）
            $organizationId = $order['organization_id'];
            $json = $this->db->value('SELECT validations FROM organizations WHERE id = ?', [$organizationId]);
            $validations = (array) json_decode((string) $json, true);
            foreach ($order['validation'] === 'ev' ? ['ov', 'ev'] : ['ov'] as $type) {
                $validations[$type] = min($validations[$type] ?? time(), time());
            }
            $this->db->update('organizations', $organizationId, ['validations' => Log::json($validations)]);
        }
    }

    /** ドメイン認証と組織認証がすべて済んでいれば発行する。 */
    public function issueIfValidated(int $certificateId): void
    {
        $certificate = $this->required($this->certificate($certificateId));
        $order = $this->required($this->find($certificate['order_id']));
        $pending = (int) $this->db->value(
            "SELECT COUNT(*) FROM dcv WHERE certificate_id = ? AND status <> 'approved'",
            [$certificateId]
        );
        if ($certificate['status'] === 'pending' && $pending === 0 && $order['org_status'] !== 'pending') {
            $this->issue($certificateId);
        }
    }

    // ---- 発行 ----

    /** 残っている認証をすべて完了扱いにして発行する。 */
    public function issue(int $certificateId): void
    {
        $certificate = $this->required($this->certificate($certificateId));
        $order = $this->required($this->find($certificate['order_id']));
        if (!in_array($certificate['status'], self::OPEN, true)) {
            throw new LogicException('未発行の証明書ではありません。');
        }
        if ($certificate['dns_names'] === []) {
            throw new LogicException('ドメイン名を読み取れません。');
        }
        $now = time();
        // 有効期間は両社とも日単位（00:00:00〜23:59:59 GMT）
        $from = intdiv($now, self::DAY) * self::DAY;
        $termStart = $order['term_start'] ?? $from;
        $termEnd = $order['term_end'] ?? $from + $order['term_days'] * self::DAY - 1;
        $params = $certificate['params'];
        $days = min($this->settings->int('max_cert_days'), $params['validity_days'] ?? PHP_INT_MAX);
        $till = min($from + $days * self::DAY - 1, $params['valid_till'] ?? PHP_INT_MAX, $termEnd);
        $till = max($from + self::DAY - 1, $till);

        $issuer = $order['provider'] . '-' . $order['validation'];
        $issued = $this->ca->issue(
            $issuer,
            $order['validation'],
            $certificate['subject'] + ($certificate['common_name'] !== '' ? ['CN' => $certificate['common_name']] : []),
            $certificate['dns_names'],
            Csr::parse($certificate['csr'])->spki,
            $from,
            $till,
            $certificate['signature_hash']
        );

        $this->completeOrganization($order);
        $this->db->run(
            "UPDATE dcv SET status = 'approved', approved_at = ? WHERE certificate_id = ? AND status <> 'approved'",
            [$now, $certificateId]
        );
        $this->db->run(
            "UPDATE requests SET status = 'approved', processed_at = ?
             WHERE certificate_id = ? AND type <> 'revoke' AND status = 'pending'",
            [$now, $certificateId]
        );
        $this->db->update('certificates', $certificateId, $issued + [
            'status' => 'issued', 'issuer' => $issuer, 'auto_issue_at' => null,
            'valid_from' => $from, 'valid_till' => $till, 'issued_at' => $now,
        ]);
        $this->db->update('orders', $order['id'], [
            'certificate_id' => $certificateId,
            'term_start' => $termStart,
            'term_end' => $termEnd,
        ]);
        $this->setOrderStatus($order['id'], 'issued');
        $period = gmdate('Y-m-d', $from) . ' 〜 ' . gmdate('Y-m-d', $till);
        $this->audit('certificate.issue', "証明書を発行しました（{$period}）", $order['id'], $certificateId, [
            'serial' => $issued['serial'], 'thumbprint' => $issued['thumbprint'],
        ]);
    }

    /**
     * 予定時刻を過ぎた自動発行と、契約期間の終了を反映する。
     * 常駐プロセスを持たないため、リクエストを受けるたびに呼び出す。
     */
    public function advance(): void
    {
        $now = time();
        $due = "SELECT id, order_id FROM certificates WHERE auto_issue_at <= ? AND status = 'pending' ORDER BY auto_issue_at, id";
        $expired = "SELECT id FROM orders WHERE status IN ('issued', 'reissue_pending') AND term_end < ?";
        if (!$this->db->row($due, [$now]) && !$this->db->row($expired, [$now])) {
            return; // 書き込みロックを取らずに済ませる
        }
        $requester = $this->operation;
        $this->operation = new Operation('system', '自動処理');
        try {
            $this->db->transaction(function () use ($due, $expired, $now): void {
                foreach ($this->db->all($due, [$now]) as $row) {
                    $this->issueScheduled($row['id'], $row['order_id']);
                }
                foreach ($this->db->all($expired, [$now]) as $row) {
                    $this->expire($row['id']);
                }
            });
        } finally {
            $this->operation = $requester;
        }
    }

    /** 予定時刻を過ぎた証明書を発行する。1 件の失敗で、ほかの注文や管理画面まで止めない。 */
    private function issueScheduled(int $certificateId, int $orderId): void
    {
        try {
            $this->db->savepoint(fn () => $this->issue($certificateId));
        } catch (PDOException $e) {
            throw $e; // この注文だけの問題ではない
        } catch (Throwable $e) {
            error_log("certmock: $e");
            $this->db->update('certificates', $certificateId, ['auto_issue_at' => null]);
            $this->audit(
                'certificate.issue_failed',
                "自動で発行できなかったため、手動での発行に切り替えました（{$e->getMessage()}）",
                $orderId,
                $certificateId
            );
        }
    }

    // ---- 終了 ----

    /**
     * 契約期間を終わらせる。期限が来る前に呼び出せば、期限切れになったときの動作を確認できる。
     * 審査中の再発行は取りやめる。
     */
    public function expire(int $orderId): void
    {
        $order = $this->required($this->find($orderId));
        if (!in_array($order['status'], ['issued', 'reissue_pending'], true)) {
            throw new LogicException('発行済みの注文ではありません。');
        }
        foreach ($this->certificates($orderId) as $certificate) {
            if (in_array($certificate['status'], self::OPEN, true)) {
                $this->close($certificate['id'], 'canceled', '契約期間の終了');
            }
        }
        $this->db->update('orders', $orderId, ['term_end' => min($order['term_end'], time() - 1)]);
        $this->setOrderStatus($orderId, 'expired');
        $this->audit('order.expire', '契約期間が終了しました', $orderId);
    }

    /** 未発行の証明書を却下（rejected）またはキャンセル（canceled）する。 */
    public function close(int $certificateId, string $status, string $reason = ''): void
    {
        $certificate = $this->required($this->certificate($certificateId));
        if (!in_array($certificate['status'], self::OPEN, true)) {
            throw new LogicException('未発行の証明書ではありません。');
        }
        $this->db->update('certificates', $certificateId, [
            'status' => $status, 'auto_issue_at' => null, 'closed_at' => time(), 'close_reason' => $reason,
        ]);
        $this->db->run(
            "UPDATE requests SET status = 'rejected', processor_comment = ?, processed_at = ?
             WHERE certificate_id = ? AND type <> 'revoke' AND status = 'pending'",
            [$reason, time(), $certificateId]
        );
        // 再発行だけを取りやめた場合、注文は元の証明書の状態に戻る
        $this->setOrderStatus(
            $certificate['order_id'],
            $certificate['kind'] === 'new' ? $status : $this->settledStatus($certificate['order_id'])
        );
        $what = $certificate['kind'] === 'new' ? '注文' : '再発行';
        $this->audit(
            'certificate.' . ($status === 'rejected' ? 'reject' : 'cancel'),
            $what . ($status === 'rejected' ? 'を却下しました' : 'をキャンセルしました'),
            $certificate['order_id'],
            $certificateId,
            $reason !== '' ? ['reason' => $reason] : []
        );
    }

    /** 発行済みの証明書を 1 枚だけ失効する。Sectigo では注文も終わることがある（settledStatus() を参照）。 */
    public function revoke(int $certificateId, string $reason = ''): void
    {
        $certificate = $this->required($this->certificate($certificateId));
        if ($certificate['status'] !== 'issued') {
            throw new LogicException('発行済みの証明書ではありません。');
        }
        $this->db->update('certificates', $certificateId, [
            'status' => 'revoked', 'closed_at' => time(), 'close_reason' => $reason,
        ]);
        $order = $this->required($this->find($certificate['order_id']));
        if ($order['status'] !== 'reissue_pending' && $this->settledStatus($order['id']) === 'revoked') {
            $this->setOrderStatus($order['id'], 'revoked');
        }
        $this->audit(
            'certificate.revoke',
            '証明書を失効しました',
            $certificate['order_id'],
            $certificateId,
            ['serial' => $certificate['serial']] + ($reason !== '' ? ['reason' => $reason] : [])
        );
    }

    /** 注文に含まれるすべての証明書を失効し、注文を終了する。 */
    public function revokeAll(int $orderId, string $reason = ''): void
    {
        foreach ($this->certificates($orderId) as $certificate) {
            if ($certificate['status'] === 'issued') {
                $this->revoke($certificate['id'], $reason);
            } elseif (in_array($certificate['status'], self::OPEN, true)) {
                $this->close($certificate['id'], 'canceled', $reason);
            }
        }
        $this->setOrderStatus($orderId, 'revoked');
    }

    // ---- 内部処理 ----

    /** @param array<string,mixed> $detail */
    public function audit(
        string $action,
        string $message,
        ?int $orderId = null,
        ?int $certificateId = null,
        array $detail = []
    ): void {
        $this->log->audit($this->operation, $action, $message, $orderId, $certificateId, $detail);
    }

    /**
     * 発行したことのある注文の、審査中の証明書がないときの状態。
     * Sectigo では、最後に発行した証明書を失効すると注文も終わる。DigiCert では注文は有効なままで、再発行できる。
     */
    private function settledStatus(int $orderId): string
    {
        $order = $this->required($this->find($orderId));
        $current = $this->required($this->certificate((int) $order['certificate_id']));
        return $order['provider'] === 'sectigo' && $current['status'] === 'revoked' ? 'revoked' : 'issued';
    }

    private function setOrderStatus(int $orderId, string $status): void
    {
        $this->db->run(
            'UPDATE orders SET status = ?, status_changed_at = ? WHERE id = ? AND status <> ?',
            [$status, time(), $orderId, $status]
        );
    }

    /** 自動発行の予定時刻を決める。組織認証が済んでいる再発行は、ドメイン認証だけの所要時間とみなす。 */
    private function schedule(int $certificateId): void
    {
        $certificate = $this->required($this->certificate($certificateId));
        $order = $this->required($this->find($certificate['order_id']));
        $delay = $this->settings->issueDelay($order['org_status'] === 'pending' ? $order['validation'] : 'dv');
        $this->db->update('certificates', $certificateId, ['auto_issue_at' => $delay === null ? null : time() + $delay]);
    }

    /**
     * @param array<string,mixed> $certificate
     * @param array<int,array<string,mixed>> $dcv
     */
    private function insertCertificate(
        int $orderId,
        string $kind,
        int $sequence,
        string $status,
        array $certificate,
        array $dcv
    ): int {
        $id = $this->db->insert('certificates', [
            'order_id' => $orderId, 'kind' => $kind, 'sequence' => $sequence, 'status' => $status, 'created_at' => time(),
        ] + $this->certificateColumns($certificate));
        $this->insertDcv($id, $dcv);
        return $id;
    }

    /** @param array<string,mixed> $certificate @return array<string,mixed> */
    private function certificateColumns(array $certificate): array
    {
        /** @var Csr $csr */
        $csr = $certificate['csr'];
        return [
            'common_name' => $certificate['common_name'],
            'dns_names' => json_encode(array_values($certificate['dns_names']), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'csr' => $csr->pem(),
            'csr_hash' => $csr->hash('sha256'),
            'key_hash' => $csr->keyHash(),
            'key_size' => $csr->keySize,
            'unique_value' => $certificate['unique_value'] ?? '',
            'signature_hash' => $certificate['signature_hash'] ?? 'sha256',
            'subject' => Log::json($certificate['subject'] ?? []),
            'params' => Log::json($certificate['params'] ?? []),
        ];
    }

    /** @param array<int,array<string,mixed>> $dcv */
    private function insertDcv(int $certificateId, array $dcv): void
    {
        foreach ($dcv as $row) {
            $approved = !empty($row['approved']);
            $this->db->insert('dcv', [
                'certificate_id' => $certificateId,
                'domain_id' => $this->domainId($row['base']),
                'dns_name' => $row['dns_name'],
                'method' => $row['method'],
                'email' => $row['email'] ?? '',
                'token' => $row['token'] ?? '',
                'token_expires_at' => $row['token_expires_at'] ?? null,
                'status' => $approved ? 'approved' : 'pending',
                'approved_at' => $approved ? time() : null,
            ]);
        }
    }

    /** ドメイン名ごとに一意の ID を振る（同じドメインなら注文をまたいで同じ ID）。 */
    private function domainId(string $name): int
    {
        $id = $this->db->value('SELECT id FROM domains WHERE name = ?', [$name]);
        return $id !== null ? (int) $id : $this->db->insert('domains', ['name' => $name]);
    }

    /**
     * @param array<string,mixed>|null $row
     * @return array<string,mixed>
     */
    private function required(?array $row): array
    {
        if ($row === null) {
            throw new LogicException('対象のデータが見つかりません。');
        }
        return $row;
    }
}
