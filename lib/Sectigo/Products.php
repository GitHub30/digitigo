<?php
declare(strict_types=1);

namespace CertMock\Sectigo;

/**
 * AutoApplySSL の product に指定できる製品。
 *
 * 契約によって使える製品コードが異なるので、足りないものは CERTIFICATES に行を足せばよい。
 * eIDAS 証明書（783〜792）は扱わない。
 */
final class Products
{
    public const TRIAL = 43;
    public const INTRANET = 44;
    /** Unified Communications Certificate。CSR の CN を主ドメインとして使う点が Multi-Domain と異なる */
    public const UCC = [361, 492];

    /** 製品コード => [名称, 認証種別, 種類, 1 年あたりの料金（架空の値）] */
    private const CERTIFICATES = [
        488 => ['COMODO SSL Certificate', 'dv', 'single', 50],
        489 => ['COMODO SSL Wildcard Certificate', 'dv', 'wildcard', 200],
        492 => ['COMODO SSL Unified Communications Certificate', 'dv', 'multi', 150],

        337 => ['COMODO EV SSL Certificate', 'ev', 'single', 250],
        410 => ['COMODO EV Multi-Domain SSL Certificate', 'ev', 'multi', 500],

        43 => ['Trial SSL Certificate', 'ov', 'single', 0],
        44 => ['Intranet SSL Certificate', 'ov', 'single', 40],
        24 => ['InstantSSL Certificate', 'ov', 'single', 100],
        34 => ['InstantSSL Pro Certificate', 'ov', 'single', 120],
        7 => ['PremiumSSL Certificate', 'ov', 'single', 150],
        35 => ['PremiumSSL Wildcard Certificate', 'ov', 'wildcard', 400],
        316 => ['PremiumSSL Legacy Certificate', 'ov', 'single', 150],
        322 => ['PremiumSSL Legacy Wildcard Certificate', 'ov', 'wildcard', 400],
        62 => ['EliteSSL Certificate', 'ov', 'single', 150],
        63 => ['GoldSSL Certificate', 'ov', 'single', 180],
        64 => ['PlatinumSSL Certificate', 'ov', 'single', 200],
        65 => ['PlatinumSSL Wildcard Certificate', 'ov', 'wildcard', 450],
        318 => ['PlatinumSSL Legacy Certificate', 'ov', 'single', 200],
        324 => ['PlatinumSSL Legacy Wildcard Certificate', 'ov', 'wildcard', 450],
        335 => ['Multi-Domain SSL Certificate', 'ov', 'multi', 300],
        361 => ['Unified Communications Certificate', 'ov', 'multi', 300],
        583 => ['SectigoSSL OV MDC', 'ov', 'multi', 300],

        510 => ['COMODO AMT SSL Certificate', 'ov', 'single', 150],
        511 => ['COMODO AMT SSL Wildcard Certificate', 'ov', 'wildcard', 400],
        512 => ['COMODO AMT SSL Multi-Domain Certificate', 'ov', 'multi', 300],
    ];

    /** 証明書に追加できる TrustLogo => 組み合わせられる証明書 */
    private const ADD_ONS = [
        490 => [488, 489],
        36 => [24, 34, 7, 35, 316, 322, 62, 63, 64, 65, 318, 324, 583],
        37 => [24, 34, 7, 35, 316, 322, 62, 63, 64, 65, 318, 324, 583],
    ];

    /**
     * カンマ区切りの製品コードを解釈する。証明書がちょうど 1 つ含まれていなければならない。
     *
     * @return array{id:int, name:string, validation:string, kind:string, price:int}
     */
    public static function parse(string $value): array
    {
        $ids = array_map('trim', explode(',', $value));
        $main = array_values(array_filter($ids, static fn (string $id): bool => isset(self::CERTIFICATES[$id])));
        $addOns = array_diff($ids, $main);
        foreach ($addOns as $addOn) {
            if (!in_array((int) ($main[0] ?? 0), self::ADD_ONS[$addOn] ?? [], true)) {
                throw new ApiError(-4, 'product');
            }
        }
        if (count($main) !== 1) {
            throw new ApiError(-4, 'product');
        }
        [$name, $validation, $kind, $price] = self::CERTIFICATES[$main[0]];
        return ['id' => (int) $main[0], 'name' => $name, 'validation' => $validation, 'kind' => $kind, 'price' => $price];
    }
}
