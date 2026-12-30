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

$notFound = static function (): void {
    http_response_code(404);
    exit('Not Found');
};

// .htaccess による保護が効かないので、公開してはいけない lib、data、tests をここで拒否する。
// 設置場所の途中に同じ名前のディレクトリがあってもよいように、モックの本体と並んでいるものだけを対象にする。
$isPrivate = static function (string $file): bool {
    $directory = '';
    foreach (explode('/', str_replace('\\', '/', $file)) as $segment) {
        // Windows では、大文字と小文字の違い、末尾のピリオドと空白、「:」以降が無視される
        $name = strtolower(rtrim(explode(':', $segment)[0], '. '));
        if (in_array($name, ['lib', 'data', 'tests'], true) && @is_file("{$directory}lib/Sectigo/Api.php")) {
            return true;
        }
        $directory .= "$segment/";
    }
    return false;
};

$root = rtrim(str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT']), '/');
$uri = preg_replace('#^[a-z][a-z0-9+.-]*://[^/?\#]*#i', '', $_SERVER['REQUEST_URI']); // プロキシ宛ての「GET http://…」
$path = rawurldecode(preg_replace('/[?\#].*/s', '', $uri));
if (strpos($path, "\0") !== false) {
    $notFound();
}

$script = '';
foreach (array_slice(explode('/', $path), 1) as $segment) {
    $script .= "/$segment";
    $file = $root . $script;
    if (preg_match('/\.(?:cgi|php)$/iD', $script) && is_file($file) && realpath($file) !== __FILE__) {
        if ($isPrivate($file) || $isPrivate((string) realpath($file))) {
            $notFound();
        }
        $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $script;
        $_SERVER['SCRIPT_FILENAME'] = $file;
        $_SERVER['PATH_INFO'] = (string) substr($path, strlen($script));
        ob_start(); // require したファイルの 1 行目（shebang）を捨てられるようにする
        require $file;
        return true;
    }
}

// 残りは内蔵サーバーに任せる。「..」などの解釈がここまでと異なっていても漏れないよう、実際に返されるファイルでも確かめる
foreach ([$path, $_SERVER['SCRIPT_NAME']] as $url) {
    if (strpos(str_replace('\\', '/', $url), '/.') !== false || $isPrivate($root . $url)) {
        $notFound();
    }
}
if ($isPrivate((string) realpath($_SERVER['SCRIPT_FILENAME']))) {
    $notFound();
}
return false;
