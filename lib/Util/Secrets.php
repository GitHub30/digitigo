<?php
declare(strict_types=1);

namespace CertMock\Util;

/**
 * パスワードや API キーなど、秘密の値の扱い。
 *
 * 本番の認証情報を設定したままモックに接続しても残らないよう、ログには伏せ字にして書く。
 */
final class Secrets
{
    private const MASK = '********';
    /** 値を伏せる項目の名前。書き間違えた名前（loginPasswd など）でも残らないよう、広めに取る */
    private const FIELD = '/pass|secret|session|(?:api|dev|access|private)[-_]?key|^(?:sid|cv[vc]2?)$/i';
    private const HEADER = '/auth|cookie|key|pass|secret|session|signature|token/i';
    /** 以前の版が保存したハッシュと見分けるための印 */
    private const HASH_PREFIX = 'sha256:';

    /** 保存用のハッシュ。bcrypt は先頭の 72 バイトしか見ないので、先に SHA-256 で短くしておく。 */
    public static function hash(string $secret): string
    {
        return self::HASH_PREFIX . password_hash(hash('sha256', $secret), PASSWORD_DEFAULT);
    }

    public static function verify(string $secret, string $hash): bool
    {
        $length = strlen(self::HASH_PREFIX);
        return strncmp($hash, self::HASH_PREFIX, $length) === 0
            ? password_verify(hash('sha256', $secret), substr($hash, $length))
            : password_verify($secret, $hash);
    }

    /** どのキーかを見分けられるよう、十分に長い値は先頭 4 文字だけ残す。空の値は、指定がなかったと分かるように空のままにする。 */
    public static function mask(string $secret): string
    {
        return $secret === '' ? '' : (strlen($secret) >= 16 ? substr($secret, 0, 4) : '') . self::MASK;
    }

    /**
     * @param array<string,string> $headers
     * @return array<string,string>
     */
    public static function maskHeaders(array $headers): array
    {
        foreach ($headers as $name => $value) {
            // Referer のように、URL の引数を含むヘッダーもある
            $headers[$name] = preg_match(self::HEADER, (string) $name) === 1 ? self::mask($value) : self::maskUri($value);
        }
        return $headers;
    }

    public static function maskUri(string $uri): string
    {
        return self::orNotice(self::maskPairs($uri));
    }

    /** 本文の形式は、Content-Type の付け間違いに左右されないよう、内容から見分ける。 */
    public static function maskBody(string $body): string
    {
        if (stripos($body, 'Content-Disposition:') !== false && preg_match('/^--[^\r\n]++/m', $body, $m) === 1) {
            return self::maskMultipart($body, $m[0]);
        }
        if (preg_match('/^\s*+[{\[]/', $body) === 1) {
            $data = json_decode($body, false, 512, JSON_BIGINT_AS_STRING);
            if ($data !== null) {
                $count = 0;
                $data = self::maskValue($data, '', false, $count);
                $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
                return $count === 0 ? $body : self::orNotice(json_encode($data, $flags) ?: null);
            }
        }
        $text = self::maskMarkup($body);
        return self::orNotice($text === null ? null : self::maskPairs($text));
    }

    /** name=value を & でつないだもの（フォームの本文、URL の引数）。 */
    private static function maskPairs(string $text): ?string
    {
        $pairs = explode('&', $text);
        foreach ($pairs as $i => $pair) {
            // 名前の始まりを (?<!…) で限るのは、長い本文を何度も調べ直さないため
            if (preg_match_all('~(?<![^=?#/;\s])[^=?#/;\s]++(?==.)~s', $pair, $names, PREG_OFFSET_CAPTURE) === false) {
                return null;
            }
            foreach ($names[0] as [$name, $offset]) {
                if (self::isSecret(urldecode($name))) {
                    $pairs[$i] = substr($pair, 0, $offset + strlen($name) + 1) . self::MASK;
                    break;
                }
            }
        }
        return implode('&', $pairs);
    }

    private static function maskMultipart(string $body, string $delimiter): string
    {
        $parts = explode($delimiter, $body);
        foreach ($parts as $i => $part) {
            if (preg_match('/\r?\n\r?\n/', $part, $m, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }
            $head = substr($part, 0, $m[0][1] + strlen($m[0][0]));
            $isSecret = preg_match('/\bname="?([^";\r\n]++)/i', $head, $m) === 1 && self::isSecret($m[1]);
            if ($isSecret && trim(substr($part, strlen($head))) !== '') {
                $parts[$i] = $head . self::MASK . "\r\n";
            }
        }
        return implode($delimiter, $parts);
    }

    /**
     * JSON の値を、入れ子の中まで調べて伏せる。
     *
     * @param mixed $value
     * @param int $count 伏せた数を加える
     * @return mixed
     */
    private static function maskValue($value, string $name, bool $isInCard, int &$count)
    {
        if ($value !== null && $value !== '' && self::isSecret($name, $isInCard)) {
            $count++;
            return self::MASK;
        }
        if (is_array($value) || is_object($value)) {
            $isInCard = $isInCard || strcasecmp($name, 'credit_card') === 0;
            foreach ($value as $key => $item) {
                $masked = self::maskValue($item, (string) $key, $isInCard, $count);
                if (is_array($value)) {
                    $value[$key] = $masked;
                } else {
                    $value->$key = $masked;
                }
            }
        }
        return $value;
    }

    /** 途中で切れた JSON や XML など、解釈できない本文。名前のすぐ後ろにある値を、文字列のまま探して伏せる。 */
    private static function maskMarkup(string $text): ?string
    {
        $hasCard = stripos($text, 'credit_card') !== false;
        $string = '(?<!\\\\)"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+'; // 閉じる引用符の手前まで
        $text = preg_replace_callback(
            "/($string\")(\\s*+:\\s*+)(?:$string\"?|[^\\s\",{}\\[\\]]++)/s",
            static function (array $m) use ($hasCard): string {
                $name = json_decode($m[1]);
                $isSecret = self::isSecret(is_string($name) ? $name : trim($m[1], '"'), $hasCard);
                return $isSecret ? "$m[1]$m[2]\"" . self::MASK . '"' : $m[0];
            },
            $text
        );
        return $text === null ? null : preg_replace_callback(
            '#(<([\w.:-]++)(?:\s[^<>]*+)?>)[^<]++#',
            static fn (array $m): string => self::isSecret($m[2], $hasCard) ? $m[1] . self::MASK : $m[0],
            $text
        );
    }

    /** @param bool $isInCard クレジットカードの情報の中か。カード番号の項目名は、ただの number なので */
    private static function isSecret(string $name, bool $isInCard = false): bool
    {
        return preg_match(self::FIELD, $name) === 1 || ($isInCard && strcasecmp($name, 'number') === 0);
    }

    /** 正規表現の上限などで処理できなかった場合に、秘密の値を残すことも、黙って空にすることもしない。 */
    private static function orNotice(?string $text): string
    {
        return $text ?? '（秘密の値を伏せられなかったため、記録していません）';
    }
}
