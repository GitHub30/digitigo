<?php
declare(strict_types=1);

namespace CertMock\Pki;

use RuntimeException;

/** CSR を受け付けられない理由。各 API のエラーコードへの変換は呼び出し側で行う。 */
final class CsrException extends RuntimeException
{
    public const BASE64 = 'base64';
    public const DECODE = 'decode';
    public const ALGORITHM = 'algorithm';
    public const SIGNATURE = 'signature';
    public const KEY_SIZE = 'key_size';

    public string $reason;

    public function __construct(string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : "Invalid CSR ($reason)");
        $this->reason = $reason;
    }
}
