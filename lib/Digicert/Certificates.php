<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Http\Response;
use CertMock\Orders;

/** 発行済みの証明書のダウンロード。 */
final class Certificates extends Handler
{
    public function chain(string $id): Response
    {
        return Response::json(['intermediates' => $this->chainOf($this->issued($this->find($id)))]);
    }

    /** 注文時に指定されたサーバー種別（または指定された種別）に合う形式で返す。 */
    public function downloadForPlatform(string $id, string $platform = ''): Response
    {
        $certificate = $this->issued($this->find($id));
        $format = Formats::ofPlatform($platform === '' ? $certificate['params']['server_platform'] : (int) $platform);
        if ($format === null) {
            throw ApiError::notFound('platform');
        }
        return $this->download($certificate, $format);
    }

    public function downloadInFormat(string $id, string $format): Response
    {
        return $this->download($this->issued($this->find($id)), $format);
    }

    /** 注文 ID で指定する。形式を省略したら、注文時のサーバー種別に合わせる。 */
    public function downloadByOrder(string $orderId, string $format = ''): Response
    {
        $order = $this->order($orderId);
        $certificate = $this->issued($this->orders->certificate((int) $order['certificate_id']));
        return $this->download($certificate, $format !== ''
            ? $format
            : (string) Formats::ofPlatform($certificate['params']['server_platform']));
    }

    /**
     * 証明書を ID またはシリアル番号で探す。
     *
     * @return array<string,mixed>
     */
    public function find(string $identifier): array
    {
        $certificate = preg_match('/^\d{1,18}$/', $identifier) ? $this->orders->certificate((int) $identifier) : null;
        if ($certificate === null) {
            $serial = strtoupper(str_replace(':', '', $identifier));
            $certificate = Orders::decode($this->app->db->row('SELECT * FROM certificates WHERE serial = ?', [$serial]));
        }
        if ($certificate === null || $this->orders->find($certificate['order_id'])['provider'] !== 'digicert') {
            throw ApiError::notFound('certificate');
        }
        $this->app->operation->orderId = $certificate['order_id'];
        return $certificate;
    }

    /**
     * サーバー証明書、中間、ルートの順に並べたもの。改行は CRLF。
     *
     * @param array<string,mixed> $certificate
     * @return array<int,array{subject_common_name:string, pem:string}>
     */
    public function chainOf(array $certificate): array
    {
        $chain = $this->app->ca->chain($certificate['issuer']);
        array_unshift($chain, ['name' => $certificate['common_name'], 'pem' => $certificate['pem']]);
        return array_map(static fn (array $item): array => [
            'subject_common_name' => $item['name'],
            'pem' => str_replace("\n", "\r\n", $item['pem']),
        ], $chain);
    }

    /**
     * 失効した証明書も取得できる。
     *
     * @param array<string,mixed> $certificate
     * @return array<string,mixed>
     */
    private function issued(array $certificate): array
    {
        if ($certificate['pem'] === null) {
            throw new ApiError(404, 'not_found|certificate', 'The certificate has not been issued yet.');
        }
        return $certificate;
    }

    /** @param array<string,mixed> $certificate */
    private function download(array $certificate, string $format): Response
    {
        $chain = $this->app->ca->chain($certificate['issuer']);
        return Formats::render($format, $certificate['common_name'], $certificate['pem'], $chain);
    }
}
