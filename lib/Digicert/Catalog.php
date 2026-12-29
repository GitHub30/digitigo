<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Http\Response;

/** 製品の参照。 */
final class Catalog extends Handler
{
    public function index(): Response
    {
        return Response::json(['products' => array_map([self::class, 'summary'], Products::ids())]);
    }

    public function show(string $id): Response
    {
        $product = Products::find($id);
        if ($product === null) {
            throw ApiError::notFound('product');
        }
        $details = self::summary($id);
        unset($details['allowed_container_ids']);
        return Response::json($details + [
            'validation_type' => strtoupper($product['validation']),
            'duplicates_allowed' => $product['validation'] !== 'dv',
            'max_multi_year_order_validity_years' => 3,
            'additional_dns_names_allowed' => $product['kind'] !== 'single',
            'increased_compatibility_allowed' => true,
            'custom_expiration_date_allowed' => true,
            'custom_order_expiration_date_allowed' => true,
            'allow_auto_renew' => true,
            'allow_auto_reissue' => true,
            'allowed_wildcards' => $product['validation'] !== 'ev' && in_array($product['kind'], ['flex', 'wildcard'], true),
            'server_platforms' => Formats::platforms(),
            'license_agreement' => 'https://www.digicert.com/master-services-agreement',
        ]);
    }

    /** @return array<string,mixed> */
    private static function summary(string $id): array
    {
        $product = Products::find($id);
        return [
            'group_name' => $product['group'],
            'name_id' => $id,
            'name' => $product['name'],
            'type' => $product['type'],
            'allowed_container_ids' => [self::CONTAINER['id']],
            'allowed_validity_years' => [1],
            'allowed_order_validity_years' => [1, 2, 3],
            'signature_hash_types' => [
                'allowed_hash_types' => [
                    ['id' => 'sha256', 'name' => 'SHA-256'],
                    ['id' => 'sha384', 'name' => 'SHA-384'],
                    ['id' => 'sha512', 'name' => 'SHA-512'],
                ],
                'default_hash_type_id' => 'sha256',
            ],
            'csr_required' => true,
        ];
    }
}
