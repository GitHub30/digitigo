<?php
declare(strict_types=1);

namespace CertMock\Sectigo;

/** リクエストの引数。名前の大文字と小文字は区別しない。 */
final class Params
{
    /** 値の種類。整数の定義は最大長を表し、正なら超過はエラー、負なら超えた分を切り捨てる。 */
    public const FLAG = 'Y/N';
    public const INT = 'integer';

    /** @var array<string,string> 仕様書での表記 => 値 */
    private array $values = [];

    /**
     * @param array<int|string,mixed> $input
     * @param array<string,int|string> $types 仕様書での表記 => 値の種類
     */
    public static function read(array $input, array $types): self
    {
        $names = [];
        foreach (array_keys($types) as $name) {
            $names[strtolower($name)] = $name;
        }
        $params = new self();
        foreach ($input as $key => $value) {
            $name = $names[strtolower((string) $key)] ?? null;
            if ($name === null || !is_string($value)) {
                throw new ApiError(-2, (string) $key);
            }
            $params->values[$name] = $name === 'loginPassword' ? $value : trim($value);
        }
        foreach ($params->values as $name => $value) {
            $params->values[$name] = self::check($name, $value, $types[$name]);
        }
        return $params;
    }

    /** 指定された値。省略時と空文字列は区別せず、どちらも空文字列を返す。 */
    public function get(string $name): string
    {
        return $this->values[$name] ?? '';
    }

    public function has(string $name): bool
    {
        return $this->get($name) !== '';
    }

    public function need(string $name): string
    {
        if (!$this->has($name)) {
            throw new ApiError(-3, $name);
        }
        return $this->get($name);
    }

    public function flag(string $name): bool
    {
        return strtoupper($this->get($name)) === 'Y';
    }

    /**
     * 決められた値のどれかであることを確かめて返す。
     *
     * @param array<int,string> $allowed
     */
    public function choice(string $name, array $allowed, string $default): string
    {
        $value = $this->has($name) ? $this->get($name) : $default;
        if (!in_array($value, $allowed, true)) {
            throw new ApiError(-4, $name);
        }
        return $value;
    }

    /** カンマまたは空白で区切られた値 @return array<int,string> */
    public function list(string $name): array
    {
        return preg_split('/[\s,]+/', $this->get($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** @return array<string,string> 記録用。パスワードと CSR は含まない */
    public function toArray(): array
    {
        $omit = ['loginPassword' => 1, 'saspSessionID' => 1, 'SID' => 1, 'csr' => 1];
        return array_filter(array_diff_key($this->values, $omit), 'strlen');
    }

    /** @param int|string $type */
    private static function check(string $name, string $value, $type): string
    {
        if ($value === '') {
            return '';
        }
        if ($type === self::FLAG) {
            $valid = preg_match('/^[YN]$/iD', $value) === 1;
        } elseif ($type === self::INT) {
            $valid = preg_match('/^-?\d{1,18}$/D', $value) === 1;
        } else {
            $length = preg_match_all('/./us', $value) ?: strlen($value); // mbstring がなくても文字数を数える
            $valid = $type < 0 || $length <= $type;
            if ($type < 0 && $length > -$type) {
                $value = preg_match('/^.{' . -$type . '}/us', $value, $m) ? $m[0] : substr($value, 0, -$type);
            }
        }
        if (!$valid) {
            throw new ApiError(-4, $name);
        }
        return $value;
    }
}
