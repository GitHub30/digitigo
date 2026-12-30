<?php
declare(strict_types=1);

namespace CertMock\Sectigo;

use CertMock\Http\Response;
use CertMock\Orders;
use CertMock\Services;

/** 各操作の処理に共通する部分。 */
abstract class Handler
{
    protected const LOGIN = ['loginName' => 64, 'loginPassword' => 128];

    protected const DCV_METHODS = ['EMAIL', 'HTTP_CSR_HASH', 'HTTPS_CSR_HASH', 'CNAME_CSR_HASH', 'DNSTXT_RANDOM_VALUE'];

    protected Services $app;
    protected Orders $orders;
    protected Params $params;
    /** Reply の形式 */
    protected string $format;
    /** 注文の持ち主（loginName） */
    protected string $account;

    public function __construct(Services $app, Params $params, string $format, string $account)
    {
        $this->app = $app;
        $this->orders = $app->orders;
        $this->params = $params;
        $this->format = $format;
        $this->account = $account;
    }

    /**
     * 注文番号などで指定された証明書を探す。見つからないものや他のアカウントのものは「引数が不正」として扱う。
     *
     * @param string ...$names 指定に使える引数。どれか 1 つは必須
     * @return array{0:array<string,mixed>, 1:array<string,mixed>} [注文, 証明書]
     */
    protected function locate(string ...$names): array
    {
        $given = array_values(array_filter($names, [$this->params, 'has']));
        if ($given === []) {
            throw new ApiError(-3, $names[0]);
        }
        $value = $this->params->get($given[0]);
        $order = null;
        $certificate = null;
        if ($given[0] === 'certificateID') {
            $certificate = $this->orders->certificate((int) $value);
        } elseif ($given[0] === 'serialNumber') {
            $serial = ltrim(strtoupper(str_replace(':', '', $value)), '0');
            $id = $this->app->db->value("SELECT id FROM certificates WHERE LTRIM(serial, '0') = ?", [$serial]);
            $certificate = $id === null ? null : $this->orders->certificate((int) $id);
        } elseif (preg_match('/^(\d{1,18})(?:repl#(\d{1,9}))?$/iD', $value, $m)) {
            $order = $this->orders->find((int) $m[1]);
            $certificate = $order === null ? null : $this->pick($order, $given[0], $m[2] ?? '');
        }
        $order = $order ?? ($certificate === null ? null : $this->orders->find($certificate['order_id']));
        if (
            $order === null || $certificate === null
            || $order['provider'] !== 'sectigo' || !$this->owns($order['account'])
        ) {
            throw new ApiError(-4, $given[0]);
        }
        $this->app->operation->orderId = $order['id'];
        return [$order, $certificate];
    }

    /** この利用者の注文か。セッションからは利用者を特定できないので、どちらかがセッションなら本人のものとみなす。 */
    protected function owns(string $account): bool
    {
        $isSession = static fn (string $name): bool => strncmp($name, Api::SESSION, strlen(Api::SESSION)) === 0;
        return $account === $this->account || $isSession($account) || $isSession($this->account);
    }

    /**
     * 注文番号が指す証明書。
     * マルチドメイン製品は再発行のたびに番号が増えるため（1234 → 1234repl#1）、枝番なしは最初の証明書を指す。
     * それ以外の製品は再発行しても番号が変わらず、常に最新の証明書を指す（却下された再発行は除く）。
     *
     * @param array<string,mixed> $order
     * @return array<string,mixed>|null
     */
    private function pick(array $order, string $name, string $replacement): ?array
    {
        if ($name === 'orderNumber' && $order['kind'] === 'multi') {
            foreach ($this->orders->certificates($order['id']) as $certificate) {
                if ($certificate['sequence'] === (int) $replacement) {
                    return $certificate;
                }
            }
            return null;
        }
        return $replacement === '' ? $this->orders->latestCertificate($order['id']) : null;
    }

    /** DNSTXT_RANDOM_VALUE で使う乱数と、その有効期限（30 日） @return array{token:string, token_expires_at:int} */
    protected static function randomValue(): array
    {
        return ['token' => base64_encode(random_bytes(16)), 'token_expires_at' => time() + 30 * 86400];
    }

    /** @param array<string,mixed> $certificate */
    protected static function certificateStatus(array $certificate): string
    {
        $names = ['pending' => 'Awaiting Validation', 'issued' => 'Issued', 'revoked' => 'Revoked'];
        return $names[$certificate['status']] ?? 'NO STATUS';
    }

    /**
     * 審査の進み具合。-1 = 不要、0 = 未完了、1 = 完了、2 = 進行中
     *
     * @param array<string,mixed> $order
     * @param array<string,mixed> $certificate
     * @return array<string,int>
     */
    protected function statusDetails(array $order, array $certificate): array
    {
        $dcv = in_array('pending', array_column($this->orders->dcv($certificate['id']), 'status'), true) ? 2 : 1;
        $approved = $order['org_status'] === 'approved';
        $ov = $order['validation'] === 'ov' ? ($approved ? 1 : 0) : -1;
        $ev = $order['validation'] === 'ev' ? ($approved ? 1 : 0) : -1;
        return [
            'csrStatus' => 1,
            'dcvStatus' => $dcv,
            'ovCallBackStatus' => $ov,
            'organizationValidationStatus' => $order['validation'] === 'dv' ? -1 : ($approved ? 1 : 2),
            'freeDVUPStatus' => -1,
            'evClickThroughStatus' => $ev,
            'brandValStatus' => -1,
            'evLegalExistence' => $ev,
            'evAssumedName' => $ev,
            'evPhysicalExistence' => $ev,
            'evOperationalExistence' => $ev,
            'evSignerApproverRequester' => $ev,
            'evSignerSecondApproval' => $ev,
            'maStatus' => -1,
        ];
    }

    /**
     * 契約期間（showValidityPeriod=Y）。まだ発行されていなければ空。
     *
     * @param array<string,mixed> $order
     * @return array<string,string|int>
     */
    protected function productTerm(array $order): array
    {
        if ($order['term_start'] === null) {
            return [];
        }
        if ($this->format === Reply::TEXT) {
            return ['productTerm' => $order['term_start'] . ' ' . $order['term_end']];
        }
        return [
            'productTermStartDate' => $order['term_start'],
            'productTermEndDate' => $order['term_end'],
            'productTermDuration' => intdiv($order['term_end'] - $order['term_start'] + 1, 86400),
        ];
    }

    /** 1 項目 1 行、または URL エンコード形式の成功応答 @param array<string,string|int> $fields */
    protected function success(array $fields = []): Response
    {
        $this->app->operation->result = '0';
        return $this->format === Reply::FORM
            ? Reply::form(['errorCode' => 0] + $fields)
            : Reply::text(array_merge([0], array_values($fields)));
    }
}
