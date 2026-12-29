<?php
declare(strict_types=1);

namespace CertMock\Sectigo;

use CertMock\Http\Response;

/** 応答の組み立て。どの形式でも HTTP ステータスは常に 200。 */
final class Reply
{
    public const TEXT = 'text';
    public const FORM = 'form';
    public const JSON = 'json';

    /** 1 行に 1 項目ずつ並べる形式 @param array<int,string|int> $lines */
    public static function text(array $lines): Response
    {
        return Response::text(implode("\n", $lines) . "\n");
    }

    /**
     * URL エンコード形式。値が配列なら同じ名前で繰り返す。
     *
     * @param array<string,string|int|array<int,string>> $fields
     */
    public static function form(array $fields): Response
    {
        $pairs = [];
        foreach ($fields as $name => $values) {
            foreach ((array) $values as $value) {
                $pairs[] = urlencode((string) $name) . '=' . urlencode((string) $value);
            }
        }
        return new Response(200, implode('&', $pairs), ['Content-Type' => 'application/x-www-form-urlencoded']);
    }

    /** @param array<string,mixed> $data */
    public static function json(array $data): Response
    {
        return self::jsonDocument($data, 0, null, null);
    }

    /** @param array<int,string> $overrides この操作だけ異なるエラー文言 */
    public static function error(string $format, ApiError $error, array $overrides, bool $withItem): Response
    {
        $message = $error->describe($overrides);
        if ($format === self::FORM) {
            $item = $withItem && in_array($error->getCode(), [-2, -3, -4], true) ? ['errorItem' => $error->item] : [];
            return self::form(['errorCode' => $error->getCode(), 'errorMessage' => $message] + $item);
        }
        if ($format === self::JSON) {
            return self::jsonDocument(null, $error->getCode(), $message, $error->item !== '' ? $error->item : null);
        }
        return self::text([$error->getCode(), $message]);
    }

    /** @param array<string,mixed>|null $data */
    private static function jsonDocument(?array $data, int $code, ?string $description, ?string $item): Response
    {
        $response = Response::json([
            'data' => $data,
            'error' => ['code' => $code, 'description' => $description, 'item' => $item],
        ]);
        $response->headers['Content-Type'] = 'application/json; charset=UTF-8';
        return $response;
    }
}
