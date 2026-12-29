<?php
declare(strict_types=1);

namespace CertMock\Sectigo;

use RuntimeException;

/** Sectigo の API が返す負のステータスコード。 */
final class ApiError extends RuntimeException
{
    /** 文言は AutoApplySSL の仕様書のもの。操作ごとの違いは Api::OPERATIONS で上書きする。 */
    private const MESSAGES = [
        -1 => 'Request was not made over https!',
        -2 => "'%s' is an unrecognised argument!",
        -3 => "The '%s' argument is missing!",
        -4 => "The value of the '%s' argument is invalid!",
        -5 => "The CSR's Common Name may NOT contain a wildcard!",
        -6 => "The CSR's Common Name MUST contain ONE wildcard!",
        -7 => "'%s' is not a valid ISO-3166 country!",
        -8 => 'The CSR is missing a required field!',
        -9 => 'The CSR is not valid Base-64 data!',
        -10 => 'The CSR cannot be decoded!',
        -11 => 'The CSR uses an unsupported algorithm!',
        -12 => 'The CSR has an invalid signature!',
        -13 => 'The CSR uses an unsupported key size!',
        -14 => 'An unknown error occurred!',
        -16 => 'Incorrect login details, account is locked, password has expired or your source IP is blocked.',
        -17 => 'Request used GET rather than POST!',
        -18 => "The CSR's Common Name may not be a Fully-Qualified Domain Name!",
        -19 => "The CSR's Common Name may not be an Internet-accessible IP Address!",
        -20 => 'The certificate request has been rejected!',
        -21 => 'The certificate has been revoked!',
        -35 => "The CSR's Common Name may not be an IP Address!",
        -36 => 'The certificate has already expired!',
        -37 => 'The Domain Name is an Intranet Server Name or Intranet IP Address!',
        -47 => 'domainName is already validated!',
        -55 => 'This Request Token is not unique!',
        -126 => 'HTTP(S) CSR Hash DCV Methods are not allowed to validate Wildcard Domain!',
    ];

    /** 問題のあった引数の名前（-7 では国コード） */
    public string $item;

    public function __construct(int $status, string $item = '')
    {
        parent::__construct(self::MESSAGES[$status], $status);
        $this->item = $item;
    }

    /** @param array<int,string> $overrides */
    public function describe(array $overrides = []): string
    {
        return sprintf($overrides[$this->getCode()] ?? $this->getMessage(), $this->item);
    }
}
