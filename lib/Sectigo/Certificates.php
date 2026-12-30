<?php
declare(strict_types=1);

namespace CertMock\Sectigo;

use CertMock\Http\Response;
use CertMock\Pki\CertificateAuthority;
use CertMock\Pki\Der;
use CertMock\Util\Zip;

/** 証明書の取得（CollectSSL）と失効（AutoRevokeSSL）。 */
final class Certificates extends Handler
{
    public const COLLECT_PARAMS = self::LOGIN + [
        'orderNumber' => 128, 'certificateID' => Params::INT, 'baseOrderNumber' => Params::INT,
        'queryType' => Params::INT, 'responseType' => Params::INT, 'responseEncoding' => Params::INT,
        'responseFormat' => Params::INT, 'responseMimeType' => 128,
        'showValidityPeriod' => Params::FLAG, 'showFQDN' => Params::FLAG, 'showExtStatus' => Params::FLAG,
        'showMDCDomainDetails' => Params::FLAG, 'showMDCDomainDetails2' => Params::FLAG,
        'showStatusDetails' => Params::FLAG, 'behaviourVersion' => Params::INT,
    ];

    public const REVOKE_PARAMS = self::LOGIN + [
        'saspSessionID' => 16, 'orderNumber' => 128, 'certificateID' => Params::INT, 'serialNumber' => 64,
        'revocationReason' => 1024, 'codeReason' => Params::INT, 'test' => Params::FLAG, 'responseFormat' => Params::INT,
    ];

    private const REASONS = [
        '0' => 'unspecified', '1' => 'keyCompromise', '3' => 'affiliationChanged', '4' => 'superseded',
        '5' => 'cessationOfOperation',
    ];

    public function collect(): Response
    {
        $this->params->need('queryType');
        $queryType = $this->params->choice('queryType', ['0', '1', '2', '3'], '');
        $responseType = $this->params->choice('responseType', ['0', '1', '2', '3'], '3');
        if ($responseType !== '3' && in_array($queryType, ['2', '3'], true)) {
            throw new ApiError(-4, 'responseType');
        }
        $isBinary = $this->params->choice('responseEncoding', ['0', '1'], '0') === '1';
        if ($isBinary && ($queryType !== '1' || !in_array($responseType, ['0', '2'], true))) {
            throw new ApiError(-4, 'responseEncoding');
        }
        $mimeType = $this->params->get('responseMimeType') ?: 'text/plain';
        // 応答には利用者の書いた文字列も載るので、ブラウザーがページやスクリプトとして開く形式は断る
        if (!preg_match('#^[\w.+-]+/[\w.+-]+$#D', $mimeType) || preg_match('#html|xml|xsl|svg|script|^multipart/|^message/#i', $mimeType)) {
            throw new ApiError(-4, 'responseMimeType');
        }
        $this->params->choice('behaviourVersion', ['0', '1'], '0');

        [$order, $certificate] = $this->locate('orderNumber', 'certificateID', 'baseOrderNumber');
        $statuses = ['issued' => $queryType === '0' ? 1 : 2, 'revoked' => -21, 'rejected' => -20, 'canceled' => -20];
        $status = $statuses[$certificate['status']] ?? 0;
        $this->app->operation->result = (string) $status;

        $files = $status === 2 ? $this->files($certificate, $queryType, $responseType) : [];
        if ($isBinary && $status === 2) {
            return new Response(200, (string) reset($files), ['Content-Type' => $mimeType]);
        }
        if ($this->format === Reply::FORM) {
            return $this->collectForm($status, $order, $certificate, $files);
        }
        $response = Reply::text($this->collectText($status, $order, $certificate, $files));
        if ($status > 0) {
            $response->headers['Content-Type'] = $mimeType;
        }
        return $response;
    }

    /**
     * 項目の並び順は仕様書の 2.2 節のとおり。
     *
     * @param array<string,mixed> $order
     * @param array<string,mixed> $certificate
     * @param array<string,string|array<int,string>> $files
     * @return array<int,string|int>
     */
    private function collectText(int $status, array $order, array $certificate, array $files): array
    {
        $showPeriod = $status > 0 && $this->params->flag('showValidityPeriod');
        $lines = [$status];
        if ($status < 0) {
            $lines[] = (new ApiError($status))->describe();
        }
        if ($showPeriod) {
            $lines[] = gmdate('d/m/Y', $certificate['valid_from']) . ' ' . gmdate('d/m/Y', $certificate['valid_till']);
        }
        if ($status > 0 && $this->params->flag('showFQDN')) {
            $lines[] = self::fqdn($certificate);
        }
        foreach ($files as $name => $contents) {
            foreach ((array) $contents as $der) {
                $lines[] = $name === 'zipFile'
                    ? rtrim(chunk_split(base64_encode($der), 64, "\n"))
                    : rtrim(Der::toPem($der, $name === 'pkcs7' ? 'PKCS7' : 'CERTIFICATE'));
            }
        }
        if ($this->params->flag('showExtStatus')) {
            $lines[] = self::certificateStatus($certificate);
            $lines[] = self::validationStatus($order);
        }
        $details = $status === 0 && $order['kind'] === 'multi' ? $this->domainDetails($certificate) : null;
        if ($details !== null && $this->params->flag('showMDCDomainDetails')) {
            $lines[] = $details;
        }
        if ($this->params->flag('showStatusDetails')) {
            array_push($lines, ...array_values($this->statusDetails($order, $certificate)));
        }
        if ($details !== null && $this->params->flag('showMDCDomainDetails2')) {
            $lines[] = $details;
        }
        if ($status > 0) {
            $lines[] = 'Authorized'; // CAA レコードの確認結果
        }
        return array_merge($lines, $showPeriod ? array_values($this->productTerm($order)) : []);
    }

    /**
     * @param array<string,mixed> $order
     * @param array<string,mixed> $certificate
     * @param array<string,string|array<int,string>> $files
     */
    private function collectForm(int $status, array $order, array $certificate, array $files): Response
    {
        $fields = ['errorCode' => $status];
        if ($status < 0) {
            $fields['errorMessage'] = (new ApiError($status))->describe();
        }
        if ($status > 0 && $this->params->flag('showValidityPeriod')) {
            $fields += [
                'notBefore' => $certificate['valid_from'],
                'notAfter' => $certificate['valid_till'],
                'certificateDuration' => intdiv($certificate['valid_till'] - $certificate['valid_from'] + 1, 86400),
            ] + $this->productTerm($order);
        }
        if ($status > 0 && $this->params->flag('showFQDN')) {
            $fields['fqdn'] = self::fqdn($certificate);
        }
        foreach ($files as $name => $contents) {
            $encoded = [];
            foreach ((array) $contents as $der) {
                $encoded[] = rtrim(chunk_split(base64_encode($der), 64, "\n"));
            }
            $fields[$name] = $encoded;
        }
        if ($this->params->flag('showExtStatus')) {
            $fields['certificateStatus'] = self::certificateStatus($certificate);
            $fields['validationStatus'] = self::validationStatus($order);
        }
        if ($status === 0 && $order['kind'] === 'multi') {
            foreach (['showMDCDomainDetails' => 'mdcDomainDetails', 'showMDCDomainDetails2' => 'mdcDomainDetails2'] as $flag => $name) {
                if ($this->params->flag($flag)) {
                    $fields[$name] = $this->domainDetails($certificate);
                }
            }
        }
        if ($this->params->flag('showStatusDetails')) {
            $fields += $this->statusDetails($order, $certificate);
        }
        return Reply::form($fields + ($status > 0 ? ['caaStatus' => 'Authorized'] : []));
    }

    /**
     * 証明書のファイル（すべてバイナリ）。CA 証明書はルート、中間の順。
     *
     * @param array<string,mixed> $certificate
     * @return array<string,string|array<int,string>> URL エンコード形式での項目名 => 内容
     */
    private function files(array $certificate, string $queryType, string $responseType): array
    {
        $chain = array_reverse($this->app->ca->chain($certificate['issuer']));
        $pems = array_merge(array_column($chain, 'pem'), [$certificate['pem']]);
        if ($responseType === '0') {
            $entries = [];
            foreach ($chain as $ca) {
                $entries[preg_replace('/[^A-Za-z0-9]/', '', $ca['name']) . '.crt'] = $ca['pem'];
            }
            $entries[str_replace(['*', '.', ':'], ['STAR', '_', '_'], self::fqdn($certificate)) . '.crt'] = $certificate['pem'];
            return ['zipFile' => Zip::build($entries)];
        }
        if ($responseType === '1') {
            return ['netscapeCertificateSequence' => CertificateAuthority::netscapeSequence($pems)];
        }
        if ($responseType === '2') {
            return ['pkcs7' => CertificateAuthority::pkcs7($pems)];
        }
        $files = [
            'caCertificate' => array_map([Der::class, 'fromPem'], array_slice($pems, 0, -1)),
            'certificate' => Der::fromPem($certificate['pem']),
        ];
        if ($queryType === '2') {
            unset($files['caCertificate']);
        } elseif ($queryType === '3') {
            unset($files['certificate']);
        }
        return $files;
    }

    public function revoke(): Response
    {
        $code = $this->params->choice('codeReason', array_map('strval', array_keys(self::REASONS)), '0');
        [$order, $certificate] = $this->locate('orderNumber', 'certificateID', 'serialNumber');
        if ($order['status'] === 'reissue_pending' && $order['kind'] !== 'multi' && $this->params->has('orderNumber')) {
            // 再発行の審査中は、番号の指す審査中の証明書ではなく、差し替えられる側の有効な証明書を失効する
            $current = $this->orders->certificate((int) $order['certificate_id']);
            $certificate = $current['status'] === 'issued' ? $current : $certificate;
        }
        if ($certificate['status'] === 'revoked') {
            throw new ApiError(-21);
        }
        if (in_array($certificate['status'], ['rejected', 'canceled'], true)) {
            throw new ApiError(-20);
        }
        if ($this->params->flag('test')) {
            return $this->success(); // 失効できるかどうかだけを確かめる
        }
        $reason = rtrim(self::REASONS[$code] . ': ' . $this->params->get('revocationReason'), ': ');
        if ($certificate['status'] === 'issued') {
            $this->orders->revoke($certificate['id'], $reason);
        } else {
            $this->orders->close($certificate['id'], 'rejected', $reason);
        }
        return $this->success();
    }

    /** @param array<string,mixed> $certificate */
    private static function fqdn(array $certificate): string
    {
        return $certificate['common_name'] !== '' ? $certificate['common_name'] : $certificate['dns_names'][0];
    }

    /** 組織の審査状況 @param array<string,mixed> $order */
    private static function validationStatus(array $order): string
    {
        return $order['org_status'] === 'pending' ? 'Awaiting Legal Documents' : 'Complete';
    }

    /** @param array<string,mixed> $certificate */
    private function domainDetails(array $certificate): string
    {
        $details = [];
        foreach ($this->orders->dcv($certificate['id']) as $dcv) {
            $details[] = $dcv['dns_name'] . ' ' . ($dcv['status'] === 'approved' ? 'VALIDATED' : 'NOTVALIDATED');
        }
        return implode(', ', $details);
    }
}
