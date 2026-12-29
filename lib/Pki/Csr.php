<?php
declare(strict_types=1);

namespace CertMock\Pki;

use InvalidArgumentException;

/** PKCS#10 証明書署名要求。 */
final class Csr
{
    private const ATTRIBUTES = [
        '2.5.4.3' => 'CN', '2.5.4.5' => 'serialNumber', '2.5.4.6' => 'C', '2.5.4.7' => 'L', '2.5.4.8' => 'ST',
        '2.5.4.9' => 'STREET', '2.5.4.10' => 'O', '2.5.4.11' => 'OU', '2.5.4.17' => 'postalCode',
        '2.5.4.18' => 'postOfficeBox', '1.2.840.113549.1.9.1' => 'emailAddress',
    ];

    private const SIGNATURES = [
        '1.2.840.113549.1.1.4' => 'md5', '1.2.840.113549.1.1.5' => 'sha1', '1.2.840.113549.1.1.14' => 'sha224',
        '1.2.840.113549.1.1.11' => 'sha256', '1.2.840.113549.1.1.12' => 'sha384', '1.2.840.113549.1.1.13' => 'sha512',
        '1.2.840.10045.4.1' => 'sha1', '1.2.840.10045.4.3.1' => 'sha224', '1.2.840.10045.4.3.2' => 'sha256',
        '1.2.840.10045.4.3.3' => 'sha384', '1.2.840.10045.4.3.4' => 'sha512',
    ];

    private const CURVES = ['1.2.840.10045.3.1.7' => 256, '1.3.132.0.34' => 384, '1.3.132.0.35' => 521];

    public string $der;
    public string $spki;
    /** RSA | EC */
    public string $keyType;
    public int $keySize;
    public string $signatureHash;
    /** @var array<string,array<int,string>> 件名。属性名 => 値の配列 */
    public array $subject = [];
    /** @var array<int,string> SAN に含まれる DNS 名と IP アドレス */
    public array $names = [];

    private function __construct()
    {
    }

    /** ヘッダー行の有無を問わず PEM（Base64）の CSR を読む。 */
    public static function parse(string $input): self
    {
        $base64 = preg_match('/-----BEGIN [^-]+-----(.*?)(?:-----END|$)/s', $input, $m) ? $m[1] : $input;
        $der = base64_decode((string) preg_replace('/\s+/', '', $base64), true);
        if ($der === false || $der === '') {
            throw new CsrException(CsrException::BASE64);
        }

        $csr = new self();
        try {
            $offset = 0;
            $root = Der::read($der, $offset);
            $csr->der = $root['raw'];
            $parts = Der::children(Der::expect($root, Der::SEQUENCE));
            $info = Der::children(Der::expect($parts[0] ?? null, Der::SEQUENCE));
            Der::expect($info[0] ?? null, Der::INTEGER);
            $csr->readSubject(Der::expect($info[1] ?? null, Der::SEQUENCE));
            Der::expect($info[2] ?? null, Der::SEQUENCE);
            $csr->spki = $info[2]['raw'];
            if (isset($info[3])) {
                $csr->readAttributes(Der::expect($info[3], 0xa0));
            }
            $algorithm = Der::children(Der::expect($parts[1] ?? null, Der::SEQUENCE));
            $signatureOid = Der::decodeOid(Der::expect($algorithm[0] ?? null, Der::OID));
            $signature = substr(Der::expect($parts[2] ?? null, Der::BIT_STRING), 1);
            $csr->readPublicKey();
        } catch (InvalidArgumentException $e) {
            throw new CsrException(CsrException::DECODE, $e->getMessage());
        }

        $hash = self::SIGNATURES[$signatureOid] ?? null;
        if ($hash === null) {
            throw new CsrException(CsrException::ALGORITHM, "Unsupported signature algorithm $signatureOid");
        }
        $csr->signatureHash = $hash;
        if (@openssl_verify($parts[0]['raw'], $signature, Der::toPem($csr->spki, 'PUBLIC KEY'), $hash) !== 1) {
            while (openssl_error_string() !== false) {
                // エラーキューを空にする
            }
            throw new CsrException(CsrException::SIGNATURE);
        }
        return $csr;
    }

    public function pem(): string
    {
        return Der::toPem($this->der, 'CERTIFICATE REQUEST');
    }

    /** 件名の属性値（複数ある場合は先頭）。なければ空文字列。 */
    public function attribute(string $name): string
    {
        return $this->subject[$name][0] ?? '';
    }

    public function hash(string $algorithm): string
    {
        return hash($algorithm, $this->der);
    }

    public function keyHash(): string
    {
        return hash('sha256', $this->spki);
    }

    private function readSubject(string $name): void
    {
        foreach (Der::children($name) as $rdn) {
            foreach (Der::children(Der::expect($rdn, Der::SET)) as $attribute) {
                $pair = Der::children(Der::expect($attribute, Der::SEQUENCE));
                $oid = Der::decodeOid(Der::expect($pair[0] ?? null, Der::OID));
                if (isset(self::ATTRIBUTES[$oid], $pair[1])) {
                    $value = trim(Der::decodeString($pair[1]));
                    if ($value !== '') {
                        $this->subject[self::ATTRIBUTES[$oid]][] = $value;
                    }
                }
            }
        }
    }

    private function readAttributes(string $attributes): void
    {
        foreach (Der::children($attributes) as $attribute) {
            $pair = Der::children(Der::expect($attribute, Der::SEQUENCE));
            $oid = Der::decodeOid(Der::expect($pair[0] ?? null, Der::OID));
            // extensionRequest と、古い Windows が使う同等の属性
            if ($oid !== '1.2.840.113549.1.9.14' && $oid !== '1.3.6.1.4.1.311.2.1.14') {
                continue;
            }
            foreach (Der::children(Der::expect($pair[1] ?? null, Der::SET)) as $extensions) {
                foreach (Der::children(Der::expect($extensions, Der::SEQUENCE)) as $extension) {
                    $fields = Der::children(Der::expect($extension, Der::SEQUENCE));
                    if (Der::decodeOid(Der::expect($fields[0] ?? null, Der::OID)) === '2.5.29.17') {
                        $this->readSubjectAltName(Der::expect($fields[count($fields) - 1], Der::OCTET_STRING));
                    }
                }
            }
        }
    }

    private function readSubjectAltName(string $der): void
    {
        foreach (Der::children(Der::expect(Der::read($der), Der::SEQUENCE)) as $name) {
            if ($name['tag'] === 0x82) {
                $this->names[] = strtolower($name['content']);
            } elseif ($name['tag'] === 0x87 && in_array(strlen($name['content']), [4, 16], true)) {
                $this->names[] = (string) inet_ntop($name['content']);
            }
        }
    }

    private function readPublicKey(): void
    {
        $fields = Der::children(Der::expect(Der::read($this->spki), Der::SEQUENCE));
        $algorithm = Der::children(Der::expect($fields[0] ?? null, Der::SEQUENCE));
        $oid = Der::decodeOid(Der::expect($algorithm[0] ?? null, Der::OID));
        $key = substr(Der::expect($fields[1] ?? null, Der::BIT_STRING), 1);
        if ($oid === '1.2.840.113549.1.1.1') {
            $modulus = Der::children(Der::expect(Der::read($key), Der::SEQUENCE))[0] ?? null;
            $bytes = ltrim(Der::expect($modulus, Der::INTEGER), "\0");
            $this->keyType = 'RSA';
            $this->keySize = $bytes === '' ? 0 : (strlen($bytes) - 1) * 8 + strlen(decbin(ord($bytes[0])));
        } elseif ($oid === '1.2.840.10045.2.1') {
            $curve = isset($algorithm[1]) && $algorithm[1]['tag'] === Der::OID
                ? Der::decodeOid($algorithm[1]['content']) : '';
            $this->keyType = 'EC';
            $this->keySize = self::CURVES[$curve] ?? 0;
        } else {
            throw new CsrException(CsrException::ALGORITHM, "Unsupported public key algorithm $oid");
        }
    }
}
