<?php
/*
 * PHP の内蔵サーバーで動かすためのルーター。
 *
 *   php -S 127.0.0.1:8080 router.php
 *
 * 内蔵サーバーは .cgi をただのファイルとして返してしまうため、ここで CGI と同じように振り分ける。
 */

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

$path = rawurldecode((string) parse_url('http://localhost' . $_SERVER['REQUEST_URI'], PHP_URL_PATH));
$root = rtrim(str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT']), '/');

// .htaccess による保護が効かないので、公開してはいけないものをここで拒否する
if (preg_match('#/(?:\.|(?:lib|data|tests)/)#i', $path)) {
    http_response_code(404);
    exit('Not Found');
}

if (preg_match_all('#/[^/]+#', $path, $segments)) {
    $script = '';
    foreach ($segments[0] as $segment) {
        $script .= $segment;
        if (preg_match('/\.(?:cgi|php)$/i', $script) && is_file($root . $script) && realpath($root . $script) !== __FILE__) {
            $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $script;
            $_SERVER['SCRIPT_FILENAME'] = $root . $script;
            $_SERVER['PATH_INFO'] = (string) substr($path, strlen($script));
            ob_start(); // require したファイルの 1 行目（shebang）を捨てられるようにする
            require $root . $script;
            return true;
        }
    }
}
return false;
