<?php
declare(strict_types=1);

namespace CertMock\Http;

final class Response
{
    private const REASONS = [
        200 => 'OK', 201 => 'Created', 204 => 'No Content', 303 => 'See Other', 400 => 'Bad Request',
        401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found', 405 => 'Method Not Allowed',
        406 => 'Not Acceptable', 415 => 'Unsupported Media Type', 429 => 'Too Many Requests',
        500 => 'Internal Server Error', 503 => 'Service Unavailable',
    ];

    public int $status;
    public string $body;
    /** @var array<string,string> */
    public array $headers;

    /** @param array<string,string> $headers */
    public function __construct(int $status, string $body = '', array $headers = [])
    {
        $this->status = $status;
        $this->body = $body;
        $this->headers = $headers;
    }

    public static function text(string $body, int $status = 200): self
    {
        return new self($status, $body, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /** @param mixed $data */
    public static function json($data, int $status = 200): self
    {
        $body = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return new self($status, (string) $body, ['Content-Type' => 'application/json']);
    }

    public function send(): void
    {
        $noBody = $this->status === 204;
        $body = $noBody ? '' : $this->body;
        $headers = $this->headers;
        if ($noBody) {
            unset($headers['Content-Type']);
        } else {
            $headers['Content-Length'] = (string) strlen($body);
        }
        $headers += [
            'Cache-Control' => 'no-store',
            // 応答には外部から届いた文字列も含まれるため、ブラウザーで開かれても、ページとして動かないようにする
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ];

        while (ob_get_level() > 0 && ob_end_clean()) {
            // 途中で出力された警告などを応答に混ぜない
        }

        if (PHP_SAPI === 'cli') {
            // CLI の header() は何も出力しないため、CGI の応答ヘッダーを自分で書く。
            echo 'Status: ', $this->status, ' ', self::REASONS[$this->status] ?? 'Unknown', "\r\n";
            foreach ($headers as $name => $value) {
                echo $name, ': ', $value, "\r\n";
            }
            echo "\r\n", $body;
            return;
        }

        if (headers_sent($file, $line)) {
            error_log("certmock: output already started at $file:$line. "
                . 'Set output_buffering=4096 or delete the first line (#!...) of the entry script.');
        } else {
            ini_set('default_charset', '');
            ini_set('default_mimetype', '');
            ini_set('zlib.output_compression', '0');
            header_remove('X-Powered-By');
            http_response_code($this->status);
            foreach ($headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }
        echo $body;
    }
}
