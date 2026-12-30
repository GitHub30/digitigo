<?php
/*
 * テストで使う道具。モックのクラスは使わず、クライアントから見える動作だけを確かめる。
 */
declare(strict_types=1);

final class Failure extends Exception
{
}

/** 環境によって確かめられないテストを飛ばす。 */
final class Skipped extends Exception
{
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new Failure($message);
    }
}

/**
 * @param mixed $expected
 * @param mixed $actual
 */
function same($expected, $actual, string $label = ''): void
{
    if ($expected !== $actual) {
        $dump = static fn ($value): string => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        throw new Failure(($label !== '' ? "$label\n" : '') . "期待: {$dump($expected)}\n実際: {$dump($actual)}");
    }
}

function contains(string $needle, string $haystack): void
{
    check(strpos($haystack, $needle) !== false, "「{$needle}」が含まれていません: " . substr($haystack, 0, 500));
}

function lacks(string $needle, string $haystack, string $label = ''): void
{
    $position = strpos($haystack, $needle);
    check($position === false, ltrim("$label ") . "「{$needle}」が含まれています: " . substr($haystack, max(0, (int) $position - 100), 300));
}

/** モックからの応答 */
final class Reply
{
    public int $status;
    /** @var array<string,string> 小文字のヘッダー名 => 値 */
    public array $headers;
    public string $body;

    /** @param array<string,string> $headers */
    public function __construct(int $status, array $headers, string $body)
    {
        $this->status = $status;
        $this->headers = $headers;
        $this->body = $body;
    }

    /** @param array<int,string> $lines 「名前: 値」の行 @return array<string,string> */
    public static function headers(array $lines): array
    {
        $headers = [];
        foreach ($lines as $line) {
            [$name, $value] = explode(':', $line, 2) + [1 => ''];
            $headers[strtolower($name)] = trim($value);
        }
        return $headers;
    }

    /** @return array<int|string,mixed> */
    public function json(): array
    {
        $data = json_decode($this->body, true);
        check(is_array($data), "JSON ではありません: {$this->body}");
        return $data;
    }

    /** @return array<int,string> */
    public function lines(): array
    {
        return explode("\n", rtrim($this->body, "\n"));
    }

    /** @return array<string,string> */
    public function form(): array
    {
        parse_str($this->body, $fields);
        return $fields;
    }

    /** DigiCert のエラーであることを確かめる。 */
    public function isError(int $status, string $code): void
    {
        same([$status, $code], [$this->status, $this->json()['errors'][0]['code'] ?? $this->body]);
    }
}

/** 一時ディレクトリに複製したモックを動かす内蔵サーバー */
final class Server
{
    public string $url;
    /** 1 つのファイルにまとめたモックをテストする場合の、そのファイル（build/index.cgi） */
    public string $singleFile;
    private string $root;
    /** @var resource */
    private $process;
    /** server.log のうち、errors() で返し終えた長さ */
    private int $read = 0;

    /** @param string $router 内蔵サーバーに渡すファイル。$singleFile を指定したときは、index.cgi でもよい */
    public function __construct(string $singleFile = '', string $router = 'router.php')
    {
        check($singleFile === '' || is_file($singleFile), "{$singleFile} がありません。php build.php で作ってください");
        $this->singleFile = $singleFile;
        $this->root = sys_get_temp_dir() . '/certmock-test-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        copy(dirname(__DIR__) . '/router.php', "{$this->root}/router.php");
        $this->install('');
        $this->install('/foo/bar');
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $this->url = "http://$address";
        $log = ['file', "{$this->root}/server.log", 'a'];
        $this->process = proc_open(
            [PHP_BINARY, '-S', $address, '-t', $this->root, "{$this->root}/$router"],
            [['pipe', 'r'], $log, $log],
            $pipes,
            $this->root,
            array_diff_key(getenv(), ['MOCK_DATA_DIR' => 1])
        );
        register_shutdown_function([$this, 'stop']);
        for ($i = 0; $i < 100; $i++) {
            if (@stream_socket_client("tcp://$address", $code, $message, 1) !== false) {
                return;
            }
            usleep(50000);
        }
        throw new RuntimeException('内蔵サーバーを起動できません: ' . $this->errors());
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
        self::remove($this->root);
    }

    /** モックを設置する。 @param string $directory ドキュメントルートからのパス。例: /foo/bar */
    public function install(string $directory): void
    {
        $source = dirname(__DIR__);
        $dir = $this->path($directory);
        if ($this->singleFile === '') {
            mkdir("$dir/data", 0700, true);
            self::copy("$source/lib", "$dir/lib");
            copy("$source/.htaccess", "$dir/.htaccess");
        } elseif (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        foreach (['index.cgi', 'index.php', 'mock.php', 'dummy.cgi'] as $file) {
            copy($this->singleFile !== '' ? $this->singleFile : "$source/index.cgi", "$dir/$file");
        }
    }

    /** ドキュメントルートからのパスを、ファイルのパスに直す。 */
    public function path(string $path): string
    {
        return $this->root . $path;
    }

    /** ドキュメントルートからのパスにファイルを作る。ディレクトリもなければ作る。 */
    public function write(string $path, string $contents): void
    {
        $file = $this->path($path);
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }
        file_put_contents($file, $contents);
    }

    /** foo/bar に設置したモックのデータベース */
    public function databaseFile(): string
    {
        return $this->path('/foo/bar/data/.ht.mock.sqlite');
    }

    /**
     * 期限切れやデータの破損など、API からは作れない状態を用意する。
     *
     * @param array<int,string|int> $params
     */
    public function sql(string $sql, array $params = []): void
    {
        $db = new PDO("sqlite:{$this->databaseFile()}", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
        $db->prepare($sql)->execute($params);
    }

    /**
     * foo/bar の index.cgi を、Web サーバーが CGI として起動するときと同じように、PHP の CLI で実行する。
     *
     * @param array<string,string> $environment 加える環境変数
     */
    public function cgi(string $method, string $path, string $contentType = '', string $body = '', array $environment = []): Reply
    {
        $directory = "{$this->root}/foo/bar";
        $process = proc_open(
            [PHP_BINARY, "$directory/index.cgi"],
            [['pipe', 'r'], ['pipe', 'w'], ['file', "{$this->root}/server.log", 'a']],
            $pipes,
            $directory,
            $environment + [
                'GATEWAY_INTERFACE' => 'CGI/1.1', 'REQUEST_METHOD' => $method, 'SCRIPT_NAME' => '/foo/bar/index.cgi',
                'PATH_INFO' => $path, 'QUERY_STRING' => '', 'CONTENT_TYPE' => $contentType,
                'CONTENT_LENGTH' => (string) strlen($body), 'HTTP_HOST' => 'localhost', 'HTTP_X_DC_DEVKEY' => Mock::API_KEY,
            ]
        );
        fwrite($pipes[0], $body);
        fclose($pipes[0]);
        [$head, $body] = explode("\r\n\r\n", (string) stream_get_contents($pipes[1]), 2) + [1 => ''];
        proc_close($process);
        $lines = explode("\r\n", $head);
        check(preg_match('/^Status: (\d+)/', $lines[0], $m) === 1, "CGI の応答ではありません: $head");
        return new Reply((int) $m[1], Reply::headers(array_slice($lines, 1)), $body);
    }

    /** サーバーに記録された警告とエラー。一度返したものは、次からは返さない。 */
    public function errors(): string
    {
        $log = (string) file_get_contents("{$this->root}/server.log", false, null, $this->read);
        $this->read += strlen($log);
        return implode("\n", preg_grep('/certmock|PHP (?:Warning|Notice|Deprecated|Fatal|Parse)/', explode("\n", $log)) ?: []);
    }

    private static function copy(string $from, string $to): void
    {
        mkdir($to, 0700, true);
        foreach (array_diff(scandir($from) ?: [], ['.', '..']) as $name) {
            is_dir("$from/$name") ? self::copy("$from/$name", "$to/$name") : copy("$from/$name", "$to/$name");
        }
    }

    private static function remove(string $path): void
    {
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $name) {
            is_dir("$path/$name") ? self::remove("$path/$name") : unlink("$path/$name");
        }
        rmdir($path);
    }
}

/** モックのクライアント */
final class Mock
{
    /** 設定の初期値 */
    private const SETTINGS = [
        'issue_delay_dv' => '', 'issue_delay_ov' => '', 'issue_delay_ev' => '', 'max_cert_days' => '199', 'log_limit' => '5000',
        'sectigo_login' => '', 'sectigo_password' => '', 'sectigo_require_https' => '0', 'sectigo_dv_requires_org' => '1',
        'digicert_api_key' => '', 'digicert_any_key' => '1', 'digicert_auto_approve' => '0', 'digicert_prevalidated' => '0',
        'digicert_check_dcv_ok' => '1',
    ];
    private const ORGANIZATION = [
        'organizationName' => 'Example K.K.', 'streetAddress1' => '1-1-1 Marunouchi', 'localityName' => 'Chiyoda-ku',
        'stateOrProvinceName' => 'Tokyo', 'postalCode' => '100-0005', 'countryName' => 'JP',
    ];
    public const LOGIN = ['loginName' => 'reseller', 'loginPassword' => 'top-secret-password'];
    public const API_KEY = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

    /** API の URL。例: http://localhost/foo/bar/index.cgi */
    public string $url;
    /** 管理画面の URL */
    public string $adminUrl;
    private string $adminToken = '';

    public function __construct(string $url)
    {
        $this->url = rtrim($url, '/');
        $this->adminUrl = "{$this->url}/admin";
    }

    /**
     * @param array<int,string> $headers
     * @param array<string,mixed> $options HTTP コンテキストオプション
     */
    public function send(string $method, string $url, string $body = '', array $headers = [], array $options = []): Reply
    {
        $stream = fopen($url, 'rb', false, stream_context_create(['http' => $options + [
            'method' => $method, 'content' => $body, 'header' => $headers, 'ignore_errors' => true, 'follow_location' => 0,
            'timeout' => 30,
        ]]));
        $received = stream_get_meta_data($stream)['wrapper_data'];
        $fields = Reply::headers(array_slice($received, 1));
        return new Reply((int) explode(' ', $received[0])[1], $fields, (string) stream_get_contents($stream));
    }

    /** @param array<string,string|int> $params */
    public function sectigo(string $operation, array $params): Reply
    {
        $headers = ['Content-Type: application/x-www-form-urlencoded'];
        return $this->send('POST', "{$this->url}/$operation", http_build_query($params + self::LOGIN), $headers);
    }

    /**
     * AutoApplySSL で注文する。
     *
     * @param array<string,string|int> $params
     * @return string 注文番号
     */
    public function sectigoOrder(array $params): string
    {
        $reply = $this->sectigo('!AutoApplySSL', $params + self::sectigoDefaults());
        same('0', $reply->lines()[0], $reply->body);
        return $reply->lines()[1];
    }

    /** @return array<string,string|int> */
    public static function sectigoDefaults(): array
    {
        return ['days' => 365, 'serverSoftware' => -1, 'servers' => 1] + self::ORGANIZATION;
    }

    /** エラーになることを確かめる。 @param array<string,string|int> $params */
    public function sectigoFails(string $code, string $operation, array $params): void
    {
        $reply = $this->sectigo($operation, $params);
        same([200, $code], [$reply->status, $reply->form()['errorCode'] ?? $reply->lines()[0]], $reply->body);
    }

    /** @param array<string,mixed>|null $body */
    public function digicert(string $method, string $path, ?array $body = null, string $key = self::API_KEY): Reply
    {
        $headers = ['Content-Type: application/json', "X-DC-DEVKEY: $key"];
        return $this->send($method, "{$this->url}/$path", $body === null ? '' : (string) json_encode($body), $headers);
    }

    /**
     * 注文が受け付けられることを確かめる。
     *
     * @param array<int,string> $names 先頭が common_name
     * @param array<string,mixed> $params
     * @return array<string,mixed> 応答
     */
    public function digicertOrder(string $product, array $names, array $params = []): array
    {
        $reply = $this->digicert('POST', "order/certificate/$product", array_replace_recursive([
            'certificate' => [
                'common_name' => $names[0], 'dns_names' => array_slice($names, 1), 'signature_hash' => 'sha256',
                'csr' => csr($names[0]),
            ],
            'order_validity' => ['years' => 1],
        ] + (strpos($product, '_dv_') === false ? ['organization' => self::organization()] : []), $params));
        same(201, $reply->status, $reply->body);
        return $reply->json();
    }

    /** 認証済みの組織が使い回されないよう、名称は毎回変える。 @return array<string,mixed> */
    public static function organization(): array
    {
        $person = [
            'first_name' => 'Taro', 'last_name' => 'Yamada', 'job_title' => 'CTO', 'email' => 'taro@example.com',
            'telephone' => '03-1234-5678',
        ];
        return [
            'name' => 'Example ' . bin2hex(random_bytes(4)), 'address' => '1-1-1 Marunouchi', 'city' => 'Chiyoda-ku', 'state' => 'Tokyo',
            'zip' => '100-0005', 'country' => 'jp', 'telephone' => '03-1234-5678',
            'contacts' => [
                ['contact_type' => 'organization_contact'] + $person, ['contact_type' => 'verified_contact'] + $person,
            ],
        ];
    }

    /** 管理画面のページを開く。 @param array<string,string|int> $query */
    public function admin(array $query = []): Reply
    {
        return $this->send('GET', "{$this->adminUrl}?" . http_build_query($query));
    }

    /** 管理画面のフォームに埋め込まれている値 */
    public function adminToken(): string
    {
        if ($this->adminToken === '') {
            $page = $this->admin(['page' => 'settings'])->body;
            check(preg_match('/name="csrf" value="(\w+)"/', $page, $m) === 1, '管理画面のフォームに csrf がありません');
            $this->adminToken = $m[1];
        }
        return $this->adminToken;
    }

    /** 管理画面のボタンを押す。 @param array<string,string|int> $fields */
    public function adminPost(string $action, array $fields = []): Reply
    {
        $body = http_build_query(['action' => $action, 'csrf' => $this->adminToken()] + $fields);
        return $this->send('POST', $this->adminUrl, $body, ['Content-Type: application/x-www-form-urlencoded']);
    }

    /** 管理画面に表示される注文の状態。例: 発行済み @param int|string $orderId */
    public function status($orderId): string
    {
        $page = $this->admin(['page' => 'order', 'id' => $orderId])->body;
        check(preg_match('#状態</th><td><span class="badge \w+">([^<]+)</span>#', $page, $m) === 1, "注文 {$orderId} の画面に状態がありません");
        return $m[1];
    }

    /**
     * 注文の画面にあるボタンを押し、その後の画面を返す。
     *
     * @param int|string $orderId
     * @param array<string,string> $input
     */
    public function press(string $action, $orderId, array $input = []): string
    {
        $page = $this->admin(['page' => 'order', 'id' => $orderId])->body;
        $pattern = '/name="action" value="' . $action . '"><input type="hidden" name="id" value="(\d+)"/';
        check(preg_match($pattern, $page, $m) === 1, "注文 {$orderId} の画面に {$action} のボタンがありません");
        $reply = $this->adminPost($action, ['id' => $m[1]] + $input);
        same(303, $reply->status, $reply->body);
        return $this->admin(['page' => 'order', 'id' => $orderId])->body;
    }

    /** 設定を保存する。指定しない項目はテスト用の初期値になる。 @param array<string,string> $values */
    public function settings(array $values = []): void
    {
        $reply = $this->adminPost('save_settings', $values + self::SETTINGS);
        same(303, $reply->status, $reply->body);
    }
}

// ---- 鍵、CSR、証明書 ----

/** テストの間、同じ名前なら同じ鍵を使う。 @return resource|OpenSSLAsymmetricKey */
function privateKey(string $name)
{
    static $keys = [];
    if (!isset($keys[$name])) {
        $type = [
            'rsa' => ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048],
            'weak' => ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 1024],
        ][$name] ?? ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
        $file = (string) tempnam(sys_get_temp_dir(), 'key'); // OS 側の openssl.cnf に左右されないようにする
        file_put_contents($file, "[req]\ndefault_bits=2048\ndistinguished_name=dn\n[dn]\n");
        $keys[$name] = openssl_pkey_new($type + ['config' => $file]);
        unlink($file);
    }
    return $keys[$name];
}

/** @param array<int,string> $names SAN に入れる名前。合わせて 127 バイトまで */
function csr(string $commonName, array $names = [], string $key = 'ec'): string
{
    $file = (string) tempnam(sys_get_temp_dir(), 'csr');
    // 「DNS:名前」と書くと、OpenSSL が改行などを取り除いてしまう
    $san = implode('', array_map(static fn (string $name): string => "\x82" . chr(strlen($name)) . $name, $names));
    $der = bin2hex("\x30" . chr(strlen($san)) . $san);
    file_put_contents($file, "[req]\ndistinguished_name=dn\n[dn]\n[san]\nsubjectAltName=DER:$der\n");
    $options = ['config' => $file, 'digest_alg' => 'sha256'] + ($names !== [] ? ['req_extensions' => 'san'] : []);
    $private = privateKey($key);
    $csr = openssl_csr_new(['commonName' => $commonName], $private, $options);
    openssl_csr_export($csr, $pem);
    unlink($file);
    return $pem;
}

/** @return array<int,string> 連結された PEM を 1 枚ずつに分ける */
function pems(string $text): array
{
    preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $text, $matches);
    return $matches[0];
}

/**
 * サーバー証明書として正しく検証できることを確かめ、内容を返す。
 *
 * @param array<int,string> $chain サーバー証明書、中間、ルートの順の PEM
 * @param array<int,string> $names SAN に入っているはずの名前
 * @return array<string,mixed> openssl_x509_parse() の結果
 */
function verify(array $chain, array $names, string $key = 'ec'): array
{
    same(3, count($chain), '証明書の枚数');
    $files = array_map(static function (string $pem): string {
        $file = (string) tempnam(sys_get_temp_dir(), 'pem');
        file_put_contents($file, $pem);
        return $file;
    }, $chain);
    $isValid = openssl_x509_checkpurpose($chain[0], X509_PURPOSE_SSL_SERVER, [$files[2]], $files[1]);
    array_map('unlink', $files);
    check($isValid === true, '証明書の検証に失敗しました: ' . openssl_error_string());
    check(openssl_x509_check_private_key($chain[0], privateKey($key)), '証明書と鍵が一致しません');
    $parsed = openssl_x509_parse($chain[0]);
    same(implode(', ', array_map(static fn (string $name): string => "DNS:$name", $names)), $parsed['extensions']['subjectAltName']);
    return $parsed;
}
