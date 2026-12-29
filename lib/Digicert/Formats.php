<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Http\Response;
use CertMock\Pki\CertificateAuthority;
use CertMock\Pki\Der;
use CertMock\Util\Zip;

/**
 * 証明書のダウンロード形式と、サーバー種別ごとの既定の形式。
 * どの形式も、中身は PEM でエンコードされている。
 */
final class Formats
{
    private const ZIP = 'application/zip';
    private const PKCS7 = 'application/x-pkcs7-certificates';
    private const PEM = 'application/x-pem-file';

    /** 形式 => [Content-Type, 証明書ファイルの拡張子, ルートを含むか, 中間を含むか] */
    private const FORMATS = [
        'default' => [self::ZIP, 'crt', true, true],
        'default_pem' => [self::ZIP, 'crt', true, true],
        'default_cer' => [self::ZIP, 'cer', true, true],
        'apache' => [self::ZIP, 'crt', false, true],
        'cer' => [self::PKCS7, 'cer', true, true],
        'p7b' => [self::PKCS7, 'p7b', true, true],
        'pem_all' => [self::PEM, 'pem', true, true],
        'pem_noroot' => [self::PEM, 'pem', false, true],
        'pem_nointermediate' => [self::PEM, 'pem', false, false],
    ];

    /** server_platform.id => [名称, 形式] */
    private const PLATFORMS = [
        -1 => ['OTHER', 'default'],
        2 => ['Apache', 'apache'],
        7 => ['IBM HTTP Server', 'default_cer'],
        9 => ['Netscape iPlanet', 'default'],
        10 => ['Java Web Server (Javasoft / Sun)', 'p7b'],
        11 => ['Lotus Domino', 'default'],
        13 => ['Microsoft IIS 1.x to 4.x', 'default'],
        14 => ['Microsoft IIS 5 or 6', 'cer'],
        15 => ['Netscape Enterprise Server', 'default'],
        17 => ['Novell NetWare', 'cer'],
        18 => ['Oracle', 'default'],
        24 => ['Tomcat', 'p7b'],
        26 => ['WebStar', 'default'],
        28 => ['Zeus Web Server', 'default'],
        29 => ['Bea Weblogic 7 and older', 'pem_all'],
        30 => ['Cisco', 'default'],
        31 => ['F5 Big-IP', 'apache'],
        32 => ['F5 FirePass', 'apache'],
        33 => ['Juniper', 'default'],
        34 => ['Qmail', 'pem_all'],
        35 => ['SunOne', 'default'],
        36 => ['Microsoft Exchange Server 2007', 'cer'],
        37 => ['Microsoft Live Communications Server 2005', 'cer'],
        38 => ['Microsoft Office Communications Server 2007', 'cer'],
        39 => ['Citrix (Other)', 'pem_noroot'],
        40 => ['Microsoft IIS 7', 'cer'],
        41 => ['Barracuda', 'default'],
        42 => ['BEA Weblogic 8 & 9', 'p7b'],
        43 => ['cPanel', 'apache'],
        44 => ['Lighttpd', 'apache'],
        45 => ['nginx', 'pem_noroot'],
        46 => ['Citrix Access Essentials', 'default'],
        47 => ['Microsoft Exchange Server 2003', 'cer'],
        48 => ['Microsoft Exchange Server 2010', 'cer'],
        49 => ['Mac OS X Server', 'apache'],
        50 => ['Citrix Access Gateway 4.x', 'pem_noroot'],
        58 => ['Citrix Access Gateway 5.x and higher', 'apache'],
        59 => ['Microsoft Lync Server 2010', 'cer'],
        60 => ['Microsoft OCS R2', 'p7b'],
        62 => ['Microsoft Small Business Server 2008 & 2011', 'default'],
        65 => ['Novell iChain', 'default'],
        66 => ['Microsoft Forefront Unified Access Gateway', 'cer'],
        67 => ['Microsoft IIS 8', 'cer'],
        68 => ['Microsoft Exchange Server 2013', 'cer'],
        69 => ['Microsoft Lync Server 2013', 'cer'],
        70 => ['Microsoft IIS 10', 'cer'],
        71 => ['Microsoft Exchange Server 2016', 'cer'],
        72 => ['Microsoft', 'p7b'],
    ];

    public static function isPlatform(int $id): bool
    {
        return isset(self::PLATFORMS[$id]);
    }

    /** server_platform.id の既定の形式。存在しない ID なら null。 */
    public static function ofPlatform(int $id): ?string
    {
        return self::PLATFORMS[$id][1] ?? null;
    }

    /** @return array<string,mixed> 注文情報に含める server_platform */
    public static function platform(int $id): array
    {
        [$name, $format] = self::PLATFORMS[$id];
        return [
            'id' => $id,
            'name' => $name,
            'install_url' => 'http://www.digicert.com/SSL-certificate-installation.htm',
            'csr_url' => 'http://www.digicert.com/csr-creation.htm',
            'best_format' => $format,
        ];
    }

    /** @return array<int,array<string,mixed>> 製品情報に含める server_platforms */
    public static function platforms(): array
    {
        return array_map([self::class, 'platform'], array_keys(self::PLATFORMS));
    }

    /**
     * @param string $format FORMATS のキー
     * @param string $name 証明書のドメイン名
     * @param string $certificate サーバー証明書（PEM）
     * @param array<int,array{name:string, pem:string}> $chain 中間、ルートの順
     */
    public static function render(string $format, string $name, string $certificate, array $chain): Response
    {
        if (!isset(self::FORMATS[$format])) {
            throw ApiError::notFound('format');
        }
        [$type, $extension, $withRoot, $withIntermediate] = self::FORMATS[$format];
        $file = str_replace(['*', '.', ':'], ['star', '_', '_'], $name);
        $files = ["$file.$extension" => $certificate];
        if ($withIntermediate) {
            $files["DigiCertCA.$extension"] = $chain[0]['pem'];
        }
        if ($withRoot) {
            $files["TrustedRoot.$extension"] = $chain[1]['pem'];
        }
        if ($type === self::ZIP) {
            $extension = 'zip';
            $body = Zip::build($files);
        } elseif ($type === self::PKCS7) {
            $body = Der::toPem(CertificateAuthority::pkcs7(array_values($files)), 'PKCS7');
        } else {
            $body = implode('', $files);
        }
        return new Response(200, $body, [
            'Content-Type' => $type,
            'Content-Disposition' => "attachment; filename=\"$file.$extension\"",
        ]);
    }
}
