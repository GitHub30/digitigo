<?php
declare(strict_types=1);

namespace CertMock\Admin;

use CertMock\Digicert\Handler;
use CertMock\Pki\Csr;
use CertMock\Util\Names;

/** ドメイン認証で「どこに何を置くべきか」。クライアントの処理結果と見比べるために表示する。 */
final class Dcv
{
    private const SECTIGO_FILE = '/.well-known/pki-validation/';

    /**
     * @param array<string,mixed> $certificate
     * @param array<string,mixed> $dcv
     * @return array<string,string> 項目名 => 値
     */
    public static function expected(string $provider, array $certificate, array $dcv): array
    {
        $host = Names::withoutWildcard($dcv['dns_name']);
        $csr = Csr::parse($certificate['csr']);
        $sha256 = $csr->hash('sha256');
        $unique = $certificate['unique_value'];
        switch ($dcv['method']) {
            case 'HTTP_CSR_HASH':
            case 'HTTPS_CSR_HASH':
                $scheme = $dcv['method'] === 'HTTP_CSR_HASH' ? 'http' : 'https';
                return [
                    'URL' => "$scheme://$host" . self::SECTIGO_FILE . strtoupper($csr->hash('md5')) . '.txt',
                    '内容' => rtrim("$sha256\nsectigo.com\n$unique"),
                ];
            case 'CNAME_CSR_HASH':
                return [
                    'CNAME' => '_' . $csr->hash('md5') . ".$host",
                    '値' => implode('.', str_split($sha256, 32)) . ($unique !== '' ? ".$unique" : '') . '.sectigo.com',
                ];
            case 'DNSTXT_RANDOM_VALUE':
                return ['TXT' => "_pki-validation.$host", '値' => $dcv['token']];
            case 'dns-txt-token':
                return ['TXT' => $dcv['domain_name'], '値' => $dcv['token']];
            case 'dns-cname-token':
                return ['CNAME' => "_dnsauth.{$dcv['domain_name']}", '値' => "{$dcv['token']}.dcv.digicert.com"];
            case 'http-token':
            case 'http-token-dynamic':
                return ['URL' => Handler::httpTokenUrl($dcv), '内容' => $dcv['token']];
            case 'token-based':
                return ['TXT、CNAME、ファイルのいずれか' => $dcv['token']];
        }
        if ($dcv['email'] !== '' || Names::isIp($host)) {
            return ['メール' => $dcv['email']];
        }
        if ($provider === 'digicert') {
            // 宛先を指定しなければ、認証するドメインの 5 つのアドレスすべてに届く
            return ['メール' => implode(', ', Names::dcvEmails($dcv['domain_name'])[substr_count($dcv['domain_name'], '.') + 1])];
        }
        return ['メール' => '宛先の指定なし（候補: ' . implode(', ', array_merge(...array_values(Names::dcvEmails($host)))) . '）'];
    }
}
