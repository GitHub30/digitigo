<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Http\Request;
use CertMock\Http\Response;
use CertMock\Orders;
use CertMock\Services;
use CertMock\Util\Names;

/** 各エンドポイントの処理に共通する部分。 */
abstract class Handler
{
    /** すべてのリクエストは、この架空のユーザーが行ったものとして応答する */
    protected const USER = [
        'id' => 1001, 'first_name' => 'Mock', 'last_name' => 'User', 'email' => 'mock.user@example.com',
    ];
    protected const USER_DETAILS = self::USER + ['job_title' => 'Tester', 'telephone' => '555-555-0100'];
    protected const CONTAINER = ['id' => 1, 'name' => 'Mock Container', 'is_active' => true];

    protected const HTTP_METHODS = ['http-token', 'http-token-dynamic'];
    /** persistent-txt と ACME の方法（dns-01、http-01）には対応していない */
    private const DCV_METHODS = [
        'email', 'dns-txt-token', 'dns-cname-token', 'http-token', 'http-token-dynamic', 'http-dynamic', 'token-based',
    ];

    protected const DAY = 86400;

    protected Services $app;
    protected Orders $orders;
    protected Request $request;
    /** 伏せ字にした API キー */
    protected string $account;

    public function __construct(Services $app, Request $request, string $account)
    {
        $this->app = $app;
        $this->orders = $app->orders;
        $this->request = $request;
        $this->account = $account;
    }

    /** URL に書かれた ID。数字でなければ、存在しない ID として扱う。 */
    protected static function id(string $value): int
    {
        return preg_match('/^\d{1,18}$/D', $value) === 1 ? (int) $value : 0;
    }

    /**
     * 注文を ID で探す。主たる証明書の拇印とシリアル番号でも指定できる。
     *
     * @return array<string,mixed>
     */
    protected function order(string $identifier): array
    {
        $order = $this->orders->find(self::id($identifier));
        if ($order === null) {
            $order = Orders::decode($this->app->db->row(
                "SELECT orders.* FROM orders JOIN certificates ON certificates.id = orders.certificate_id
                 WHERE ? IN (certificates.thumbprint, certificates.serial)",
                [strtoupper($identifier)]
            ));
        }
        if ($order === null || $order['provider'] !== 'digicert') {
            throw ApiError::notFound('order');
        }
        $this->app->operation->orderId = $order['id'];
        return $order;
    }

    /**
     * 審査中（承認済み・未発行）の証明書。
     *
     * @param array<string,mixed> $order
     * @return array<string,mixed>
     */
    protected function pendingCertificate(array $order): array
    {
        $certificate = $this->orders->latestCertificate($order['id']);
        if ($certificate['status'] !== 'pending') {
            throw new ApiError(400, 'order_not_pending', 'The order is not pending validation.');
        }
        return $certificate;
    }

    /**
     * dcv_method を読む。
     *
     * @param array<int,string> $names 対象のドメイン名
     * @param string $default 空なら省略できない
     */
    protected static function dcvMethod(Input $input, string $validation, array $names, string $default = ''): string
    {
        $method = $input->choice('dcv_method', self::DCV_METHODS, $default, $default === '');
        if ($method === 'http-dynamic') {
            $method = 'http-token-dynamic'; // 同じ方法の別名
        }
        if ($validation === 'dv' && $method === 'http-token-dynamic') {
            $input->invalid('dcv_method', 'http-token-dynamic is not supported for DV certificates.');
        }
        if (in_array($method, self::HTTP_METHODS, true) && array_filter($names, [Names::class, 'isWildcard']) !== []) {
            $input->fail(
                'invalid_wildcard_dcv_method',
                'File-based DCV methods cannot be used to validate wildcard domain names.'
            );
        }
        return $method;
    }

    /** @return array{token:string, token_expires_at:int} 注文内の全ドメインに共通の乱数（有効期限は 30 日） */
    protected static function randomValue(): array
    {
        $token = '';
        for ($i = 0; $i < 32; $i++) {
            $token .= base_convert((string) random_int(0, 35), 10, 36);
        }
        return ['token' => $token, 'token_expires_at' => time() + 30 * self::DAY];
    }

    /**
     * dcv_token オブジェクト。
     *
     * @param array<string,mixed> $dcv
     * @return array<string,string>
     */
    protected static function token(array $dcv): array
    {
        $token = [
            'token' => $dcv['token'],
            'status' => $dcv['status'] === 'approved' ? 'active' : 'pending',
            'expiration_date' => self::iso($dcv['token_expires_at']),
        ];
        if ($dcv['method'] === 'dns-cname-token') {
            $token['verification_value'] = 'dcv.digicert.com';
        } elseif (in_array($dcv['method'], self::HTTP_METHODS, true)) {
            $token['http_token_url'] = self::httpTokenUrl($dcv);
        }
        return $token;
    }

    /** 乱数を書いたファイルを置く URL @param array<string,mixed> $dcv */
    public static function httpTokenUrl(array $dcv): string
    {
        // dynamic ではファイル名も注文ごとに変わる
        $file = $dcv['method'] === 'http-token-dynamic' ? substr(sha1($dcv['token']), 0, 16) : 'fileauth';
        return "http://{$dcv['dns_name']}/.well-known/pki-validation/$file.txt";
    }

    protected static function iso(int $time): string
    {
        return gmdate('Y-m-d\TH:i:s+00:00', $time);
    }

    protected static function noContent(): Response
    {
        return new Response(204);
    }

    /**
     * 一覧に limit と offset を適用する。
     *
     * @param array<int,mixed> $items
     * @return array{0:array<int,mixed>, 1:array{total:int, limit:int, offset:int}}
     */
    protected function paginate(array $items, int $max): array
    {
        $limit = (int) ($this->request->query['limit'] ?? 0);
        $limit = $limit > 0 ? min($limit, $max) : 1000;
        $offset = max(0, (int) ($this->request->query['offset'] ?? 0));
        return [
            array_slice($items, $offset, $limit),
            ['total' => count($items), 'limit' => $limit, 'offset' => $offset],
        ];
    }
}
