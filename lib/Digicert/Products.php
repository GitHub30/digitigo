<?php
declare(strict_types=1);

namespace CertMock\Digicert;

/**
 * 注文できる製品。名称とグループは
 * https://dev.digicert.com/certcentral-apis/services-api/glossary.html の Product identifiers による。
 */
final class Products
{
    private const DV = 'dv_ssl_certificate';
    private const TLS = 'ssl_certificate';
    private const SECURE_SITE = 'securesite_ssl_certificate';

    /**
     * name_id => [名称, グループ, 認証種別, 種類, 1 年あたりの料金（架空の値）]
     * 種類の flex は、単一・複数ドメインとワイルドカードを自由に組み合わせられる製品。
     */
    private const TABLE = [
        'ssl_dv_geotrust_flex' => ['GeoTrust DV SSL', self::DV, 'dv', 'flex', 149],
        'ssl_dv_geotrust' => ['GeoTrust Standard DV SSL Certificate', self::DV, 'dv', 'single', 149],
        'ssl_dv_rapidssl' => ['RapidSSL Standard DV SSL Certificate', self::DV, 'dv', 'single', 59],
        'ssl_dv_thawte' => ['Thawte SSL123 DV', self::DV, 'dv', 'single', 149],
        'ssl_dv_ee' => ['Encryption Everywhere DV', self::DV, 'dv', 'single', 0],
        'wildcard_dv_geotrust' => ['GeoTrust Wildcard DV SSL Certificate', self::DV, 'dv', 'wildcard', 688],
        'wildcard_dv_rapidssl' => ['RapidSSL Wildcard DV SSL Certificate', self::DV, 'dv', 'wildcard', 249],
        'cloud_dv_geotrust' => ['GeoTrust Cloud DV', self::DV, 'dv', 'flex', 299],

        'ssl_basic' => ['Basic OV', self::TLS, 'ov', 'flex', 268],
        'ssl_plus' => ['Standard SSL Certificate', self::TLS, 'ov', 'single', 268],
        'ssl_multi_domain' => ['SSL Multi Domain Certificates', self::TLS, 'ov', 'multi', 399],
        'ssl_wildcard' => ['Wildcard Certificate', self::TLS, 'ov', 'wildcard', 999],
        'ssl_cloud_wildcard' => ['SSL Cloud Certificates', self::TLS, 'ov', 'flex', 999],
        'ssl_thawte_webserver' => ['Thawte SSL Webserver OV', self::TLS, 'ov', 'flex', 199],
        'ssl_geotrust_truebizid' => ['GeoTrust TrueBusiness ID OV', self::TLS, 'ov', 'flex', 199],
        'ssl_securesite' => ['Secure Site SSL', self::SECURE_SITE, 'ov', 'single', 399],
        'ssl_securesite_multi_domain' => ['Secure Site Multi-Domain SSL', self::SECURE_SITE, 'ov', 'multi', 599],
        'ssl_securesite_wildcard' => ['Secure Site Wildcard SSL', self::SECURE_SITE, 'ov', 'wildcard', 1999],
        'ssl_securesite_flex' => ['Secure Site OV', self::SECURE_SITE, 'ov', 'flex', 399],
        'ssl_securesite_pro' => ['Secure Site Pro SSL', self::SECURE_SITE, 'ov', 'flex', 995],

        'ssl_ev_basic' => ['Basic EV', self::TLS, 'ev', 'flex', 430],
        'ssl_ev_plus' => ['EV SSL Certificate', self::TLS, 'ev', 'single', 430],
        'ssl_ev_multi_domain' => ['SSL EV Multi Domain Certificate', self::TLS, 'ev', 'multi', 699],
        'ssl_ev_thawte_webserver' => ['Thawte SSL Webserver EV', self::TLS, 'ev', 'flex', 299],
        'ssl_ev_geotrust_truebizid' => ['GeoTrust TrueBusiness ID EV', self::TLS, 'ev', 'flex', 299],
        'ssl_ev_securesite' => ['Secure Site EV SSL', self::SECURE_SITE, 'ev', 'single', 995],
        'ssl_ev_securesite_multi_domain' => ['Secure Site EV Multi-Domain SSL', self::SECURE_SITE, 'ev', 'multi', 1495],
        'ssl_ev_securesite_flex' => ['Secure Site EV', self::SECURE_SITE, 'ev', 'flex', 995],
        'ssl_ev_securesite_pro' => ['Secure Site Pro EV SSL', self::SECURE_SITE, 'ev', 'flex', 1499],
    ];

    /** 認証種別 => [名称, 説明] */
    public const VALIDATIONS = [
        'ov' => ['OV', 'Normal Organization Validation'],
        'ev' => ['EV', 'Extended Organization Validation (EV)'],
    ];

    /**
     * @return array{id:string, name:string, group:string, type:string, validation:string, kind:string, price:int}|null
     */
    public static function find(string $id): ?array
    {
        if (!isset(self::TABLE[$id])) {
            return null;
        }
        [$name, $group, $validation, $kind, $price] = self::TABLE[$id];
        return [
            'id' => $id, 'name' => $name, 'group' => $group, 'type' => $group === self::DV ? self::DV : self::TLS,
            'validation' => $validation, 'kind' => $kind, 'price' => $price,
        ];
    }

    /** @return array<int,string> */
    public static function ids(): array
    {
        return array_keys(self::TABLE);
    }
}
