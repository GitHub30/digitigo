<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use RuntimeException;

/** クライアントに返すエラー。コードは https://dev.digicert.com/certcentral-apis/services-api/errors.html を参照。 */
final class ApiError extends RuntimeException
{
    public const DEFAULT_MESSAGE = 'An error occurred while processing your request.';

    public int $status;
    /** @var array<int,array{code:string, message:string}> */
    public array $errors;

    public function __construct(int $status, string $code, string $message = self::DEFAULT_MESSAGE)
    {
        parent::__construct("$code: $message");
        $this->status = $status;
        $this->errors = [['code' => $code, 'message' => $message]];
    }

    /** @param array<int,array{code:string, message:string}> $errors 1 件以上 */
    public static function many(array $errors): self
    {
        $error = new self(400, $errors[0]['code'], $errors[0]['message']);
        $error->errors = $errors;
        return $error;
    }

    public static function notFound(string $what): self
    {
        return new self(404, "not_found|$what", "The specified $what was not found.");
    }
}
