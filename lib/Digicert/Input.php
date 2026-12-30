<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use ArrayObject;
use CertMock\Http\Request;

/**
 * JSON の本文を、型を確かめながら読む。
 * 複数の間違いを一度に報告できるよう、見つけた問題は溜めておき check() でまとめて投げる。
 */
final class Input
{
    /** @var array<string,mixed> */
    private array $values;
    /** 親オブジェクトからのパス。例: "certificate." */
    private string $path;
    /** @var ArrayObject<int,array{code:string, message:string}> 入れ子のオブジェクトと共有する */
    private ArrayObject $errors;

    /** @param array<string,mixed> $values */
    private function __construct(array $values, string $path, ArrayObject $errors)
    {
        $this->values = $values;
        $this->path = $path;
        $this->errors = $errors;
    }

    /** @param bool $required false なら本文を省略できる */
    public static function fromRequest(Request $request, bool $required = true): self
    {
        if (trim($request->body) === '') {
            if ($required) {
                throw new ApiError(400, 'missing_request_data', 'No body was sent with the request.');
            }
            return new self([], '', new ArrayObject());
        }
        if (stripos($request->contentType, 'xml') !== false) {
            throw new ApiError(400, 'bad_request_format', 'This mock server supports JSON only.');
        }
        $values = json_decode($request->body, true);
        if (!is_array($values)) {
            throw new ApiError(400, 'bad_request_format', 'The request body is not a valid JSON object.');
        }
        return new self($values, '', new ArrayObject());
    }

    public function has(string $name): bool
    {
        return isset($this->values[$name]) && $this->values[$name] !== '';
    }

    public function string(string $name, bool $required = false, int $max = 255): string
    {
        $value = $this->scalar($name, $required);
        if (self::length($value) > $max) {
            $this->invalid($name, "The value is too long (maximum is $max characters).");
        }
        return $value;
    }

    public function email(string $name, bool $required = false): string
    {
        $value = $this->string($name, $required);
        if ($value !== '' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            $this->fail('email_not_valid_email_format', "The email address $value is not valid.");
        }
        return $value;
    }

    /** 数値を表す文字列も受け付ける。 */
    public function int(string $name, bool $required = false): ?int
    {
        $value = $this->scalar($name, $required);
        if ($value === '') {
            return null;
        }
        if (!preg_match('/^-?\d{1,18}$/D', $value)) {
            $this->invalid($name, 'The value must be an integer.');
            return null;
        }
        return (int) $value;
    }

    /** true / false のほか、1 / 0 も受け付ける。 */
    public function bool(string $name): bool
    {
        $value = $this->scalar($name, false);
        if (!in_array(strtolower($value), ['', '0', '1', 'true', 'false'], true)) {
            $this->invalid($name, 'The value must be a boolean.');
        }
        return in_array(strtolower($value), ['1', 'true'], true);
    }

    /** @param array<int,string> $allowed */
    public function choice(string $name, array $allowed, string $default = '', bool $required = false): string
    {
        $value = $this->scalar($name, $required);
        if ($value === '') {
            return $default;
        }
        if (!in_array($value, $allowed, true)) {
            $this->invalid($name, 'Allowed values: ' . implode(', ', $allowed));
        }
        return $value;
    }

    /** YYYY-MM-DD を、その日の始まり（UTC）のタイムスタンプにする。 */
    public function date(string $name): ?int
    {
        $value = $this->scalar($name, false);
        if ($value === '') {
            return null;
        }
        $time = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            ? strtotime("$value 00:00:00 UTC")
            : false;
        if ($time === false) {
            $this->invalid($name, 'The value must be a date in the YYYY-MM-DD format.');
            return null;
        }
        return $time;
    }

    /** @return array<int,string> */
    public function strings(string $name): array
    {
        $values = $this->values[$name] ?? [];
        if (!is_array($values) || $values !== array_filter($values, 'is_string')) {
            $this->invalid($name, 'The value must be an array of strings.');
            return [];
        }
        return array_values(array_filter(array_map('trim', $values), 'strlen'));
    }

    /** 入れ子のオブジェクト。なければ空のオブジェクト。 */
    public function object(string $name, bool $required = false): self
    {
        $value = $this->values[$name] ?? null;
        if ($value === null && $required) {
            $this->missing($name);
        }
        if ($value !== null && !is_array($value)) {
            $this->invalid($name, 'The value must be an object.');
            $value = null;
        }
        return new self($value ?? [], "$this->path$name.", $this->errors);
    }

    /** @return array<int,self> */
    public function objects(string $name): array
    {
        $objects = [];
        $values = $this->values[$name] ?? [];
        foreach (is_array($values) ? array_values($values) : [$values] as $i => $value) {
            if (!is_array($value)) {
                $this->invalid($name, 'The value must be an array of objects.');
                return [];
            }
            $objects[] = new self($value, "$this->path{$name}[$i].", $this->errors);
        }
        return $objects;
    }

    /** 文字数（mbstring がなくても動くように正規表現で数える） */
    public static function length(string $value): int
    {
        return (int) preg_match_all('/./su', $value);
    }

    public function missing(string $name): void
    {
        $this->fail("required_param:$this->path$name", "The $this->path$name parameter is required.");
    }

    public function invalid(string $name, string $message): void
    {
        $this->fail("invalid_value:$this->path$name", $message);
    }

    public function fail(string $code, string $message): void
    {
        $this->errors->append(['code' => $code, 'message' => $message]);
    }

    /** ここまでに見つかった問題があれば投げる。 */
    public function check(): void
    {
        if (count($this->errors) > 0) {
            throw ApiError::many($this->errors->getArrayCopy());
        }
    }

    private function scalar(string $name, bool $required): string
    {
        $value = $this->values[$name] ?? '';
        if (is_bool($value)) {
            $value = $value ? '1' : '0';
        }
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            $this->invalid($name, 'The value has an invalid type.');
            return '';
        }
        $value = trim((string) $value);
        if ($value === '' && $required) {
            $this->missing($name);
        }
        return $value;
    }
}
