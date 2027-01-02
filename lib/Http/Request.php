<?php
declare(strict_types=1);

namespace CertMock\Http;

/**
 * 受信した HTTP リクエスト。
 *
 * mod_php / PHP-FPM / php-cgi / php -S に加え、shebang 経由の CGI（PHP CLI）でも同じ値になるように、
 * CLI では環境変数と標準入力から自前で組み立てる。
 */
final class Request
{
    public string $method;
    /** リクエスト行の URI（クエリ文字列を含む） */
    public string $uri;
    /** エントリースクリプトより後ろのパス。例: /order/certificate/ssl_basic */
    public string $path;
    /** 整える前の $path。例: //products/order/certificate/ssl_basic/ */
    public string $rawPath;
    /** エントリースクリプトの URL パス。例: /foo/bar/index.cgi */
    public string $scriptName;
    public string $body;
    public string $contentType;
    public string $remoteAddr;
    public string $host;
    public bool $https;
    /** @var array<string,string> 小文字のヘッダー名 => 値 */
    public array $headers = [];
    /** @var array<string,mixed> */
    public array $query = [];
    /** @var array<string,mixed> */
    public array $post = [];

    public static function capture(): self
    {
        $isCli = PHP_SAPI === 'cli';
        // CLI は SCRIPT_NAME などを自分の値で上書きするので、Web サーバーが渡した環境変数を優先する。
        $server = $isCli ? getenv() + $_SERVER : $_SERVER;

        $r = new self();
        $r->method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));
        $r->headers = self::readHeaders($server);
        $r->contentType = (string) ($r->headers['content-type'] ?? '');
        $r->remoteAddr = (string) ($server['REMOTE_ADDR'] ?? '');
        // GitHub Codespaces などのプロキシは、元のホスト名とプロトコルを X-Forwarded-* に入れる。プロキシを重ねると、先頭が元の値になる
        $forwarded = static fn (string $name): string => trim(explode(',', $r->headers["x-forwarded-$name"] ?? '')[0]);
        $r->host = $forwarded('host') ?: (string) ($r->headers['host'] ?? $server['SERVER_NAME'] ?? 'localhost');
        $r->https = in_array(strtolower((string) ($server['HTTPS'] ?? '')), ['on', '1'], true)
            || strtolower($forwarded('proto')) === 'https';
        $r->scriptName = (string) ($server['SCRIPT_NAME'] ?? '');
        $r->uri = (string) ($server['REQUEST_URI']
            ?? $r->scriptName . ($server['PATH_INFO'] ?? '') . (($server['QUERY_STRING'] ?? '') !== '' ? '?' . $server['QUERY_STRING'] : ''));
        $r->rawPath = self::findPath((string) ($server['PATH_INFO'] ?? ''), $r->uri, $r->scriptName);
        $r->path = self::normalize($r->rawPath);
        $r->body = $isCli ? self::readStdin($server) : (string) file_get_contents('php://input');

        parse_str((string) ($server['QUERY_STRING'] ?? ''), $r->query);
        $r->parseForm($isCli);
        return $r;
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    /** エントリースクリプトの URL。クライアントには、本物のベース URL の代わりにこれを設定する。 */
    public function baseUrl(): string
    {
        return ($this->https ? 'https' : 'http') . '://' . $this->host . rtrim($this->scriptName, '/');
    }

    /**
     * エントリースクリプトより後ろのパスを求める。
     * スクリプト名には依存しない。PATH_INFO を渡さないサーバー設定では REQUEST_URI から割り出す。
     */
    private static function findPath(string $pathInfo, string $uri, string $scriptName): string
    {
        if ($pathInfo !== '') {
            return $pathInfo;
        }
        $requested = rawurldecode(substr($uri, 0, strcspn($uri, '?#')));
        $dir = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
        if ($scriptName !== '' && strpos($requested . '/', $scriptName . '/') === 0) {
            return (string) substr($requested, strlen($scriptName));
        }
        if (preg_match('#^.*?/[^/]+\.(?:cgi|fcgi|php\d?|phtml|pl)(/.*)?$#iD', $requested, $m)) {
            return $m[1] ?? '';
        }
        if ($dir !== '' && strpos($requested, $dir . '/') === 0) {
            return substr($requested, strlen($dir)); // index.php へ書き換えるだけのリライト設定
        }
        return $requested;
    }

    private static function normalize(string $path): string
    {
        $path = '/' . trim((string) preg_replace('#/{2,}#', '/', $path), '/');
        // ホスト名だけを差し替えたクライアント向けに、本物のベースパスが付いていても受け付ける。
        return (string) preg_replace('#^/(?:services/v2|products)(?=/|$)#', '', $path) ?: '/';
    }

    /** @param array<string,mixed> $server */
    private static function readHeaders(array $server): array
    {
        $headers = [];
        foreach ($server as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (strncmp((string) $key, 'HTTP_', 5) === 0) {
                $headers[strtolower(str_replace('_', '-', substr((string) $key, 5)))] = $value;
            } elseif (($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') && $value !== '') {
                $headers[strtolower(str_replace('_', '-', $key))] = $value;
            }
        }
        unset($headers['proxy']); // HTTP_PROXY（httpoxy）はリクエストヘッダーとして扱わない
        ksort($headers);
        return $headers;
    }

    /** CGI では Content-Length 分だけ読む（サーバーが標準入力を閉じるとは限らない）。 */
    private static function readStdin(array $server): string
    {
        $length = (int) ($server['CONTENT_LENGTH'] ?? 0);
        $chunked = stripos((string) ($server['HTTP_TRANSFER_ENCODING'] ?? ''), 'chunked') !== false;
        if ($length <= 0 && !$chunked) {
            return '';
        }
        $in = fopen('php://stdin', 'rb');
        $body = $in === false ? '' : (string) stream_get_contents($in, $length > 0 ? $length : -1);
        return $body;
    }

    private function parseForm(bool $isCli): void
    {
        if ($this->method !== 'POST') {
            return;
        }
        if (stripos($this->contentType, 'multipart/form-data') === 0) {
            // PHP の curl で CURLOPT_POSTFIELDS に配列を渡すとこの形式になる。
            $this->post = $isCli ? self::parseMultipart($this->contentType, $this->body) : $_POST + self::uploadedFiles();
            if ($this->body === '') {
                $this->body = http_build_query($this->post); // Web の SAPI では生の本文を取得できない
            }
        } elseif ($this->contentType === '' || stripos($this->contentType, 'application/x-www-form-urlencoded') === 0) {
            parse_str($this->body, $this->post);
        }
    }

    /** ファイルとして送られた値（curl -F 'csr=@server.csr' など）。PHP は $_POST に入れない。 @return array<string,string> */
    private static function uploadedFiles(): array
    {
        $fields = [];
        foreach ($_FILES as $name => $file) {
            if (is_string($file['tmp_name']) && is_uploaded_file($file['tmp_name'])) {
                $fields[$name] = (string) file_get_contents($file['tmp_name']);
            }
        }
        return $fields;
    }

    /** @return array<string,string> */
    private static function parseMultipart(string $contentType, string $body): array
    {
        if (!preg_match('/boundary=(?:"([^"]+)"|([^;]+))/i', $contentType, $m)) {
            return [];
        }
        $fields = [];
        $boundary = '--' . trim($m[1] !== '' ? $m[1] : $m[2]);
        foreach (array_slice(explode($boundary, $body), 1) as $part) {
            [$head, $value] = array_pad(explode("\r\n\r\n", $part, 2), 2, null);
            if ($value !== null && preg_match('/\bname="([^"]*)"/i', $head, $n)) {
                $fields[$n[1]] = (string) preg_replace('/\r\n$/', '', $value);
            }
        }
        return $fields;
    }
}
