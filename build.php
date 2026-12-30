<?php
/*
 * lib/ を 1 つのファイルにまとめ、それだけで動く build/index.cgi を作る。
 *
 *   php build.php [出力先]
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$build = <<<'PHP'
#!/usr/bin/env php
<?php
/*
 * DigiCert CertCentral Services API / Sectigo (trust-provider.com) モックサーバー（1 ファイル版）。
 * URL の末尾に /admin を付けると（index.cgi/admin）、管理画面になる。
 *
 * このファイルだけで動く。ファイル名も設置場所も自由に変えてよい（index.php, mock.php, dummy.cgi など）。
 * データは、このファイルと同じ場所に data/ を作って保存する。
 *
 * 管理画面に認証はない。関係者だけが接続できる場所に置くこと。
 *
 * build.php が lib/ から作ったファイル。1 行目を除いて直接は編集せず、lib/ を変更して作り直すこと。
 */

// mod_php と PHP-FPM は 1 行目の shebang を本文として出力するため、出力バッファごと捨てる。
while (ob_get_level() > 0 && ob_end_clean()) {
}

/*
 * このファイルの後半に入っている lib/ を、certmock://lib/App.php のような名前で読めるようにする。
 * 古い PHP でもエラーを読める形で返せるよう、ここは古い文法で書く。
 */
final class CertMockFiles
{
    public $context;
    private static $files = array();
    private $contents;
    private $position = 0;

    public static function register()
    {
        $parts = preg_split('/^\/\/== (\S+) ==\r?\n/m', file_get_contents(__FILE__), -1, PREG_SPLIT_DELIM_CAPTURE);
        for ($i = 1; $i < count($parts); $i += 2) {
            self::$files['certmock://' . $parts[$i]] = $parts[$i + 1];
        }
        stream_wrapper_register('certmock', __CLASS__);
    }

    public function stream_open($path)
    {
        $this->contents = isset(self::$files[$path]) ? self::$files[$path] : null;
        return $this->contents !== null;
    }

    public function stream_read($length)
    {
        $data = (string) substr($this->contents, $this->position, $length);
        $this->position += strlen($data);
        return $data;
    }

    public function stream_eof()
    {
        return $this->position >= strlen($this->contents);
    }

    public function stream_stat()
    {
        return array('mode' => 0100444, 'size' => strlen($this->contents));
    }

    public function stream_set_option()
    {
        return false;
    }

    public function url_stat($path)
    {
        return isset(self::$files[$path]) ? array('mode' => 0100444, 'size' => strlen(self::$files[$path])) : false;
    }
}

// 「php -S 127.0.0.1:8080 index.cgi」で動かすと、このファイル以外の URL へのリクエストもここに来る。
// data/ などのファイルは返さず、どの URL もモックへのリクエストとして扱う。
if (PHP_SAPI === 'cli-server' && realpath($_SERVER['DOCUMENT_ROOT'] . $_SERVER['SCRIPT_NAME']) !== __FILE__) {
    $hasName = preg_match('#^/[^?\#]*?\.(?:cgi|php)(?=[/?\#]|$)#iD', $_SERVER['REQUEST_URI'], $matches);
    $_SERVER['SCRIPT_NAME'] = $hasName ? rawurldecode($matches[0]) : '';
    $_SERVER['PATH_INFO'] = '';
}

CertMockFiles::register();
define('CERTMOCK_DIR', __DIR__);
require 'certmock://lib/bootstrap.php';

CertMock\App::run();

__halt_compiler();

PHP;

$names = [];
$directory = new RecursiveDirectoryIterator(__DIR__ . '/lib', FilesystemIterator::SKIP_DOTS);
foreach (new RecursiveIteratorIterator($directory) as $file) {
    if (in_array($file->getExtension(), ['php', 'sql', 'css', 'js'], true)) {
        $names[] = str_replace('\\', '/', substr($file->getPathname(), strlen(__DIR__) + 1));
    }
}
sort($names);
foreach ($names as $name) {
    $contents = (string) file_get_contents(__DIR__ . "/$name");
    if (substr($contents, -1) !== "\n" || preg_match('/^\/\/== /m', $contents) === 1) {
        fwrite(STDERR, "$name: 末尾に改行がないか、区切りの行（//== ）と紛らわしい行があります\n");
        exit(1);
    }
    $build .= "//== $name ==\n$contents";
}

$build = str_replace("\r\n", "\n", $build); // Windows では、git が改行を CRLF に変えていることがある

$output = $argv[1] ?? __DIR__ . '/build/index.cgi';
if (!is_dir(dirname($output))) {
    mkdir(dirname($output), 0777, true);
}
if (file_put_contents($output, $build) === false) {
    exit(1);
}
chmod($output, 0755);
printf("%s を作りました（%d ファイル、%.0f KB）\n", $output, count($names), strlen($build) / 1024);
