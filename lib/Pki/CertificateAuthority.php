<?php
declare(strict_types=1);

namespace CertMock\Pki;

use CertMock\Db;
use RuntimeException;

/**
 * モック認証局。ルートと中間 CA を初回利用時に生成し、本物と同じ構成の証明書を発行する。
 *
 * どの OS やブラウザーにも信頼されていない自己署名のルートで、名前にも MOCK を付けている。
 */
final class CertificateAuthority
{
    private const ORGANIZATION = 'Mock CA - TEST ONLY - DO NOT TRUST';

    /** 認証局名 => [CN, 上位の認証局] */
    private const AUTHORITIES = [
        'sectigo-root' => ['MOCK Sectigo Public Server Authentication Root R46', null],
        'sectigo-dv' => ['MOCK Sectigo Public Server Authentication CA DV R36', 'sectigo-root'],
        'sectigo-ov' => ['MOCK Sectigo Public Server Authentication CA OV R36', 'sectigo-root'],
        'sectigo-ev' => ['MOCK Sectigo Public Server Authentication CA EV R36', 'sectigo-root'],
        'digicert-root' => ['MOCK DigiCert Global Root G2', null],
        'digicert-dv' => ['MOCK GeoTrust TLS RSA CA G1', 'digicert-root'],
        'digicert-ov' => ['MOCK DigiCert Global G2 TLS RSA SHA256 2020 CA1', 'digicert-root'],
        'digicert-ev' => ['MOCK DigiCert EV RSA CA G2', 'digicert-root'],
    ];

    /** CA/Browser Forum のポリシー OID */
    private const POLICIES = ['dv' => '2.23.140.1.2.1', 'ov' => '2.23.140.1.2.2', 'ev' => '2.23.140.1.1'];

    private const SIGNATURE_OIDS = [
        'sha256' => '1.2.840.113549.1.1.11', 'sha384' => '1.2.840.113549.1.1.12', 'sha512' => '1.2.840.113549.1.1.13',
    ];

    /** 件名の属性 => [OID, 文字列型] */
    private const SUBJECT_ATTRIBUTES = [
        'businessCategory' => ['2.5.4.15', Der::UTF8_STRING],
        'jurisdictionC' => ['1.3.6.1.4.1.311.60.2.1.3', Der::PRINTABLE_STRING],
        'jurisdictionST' => ['1.3.6.1.4.1.311.60.2.1.2', Der::UTF8_STRING],
        'jurisdictionL' => ['1.3.6.1.4.1.311.60.2.1.1', Der::UTF8_STRING],
        'serialNumber' => ['2.5.4.5', Der::PRINTABLE_STRING],
        'C' => ['2.5.4.6', Der::PRINTABLE_STRING],
        'ST' => ['2.5.4.8', Der::UTF8_STRING],
        'L' => ['2.5.4.7', Der::UTF8_STRING],
        'O' => ['2.5.4.10', Der::UTF8_STRING],
        'CN' => ['2.5.4.3', Der::UTF8_STRING],
    ];

    /** 鍵の生成に使う設定。OS 側の openssl.cnf の有無や内容に左右されないよう、最小構成のものを渡す。 */
    private const OPENSSL_CONFIG = "[req]\ndefault_bits = 2048\ndefault_md = sha256\ndistinguished_name = dn\n[dn]\n";

    private Db $db;
    /** @var array<string,array{certificate:string,private_key:string}> */
    private array $loaded = [];

    public function __construct(Db $db)
    {
        $this->db = $db;
    }

    /**
     * サーバー証明書を発行する。
     *
     * @param array<string,string> $subject SUBJECT_ATTRIBUTES のキー => 値（空の値は載せない）
     * @param array<int,string> $names SAN に載せる DNS 名と IP アドレス
     * @return array{pem:string, serial:string, thumbprint:string}
     */
    public function issue(
        string $issuer,
        string $validation,
        array $subject,
        array $names,
        string $spki,
        int $from,
        int $till,
        string $hash = 'sha256'
    ): array {
        $san = '';
        foreach ($names as $name) {
            $ip = @inet_pton($name);
            $san .= $ip !== false ? Der::context(7, $ip, false) : Der::context(2, $name, false);
        }
        $algorithm = Der::children(Der::children(Der::expect(Der::read($spki), Der::SEQUENCE))[0]['content'])[0];
        $isRsa = Der::decodeOid($algorithm['content']) === '1.2.840.113549.1.1.1';
        $extensions = [
            self::extension('2.5.29.35', Der::sequence(Der::context(0, $this->keyIdentifier($issuer), false))),
            self::extension('2.5.29.14', Der::octets(self::keyId($spki))),
            self::extension('2.5.29.17', Der::sequence($san), $subject === []),
            // digitalSignature（RSA は keyEncipherment も）
            self::extension('2.5.29.15', $isRsa ? Der::bits("\xa0", 5) : Der::bits("\x80", 7), true),
            self::extension('2.5.29.37', Der::sequence(Der::oid('1.3.6.1.5.5.7.3.1'))), // serverAuth
            self::extension('2.5.29.32', Der::sequence(Der::sequence(Der::oid(self::POLICIES[$validation])))),
            self::extension('2.5.29.19', Der::sequence(), true),
        ];
        $der = $this->sign($issuer, self::name($subject), $spki, $from, $till, $extensions, $hash, $serial);
        return [
            'pem' => Der::toPem($der, 'CERTIFICATE'),
            'serial' => strtoupper(bin2hex($serial)),
            'thumbprint' => strtoupper(sha1($der)),
        ];
    }

    /** @return array<string,string> 認証局名 => CN */
    public static function names(): array
    {
        return array_map(static fn (array $authority): string => $authority[0], self::AUTHORITIES);
    }

    /**
     * 発行元から順にルートまでの CA 証明書。
     *
     * @return array<int,array{name:string, pem:string}>
     */
    public function chain(string $issuer): array
    {
        $chain = [];
        for ($name = $issuer; $name !== null; $name = self::AUTHORITIES[$name][1]) {
            $chain[] = ['name' => self::AUTHORITIES[$name][0], 'pem' => $this->load($name)['certificate']];
        }
        return $chain;
    }

    /** 証明書だけを入れた PKCS#7（DER） @param array<int,string> $pems */
    public static function pkcs7(array $pems): string
    {
        $certificates = implode('', array_map([Der::class, 'fromPem'], $pems));
        return Der::sequence(
            Der::oid('1.2.840.113549.1.7.2'),
            Der::context(0, Der::sequence(
                Der::integer(1),
                Der::set(),
                Der::sequence(Der::oid('1.2.840.113549.1.7.1')),
                Der::context(0, $certificates),
                Der::set()
            ))
        );
    }

    /** Netscape Certificate Sequence（DER） @param array<int,string> $pems */
    public static function netscapeSequence(array $pems): string
    {
        $certificates = implode('', array_map([Der::class, 'fromPem'], $pems));
        return Der::sequence(
            Der::oid('2.16.840.1.113730.2.5'),
            Der::context(0, Der::sequence($certificates))
        );
    }

    /** @return array{certificate:string, private_key:string} */
    private function load(string $name): array
    {
        if (!isset($this->loaded[$name])) {
            $row = $this->db->row('SELECT certificate, private_key FROM authorities WHERE name = ?', [$name]);
            $this->loaded[$name] = $row ?? $this->create($name);
        }
        return $this->loaded[$name];
    }

    /** @return array{certificate:string, private_key:string} */
    private function create(string $name): array
    {
        [$commonName, $parent] = self::AUTHORITIES[$name];
        $config = ['config' => (string) tempnam(dirname($this->db->file), 'openssl')];
        file_put_contents($config['config'], self::OPENSSL_CONFIG);
        $key = openssl_pkey_new($config + ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $isExported = $key !== false && openssl_pkey_export($key, $privateKey, null, $config);
        unlink($config['config']);
        if (!$isExported) {
            throw new RuntimeException('認証局の鍵を生成できません: ' . openssl_error_string());
        }
        $spki = Der::fromPem(openssl_pkey_get_details($key)['key']);
        $extensions = [
            self::extension('2.5.29.14', Der::octets(self::keyId($spki))),
            self::extension('2.5.29.15', Der::bits("\x06", 1), true), // keyCertSign, cRLSign
            self::extension('2.5.29.19', $parent === null
                ? Der::sequence(Der::boolean(true))
                : Der::sequence(Der::boolean(true), Der::integer(0)), true),
        ];
        if ($parent !== null) {
            $keyId = Der::sequence(Der::context(0, $this->keyIdentifier($parent), false));
            array_unshift($extensions, self::extension('2.5.29.35', $keyId));
            $extensions[] = self::extension('2.5.29.37', Der::sequence(Der::oid('1.3.6.1.5.5.7.3.1')));
            $extensions[] = self::extension('2.5.29.32', Der::sequence(Der::sequence(Der::oid('2.5.29.32.0'))));
        }
        $this->loaded[$name] = ['certificate' => '', 'private_key' => $privateKey];
        $from = gmmktime(0, 0, 0, 1, 1, 2021);
        $der = $this->sign(
            $parent ?? $name,
            self::authorityName($commonName),
            $spki,
            $from,
            gmmktime(23, 59, 59, 12, 31, $parent === null ? 2046 : 2036),
            $extensions
        );
        $row = ['certificate' => Der::toPem($der, 'CERTIFICATE'), 'private_key' => $privateKey];
        $this->db->insert('authorities', ['name' => $name] + $row);
        return $row;
    }

    /** @param array<int,string> $extensions */
    private function sign(
        string $issuer,
        string $subject,
        string $spki,
        int $from,
        int $till,
        array $extensions,
        string $hash = 'sha256',
        ?string &$serial = null
    ): string {
        $serial = random_bytes(16);
        $serial[0] = chr((ord($serial[0]) & 0x3f) | 0x40); // 正の数、かつ常に 16 バイトにする
        $algorithm = Der::sequence(Der::oid(self::SIGNATURE_OIDS[$hash]), Der::null());
        $tbs = Der::sequence(
            Der::context(0, Der::integer(2)), // v3
            Der::unsigned($serial),
            $algorithm,
            self::authorityName(self::AUTHORITIES[$issuer][0]),
            Der::sequence(Der::time($from), Der::time($till)),
            $subject,
            $spki,
            Der::context(3, Der::sequence(...$extensions))
        );
        if (!openssl_sign($tbs, $signature, $this->load($issuer)['private_key'], $hash)) {
            throw new RuntimeException('証明書に署名できません: ' . openssl_error_string());
        }
        return Der::sequence($tbs, $algorithm, Der::bits($signature));
    }

    /** 発行元の証明書に合わせた鍵識別子 */
    private function keyIdentifier(string $authority): string
    {
        $details = openssl_pkey_get_details(openssl_pkey_get_private($this->load($authority)['private_key']));
        return self::keyId(Der::fromPem($details['key']));
    }

    /** RFC 5280 4.2.1.2 の (1)。公開鍵ビット列の SHA-1 */
    private static function keyId(string $spki): string
    {
        $bits = Der::children(Der::expect(Der::read($spki), Der::SEQUENCE))[1];
        return sha1(substr($bits['content'], 1), true);
    }

    private static function extension(string $oid, string $value, bool $critical = false): string
    {
        return Der::sequence(Der::oid($oid), $critical ? Der::boolean(true) : '', Der::octets($value));
    }

    private static function authorityName(string $commonName): string
    {
        return self::name(['O' => self::ORGANIZATION, 'CN' => $commonName]);
    }

    /** @param array<string,string> $subject */
    private static function name(array $subject): string
    {
        $rdns = '';
        foreach (self::SUBJECT_ATTRIBUTES as $attribute => [$oid, $type]) {
            $value = $subject[$attribute] ?? '';
            if ($type === Der::PRINTABLE_STRING && !preg_match("#^[A-Za-z0-9 '()+,./:=?-]*$#D", $value)) {
                $type = Der::UTF8_STRING; // 「第123号」のような登記番号
            }
            if ($value !== '') {
                $rdns .= Der::set(Der::sequence(Der::oid($oid), Der::tlv($type, $value)));
            }
        }
        return Der::sequence($rdns);
    }
}
