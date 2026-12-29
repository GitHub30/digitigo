<?php
declare(strict_types=1);

namespace CertMock\Pki;

use InvalidArgumentException;

/**
 * ASN.1 DER の最小限の読み書き。
 *
 * PHP の openssl 拡張では CSR の SAN を読めず、証明書の件名・有効期間・シリアル番号も自由に決められないため、
 * モックに必要な範囲だけを自前で扱う。
 */
final class Der
{
    public const INTEGER = 0x02;
    public const BIT_STRING = 0x03;
    public const OCTET_STRING = 0x04;
    public const OID = 0x06;
    public const UTF8_STRING = 0x0c;
    public const PRINTABLE_STRING = 0x13;
    public const IA5_STRING = 0x16;
    public const UNIVERSAL_STRING = 0x1c;
    public const BMP_STRING = 0x1e;
    public const SEQUENCE = 0x30;
    public const SET = 0x31;

    // ---- 書き込み ----

    public static function tlv(int $tag, string $content): string
    {
        $length = strlen($content);
        if ($length < 0x80) {
            return chr($tag) . chr($length) . $content;
        }
        $bytes = ltrim(pack('N', $length), "\0");
        return chr($tag) . chr(0x80 | strlen($bytes)) . $bytes . $content;
    }

    public static function sequence(string ...$items): string
    {
        return self::tlv(self::SEQUENCE, implode('', $items));
    }

    public static function set(string ...$items): string
    {
        return self::tlv(self::SET, implode('', $items));
    }

    /** 符号なし整数（バイト列）を INTEGER にする。 */
    public static function unsigned(string $bytes): string
    {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '' || (ord($bytes[0]) & 0x80)) {
            $bytes = "\0" . $bytes;
        }
        return self::tlv(self::INTEGER, $bytes);
    }

    public static function integer(int $value): string
    {
        return self::unsigned(pack('N', $value));
    }

    public static function boolean(bool $value): string
    {
        return self::tlv(0x01, $value ? "\xff" : "\0");
    }

    public static function null(): string
    {
        return "\x05\x00";
    }

    public static function oid(string $dotted): string
    {
        $parts = array_map('intval', explode('.', $dotted));
        $out = chr($parts[0] * 40 + $parts[1]);
        foreach (array_slice($parts, 2) as $n) {
            $encoded = chr($n & 0x7f);
            while ($n >>= 7) {
                $encoded = chr(0x80 | ($n & 0x7f)) . $encoded;
            }
            $out .= $encoded;
        }
        return self::tlv(self::OID, $out);
    }

    public static function octets(string $bytes): string
    {
        return self::tlv(self::OCTET_STRING, $bytes);
    }

    public static function bits(string $bytes, int $unusedBits = 0): string
    {
        return self::tlv(self::BIT_STRING, chr($unusedBits) . $bytes);
    }

    /** RFC 5280: 2049 年までは UTCTime、以降は GeneralizedTime。 */
    public static function time(int $timestamp): string
    {
        return gmdate('Y', $timestamp) < '2050'
            ? self::tlv(0x17, gmdate('ymdHis\Z', $timestamp))
            : self::tlv(0x18, gmdate('YmdHis\Z', $timestamp));
    }

    public static function context(int $number, string $content, bool $constructed = true): string
    {
        return self::tlv(0x80 | ($constructed ? 0x20 : 0) | $number, $content);
    }

    // ---- 読み込み ----

    /**
     * $offset の位置から要素を 1 つ読み、$offset を次の要素へ進める。
     *
     * @return array{tag:int, content:string, raw:string}
     */
    public static function read(string $der, int &$offset = 0): array
    {
        $start = $offset;
        $total = strlen($der);
        if ($offset + 2 > $total) {
            throw new InvalidArgumentException('Unexpected end of DER data');
        }
        $tag = ord($der[$offset++]);
        if (($tag & 0x1f) === 0x1f) {
            throw new InvalidArgumentException('Multi-byte tags are not supported');
        }
        $length = ord($der[$offset++]);
        if ($length & 0x80) {
            $count = $length & 0x7f;
            if ($count === 0 || $count > 4 || $offset + $count > $total) {
                throw new InvalidArgumentException('Invalid DER length');
            }
            $length = 0;
            while ($count-- > 0) {
                $length = ($length << 8) | ord($der[$offset++]);
            }
        }
        if ($offset + $length > $total) {
            throw new InvalidArgumentException('DER element exceeds the available data');
        }
        $content = (string) substr($der, $offset, $length);
        $offset += $length;
        return ['tag' => $tag, 'content' => $content, 'raw' => (string) substr($der, $start, $offset - $start)];
    }

    /**
     * 構造型の中身をすべて読む。
     *
     * @return array<int,array{tag:int, content:string, raw:string}>
     */
    public static function children(string $content): array
    {
        $items = [];
        $offset = 0;
        while ($offset < strlen($content)) {
            $items[] = self::read($content, $offset);
        }
        return $items;
    }

    /** @param array{tag:int, content:string, raw:string}|null $element */
    public static function expect(?array $element, int $tag): string
    {
        if ($element === null || $element['tag'] !== $tag) {
            throw new InvalidArgumentException(sprintf('Expected DER tag 0x%02x', $tag));
        }
        return $element['content'];
    }

    public static function decodeOid(string $content): string
    {
        if ($content === '') {
            throw new InvalidArgumentException('Empty OID');
        }
        $numbers = [];
        $value = 0;
        foreach (str_split($content) as $char) {
            $byte = ord($char);
            $value = ($value << 7) | ($byte & 0x7f);
            if (!($byte & 0x80)) {
                $numbers[] = $value;
                $value = 0;
            }
        }
        $first = min(2, intdiv($numbers[0], 40));
        return implode('.', array_merge([$first, $numbers[0] - $first * 40], array_slice($numbers, 1)));
    }

    /** 文字列型を UTF-8 にする。 @param array{tag:int, content:string, raw:string} $element */
    public static function decodeString(array $element): string
    {
        $value = $element['content'];
        $format = [self::BMP_STRING => 'n*', self::UNIVERSAL_STRING => 'N*'][$element['tag']] ?? null;
        if ($value === '' || ($format === null && preg_match('//u', $value))) {
            return $value;
        }
        // 中身が Latin-1 の TeletexString も受け付ける。iconv や mbstring がなくても動くよう、文字参照を経由して変換する
        $codePoints = unpack($format ?? 'C*', $value) ?: [];
        return html_entity_decode('&#' . implode(';&#', $codePoints) . ';', ENT_QUOTES, 'UTF-8');
    }

    // ---- PEM ----

    public static function toPem(string $der, string $label, string $eol = "\n"): string
    {
        return "-----BEGIN $label-----$eol" . chunk_split(base64_encode($der), 64, $eol) . "-----END $label-----$eol";
    }

    public static function fromPem(string $pem): string
    {
        return (string) base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $pem), false);
    }
}
