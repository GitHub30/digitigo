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
//== lib/Admin/Actions.php ==
<?php
declare(strict_types=1);

namespace CertMock\Admin;

use CertMock\Digicert\ApiError;
use CertMock\Digicert\Approvals;
use CertMock\Http\Request;
use CertMock\Orders;
use CertMock\Services;
use CertMock\Util\Secrets;
use InvalidArgumentException;
use LogicException;

/** 画面のボタンから行う操作。審査担当者やドメイン所有者、認証局の運用者の役を代わりに務める。 */
final class Actions
{
    /** 操作名（フォームの action）=> メソッド */
    private const ACTIONS = [
        'approve_request' => 'approveRequest', 'reject_request' => 'rejectRequest',
        'approve_domain' => 'approveDomain', 'approve_organization' => 'approveOrganization',
        'issue' => 'issue', 'reject' => 'reject', 'cancel' => 'cancel',
        'revoke' => 'revoke', 'revoke_order' => 'revokeOrder', 'expire' => 'expire',
        'save_settings' => 'saveSettings', 'clear_logs' => 'clearLogs', 'clear_orders' => 'clearOrders',
    ];
    /** データを大量に削除する操作 */
    private const CLEARING = ['clear_logs', 'clear_orders'];

    private Services $app;
    private Orders $orders;
    private Request $request;

    public function __construct(Services $app, Request $request)
    {
        $this->app = $app;
        $this->orders = $app->orders;
        $this->request = $request;
    }

    /**
     * 操作を実行する。
     *
     * @return array<string,int|string> 次に表示するページ（URL のパラメーター）
     * @throws InvalidArgumentException 実行できなかった場合。メッセージはそのまま画面に出す
     */
    public function run(string $action): array
    {
        if (!isset(self::ACTIONS[$action])) {
            throw new InvalidArgumentException('不明な操作です。');
        }
        $method = self::ACTIONS[$action];
        try {
            $next = $this->app->db->transaction(fn (): array => $this->$method());
        } catch (LogicException $e) {
            if ($e instanceof InvalidArgumentException) {
                throw $e;
            }
            // 画面を開いている間に、自動発行や API の操作で状態が変わっていた場合
            throw new InvalidArgumentException("状態が変わったため実行できませんでした。{$e->getMessage()}");
        } catch (ApiError $e) {
            throw new InvalidArgumentException("状態が変わったため実行できませんでした。（{$e->errors[0]['message']}）");
        }
        if (in_array($action, self::CLEARING, true)) {
            $this->app->db->vacuum();
        }
        return $next;
    }

    private function approveRequest(): array
    {
        (new Approvals($this->app))->approve($this->id(), $this->input('comment'));
        return $this->orderOfRequest();
    }

    private function rejectRequest(): array
    {
        (new Approvals($this->app))->reject($this->id(), $this->input('comment'));
        return $this->orderOfRequest();
    }

    private function approveDomain(): array
    {
        $this->orders->approveDomain($this->id());
        $certificateId = $this->app->db->value('SELECT certificate_id FROM dcv WHERE id = ?', [$this->id()]);
        return self::orderPage($this->orders->certificate((int) $certificateId)['order_id']);
    }

    private function approveOrganization(): array
    {
        $this->orders->approveOrganization($this->id());
        return self::orderPage($this->id());
    }

    private function issue(): array
    {
        $this->orders->issue($this->id());
        return $this->orderOfCertificate();
    }

    private function reject(): array
    {
        $this->orders->close($this->id(), 'rejected', $this->input('comment'));
        return $this->orderOfCertificate();
    }

    private function cancel(): array
    {
        $this->orders->close($this->id(), 'canceled', $this->input('comment'));
        return $this->orderOfCertificate();
    }

    private function revoke(): array
    {
        $this->orders->revoke($this->id(), $this->input('comment'));
        return $this->orderOfCertificate();
    }

    private function revokeOrder(): array
    {
        $this->orders->revokeAll($this->id(), $this->input('comment'));
        return self::orderPage($this->id());
    }

    private function expire(): array
    {
        $this->orders->expire($this->id());
        return self::orderPage($this->id());
    }

    private function saveSettings(): array
    {
        $settings = $this->app->settings;
        $values = [];
        foreach (['dv' => 'DV', 'ov' => 'OV', 'ev' => 'EV'] as $validation => $label) {
            $delay = $this->input("issue_delay_$validation");
            if ($delay !== '' && !preg_match('/^\d{1,8}$/D', $delay)) {
                throw new InvalidArgumentException("{$label} の発行までの秒数は 0 以上の整数で入力してください。");
            }
            $values["issue_delay_$validation"] = $delay;
        }
        foreach (['max_cert_days' => '証明書の最大有効日数', 'log_limit' => 'HTTP ログの保存件数'] as $name => $label) {
            $number = $this->input($name);
            if (!preg_match('/^[1-9]\d{0,6}$/D', $number)) {
                throw new InvalidArgumentException("{$label}は 1 以上の整数で入力してください。");
            }
            $values[$name] = $number;
        }
        $switches = [
            'sectigo_require_https', 'sectigo_dv_requires_org',
            'digicert_auto_approve', 'digicert_prevalidated', 'digicert_check_dcv_ok',
        ];
        foreach ($switches as $name) {
            $values[$name] = $this->input($name) === '1' ? '1' : '0';
        }

        // 認証情報は、空のまま保存すれば変わらない。ログイン名を消すと、どの値でも受け付ける状態に戻る
        $values['sectigo_login'] = $this->input('sectigo_login');
        $password = $this->input('sectigo_password');
        if ($values['sectigo_login'] === '') {
            $values['sectigo_password_hash'] = '';
        } elseif ($password !== '') {
            $values['sectigo_password_hash'] = Secrets::hash($password);
        } elseif ($settings->get('sectigo_password_hash') === '') {
            throw new InvalidArgumentException('loginName を限定する場合は、loginPassword も入力してください。');
        }
        $key = $this->input('digicert_api_key');
        if ($this->input('digicert_any_key') === '1') {
            $values['digicert_api_key_hash'] = '';
        } elseif ($key !== '') {
            $values['digicert_api_key_hash'] = Secrets::hash($key);
        }

        $changes = [];
        foreach ($values as $name => $value) {
            if ($settings->get($name) !== $value) {
                $isSecret = substr($name, -5) === '_hash';
                $changes[$name] = $isSecret ? ($value === '' ? '（解除）' : '（変更）') : $value;
                $settings->set($name, $value);
            }
        }
        if ($changes !== []) {
            $this->orders->audit('settings.update', '設定を変更しました', null, null, $changes);
        }
        return ['page' => 'settings'];
    }

    private function clearLogs(): array
    {
        $this->app->db->run('DELETE FROM http_log');
        $this->app->db->run('DELETE FROM audit_log');
        $this->orders->audit('log.clear', 'HTTP ログと監査ログを消去しました');
        return ['page' => 'settings'];
    }

    /** 番号の採番は続きから行う。クライアント側に残っている古い注文番号と衝突させないため。 */
    private function clearOrders(): array
    {
        foreach (['requests', 'dcv', 'certificates', 'orders', 'domains', 'organizations', 'http_log', 'audit_log'] as $table) {
            $this->app->db->run("DELETE FROM $table");
        }
        $this->orders->audit('order.clear', '注文、組織、ログをすべて削除しました');
        return ['page' => 'settings'];
    }

    private function input(string $name): string
    {
        $value = $this->request->post[$name] ?? '';
        return is_string($value) ? trim($value) : '';
    }

    private function id(): int
    {
        return (int) $this->input('id');
    }

    /** @return array<string,int|string> */
    private function orderOfRequest(): array
    {
        return self::orderPage((int) $this->app->db->value('SELECT order_id FROM requests WHERE id = ?', [$this->id()]));
    }

    /** @return array<string,int|string> */
    private function orderOfCertificate(): array
    {
        return self::orderPage($this->orders->certificate($this->id())['order_id']);
    }

    /** @return array<string,int|string> */
    private static function orderPage(int $orderId): array
    {
        return ['page' => 'order', 'id' => $orderId];
    }
}
//== lib/Admin/App.php ==
<?php
declare(strict_types=1);

namespace CertMock\Admin;

use CertMock\Http\Request;
use CertMock\Http\Response;
use CertMock\Operation;
use CertMock\Services;
use InvalidArgumentException;
use Throwable;

/** 管理画面（index.cgi/admin）の入口。ログの閲覧と、審査や失効などの操作を提供する。 */
final class App
{
    /**
     * Web サーバーの設定で管理画面への接続を制限しても、URL の書き方を変えてすり抜けられないよう、
     * API と違って、スラッシュの重複や本物のベースパスの付いたパスは受け付けない。
     */
    private const PATHS = ['/admin', '/admin/'];

    private Request $request;
    private Services $app;
    private string $csrf;
    private string $nonce;

    public static function matches(Request $request): bool
    {
        return in_array($request->rawPath, self::PATHS, true);
    }

    public function __construct(Request $request)
    {
        $this->request = $request;
        $this->nonce = bin2hex(random_bytes(16));
    }

    public function handle(): Response
    {
        try {
            $this->app = new Services(new Operation('admin', $this->request->remoteAddr));
            $this->csrf = $this->app->settings->adminToken();
            $this->app->orders->advance();
            return $this->request->method === 'POST' ? $this->post() : $this->get();
        } catch (Throwable $e) {
            error_log("certmock: $e");
            return Response::text("管理画面でエラーが発生しました: {$e->getMessage()}\n", 500);
        }
    }

    private function get(): Response
    {
        $pages = new Pages($this->app, $this->request);
        $name = $this->request->query['page'] ?? 'home';
        if ($name === 'download') {
            return $pages->download() ?? $this->notFound();
        }
        $method = is_string($name) ? Pages::PAGES[$name] ?? null : null;
        $page = $method === null ? null : $pages->$method();
        return $page === null ? $this->notFound() : $this->page($name, $page);
    }

    private function post(): Response
    {
        // ほかのページは、管理画面へ操作を送れても、中身は読めない。埋め込んだ値が付いていれば、この画面から送られたと分かる。
        // Cookie との照合では、同じホストの別のポートで動くページを防げない（Cookie はポートを区別せず、書き換えられる）
        $token = $this->request->post['csrf'] ?? '';
        if (!is_string($token) || !hash_equals($this->csrf, $token)) {
            return $this->message('操作できませんでした', '管理画面から送られた操作か確認できませんでした。前の画面に戻り、再読み込みしてからやり直してください。', 403);
        }
        $action = $this->request->post['action'] ?? '';
        try {
            $next = (new Actions($this->app, $this->request))->run(is_string($action) ? $action : '');
        } catch (InvalidArgumentException $e) {
            return $this->message('操作できませんでした', $e->getMessage(), 400);
        }
        // 再読み込みで二重に実行されないよう、結果の画面へ移動させる
        return new Response(303, '', ['Location' => '?' . http_build_query($next + ['done' => 1])]);
    }

    private function notFound(): Response
    {
        return $this->message('見つかりません', '指定されたページまたはデータはありません。', 404);
    }

    private function message(string $title, string $text, int $status): Response
    {
        return $this->page('', [$title, 'message', ['text' => $text]], $status);
    }

    /** @param array{0:string, 1:string, 2:array<string,mixed>} $page [見出し, テンプレート, 変数] */
    private function page(string $name, array $page, int $status = 200): Response
    {
        [$title, $template, $vars] = $page;
        $view = new View($this->csrf, $this->nonce);
        $html = $view->render('layout', [
            'title' => $title,
            'current' => $name,
            'content' => $view->render($template, $vars),
            'refresh' => $vars['refresh'] ?? 0,
            'isDone' => isset($this->request->query['done']),
        ]);
        return new Response($status, $html, [
            'Content-Type' => 'text/html; charset=UTF-8',
            // ログには外部から届いた文字列が含まれるため、埋め込んだもの以外のスクリプトは動かさない
            'Content-Security-Policy' => "default-src 'none'; style-src 'nonce-{$this->nonce}'; script-src 'nonce-{$this->nonce}'; "
                . "img-src data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'same-origin',
        ]);
    }
}
//== lib/Admin/Dcv.php ==
<?php
declare(strict_types=1);

namespace CertMock\Admin;

use CertMock\Digicert\Handler;
use CertMock\Pki\Csr;
use CertMock\Util\Names;

/** ドメイン認証で「どこに何を置くべきか」。クライアントの処理結果と見比べるために表示する。 */
final class Dcv
{
    private const SECTIGO_FILE = '/.well-known/pki-validation/';

    /**
     * @param string $unique uniqueValue
     * @param array<string,mixed> $dcv
     * @return array<string,string> 項目名 => 値
     */
    public static function expected(string $provider, Csr $csr, string $unique, array $dcv): array
    {
        $host = Names::withoutWildcard($dcv['dns_name']);
        $sha256 = $csr->hash('sha256');
        switch ($dcv['method']) {
            case 'HTTP_CSR_HASH':
            case 'HTTPS_CSR_HASH':
                $scheme = $dcv['method'] === 'HTTP_CSR_HASH' ? 'http' : 'https';
                return [
                    'URL' => "$scheme://$host" . self::SECTIGO_FILE . strtoupper($csr->hash('md5')) . '.txt',
                    '内容' => rtrim("$sha256\nsectigo.com\n$unique"),
                ];
            case 'CNAME_CSR_HASH':
                return [
                    'CNAME' => '_' . $csr->hash('md5') . ".$host",
                    '値' => implode('.', str_split($sha256, 32)) . ($unique !== '' ? ".$unique" : '') . '.sectigo.com',
                ];
            case 'DNSTXT_RANDOM_VALUE':
                return ['TXT' => "_pki-validation.$host", '値' => $dcv['token']];
            case 'dns-txt-token':
                return ['TXT' => $dcv['domain_name'], '値' => $dcv['token']];
            case 'dns-cname-token':
                return ['CNAME' => "_dnsauth.{$dcv['domain_name']}", '値' => "{$dcv['token']}.dcv.digicert.com"];
            case 'http-token':
            case 'http-token-dynamic':
                return ['URL' => Handler::httpTokenUrl($dcv), '内容' => $dcv['token']];
            case 'token-based':
                return ['TXT、CNAME、ファイルのいずれか' => $dcv['token']];
        }
        if ($dcv['email'] !== '' || Names::isIp($host)) {
            return ['メール' => $dcv['email']];
        }
        if ($provider === 'digicert') {
            // 宛先を指定しなければ、認証するドメインの 5 つのアドレスすべてに届く
            return ['メール' => implode(', ', Names::dcvEmails($dcv['domain_name'])[substr_count($dcv['domain_name'], '.') + 1])];
        }
        return ['メール' => '宛先の指定なし（候補: ' . implode(', ', array_merge(...array_values(Names::dcvEmails($host)))) . '）'];
    }
}
//== lib/Admin/Pages.php ==
<?php
declare(strict_types=1);

namespace CertMock\Admin;

use CertMock\Db;
use CertMock\Http\Request;
use CertMock\Http\Response;
use CertMock\Orders;
use CertMock\Pki\CertificateAuthority;
use CertMock\Pki\Csr;
use CertMock\Services;
use CertMock\Settings;

/** 表示するページの内容を集める。各メソッドは [見出し, テンプレート名, 変数] を返す。見つからなければ null。 */
final class Pages
{
    /** ページ名（URL の page）=> メソッド */
    public const PAGES = [
        'home' => 'home', 'http' => 'httpLogs', 'http_detail' => 'httpLog', 'audit' => 'auditLogs',
        'orders' => 'orders', 'order' => 'order', 'settings' => 'settings',
    ];
    private const PER_PAGE = 50;
    private const HTTP_COLUMNS = 'id, created_at, provider, action, method, uri, status, result, duration_ms, order_id';

    private Services $app;
    private Db $db;
    private Request $request;

    public function __construct(Services $app, Request $request)
    {
        $this->app = $app;
        $this->db = $app->db;
        $this->request = $request;
    }

    public function home(): array
    {
        $counts = array_column($this->db->all('SELECT status, COUNT(*) AS n FROM orders GROUP BY status'), 'n', 'status');
        return ['ダッシュボード', 'home', [
            'baseUrl' => $this->request->baseUrl(),
            'counts' => array_map('intval', $counts),
            'dataFile' => $this->db->file,
            'isTemporary' => $this->db->isFallbackDir(),
            'httpLogs' => $this->db->all('SELECT ' . self::HTTP_COLUMNS . ' FROM http_log ORDER BY id DESC LIMIT 10'),
            'auditLogs' => $this->db->all('SELECT * FROM audit_log ORDER BY id DESC LIMIT 10'),
        ]];
    }

    public function httpLogs(): array
    {
        $filter = $this->filter(['provider', 'result', 'order', 'q']);
        $where = [];
        if ($filter['provider'] !== '') {
            $where[] = ['provider = ?', [$filter['provider']]];
        }
        if ($filter['result'] === 'error') {
            $where[] = ["(status IS NULL OR status >= 400 OR result LIKE '-%')", []];
        } elseif ($filter['result'] === 'ok') {
            $where[] = ["(status < 400 AND result NOT LIKE '-%')", []];
        }
        if ($filter['order'] !== '') {
            $where[] = ['order_id = ?', [(int) $filter['order']]];
        }
        if ($filter['q'] !== '') {
            $where[] = self::contains(['uri', 'action', 'result', 'request_body', 'response_body'], $filter['q']);
        }
        [$rows, $pager] = $this->select(self::HTTP_COLUMNS, 'http_log', $where);
        return ['HTTP ログ', 'http', ['logs' => $rows, 'pager' => $pager, 'filter' => $filter, 'refresh' => $this->refresh()]];
    }

    public function httpLog(): ?array
    {
        $log = $this->db->row('SELECT * FROM http_log WHERE id = ?', [$this->id()]);
        if ($log === null) {
            return null;
        }
        $log['request_headers'] = (array) json_decode($log['request_headers'], true);
        $log['response_headers'] = (array) json_decode($log['response_headers'], true);
        return ["HTTP ログ #{$log['id']}", 'http_detail', [
            'log' => $log,
            'previous' => $this->db->value('SELECT MAX(id) FROM http_log WHERE id < ?', [$log['id']]),
            'next' => $this->db->value('SELECT MIN(id) FROM http_log WHERE id > ?', [$log['id']]),
            'auditLogs' => $this->db->all('SELECT * FROM audit_log WHERE http_log_id = ? ORDER BY id', [$log['id']]),
        ]];
    }

    public function auditLogs(): array
    {
        $filter = $this->filter(['actor', 'operation', 'order', 'q']);
        $where = [];
        if ($filter['actor'] !== '') {
            $where[] = ['actor = ?', [$filter['actor']]];
        }
        if ($filter['operation'] !== '') {
            $where[] = ['action = ?', [$filter['operation']]];
        }
        if ($filter['order'] !== '') {
            $where[] = ['order_id = ?', [(int) $filter['order']]];
        }
        if ($filter['q'] !== '') {
            $where[] = self::contains(['message', 'action', 'actor_name', 'detail'], $filter['q']);
        }
        [$rows, $pager] = $this->select('*', 'audit_log', $where);
        return ['監査ログ', 'audit', [
            'logs' => $rows,
            'pager' => $pager,
            'filter' => $filter,
            'operations' => array_column($this->db->all('SELECT DISTINCT action FROM audit_log ORDER BY action'), 'action'),
            'refresh' => $this->refresh(),
        ]];
    }

    public function orders(): array
    {
        $filter = $this->filter(['provider', 'validation', 'status', 'q']);
        $where = [];
        foreach (['provider', 'validation', 'status'] as $name) {
            if ($filter[$name] !== '') {
                $where[] = ["orders.$name = ?", [$filter[$name]]];
            }
        }
        if ($filter['q'] !== '') {
            $columns = ['orders.id', 'orders.external_number', 'orders.product', 'certificates.dns_names', 'certificates.serial'];
            $where[] = self::contains($columns, $filter['q']);
        }
        [$rows, $pager] = $this->select(
            'orders.*, certificates.common_name, certificates.dns_names, certificates.valid_till',
            'orders JOIN certificates ON certificates.id = orders.certificate_id',
            $where,
            'orders.id'
        );
        return ['注文', 'orders', [
            'orders' => array_map([Orders::class, 'decode'], $rows), 'pager' => $pager, 'filter' => $filter,
        ]];
    }

    public function order(): ?array
    {
        $order = $this->app->orders->find($this->id());
        if ($order === null) {
            return null;
        }
        $certificates = array_reverse($this->app->orders->certificates($order['id']));
        $latest = $certificates[0];
        $csr = Csr::parse($latest['csr']);
        $dcv = [];
        foreach ($this->app->orders->dcv($latest['id']) as $row) {
            $dcv[] = $row + ['expected' => Dcv::expected($order['provider'], $csr, $latest['unique_value'], $row)];
        }
        $renewedBy = $this->db->value('SELECT id FROM orders WHERE renewal_of = ? ORDER BY id DESC', [$order['id']]);
        return ["注文 {$order['id']}", 'order', [
            'order' => $order,
            'certificates' => $certificates,
            'latest' => $latest,
            'dcv' => $dcv,
            'renewedBy' => $renewedBy === null ? null : (int) $renewedBy,
            'organization' => $this->db->row('SELECT * FROM organizations WHERE id = ?', [$order['organization_id']]),
            'requests' => $this->db->all('SELECT * FROM requests WHERE order_id = ? ORDER BY id DESC', [$order['id']]),
            'httpLogs' => $this->db->all(
                'SELECT ' . self::HTTP_COLUMNS . ' FROM http_log WHERE order_id = ? ORDER BY id DESC LIMIT 20',
                [$order['id']]
            ),
            'auditLogs' => $this->db->all('SELECT * FROM audit_log WHERE order_id = ? ORDER BY id DESC LIMIT 50', [$order['id']]),
        ]];
    }

    public function settings(): array
    {
        $values = [];
        foreach (array_keys(Settings::DEFAULTS) as $name) {
            $values[$name] = $this->app->settings->get($name);
        }
        return ['設定', 'settings', ['values' => $values, 'authorities' => CertificateAuthority::names()]];
    }

    /** 本文や証明書をファイルとして返す。 */
    public function download(): ?Response
    {
        $type = $this->request->query['type'] ?? '';
        if ($type === 'request' || $type === 'response') {
            $body = $this->db->value("SELECT {$type}_body FROM http_log WHERE id = ?", [$this->id()]);
            return $body === null ? null : self::file("{$type}-{$this->id()}.bin", $body);
        }
        if ($type === 'ca') {
            $name = $this->filter(['name'])['name'];
            if (!isset(CertificateAuthority::names()[$name])) {
                return null;
            }
            // まだ使われていない認証局は、ここで生成される
            $chain = $this->db->transaction(fn (): array => $this->app->ca->chain($name));
            return self::file("$name.pem", $chain[0]['pem']);
        }
        $certificate = $this->app->orders->certificate($this->id());
        if ($certificate === null || ($type !== 'csr' && $certificate['pem'] === null)) {
            return null;
        }
        if ($type === 'csr') {
            return self::file("{$certificate['id']}.csr", $certificate['csr']);
        }
        $chain = $type === 'chain' ? array_column($this->app->ca->chain($certificate['issuer']), 'pem') : [];
        return self::file("{$certificate['id']}" . ($chain !== [] ? '-chain' : '') . '.pem', $certificate['pem'] . implode('', $chain));
    }

    private static function file(string $name, string $body): Response
    {
        return new Response(200, $body, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => "attachment; filename=\"$name\"",
        ]);
    }

    private function id(): int
    {
        return (int) ($this->request->query['id'] ?? 0);
    }

    /** 自動更新の間隔（秒）。0 なら自動更新しない。 */
    private function refresh(): int
    {
        return ($this->request->query['refresh'] ?? '') === '5' ? 5 : 0;
    }

    /** @param array<int,string> $names @return array<string,string> */
    private function filter(array $names): array
    {
        $filter = [];
        foreach ($names as $name) {
            $value = $this->request->query[$name] ?? '';
            $filter[$name] = is_string($value) ? trim($value) : '';
        }
        return $filter;
    }

    /** いずれかの列に部分一致する条件。 @param array<int,string> $columns @return array{0:string, 1:array<int,string>} */
    private static function contains(array $columns, string $text): array
    {
        $pattern = '%' . addcslashes($text, '%_\\') . '%';
        $sql = implode(' OR ', array_map(static fn (string $column): string => "$column LIKE ? ESCAPE '\\'", $columns));
        return ["($sql)", array_fill(0, count($columns), $pattern)];
    }

    /**
     * 新しい順に 1 ページ分を取り出す。
     *
     * @param array<int,array{0:string, 1:array<int,mixed>}> $conditions
     * @return array{0:array<int,array<string,mixed>>, 1:array{page:int, pages:int, total:int}}
     */
    private function select(string $columns, string $from, array $conditions, string $key = 'id'): array
    {
        $where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', array_column($conditions, 0));
        $params = array_merge([], ...array_column($conditions, 1));
        $total = (int) $this->db->value("SELECT COUNT(*) FROM $from$where", $params);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($pages, max(1, (int) ($this->request->query['p'] ?? 1)));
        $rows = $this->db->all(
            "SELECT $columns FROM $from$where ORDER BY $key DESC LIMIT " . self::PER_PAGE . ' OFFSET ' . ($page - 1) * self::PER_PAGE,
            $params
        );
        return [$rows, ['page' => $page, 'pages' => $pages, 'total' => $total]];
    }
}
//== lib/Admin/View.php ==
<?php
declare(strict_types=1);

namespace CertMock\Admin;

use DateTimeImmutable;
use DateTimeZone;

/**
 * テンプレート（views/*.php）の描画。テンプレートの中では $this のメソッドを使える。
 * 名前に Html の付くメソッドと url() / action() はエスケープ済みの HTML を、それ以外は生の文字列を返す。
 */
final class View
{
    /** 状態 => [表示名, 色分け] */
    private const STATUSES = [
        'needs_approval' => ['承認待ち', 'wait'],
        'pending' => ['審査中', 'wait'],
        'reissue_pending' => ['再発行の審査中', 'wait'],
        'issued' => ['発行済み', 'good'],
        'rejected' => ['却下', 'bad'],
        'revoked' => ['失効', 'bad'],
        'canceled' => ['キャンセル', 'quiet'],
        'expired' => ['期限切れ', 'quiet'],
    ];
    /** 手続き（承認、組織認証、ドメイン認証）の状態 */
    private const STEPS = [
        'waiting' => ['未開始', 'quiet'],
        'pending' => ['未完了', 'wait'],
        'approved' => ['完了', 'good'],
        'rejected' => ['却下', 'bad'],
    ];
    private const PROVIDERS = ['sectigo' => 'Sectigo', 'digicert' => 'DigiCert'];
    /** 画面に表示する本文の上限（バイト） */
    private const MAX_BODY = 200000;

    private string $csrf;
    private string $nonce;

    public function __construct(string $csrf, string $nonce)
    {
        $this->csrf = $csrf;
        $this->nonce = $nonce;
    }

    /** @param array<string,mixed> $vars テンプレート内の変数になる */
    public function render(string $template, array $vars): string
    {
        extract($vars, EXTR_SKIP);
        ob_start();
        require __DIR__ . "/views/$template.php";
        return (string) ob_get_clean();
    }

    /** @param mixed $value */
    public function e($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** このスクリプトの別のページへの相対 URL。 @param array<string,mixed> $params 空の値は省く */
    public function url(string $page, array $params = []): string
    {
        $params = array_filter($params, static fn ($value): bool => $value !== '' && $value !== null);
        return $this->e('?' . http_build_query(['page' => $page] + $params));
    }

    /** @return array<string,string> 状態 => 表示名 */
    public function statuses(): array
    {
        return array_map(static fn (array $status): string => $status[0], self::STATUSES);
    }

    public function provider(string $provider): string
    {
        return self::PROVIDERS[$provider] ?? $provider;
    }

    public function statusHtml(string $status): string
    {
        return self::badge(...self::STATUSES[$status]);
    }

    public function stepHtml(string $status): string
    {
        return self::badge(...self::STEPS[$status]);
    }

    private static function badge(string $label, string $tone): string
    {
        return "<span class=\"badge $tone\">$label</span>";
    }

    /** HTTP ログの結果。Sectigo は失敗しても 200 を返すので、負のエラーコードも見る。 @param array<string,mixed> $log */
    public function resultHtml(array $log): string
    {
        if ($log['status'] === null) {
            return self::badge('応答なし', 'bad');
        }
        $tone = $log['status'] >= 400 || strncmp($log['result'], '-', 1) === 0 ? 'bad' : 'good';
        return "<span class=\"badge $tone\">{$log['status']}</span> <code>{$this->e($log['result'])}</code>";
    }

    /** @param int|float|string|null $time */
    public function timeHtml($time, bool $withMillis = false): string
    {
        if ($time === null) {
            return '—';
        }
        $date = new DateTimeImmutable('@' . (int) $time);
        $text = $date->setTimezone(new DateTimeZone(CERTMOCK_LOCAL_TIMEZONE))->format('Y-m-d H:i:s');
        if ($withMillis) {
            $text .= sprintf('<small>.%03d</small>', (int) (((float) $time - (int) $time) * 1000));
        }
        return "<time datetime=\"{$date->format('Y-m-d\TH:i:s\Z')}\">$text</time>";
    }

    /** 証明書と契約の期間は UTC の日付で数えるので、現地時刻に直さず日付だけを示す。 */
    public function date(?int $time): string
    {
        return $time === null ? '—' : gmdate('Y-m-d', $time);
    }

    public function orderHtml(?int $orderId): string
    {
        return $orderId === null ? '' : "<a href=\"{$this->url('order', ['id' => $orderId])}\">$orderId</a>";
    }

    /**
     * 状態を変えるボタン。
     *
     * @param array<string,int|string> $fields 一緒に送る値
     * @param string $tone primary | danger | （なし）
     * @param string $confirm 実行前に確認する文言
     * @param string $comment 入力欄を付ける場合の説明
     */
    public function action(
        string $action,
        string $label,
        array $fields = [],
        string $tone = '',
        string $confirm = '',
        string $comment = ''
    ): string {
        $html = '<form method="post" action="?" class="action"'
            . ($confirm !== '' ? " data-confirm=\"{$this->e($confirm)}\"" : '') . '>';
        foreach (['csrf' => $this->csrf, 'action' => $action] + $fields as $name => $value) {
            $html .= "<input type=\"hidden\" name=\"{$this->e($name)}\" value=\"{$this->e($value)}\">";
        }
        if ($comment !== '') {
            $html .= "<input type=\"text\" name=\"comment\" placeholder=\"{$this->e($comment)}\""
                . " aria-label=\"{$this->e($comment)}\">";
        }
        return "$html<button class=\"$tone\">{$this->e($label)}</button></form>";
    }

    /** コピーボタン付きの値。 */
    public function copyHtml(string $value): string
    {
        return "<code class=\"value\">{$this->e($value)}</code>"
            . '<button type="button" class="copy" data-copy>コピー</button>';
    }

    /** @param mixed $values */
    public function jsonHtml($values): string
    {
        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
        return '<pre>' . $this->e(json_encode($values, $flags)) . '</pre>';
    }

    /**
     * リクエストやレスポンスの本文。フォームは項目ごとの表に、JSON は字下げして表示する。
     *
     * @param string $download 全体をダウンロードする URL
     */
    public function bodyHtml(string $body, string $contentType, string $download): string
    {
        if ($body === '') {
            return '<p class="empty">本文はありません。</p>';
        }
        $size = number_format(strlen($body)) . ' バイト';
        $link = "<p class=\"note\"><a href=\"$download\">本文をダウンロード</a>（{$size}）</p>";
        if (!preg_match('//u', $body) || strpos($body, "\0") !== false) {
            return "<p class=\"empty\">バイナリデータのため表示できません。</p>$link";
        }
        if (strlen($body) > self::MAX_BODY) {
            // 文字の途中で切れた部分は e() が置き換える
            return '<pre>' . $this->e(substr($body, 0, self::MAX_BODY)) . "</pre><p class=\"empty\">長いため省略しました。</p>$link";
        }
        $raw = "<details><summary>送受信したままの本文</summary><pre>{$this->e($body)}</pre></details>$link";
        // 空のオブジェクトを配列と取り違えて表示しないよう、連想配列にはしない
        $json = json_decode($body, false, 512, JSON_BIGINT_AS_STRING);
        if (is_object($json) || is_array($json)) {
            return $this->jsonHtml($json) . $raw;
        }
        if (stripos($contentType, 'application/x-www-form-urlencoded') === 0) {
            $rows = '';
            foreach (explode('&', trim($body)) as $pair) {
                [$name, $value] = array_map('urldecode', explode('=', $pair, 2) + [1 => '']);
                $rows .= "<tr><th scope=\"row\">{$this->e($name)}</th><td class=\"pre\">{$this->e($value)}</td></tr>";
            }
            return "<table class=\"fields\">$rows</table>$raw";
        }
        return "<pre>{$this->e($body)}</pre>$link";
    }
}
//== lib/Admin/admin.css ==
:root {
  color-scheme: light dark;
  --page: #f4f6f8;
  --surface: #ffffff;
  --text: #1b2430;
  --muted: #566373;
  --line: #d5dbe3;
  --head: #1d2b3a;
  --head-text: #ffffff;
  --head-muted: #b9c6d4;
  --link: #0a58a8;
  --primary: #0a58a8;
  --primary-text: #ffffff;
  --good: #11603a;
  --good-bg: #dcf2e5;
  --wait: #7a4a00;
  --wait-bg: #fcecc8;
  --bad: #a11d17;
  --bad-bg: #fce2df;
  --quiet: #465362;
  --quiet-bg: #e4e9ef;
  --mono: ui-monospace, SFMono-Regular, Menlo, Consolas, "BIZ UDGothic", monospace;
}
@media (prefers-color-scheme: dark) {
  :root {
    --page: #12181f;
    --surface: #1a222c;
    --text: #e4e9ef;
    --muted: #a2afbd;
    --line: #33404e;
    --head: #0b1016;
    --link: #82bcf5;
    --primary: #2a72bd;
    --good: #8fdcb0;
    --good-bg: #173a28;
    --wait: #f3cd82;
    --wait-bg: #44330f;
    --bad: #f7ada7;
    --bad-bg: #4b1f1c;
    --quiet: #c2ccd7;
    --quiet-bg: #2b3743;
  }
}
* { box-sizing: border-box; }
body {
  margin: 0;
  background: var(--page);
  color: var(--text);
  font: 14px/1.6 system-ui, -apple-system, "Hiragino Sans", "Noto Sans JP", "Yu Gothic UI", Meiryo, sans-serif;
}
a { color: var(--link); }
code, pre { font-family: var(--mono); font-size: 13px; }
small { font-size: 12px; color: var(--muted); }
h1 { margin: 0 0 16px; font-size: 22px; line-height: 1.4; }
h2 { margin: 0 0 10px; font-size: 16px; }
h3 { margin: 0 0 8px; font-size: 14px; }
:focus-visible { outline: 2px solid var(--link); outline-offset: 2px; }

/* 枠組み */
header { display: flex; flex-wrap: wrap; gap: 0 28px; align-items: center; padding: 0 20px; background: var(--head); }
.brand { padding: 12px 0; color: var(--head-text); font-weight: 700; text-decoration: none; }
nav { display: flex; overflow-x: auto; }
nav a { padding: 12px; color: var(--head-muted); text-decoration: none; white-space: nowrap; border-bottom: 3px solid transparent; }
nav a:hover { color: var(--head-text); }
nav a[aria-current] { color: var(--head-text); border-color: var(--head-text); }
header :focus-visible { outline-color: var(--head-text); outline-offset: -2px; }
main { max-width: 1320px; margin: 0 auto; padding: 22px 20px 8px; }
section { margin-top: 30px; }
footer { max-width: 1320px; margin: 0 auto; padding: 16px 20px 28px; color: var(--muted); font-size: 12px; }

/* 状態と通知 */
.badge { display: inline-block; padding: 1px 8px; border-radius: 4px; font-size: 12px; font-weight: 600; white-space: nowrap; }
.good { color: var(--good); background: var(--good-bg); }
.wait { color: var(--wait); background: var(--wait-bg); }
.bad { color: var(--bad); background: var(--bad-bg); }
.quiet { color: var(--quiet); background: var(--quiet-bg); }
.notice { padding: 10px 14px; border-radius: 6px; }
.empty { color: var(--muted); }
.counts { display: flex; flex-wrap: wrap; gap: 8px; margin: 0; padding: 0; list-style: none; }
.counts a { display: block; padding: 6px 12px; background: var(--surface); border: 1px solid var(--line); border-radius: 6px; color: inherit; text-decoration: none; }
.counts a:hover { border-color: var(--link); }

/* 表 */
.scroll { overflow-x: auto; background: var(--surface); border: 1px solid var(--line); border-radius: 6px; }
table { border-collapse: collapse; }
th { text-align: left; font-weight: 600; }
.list { width: 100%; }
.list th, .list td { padding: 7px 12px; vertical-align: top; }
.list thead th { color: var(--muted); font-size: 12px; white-space: nowrap; }
.list tbody tr { border-top: 1px solid var(--line); }
.list tbody tr:hover { background: color-mix(in srgb, var(--link) 6%, transparent); }
.number { text-align: right !important; white-space: nowrap; font-variant-numeric: tabular-nums; }
.nowrap { white-space: nowrap; font-variant-numeric: tabular-nums; }
.uri { min-width: 240px; }
.uri code { display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2; overflow: hidden; overflow-wrap: anywhere; }
.fields, .steps { width: 100%; background: var(--surface); border: 1px solid var(--line); }
.fields th, .fields td, .steps th, .steps td { padding: 6px 12px; border-top: 1px solid var(--line); vertical-align: top; overflow-wrap: anywhere; }
.fields th { width: 180px; color: var(--muted); }
.steps th, .steps td { vertical-align: middle; }
.steps th { width: 180px; }
.steps td:nth-child(2) { width: 80px; }
.detail { color: var(--muted); font-size: 12px; overflow-wrap: anywhere; }
.pre { white-space: pre-wrap; overflow-wrap: anywhere; font-family: var(--mono); font-size: 13px; }
.expected { display: flex; gap: 8px; align-items: baseline; }
.expected span { flex: none; min-width: 44px; color: var(--muted); font-size: 12px; }

/* ログの詳細 */
.siblings { display: flex; gap: 16px; }
.columns { display: grid; grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); gap: 0 24px; }
.line { overflow-wrap: anywhere; }
.note { font-size: 12px; }
pre { margin: 0; padding: 12px; max-height: 640px; overflow: auto; white-space: pre-wrap; overflow-wrap: anywhere; background: var(--surface); border: 1px solid var(--line); border-radius: 6px; }
details { margin: 10px 0; }
summary { cursor: pointer; color: var(--link); }
details > :not(summary) { margin-top: 6px; }

/* フォーム */
input, select, button { font: inherit; color: inherit; }
input[type="text"], input[type="search"], input[type="password"], select { height: 34px; padding: 0 8px; background: var(--surface); border: 1px solid var(--line); border-radius: 5px; }
button { padding: 5px 14px; background: var(--surface); border: 1px solid var(--line); border-radius: 5px; white-space: nowrap; cursor: pointer; }
button:hover { border-color: var(--link); }
button.primary { color: var(--primary-text); background: var(--primary); border-color: var(--primary); }
button.danger { color: var(--bad); border-color: currentColor; }
button.copy { padding: 1px 8px; font-size: 12px; }
.filter { display: flex; flex-wrap: wrap; gap: 10px 14px; align-items: end; }
.filter label { display: grid; gap: 2px; color: var(--muted); font-size: 12px; }
.filter :is(input, select) { color: var(--text); font-size: 14px; }
.filter input[type="search"] { width: 240px; }
.pager { display: flex; flex-wrap: wrap; gap: 4px 16px; margin: 12px 0; }
.refresh { margin-left: auto; }
.actions { display: flex; flex-wrap: wrap; gap: 10px 18px; align-items: center; margin-top: 12px; }
.action { display: inline-flex; gap: 6px; max-width: 100%; }
.action input { min-width: 0; }
.steps .action { margin: 2px 12px 2px 0; }
article { margin-top: 14px; padding: 14px; background: var(--surface); border: 1px solid var(--line); border-radius: 6px; }
article .fields { border: 0; }
article .fields tr:first-child > * { border-top: 0; }
.copyable { display: flex; gap: 10px; align-items: center; margin: 6px 0; }
.value { padding: 6px 10px; background: var(--surface); border: 1px solid var(--line); border-radius: 5px; overflow-wrap: anywhere; }
fieldset { margin: 0 0 18px; padding: 8px 18px 14px; background: var(--surface); border: 1px solid var(--line); border-radius: 6px; }
legend { padding: 0 6px; font-weight: 700; }
.field { display: flex; flex-wrap: wrap; gap: 4px 10px; align-items: center; margin: 8px 0; }
.field > span { width: 170px; }
.switch { display: flex; gap: 8px; align-items: baseline; margin: 10px 0; }

@media (max-width: 860px) {
  .columns { grid-template-columns: minmax(0, 1fr); }
  .list { min-width: 760px; }
  .fields th { width: 38%; }
  .field > span { width: 100%; }
  .steps, .steps tbody { display: block; }
  .steps tr { display: flex; flex-wrap: wrap; gap: 6px 12px; padding: 10px 12px; border-top: 1px solid var(--line); }
  .steps th, .steps td, .steps td:nth-child(2) { width: auto; padding: 0; border: 0; }
  .steps td:last-child { flex-basis: 100%; }
}
//== lib/Admin/admin.js ==
// 取り消せない操作は、実行前に確認する
document.addEventListener('submit', function (event) {
  var message = event.target.dataset.confirm;
  if (message && !window.confirm(message)) {
    event.preventDefault();
  }
});

// 値のコピー。HTTPS でも localhost でもない場合や、許可されていない場合は Clipboard API が使えないため、選択してコピーする
document.addEventListener('click', function (event) {
  var button = event.target.closest('[data-copy]');
  if (!button) {
    return;
  }
  var source = button.previousElementSibling;
  var done = function () {
    button.textContent = 'コピーしました';
    setTimeout(function () { button.textContent = 'コピー'; }, 1500);
  };
  var fallback = function () {
    window.getSelection().selectAllChildren(source);
    if (document.execCommand('copy')) {
      done();
    }
  };
  if (navigator.clipboard) {
    navigator.clipboard.writeText(source.textContent).then(done, fallback);
  } else {
    fallback();
  }
});
//== lib/Admin/views/_audit_table.php ==
<?php
/** @var array<int,array<string,mixed>> $logs */
$actors = ['api' => 'API', 'admin' => '管理画面', 'system' => 'モック'];
?>
<?php if ($logs === []) : ?>
<p class="empty">該当するログはありません。</p>
<?php else : ?>
<div class="scroll">
<table class="list">
<thead><tr><th>時刻</th><th>操作元</th><th>操作</th><th>内容</th><th>注文</th><th>HTTP ログ</th></tr></thead>
<tbody>
<?php foreach ($logs as $log) : ?>
<tr>
  <td class="nowrap"><?= $this->timeHtml($log['created_at'], true) ?></td>
  <td><?= $actors[$log['actor']] ?><br><small><?= $this->e($log['actor_name']) ?></small></td>
  <td><code><?= $this->e($log['action']) ?></code></td>
  <td><?= $this->e($log['message']) ?>
<?php foreach ((array) json_decode($log['detail'], true) as $name => $value) : ?>
    <div class="detail"><?= $this->e($name) ?>: <?= $this->e(is_array($value) ? json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $value) ?></div>
<?php endforeach ?>
  </td>
  <td><?= $this->orderHtml($log['order_id']) ?></td>
  <td><?php if ($log['http_log_id'] !== null) : ?><a href="<?= $this->url('http_detail', ['id' => $log['http_log_id']]) ?>">#<?= $log['http_log_id'] ?></a><?php endif ?></td>
</tr>
<?php endforeach ?>
</tbody>
</table>
</div>
<?php endif ?>
//== lib/Admin/views/_http_table.php ==
<?php /** @var array<int,array<string,mixed>> $logs */ ?>
<?php if ($logs === []) : ?>
<p class="empty">該当するログはありません。</p>
<?php else : ?>
<div class="scroll">
<table class="list">
<thead><tr><th>時刻</th><th>API</th><th>操作</th><th>リクエスト</th><th>結果</th><th>注文</th><th class="number">所要時間</th></tr></thead>
<tbody>
<?php foreach ($logs as $log) : ?>
<tr>
  <td class="nowrap"><a href="<?= $this->url('http_detail', ['id' => $log['id']]) ?>"><?= $this->timeHtml($log['created_at'], true) ?></a></td>
  <td><?= $this->provider($log['provider']) ?></td>
  <td><code><?= $this->e($log['action']) ?></code></td>
  <td class="uri"><code title="<?= $this->e($log['uri']) ?>"><b><?= $this->e($log['method']) ?></b> <?= str_replace('/', '/<wbr>', $this->e($log['uri'])) ?></code></td>
  <td><?= $this->resultHtml($log) ?></td>
  <td><?= $this->orderHtml($log['order_id']) ?></td>
  <td class="number"><?= $log['duration_ms'] === null ? '—' : $log['duration_ms'] . ' ms' ?></td>
</tr>
<?php endforeach ?>
</tbody>
</table>
</div>
<?php endif ?>
//== lib/Admin/views/_pager.php ==
<?php /** @var array{page:int, pages:int, total:int} $pager @var string $target @var array<string,mixed> $params */ ?>
<div class="pager">
  <span><?= number_format($pager['total']) ?> 件</span>
<?php if ($pager['pages'] > 1) : ?>
<?php if ($pager['page'] > 1) : ?>
  <a href="<?= $this->url($target, ['p' => $pager['page'] - 1] + $params) ?>">← 新しい</a>
<?php endif ?>
  <span><?= $pager['page'] ?> / <?= $pager['pages'] ?> ページ</span>
<?php if ($pager['page'] < $pager['pages']) : ?>
  <a href="<?= $this->url($target, ['p' => $pager['page'] + 1] + $params) ?>">古い →</a>
<?php endif ?>
<?php endif ?>
<?php if (array_key_exists('refresh', $params)) : ?>
  <a class="refresh" href="<?= $this->url($target, ['refresh' => $params['refresh'] ? '' : 5] + $params) ?>"><?= $params['refresh'] ? '自動更新を止める' : '5 秒ごとに自動更新' ?></a>
<?php endif ?>
</div>
//== lib/Admin/views/_select.php ==
<?php /** @var string $label @var string $name @var array<string,string> $options @var string $selected */ ?>
<label><?= $label ?>
  <select name="<?= $name ?>">
    <option value="">すべて</option>
<?php foreach ($options as $value => $text) : ?>
    <option value="<?= $this->e($value) ?>"<?= (string) $value === $selected ? ' selected' : '' ?>><?= $this->e($text) ?></option>
<?php endforeach ?>
  </select>
</label>
//== lib/Admin/views/audit.php ==
<?php
/**
 * @var array<int,array<string,mixed>> $logs @var array{page:int, pages:int, total:int} $pager
 * @var array<string,string> $filter @var array<int,string> $operations @var int $refresh
 */
$pagerHtml = $this->render('_pager', ['pager' => $pager, 'target' => 'audit', 'params' => $filter + ['refresh' => $refresh ?: '']]);
?>
<p>注文、認証、発行、失効など、状態を変えた操作の記録です。</p>
<form class="filter" method="get" action="?">
<input type="hidden" name="page" value="audit">
<?= $this->render('_select', ['label' => '操作元', 'name' => 'actor', 'selected' => $filter['actor'],
    'options' => ['api' => 'API', 'admin' => '管理画面', 'system' => 'モック（自動処理）']]) ?>
<?= $this->render('_select', ['label' => '操作', 'name' => 'operation', 'selected' => $filter['operation'],
    'options' => array_combine($operations, $operations)]) ?>
<label>注文番号 <input type="text" name="order" inputmode="numeric" size="11" value="<?= $this->e($filter['order']) ?>"></label>
<label>キーワード <input type="search" name="q" placeholder="内容、アカウント名など" value="<?= $this->e($filter['q']) ?>"></label>
<button class="primary">絞り込む</button>
<a href="<?= $this->url('audit') ?>">条件を消す</a>
</form>
<?= $pagerHtml ?>
<?= $this->render('_audit_table', ['logs' => $logs]) ?>
<?= $logs !== [] ? $pagerHtml : '' ?>
//== lib/Admin/views/home.php ==
<?php
/**
 * @var string $baseUrl @var array<string,int> $counts @var string $dataFile @var bool $isTemporary
 * @var array<int,array<string,mixed>> $httpLogs @var array<int,array<string,mixed>> $auditLogs
 */
?>
<?php if ($isTemporary) : ?>
<p class="notice wait">data/ に書き込めないため、一時ディレクトリに保存しています（<code><?= $this->e($dataFile) ?></code>）。サーバーの再起動などで消えることがあります。Web サーバーの実行ユーザーが書き込める <code><?= $this->e(CERTMOCK_DIR . '/data') ?></code> を用意してください。</p>
<?php endif ?>

<section>
<h2>接続先</h2>
<p>クライアントに設定している次の URL を、どちらも下のモックの URL に置き換えてください。</p>
<ul>
  <li>DigiCert: <code>https://www.digicert.com/services/v2</code></li>
  <li>Sectigo: <code>https://secure.trust-provider.com/products</code></li>
</ul>
<p class="copyable"><?= $this->copyHtml($baseUrl) ?></p>
</section>

<section>
<h2>注文の状況</h2>
<?php if ($counts === []) : ?>
<p class="empty">注文はまだありません。</p>
<?php else : ?>
<ul class="counts">
<?php foreach (array_intersect_key($this->statuses(), $counts) as $status => $label) : ?>
  <li><a href="<?= $this->url('orders', ['status' => $status]) ?>"><?= $this->statusHtml($status) ?> <strong><?= $counts[$status] ?></strong> 件</a></li>
<?php endforeach ?>
</ul>
<?php endif ?>
</section>

<section>
<h2>最近の HTTP ログ</h2>
<?= $this->render('_http_table', ['logs' => $httpLogs]) ?>
<p><a href="<?= $this->url('http') ?>">HTTP ログをすべて見る</a></p>
</section>

<section>
<h2>最近の監査ログ</h2>
<?= $this->render('_audit_table', ['logs' => $auditLogs]) ?>
<p><a href="<?= $this->url('audit') ?>">監査ログをすべて見る</a></p>
</section>
//== lib/Admin/views/http.php ==
<?php
/**
 * @var array<int,array<string,mixed>> $logs @var array{page:int, pages:int, total:int} $pager
 * @var array<string,string> $filter @var int $refresh
 */
$pagerHtml = $this->render('_pager', ['pager' => $pager, 'target' => 'http', 'params' => $filter + ['refresh' => $refresh ?: '']]);
?>
<form class="filter" method="get" action="?">
<input type="hidden" name="page" value="http">
<?= $this->render('_select', ['label' => 'API', 'name' => 'provider', 'selected' => $filter['provider'],
    'options' => ['sectigo' => 'Sectigo', 'digicert' => 'DigiCert']]) ?>
<?= $this->render('_select', ['label' => '結果', 'name' => 'result', 'selected' => $filter['result'],
    'options' => ['ok' => '成功', 'error' => 'エラー']]) ?>
<label>注文番号 <input type="text" name="order" inputmode="numeric" size="11" value="<?= $this->e($filter['order']) ?>"></label>
<label>キーワード <input type="search" name="q" placeholder="URL、本文、エラーコードなど" value="<?= $this->e($filter['q']) ?>"></label>
<button class="primary">絞り込む</button>
<a href="<?= $this->url('http') ?>">条件を消す</a>
</form>
<?= $pagerHtml ?>
<?= $this->render('_http_table', ['logs' => $logs]) ?>
<?= $logs !== [] ? $pagerHtml : '' ?>
//== lib/Admin/views/http_detail.php ==
<?php
/**
 * @var array<string,mixed> $log @var string|null $previous @var string|null $next
 * @var array<int,array<string,mixed>> $auditLogs
 */
$headers = function (array $headers): string {
    $rows = '';
    foreach ($headers as $name => $value) {
        $rows .= "<tr><th scope=\"row\">{$this->e($name)}</th><td>{$this->e($value)}</td></tr>";
    }
    return "<details><summary>ヘッダー（" . count($headers) . " 件）</summary><table class=\"fields\">$rows</table></details>";
};
$responseType = array_change_key_case($log['response_headers'])['content-type'] ?? '';
?>
<p class="siblings">
<?php if ($next !== null) : ?><a href="<?= $this->url('http_detail', ['id' => $next]) ?>">← 次のログ</a><?php endif ?>
<?php if ($previous !== null) : ?><a href="<?= $this->url('http_detail', ['id' => $previous]) ?>">前のログ →</a><?php endif ?>
</p>
<table class="fields">
  <tr><th scope="row">時刻</th><td><?= $this->timeHtml($log['created_at'], true) ?></td></tr>
  <tr><th scope="row">操作</th><td><?= $this->provider($log['provider']) ?> <code><?= $this->e($log['action']) ?></code></td></tr>
  <tr><th scope="row">結果</th><td><?= $this->resultHtml($log) ?></td></tr>
  <tr><th scope="row">注文</th><td><?= $this->orderHtml($log['order_id']) ?: '—' ?></td></tr>
  <tr><th scope="row">接続元</th><td><?= $this->e($log['remote_addr']) ?></td></tr>
  <tr><th scope="row">所要時間</th><td><?= $log['duration_ms'] === null ? '—' : $log['duration_ms'] . ' ms' ?></td></tr>
</table>

<div class="columns">
<section>
<h2>リクエスト</h2>
<p class="line"><code><b><?= $this->e($log['method']) ?></b> <?= $this->e($log['uri']) ?></code></p>
<?= $headers($log['request_headers']) ?>
<?= $this->bodyHtml(
    $log['request_body'],
    $log['request_headers']['content-type'] ?? '',
    $this->url('download', ['type' => 'request', 'id' => $log['id']])
) ?>
</section>

<section>
<h2>レスポンス</h2>
<?php if ($log['status'] === null) : ?>
<p class="empty">処理の途中で異常終了したため、レスポンスは記録されていません。PHP のエラーログを確認してください。</p>
<?php else : ?>
<p class="line"><code>HTTP <?= $log['status'] ?></code></p>
<?= $headers($log['response_headers']) ?>
<?= $this->bodyHtml($log['response_body'], $responseType, $this->url('download', ['type' => 'response', 'id' => $log['id']])) ?>
<?php endif ?>
</section>
</div>

<section>
<h2>このリクエストで行われた操作</h2>
<?= $this->render('_audit_table', ['logs' => $auditLogs]) ?>
</section>
//== lib/Admin/views/layout.php ==
<?php
/** @var string $title @var string $current @var string $content @var int $refresh @var bool $isDone */
$menu = ['home' => 'ダッシュボード', 'http' => 'HTTP ログ', 'audit' => '監査ログ', 'orders' => '注文', 'settings' => '設定'];
$parent = ['http_detail' => 'http', 'order' => 'orders'][$current] ?? $current;
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<?php if ($refresh > 0) : ?>
<meta http-equiv="refresh" content="<?= $refresh ?>">
<?php endif ?>
<title><?= $this->e($title) ?> - 証明書 API モック</title>
<link rel="icon" href="data:,">
<style nonce="<?= $this->nonce ?>">
<?php readfile(dirname(__DIR__) . '/admin.css') ?>
</style>
</head>
<body>
<header>
  <a class="brand" href="?">証明書 API モック</a>
  <nav>
<?php foreach ($menu as $page => $label) : ?>
    <a href="<?= $this->url($page) ?>"<?= $page === $parent ? ' aria-current="page"' : '' ?>><?= $label ?></a>
<?php endforeach ?>
  </nav>
</header>
<main>
<h1><?= $this->e($title) ?></h1>
<?php if ($isDone) : ?>
<p class="notice good" role="status">操作を実行しました。</p>
<?php endif ?>
<?= $content ?>
</main>
<footer>時刻のタイムゾーンは <?= $this->e(CERTMOCK_LOCAL_TIMEZONE) ?> です。証明書と契約の期間は、UTC の日付で表示しています。</footer>
<script nonce="<?= $this->nonce ?>">
<?php readfile(dirname(__DIR__) . '/admin.js') ?>
</script>
</body>
</html>
//== lib/Admin/views/message.php ==
<?php /** @var string $text */ ?>
<p class="notice bad"><?= $this->e($text) ?></p>
<p><a href="?">ダッシュボードへ戻る</a></p>
//== lib/Admin/views/order.php ==
<?php
/**
 * @var array<string,mixed> $order @var array<int,array<string,mixed>> $certificates 新しい順
 * @var array<string,mixed> $latest @var array<int,array<string,mixed>> $dcv @var int|null $renewedBy
 * @var array<string,mixed>|null $organization @var array<int,array<string,mixed>> $requests
 * @var array<int,array<string,mixed>> $httpLogs @var array<int,array<string,mixed>> $auditLogs
 */
$isDigicert = $order['provider'] === 'digicert';
$isOpen = in_array($latest['status'], \CertMock\Orders::OPEN, true);
$requestTypes = ['new_request' => '新規注文', 'reissue' => '再発行', 'revoke' => '失効'];
$pendingRequests = array_filter($requests, static fn (array $request): bool => $request['status'] === 'pending');
$approvedDomains = count(array_filter($dcv, static fn (array $row): bool => $row['status'] === 'approved'));
$isValidated = $approvedDomains === count($dcv) && $order['org_status'] !== 'pending';
?>
<table class="fields">
  <tr><th scope="row">状態</th><td><?= $this->statusHtml($order['status']) ?></td></tr>
  <tr><th scope="row">API</th><td><?= $this->provider($order['provider']) ?>（<?= $this->e($order['account']) ?>）</td></tr>
  <tr><th scope="row">製品</th><td><?= strtoupper($order['validation']) ?> / <?= $this->e($order['product_name']) ?> <code><?= $this->e($order['product']) ?></code></td></tr>
<?php if ($organization !== null) : ?>
  <tr><th scope="row">組織</th><td><?= $this->e($organization['name']) ?>（ID: <?= $organization['id'] ?>）</td></tr>
<?php endif ?>
  <tr><th scope="row">受付日時</th><td><?= $this->timeHtml($order['created_at']) ?></td></tr>
  <tr><th scope="row">契約期間</th><td><?= $order['term_start'] === null
      ? "{$order['term_days']} 日（発行時に確定）"
      : $this->date($order['term_start']) . ' 〜 ' . $this->date($order['term_end']) ?></td></tr>
  <tr><th scope="row">料金</th><td><?= $this->e($order['price']) ?>（架空の値）</td></tr>
<?php if ((string) $order['external_number'] !== '') : ?>
  <tr><th scope="row">利用者側の番号</th><td><code><?= $this->e($order['external_number']) ?></code></td></tr>
<?php endif ?>
<?php if ($order['renewal_of'] !== null) : ?>
  <tr><th scope="row">更新元の注文</th><td><?= $this->orderHtml($order['renewal_of']) ?></td></tr>
<?php endif ?>
<?php if ($renewedBy !== null) : ?>
  <tr><th scope="row">更新後の注文</th><td><?= $this->orderHtml($renewedBy) ?></td></tr>
<?php endif ?>
</table>
<?php if (in_array($order['status'], ['issued', 'expired'], true)) : ?>
<div class="actions">
<?php if ($order['status'] === 'issued') : ?>
<?= $this->action('expire', '期限切れにする', ['id' => $order['id']], '', '契約期間を終わらせ、注文を期限切れにします。元には戻せません。よろしいですか？') ?>
<?php endif ?>
<?php if ($isDigicert) : ?>
<?= $this->action('revoke_order', '注文全体を失効する', ['id' => $order['id']], 'danger', 'この注文の証明書をすべて失効します。元には戻せません。よろしいですか？') ?>
<?php endif ?>
</div>
<?php endif ?>

<?php if ($isOpen || $pendingRequests !== []) : ?>
<section>
<h2><?= $isOpen ? '発行までの手続き' : '承認待ちのリクエスト' ?></h2>
<table class="steps">
<?php foreach ($pendingRequests as $request) : ?>
  <tr>
    <th scope="row"><?= $requestTypes[$request['type']] ?>の承認</th>
    <td><?= $this->stepHtml('pending') ?></td>
    <td>
      <?= $this->action('approve_request', '承認する', ['id' => $request['id']], 'primary') ?>
      <?= $this->action('reject_request', '却下する', ['id' => $request['id']], 'danger', '', '却下の理由（任意）') ?>
    </td>
  </tr>
<?php endforeach ?>
<?php if ($isOpen && $order['org_status'] !== 'none') : ?>
  <tr>
    <th scope="row"><?= $order['validation'] === 'ev' ? 'EV 審査' : '組織認証' ?></th>
    <td><?= $this->stepHtml($order['org_status'] === 'pending' ? $latest['status'] === 'pending' ? 'pending' : 'waiting' : 'approved') ?></td>
    <td><?= $latest['status'] === 'pending' && $order['org_status'] === 'pending'
        ? $this->action('approve_organization', '完了にする', ['id' => $order['id']]) : '' ?></td>
  </tr>
<?php endif ?>
<?php if ($isOpen) : ?>
  <tr>
    <th scope="row">ドメイン認証</th>
    <td><?= $this->stepHtml($approvedDomains < count($dcv) ? $latest['status'] === 'pending' ? 'pending' : 'waiting' : 'approved') ?></td>
    <td><?= count($dcv) ?> 件中 <?= $approvedDomains ?> 件完了</td>
  </tr>
<?php endif ?>
</table>
<?php if ($isOpen) : ?>
<p>
<?php if ($latest['status'] === 'needs_approval') : ?>
承認されると、審査が始まります。
<?php elseif ($latest['auto_issue_at'] !== null) : ?>
<?= $this->timeHtml($latest['auto_issue_at']) ?>（あと <?= max(0, $latest['auto_issue_at'] - time()) ?> 秒）を過ぎると、<?= $isValidated ? '' : '残りの手続きを完了したものとして' ?>自動で発行します。
<?php else : ?>
下のボタンを押すと発行します。<?= $isValidated ? '' : '残りの認証を 1 つずつ完了にした場合も、すべて済んだ時点で発行します。' ?>
<?php endif ?>
</p>
<div class="actions">
  <?= $this->action('issue', 'すべて完了にして発行する', ['id' => $latest['id']], $latest['status'] === 'pending' ? 'primary' : '') ?>
<?php if ($latest['status'] === 'pending') : ?>
  <?= $this->action('reject', '審査で却下する', ['id' => $latest['id']], 'danger', '', '却下の理由（任意）') ?>
<?php if ($isDigicert) : ?>
  <?= $this->action('cancel', 'キャンセルする', ['id' => $latest['id']], 'danger', '', 'キャンセルの理由（任意）') ?>
<?php endif ?>
<?php endif ?>
</div>
<?php endif ?>
</section>
<?php endif ?>

<section>
<h2>ドメイン認証</h2>
<div class="scroll">
<table class="list">
<thead><tr><th>ドメイン名</th><th>方法</th><th>認証局が確認する内容</th><th>状態</th></tr></thead>
<tbody>
<?php foreach ($dcv as $row) : ?>
<tr>
  <td><?= $this->e($row['dns_name']) ?></td>
  <td><code><?= $this->e($row['method']) ?></code></td>
  <td>
<?php foreach ($row['expected'] as $name => $value) : ?>
    <div class="expected"><span><?= $name ?></span> <code class="pre"><?= $this->e($value) ?></code></div>
<?php endforeach ?>
<?php if ($row['token_expires_at'] !== null) : ?>
    <div class="detail">値の有効期限: <?= $this->timeHtml($row['token_expires_at']) ?></div>
<?php endif ?>
  </td>
  <td><?= $this->stepHtml($row['status']) ?>
<?php if ($latest['status'] === 'pending' && $row['status'] !== 'approved') : ?>
    <?= $this->action('approve_domain', '完了にする', ['id' => $row['id']]) ?>
<?php endif ?>
  </td>
</tr>
<?php endforeach ?>
</tbody>
</table>
</div>
</section>

<section>
<h2>証明書</h2>
<?php foreach ($certificates as $certificate) : ?>
<article>
<h3>
  <?= $certificate['id'] ?> <?= $this->statusHtml($certificate['status']) ?>
  <small><?= $certificate['kind'] === 'new' ? '新規' : "再発行 {$certificate['sequence']} 回目" ?></small>
</h3>
<table class="fields">
  <tr><th scope="row">コモンネーム</th><td><?= $this->e($certificate['common_name']) ?: '（なし）' ?></td></tr>
  <tr><th scope="row">SAN</th><td><?= $this->e(implode(', ', $certificate['dns_names'])) ?></td></tr>
<?php if ($certificate['subject'] !== []) : ?>
  <tr><th scope="row">組織情報</th><td><?= $this->e(implode(', ', array_map(
      static fn (string $name, string $value): string => "$name=$value",
      array_keys($certificate['subject']),
      $certificate['subject']
  ))) ?></td></tr>
<?php endif ?>
<?php if ($certificate['pem'] !== null) : ?>
  <tr><th scope="row">有効期間</th><td><?= $this->date($certificate['valid_from']) ?> 〜 <?= $this->date($certificate['valid_till']) ?></td></tr>
  <tr><th scope="row">シリアル番号</th><td><code><?= $this->e($certificate['serial']) ?></code></td></tr>
  <tr><th scope="row">拇印（SHA-1）</th><td><code><?= $this->e($certificate['thumbprint']) ?></code></td></tr>
  <tr><th scope="row">発行日時</th><td><?= $this->timeHtml($certificate['issued_at']) ?></td></tr>
<?php endif ?>
  <tr><th scope="row">鍵と署名</th><td><?= $certificate['key_size'] ?> ビット、<?= $this->e(strtoupper($certificate['signature_hash'])) ?></td></tr>
<?php if ($certificate['closed_at'] !== null) : ?>
  <tr><th scope="row">終了</th><td><?= $this->timeHtml($certificate['closed_at']) ?><?= $certificate['close_reason'] !== '' ? "（{$this->e($certificate['close_reason'])}）" : '' ?></td></tr>
<?php endif ?>
</table>
<div class="actions">
<?php if ($certificate['pem'] !== null) : ?>
  <a href="<?= $this->url('download', ['type' => 'certificate', 'id' => $certificate['id']]) ?>">証明書（PEM）</a>
  <a href="<?= $this->url('download', ['type' => 'chain', 'id' => $certificate['id']]) ?>">中間・ルート証明書付き（PEM）</a>
<?php endif ?>
  <a href="<?= $this->url('download', ['type' => 'csr', 'id' => $certificate['id']]) ?>">CSR</a>
<?php if ($certificate['status'] === 'issued') : ?>
  <?= $this->action('revoke', '失効する', ['id' => $certificate['id']], 'danger', 'この証明書を失効します。元には戻せません。よろしいですか？', '失効の理由（任意）') ?>
<?php endif ?>
</div>
</article>
<?php endforeach ?>
</section>

<?php if ($requests !== []) : ?>
<section>
<h2>承認リクエスト</h2>
<div class="scroll">
<table class="list">
<thead><tr><th>リクエスト ID</th><th>種別</th><th>状態</th><th>受付</th><th>処理</th><th>コメント</th></tr></thead>
<tbody>
<?php foreach ($requests as $request) : ?>
<tr>
  <td><?= $request['id'] ?></td>
  <td><?= $requestTypes[$request['type']] ?></td>
  <td><?= $this->stepHtml($request['status']) ?></td>
  <td class="nowrap"><?= $this->timeHtml($request['created_at']) ?></td>
  <td class="nowrap"><?= $this->timeHtml($request['processed_at']) ?></td>
  <td><?= $this->e($request['comments']) ?><?= $request['processor_comment'] !== '' ? "<div class=\"detail\">承認者: {$this->e($request['processor_comment'])}</div>" : '' ?></td>
</tr>
<?php endforeach ?>
</tbody>
</table>
</div>
</section>
<?php endif ?>

<section>
<h2>HTTP ログ</h2>
<?= $this->render('_http_table', ['logs' => $httpLogs]) ?>
<p><a href="<?= $this->url('http', ['order' => $order['id']]) ?>">この注文の HTTP ログをすべて見る</a></p>
</section>

<section>
<h2>監査ログ</h2>
<?= $this->render('_audit_table', ['logs' => $auditLogs]) ?>
<p><a href="<?= $this->url('audit', ['order' => $order['id']]) ?>">この注文の監査ログをすべて見る</a></p>
</section>

<details>
<summary>注文時のパラメーター</summary>
<?= $this->jsonHtml(['order' => $order['params'], 'certificate' => $latest['params']]) ?>
</details>
//== lib/Admin/views/orders.php ==
<?php
/**
 * @var array<int,array<string,mixed>> $orders @var array{page:int, pages:int, total:int} $pager
 * @var array<string,string> $filter
 */
$pagerHtml = $this->render('_pager', ['pager' => $pager, 'target' => 'orders', 'params' => $filter]);
?>
<form class="filter" method="get" action="?">
<input type="hidden" name="page" value="orders">
<?= $this->render('_select', ['label' => 'API', 'name' => 'provider', 'selected' => $filter['provider'],
    'options' => ['sectigo' => 'Sectigo', 'digicert' => 'DigiCert']]) ?>
<?= $this->render('_select', ['label' => '認証種別', 'name' => 'validation', 'selected' => $filter['validation'],
    'options' => ['dv' => 'DV', 'ov' => 'OV', 'ev' => 'EV']]) ?>
<?= $this->render('_select', ['label' => '状態', 'name' => 'status', 'selected' => $filter['status'], 'options' => $this->statuses()]) ?>
<label>キーワード <input type="search" name="q" placeholder="注文番号、ドメイン名など" value="<?= $this->e($filter['q']) ?>"></label>
<button class="primary">絞り込む</button>
<a href="<?= $this->url('orders') ?>">条件を消す</a>
</form>
<?= $pagerHtml ?>
<?php if ($orders === []) : ?>
<p class="empty">該当する注文はありません。</p>
<?php else : ?>
<div class="scroll">
<table class="list">
<thead><tr><th>注文番号</th><th>API</th><th>種別</th><th>製品</th><th>ドメイン名</th><th>状態</th><th>証明書の期限</th><th>受付日時</th></tr></thead>
<tbody>
<?php foreach ($orders as $order) : ?>
<?php $others = count($order['dns_names']) - 1 ?>
<tr>
  <td><?= $this->orderHtml($order['id']) ?></td>
  <td><?= $this->provider($order['provider']) ?></td>
  <td><?= strtoupper($order['validation']) ?></td>
  <td><?= $this->e($order['product_name']) ?></td>
  <td><?= $this->e($order['common_name'] !== '' ? $order['common_name'] : $order['dns_names'][0] ?? '') ?><?= $others > 0 ? " <small>他 {$others} 件</small>" : '' ?></td>
  <td><?= $this->statusHtml($order['status']) ?></td>
  <td class="nowrap"><?= $this->date($order['valid_till']) ?></td>
  <td class="nowrap"><?= $this->timeHtml($order['created_at']) ?></td>
</tr>
<?php endforeach ?>
</tbody>
</table>
</div>
<?= $pagerHtml ?>
<?php endif ?>
//== lib/Admin/views/settings.php ==
<?php
/** @var array<string,string> $values @var array<string,string> $authorities 認証局名 => CN */
$number = fn (string $name, string $label, string $note = ''): string =>
    "<label class=\"field\"><span>$label</span> <input type=\"text\" inputmode=\"numeric\" size=\"8\" name=\"$name\""
    . " value=\"{$this->e($values[$name])}\"> <small>$note</small></label>";
$switch = fn (string $name, string $label, string $note = ''): string =>
    "<label class=\"switch\"><input type=\"checkbox\" name=\"$name\" value=\"1\"" . ($values[$name] === '1' ? ' checked' : '') . '>'
    . "<span>$label" . ($note !== '' ? "<br><small>$note</small>" : '') . '</span></label>';
?>
<form method="post" action="?">
<input type="hidden" name="csrf" value="<?= $this->csrf ?>">
<input type="hidden" name="action" value="save_settings">

<fieldset>
<legend>発行</legend>
<p>秒数が空なら、注文の画面で操作するか、API による認証が完了するまで発行しません。入力すると、審査に入ってからその時間が過ぎたときに自動で発行します。</p>
<?= $number('issue_delay_dv', 'DV', '秒後に自動で発行する') ?>
<?= $number('issue_delay_ov', 'OV', '秒後に自動で発行する') ?>
<?= $number('issue_delay_ev', 'EV', '秒後に自動で発行する') ?>
<?= $number('max_cert_days', '証明書の最大有効日数', '日（契約期間がこれより長い場合は、この日数で発行します）') ?>
</fieldset>

<fieldset>
<legend>Sectigo</legend>
<label class="field"><span>loginName</span> <input type="text" name="sectigo_login" autocomplete="off" value="<?= $this->e($values['sectigo_login']) ?>">
  <small>空なら、どの loginName と loginPassword でも受け付けます</small></label>
<label class="field"><span>loginPassword</span> <input type="password" name="sectigo_password" autocomplete="new-password">
  <small><?= $values['sectigo_password_hash'] !== '' ? '設定済みです。変更する場合だけ入力してください' : 'loginName を限定する場合に入力してください' ?></small></label>
<?= $switch('sectigo_require_https', 'HTTPS 以外の接続をエラー（-1）にする') ?>
<?= $switch('sectigo_dv_requires_org', 'DV でも組織情報（organizationName など）を必須にする', '仕様書どおりの動作です。') ?>
</fieldset>

<fieldset>
<legend>DigiCert</legend>
<label class="field"><span>API キー</span> <input type="password" name="digicert_api_key" autocomplete="new-password">
  <small><?= $values['digicert_api_key_hash'] !== '' ? '設定済みです。変更する場合だけ入力してください' : '空なら、どの API キーでも受け付けます' ?></small></label>
<?php if ($values['digicert_api_key_hash'] !== '') : ?>
<label class="switch"><input type="checkbox" name="digicert_any_key" value="1"><span>API キーの限定をやめる</span></label>
<?php endif ?>
<?= $switch('digicert_auto_approve', 'リクエストを自動で承認する', 'skip_approval を指定しない注文、再発行、失効も、承認を待たずに処理します。') ?>
<?= $switch('digicert_prevalidated', '組織とドメインを事前に認証済みとして扱う', '承認が済んだ OV と EV の証明書を、その場で発行します（レスポンスに certificate_chain が付きます）。') ?>
<?= $switch('digicert_check_dcv_ok', 'DCV の確認（check-dcv など）を成功させる', '外すと、値が見つからなかったときのエラーを返します。') ?>
</fieldset>

<fieldset>
<legend>ログ</legend>
<?= $number('log_limit', 'HTTP ログの保存件数', '件（古いものから削除します）') ?>
</fieldset>

<div class="actions"><button class="primary">設定を保存する</button></div>
</form>

<section>
<h2>モック認証局の証明書</h2>
<p>発行した証明書を検証するには、ルート証明書をテスト環境に登録してください。誰でも発行できる証明書を信頼することになるため、本番環境や普段使う端末には登録しないでください。</p>
<ul>
<?php foreach ($authorities as $name => $commonName) : ?>
  <li><a href="<?= $this->url('download', ['type' => 'ca', 'name' => $name]) ?>"><?= $this->e($commonName) ?></a><?= substr($name, -5) === '-root' ? '（ルート）' : '' ?></li>
<?php endforeach ?>
</ul>
</section>

<section>
<h2>データの削除</h2>
<p>どちらも元には戻せません。設定とモック認証局は残ります。</p>
<div class="actions">
<?= $this->action('clear_logs', 'ログだけを消去する', [], 'danger', 'HTTP ログと監査ログをすべて消去します。よろしいですか？') ?>
<?= $this->action('clear_orders', '注文とログをすべて削除する', [], 'danger', '注文、証明書、組織、ログをすべて削除します。よろしいですか？') ?>
</div>
</section>
//== lib/App.php ==
<?php
declare(strict_types=1);

namespace CertMock;

use CertMock\Http\Request;
use CertMock\Http\Response;
use Throwable;

/** モックの入口。管理画面を除き、リクエストを記録して、パスに応じて Sectigo と DigiCert の API に振り分ける。 */
final class App
{
    public static function run(): void
    {
        $request = Request::capture();
        if (Admin\App::matches($request)) {
            $response = (new Admin\App($request))->handle();
        } elseif ($request->path === '/' && in_array($request->method, ['GET', 'HEAD'], true)) {
            $response = self::help($request->baseUrl());
        } else {
            $response = self::handle($request);
        }
        $response->send();
    }

    private static function handle(Request $request): Response
    {
        $startedAt = microtime(true);
        $isSectigo = Sectigo\Api::matches($request->path);
        $operation = new Operation('api');
        $app = null;
        try {
            $app = new Services($operation);
            $operation->httpLogId = $app->log->begin($request, $isSectigo ? 'sectigo' : 'digicert');
            $app->orders->advance();
            $response = ($isSectigo ? new Sectigo\Api($app) : new Digicert\Api($app))->handle($request);
        } catch (Throwable $e) {
            error_log("certmock: $e");
            $operation->result = 'exception';
            $response = Response::text("Mock server error: {$e->getMessage()}\n", 500);
        }
        if ($app !== null && $operation->httpLogId !== null) {
            try {
                $app->log->finish($operation, $response, $startedAt);
            } catch (Throwable $e) {
                // 注文などの処理は済んでいるので、記録できなくても結果は返す
                error_log("certmock: $e");
            }
        }
        return $response;
    }

    private static function help(string $base): Response
    {
        return Response::text(<<<TEXT
            DigiCert / Sectigo API mock server

            Replace the production base URL with this one:

              https://www.digicert.com/services/v2          -> $base
              https://secure.trust-provider.com/products    -> $base

            Examples:

              POST $base/!AutoApplySSL
              POST $base/download/CollectSSL
              POST $base/order/certificate/ssl_basic
              GET  $base/order/certificate/{order_id}

            Open the admin page to see the request logs and control the orders:

              $base/admin

            TEXT);
    }
}
//== lib/Db.php ==
<?php
declare(strict_types=1);

namespace CertMock;

use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use Throwable;

/** SQLite への薄いラッパー。初回アクセス時にデータベースを作成する。 */
final class Db
{
    private const SCHEMA_VERSION = 1;

    public string $file;
    private PDO $pdo;

    private function __construct(string $file)
    {
        $this->file = $file;
        $this->pdo = new PDO('sqlite:' . $file, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 15, // 他のリクエストの書き込みを待つ秒数
            PDO::ATTR_STRINGIFY_FETCHES => true, // PHP のバージョンによる型の違いをなくす（all() を参照）
        ]);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('PRAGMA synchronous = NORMAL');
    }

    public static function open(): self
    {
        $dir = self::dataDir();
        $file = "$dir/mock.sqlite"; // 以前の版で作ったデータベースがあれば、そのまま使う
        if (!is_file($file)) {
            // .htaccess が効かない設定の Apache でも、.ht で始まるファイルは初期設定で公開されない
            $file = "$dir/.ht.mock.sqlite";
        }
        if (is_file($file) && !(is_readable($file) && is_writable($file))) {
            // 例えば php -S で作成したデータを、別のユーザーで動く Apache から使おうとした場合
            throw new RuntimeException("$file を読み書きできません。ファイルの所有者と PHP の実行ユーザーを合わせてください。");
        }
        $db = new self($file);
        if ((int) $db->value('PRAGMA user_version') < self::SCHEMA_VERSION) {
            $db->transaction(function () use ($db): void {
                // 同時アクセスで先に作成されていないか、ロックを取ってから確かめ直す
                if ((int) $db->value('PRAGMA user_version') < self::SCHEMA_VERSION) {
                    $db->pdo->exec((string) file_get_contents(__DIR__ . '/schema.sql'));
                    $db->pdo->exec('PRAGMA user_version = ' . self::SCHEMA_VERSION);
                }
            });
            @chmod($db->file, 0600);
        }
        return $db;
    }

    /**
     * 保存先。環境変数 MOCK_DATA_DIR > data/ > 一時ディレクトリの順に使う。
     */
    public static function dataDir(): string
    {
        $configured = (string) (getenv('MOCK_DATA_DIR') ?: ($_SERVER['MOCK_DATA_DIR'] ?? ''));
        if ($configured !== '') {
            if (!is_dir($configured)) {
                @mkdir($configured, 0700, true);
            }
            if (!is_dir($configured) || !is_writable($configured)) {
                throw new RuntimeException("MOCK_DATA_DIR に書き込めません: $configured");
            }
            return rtrim($configured, '/\\');
        }
        $default = CERTMOCK_DIR . '/data';
        if (!is_file("$default/.htaccess")) {
            self::prepare($default);
        }
        if (is_dir($default) && is_writable($default)) {
            return $default;
        }
        $fallback = self::fallbackDir();
        if (!is_dir($fallback)) {
            @mkdir($fallback, 0700);
        }
        clearstatcache();
        $ownedByOther = function_exists('posix_geteuid') && @fileowner($fallback) !== posix_geteuid();
        if (is_link($fallback) || $ownedByOther || !is_dir($fallback) || !is_writable($fallback)) {
            throw new RuntimeException("データを保存できません。Web サーバーの実行ユーザーが書き込める $default を用意してください。");
        }
        return $fallback;
    }

    /** data/ がなければ作る。公開ディレクトリの中にあるので、Web サーバーから中身を取得されないようにしておく。 */
    private static function prepare(string $dir): void
    {
        @mkdir($dir, 0700);
        if (@scandir($dir) === ['.', '..']) { // 利用者が用意した、空のディレクトリも含む
            @file_put_contents("$dir/.htaccess", "Require all denied\n");
            @file_put_contents("$dir/.gitignore", "*\n");
        }
    }

    /** data/ に書き込めないときに使う一時ディレクトリ。設置場所と実行ユーザーごとに分ける。 */
    private static function fallbackDir(): string
    {
        $user = function_exists('posix_geteuid') ? (string) posix_geteuid() : get_current_user();
        return sys_get_temp_dir() . '/certmock-' . substr(sha1(CERTMOCK_DIR . "\0" . $user), 0, 16);
    }

    public function isFallbackDir(): bool
    {
        return dirname($this->file) === self::fallbackDir();
    }

    /** @param array<int|string,mixed> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $type = PDO::PARAM_STR;
            if (is_int($value) || is_bool($value)) {
                $type = PDO::PARAM_INT;
                $value = (int) $value;
            } elseif ($value === null) {
                $type = PDO::PARAM_NULL;
            }
            $stmt->bindValue(is_int($key) ? $key + 1 : $key, $value, $type);
        }
        $stmt->execute();
        return $stmt;
    }

    /** @param array<int|string,mixed> $params @return array<string,mixed>|null */
    public function row(string $sql, array $params = []): ?array
    {
        return $this->all($sql, $params)[0] ?? null;
    }

    /**
     * INTEGER と宣言された列は int、それ以外は文字列（または null）で返す。
     * PDO が整数を int で返すのは PHP 8.1 以降だけなので、ここで揃える。
     *
     * @param array<int|string,mixed> $params
     * @return array<int,array<string,mixed>>
     */
    public function all(string $sql, array $params = []): array
    {
        $stmt = $this->run($sql, $params);
        $integers = [];
        for ($i = 0; $i < $stmt->columnCount(); $i++) {
            $column = $stmt->getColumnMeta($i);
            if ($column !== false && ($column['sqlite:decl_type'] ?? '') === 'INTEGER') {
                $integers[] = $column['name'];
            }
        }
        $rows = $stmt->fetchAll();
        foreach ($rows as $i => $row) {
            foreach ($integers as $name) {
                if ($row[$name] !== null) {
                    $rows[$i][$name] = (int) $row[$name];
                }
            }
        }
        return $rows;
    }

    /** 先頭の行の先頭の列。行がなければ null。 @param array<int|string,mixed> $params */
    public function value(string $sql, array $params = []): ?string
    {
        $value = $this->run($sql, $params)->fetchColumn();
        return $value === false || $value === null ? null : (string) $value;
    }

    /** @param array<string,mixed> $values */
    public function insert(string $table, array $values): int
    {
        $columns = array_keys($values);
        $this->run(
            "INSERT INTO $table (" . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')',
            $values
        );
        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string,mixed> $values */
    public function update(string $table, int $id, array $values): void
    {
        $sets = [];
        foreach (array_keys($values) as $column) {
            $sets[] = "$column = :$column";
        }
        $this->run("UPDATE $table SET " . implode(', ', $sets) . ' WHERE id = :id', $values + ['id' => $id]);
    }

    /**
     * 書き込みロックを取ってから実行する。例外が出たら変更をすべて取り消す。
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public function transaction(callable $fn)
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $result = $fn();
            $this->pdo->exec('COMMIT');
            return $result;
        } catch (Throwable $e) {
            try {
                $this->pdo->exec('ROLLBACK');
            } catch (Throwable $ignored) {
                // SQLite 側で取り消し済みの場合。元の例外を優先する
            }
            throw $e;
        }
    }

    /**
     * トランザクションの一部を実行する。例外が出たら、この部分の変更だけを取り消す。
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public function savepoint(callable $fn)
    {
        $this->pdo->exec('SAVEPOINT part');
        try {
            $result = $fn();
            $this->pdo->exec('RELEASE part');
            return $result;
        } catch (Throwable $e) {
            try {
                $this->pdo->exec('ROLLBACK TO part');
                $this->pdo->exec('RELEASE part');
            } catch (Throwable $ignored) {
                // SQLite 側でトランザクション全体が取り消された場合。元の例外を優先する
            }
            throw $e;
        }
    }

    /** 削除した分だけファイルを小さくする。ほかのリクエストの処理中などでできなければ、次に削除したときに任せる。 */
    public function vacuum(): void
    {
        try {
            $this->pdo->exec('VACUUM');
        } catch (PDOException $e) {
            error_log("certmock: {$e->getMessage()}");
        }
    }
}
//== lib/Digicert/Api.php ==
<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Http\Request;
use CertMock\Http\Response;
use CertMock\Services;
use CertMock\Util\Secrets;
use Throwable;

/** https://www.digicert.com/services/v2 のモック。 */
final class Api
{
    /**
     * [メソッド, パス, クラス, 処理, ログに残す操作名]。上から順に調べる。
     * パスの * は 1 階層に一致し、処理の引数になる。
     */
    private const ROUTES = [
        ['GET', 'order/certificate', OrderInfo::class, 'index', 'order.list'],
        ['GET', 'order/certificate/status-changes', OrderInfo::class, 'statusChanges', 'order.status_changes'],
        ['POST', 'order/certificate/*', Ordering::class, 'create', 'order.create'],
        ['GET', 'order/certificate/*', OrderInfo::class, 'show', 'order.info'],
        ['POST', 'order/certificate/*/reissue', Ordering::class, 'reissue', 'order.reissue'],
        ['GET', 'order/certificate/*/reissue', OrderInfo::class, 'reissues', 'order.reissue_list'],
        ['PUT', 'order/certificate/*/resend-emails', Validation::class, 'resendOrderEmails', 'order.resend_emails'],
        ['PUT', 'order/certificate/*/check-dcv', Validation::class, 'checkOrder', 'order.check_dcv'],
        ['PUT', 'order/certificate/*/dcv-method', Validation::class, 'changeOrderMethod', 'order.dcv_method'],
        ['PUT', 'order/certificate/*/dcv-random-value', Validation::class, 'orderRandomValue', 'order.dcv_random_value'],
        ['PUT', 'order/certificate/*/status', Requests::class, 'updateOrderStatus', 'order.status'],
        ['PUT', 'order/certificate/*/revoke', Requests::class, 'revokeOrder', 'order.revoke'],
        ['POST', 'order/certificate/*/csr', Ordering::class, 'updateCsr', 'order.csr'],
        ['GET', 'order/certificate/*/validation', OrderInfo::class, 'validation', 'order.validation'],

        ['GET', 'certificate/download/order/*', Certificates::class, 'downloadByOrder', 'certificate.download'],
        ['GET', 'certificate/download/order/*/format/*', Certificates::class, 'downloadByOrder', 'certificate.download'],
        ['GET', 'certificate/*/download/platform', Certificates::class, 'downloadForPlatform', 'certificate.download'],
        ['GET', 'certificate/*/download/platform/*', Certificates::class, 'downloadForPlatform', 'certificate.download'],
        ['GET', 'certificate/*/download/format/*', Certificates::class, 'downloadInFormat', 'certificate.download'],
        ['GET', 'certificate/*/chain', Certificates::class, 'chain', 'certificate.chain'],
        ['PUT', 'certificate/*/revoke', Requests::class, 'revokeCertificate', 'certificate.revoke'],

        ['GET', 'request', Requests::class, 'index', 'request.list'],
        ['GET', 'request/*', Requests::class, 'show', 'request.info'],
        ['PUT', 'request/*/status', Requests::class, 'updateStatus', 'request.status'],

        ['GET', 'organization', Organizations::class, 'index', 'organization.list'],
        ['POST', 'organization', Organizations::class, 'create', 'organization.create'],
        ['GET', 'organization/*', Organizations::class, 'show', 'organization.info'],
        ['GET', 'organization/*/validation', Organizations::class, 'validation', 'organization.validation'],
        ['POST', 'organization/*/validation', Organizations::class, 'submit', 'organization.submit'],

        ['GET', 'domain/*', Validation::class, 'domain', 'domain.info'],
        ['POST', 'domain/*/dcv/token', Validation::class, 'newDomainToken', 'domain.dcv_token'],
        ['PUT', 'domain/*/dcv/method', Validation::class, 'changeDomainMethod', 'domain.dcv_method'],
        ['PUT', 'domain/*/dcv/validate-token', Validation::class, 'checkDomain', 'domain.check_dcv'],
        ['GET', 'domain/*/dcv/emails', Validation::class, 'domainEmails', 'domain.emails'],
        ['PUT', 'domain/*/dcv/emails', Validation::class, 'resendDomainEmails', 'domain.resend_emails'],

        ['GET', 'product', Catalog::class, 'index', 'product.list'],
        ['GET', 'product/*', Catalog::class, 'show', 'product.info'],
    ];

    private Services $app;

    public function __construct(Services $app)
    {
        $this->app = $app;
    }

    public function handle(Request $request): Response
    {
        try {
            $key = $request->header('X-DC-DEVKEY');
            $this->app->operation->actorName = Secrets::mask($key);
            [$class, $method, $arguments] = $this->route($request);
            $this->authenticate($key);
            return $this->app->db->transaction(function () use ($request, $class, $method, $arguments): Response {
                return (new $class($this->app, $request, $this->app->operation->actorName))->$method(...$arguments);
            });
        } catch (ApiError $e) {
            $this->app->operation->result = $e->errors[0]['code'];
            return Response::json(['errors' => $e->errors], $e->status);
        } catch (Throwable $e) {
            error_log("certmock: $e");
            $this->app->operation->result = 'exception';
            $message = "Mock server error: {$e->getMessage()}";
            return Response::json(['errors' => [['code' => 'internal_server_error', 'message' => $message]]], 500);
        }
    }

    /** @return array{0:string, 1:string, 2:array<int,string>} [クラス, 処理, 引数] */
    private function route(Request $request): array
    {
        $segments = explode('/', trim($request->path, '/'));
        foreach (self::ROUTES as [$method, $pattern, $class, $handler, $action]) {
            $expected = explode('/', $pattern);
            if ($method !== $request->method || count($expected) !== count($segments)) {
                continue;
            }
            $arguments = [];
            foreach ($expected as $i => $segment) {
                if ($segment === '*') {
                    $arguments[] = $segments[$i];
                } elseif ($segment !== $segments[$i]) {
                    continue 2;
                }
            }
            $this->app->operation->action = $action;
            return [$class, $handler, $arguments];
        }
        throw ApiError::notFound('route');
    }

    private function authenticate(string $key): void
    {
        $hash = $this->app->settings->get('digicert_api_key_hash');
        if ($key === '' || ($hash !== '' && !Secrets::verify($key, $hash))) {
            throw new ApiError(401, 'access_denied|invalid_api_key', 'The API key is missing or invalid.');
        }
    }
}
//== lib/Digicert/ApiError.php ==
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
//== lib/Digicert/Approvals.php ==
<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Services;

/**
 * 承認リクエスト。CertCentral の管理者による承認と却下に当たり、API と管理画面の両方から使う。
 */
final class Approvals
{
    private const LABELS = ['new_request' => '新規注文', 'reissue' => '再発行', 'revoke' => '失効'];

    private Services $app;

    public function __construct(Services $app)
    {
        $this->app = $app;
    }

    /**
     * リクエストを登録する。
     *
     * @param int|null $certificateId null なら注文全体（失効のみ）
     * @param bool $approved 登録と同時に承認済みにする（自動承認）
     */
    public function open(
        string $type,
        int $orderId,
        ?int $certificateId,
        bool $approved,
        string $comments = '',
        string $revocationReason = ''
    ): int {
        $id = $this->app->db->insert('requests', [
            'order_id' => $orderId,
            'certificate_id' => $certificateId,
            'type' => $type,
            'status' => $approved ? 'approved' : 'pending',
            'revocation_reason' => $revocationReason,
            'comments' => $comments,
            'created_at' => time(),
            'processed_at' => $approved ? time() : null,
        ]);
        $label = self::LABELS[$type];
        $this->app->orders->audit(
            'request.create',
            $approved ? "{$label}のリクエストを自動承認しました" : "{$label}のリクエストが承認待ちになりました",
            $orderId,
            $certificateId,
            ['request_id' => $id]
        );
        return $id;
    }

    public function approve(int $requestId, string $comment = ''): void
    {
        $request = $this->pending($requestId);
        $this->finish($request, 'approved', $comment);
        if ($request['type'] === 'revoke') {
            $this->revoke($request['order_id'], $request['certificate_id'], $request['revocation_reason']);
        } else {
            $this->proceed($request['certificate_id']);
        }
    }

    public function reject(int $requestId, string $comment = ''): void
    {
        $request = $this->pending($requestId);
        $this->finish($request, 'rejected', $comment);
        if ($request['type'] !== 'revoke') {
            $this->app->orders->close($request['certificate_id'], 'rejected', $comment);
        }
    }

    /** 承認が済んだ証明書を審査に進める。事前認証済みとみなせるなら、そのまま発行する。 */
    public function proceed(int $certificateId): void
    {
        $this->app->orders->startValidation($certificateId);
        $certificate = $this->app->orders->certificate($certificateId);
        $order = $this->app->orders->find($certificate['order_id']);
        $isPrevalidated = $order['validation'] === 'dv'
            ? !empty($certificate['params']['use_auth_key'])
            : $this->app->settings->enabled('digicert_prevalidated');
        if ($isPrevalidated) {
            $this->app->orders->issue($certificateId);
        }
    }

    /** @param int|null $certificateId null なら注文全体 */
    public function revoke(int $orderId, ?int $certificateId, string $reason): void
    {
        if ($certificateId === null) {
            $this->app->orders->revokeAll($orderId, $reason);
        } elseif ($this->app->orders->certificate($certificateId)['status'] === 'issued') {
            // 証明書だけを失効した場合、注文は有効なままで再発行できる
            $this->app->orders->revoke($certificateId, $reason);
        }
    }

    /** @return array<string,mixed> */
    private function pending(int $requestId): array
    {
        $request = $this->app->db->row('SELECT * FROM requests WHERE id = ?', [$requestId]);
        if ($request === null) {
            throw ApiError::notFound('request');
        }
        if ($request['status'] !== 'pending') {
            throw new ApiError(400, 'invalid_value:status', "The request has already been {$request['status']}.");
        }
        return $request;
    }

    /** @param array<string,mixed> $request */
    private function finish(array $request, string $status, string $comment): void
    {
        $this->app->db->update('requests', $request['id'], [
            'status' => $status, 'processor_comment' => $comment, 'processed_at' => time(),
        ]);
        $this->app->orders->audit(
            $status === 'approved' ? 'request.approve' : 'request.reject',
            self::LABELS[$request['type']] . 'のリクエストを' . ($status === 'approved' ? '承認しました' : '却下しました'),
            $request['order_id'],
            $request['certificate_id'],
            ['request_id' => $request['id']] + ($comment !== '' ? ['comment' => $comment] : [])
        );
    }
}
//== lib/Digicert/Catalog.php ==
<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Http\Response;

/** 製品の参照。 */
final class Catalog extends Handler
{
    public function index(): Response
    {
        return Response::json(['products' => array_map([self::class, 'summary'], Products::ids())]);
    }

    public function show(string $id): Response
    {
        $product = Products::find($id);
        if ($product === null) {
            throw ApiError::notFound('product');
        }
        $details = self::summary($id);
        unset($details['allowed_container_ids']);
        return Response::json($details + [
            'validation_type' => strtoupper($product['validation']),
            'duplicates_allowed' => $product['validation'] !== 'dv',
            'max_multi_year_order_validity_years' => 3,
            'additional_dns_names_allowed' => $product['kind'] !== 'single',
            'increased_compatibility_allowed' => true,
            'custom_expiration_date_allowed' => true,
            'custom_order_expiration_date_allowed' => true,
            'allow_auto_renew' => true,
            'allow_auto_reissue' => true,
            'allowed_wildcards' => $product['validation'] !== 'ev' && in_array($product['kind'], ['flex', 'wildcard'], true),
            'server_platforms' => Formats::platforms(),
            'license_agreement' => 'https://www.digicert.com/master-services-agreement',
        ]);
    }

    /** @return array<string,mixed> */
    private static function summary(string $id): array
    {
        $product = Products::find($id);
        return [
            'group_name' => $product['group'],
            'name_id' => $id,
            'name' => $product['name'],
            'type' => $product['type'],
            'allowed_container_ids' => [self::CONTAINER['id']],
            'allowed_validity_years' => [1],
            'allowed_order_validity_years' => [1, 2, 3],
            'signature_hash_types' => [
                'allowed_hash_types' => [
                    ['id' => 'sha256', 'name' => 'SHA-256'],
                    ['id' => 'sha384', 'name' => 'SHA-384'],
                    ['id' => 'sha512', 'name' => 'SHA-512'],
                ],
                'default_hash_type_id' => 'sha256',
            ],
            'csr_required' => true,
        ];
    }
}
//== lib/Digicert/Certificates.php ==
<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Http\Response;
use CertMock\Orders;

/** 発行済みの証明書のダウンロード。 */
final class Certificates extends Handler
{
    public function chain(string $id): Response
    {
        return Response::json(['intermediates' => $this->chainOf($this->issued($this->find($id)))]);
    }

    /** 注文時に指定されたサーバー種別（または指定された種別）に合う形式で返す。 */
    public function downloadForPlatform(string $id, string $platform = ''): Response
    {
        $certificate = $this->issued($this->find($id));
        $format = Formats::ofPlatform($platform === '' ? $certificate['params']['server_platform'] : (int) $platform);
        if ($format === null) {
            throw ApiError::notFound('platform');
        }
        return $this->download($certificate, $format);
    }

    public function downloadInFormat(string $id, string $format): Response
    {
        return $this->download($this->issued($this->find($id)), $format);
    }

    /** 注文 ID で指定する。形式を省略したら、注文時のサーバー種別に合わせる。 */
    public function downloadByOrder(string $orderId, string $format = ''): Response
    {
        $order = $this->order($orderId);
        $certificate = $this->issued($this->orders->certificate((int) $order['certificate_id']));
        return $this->download($certificate, $format !== ''
            ? $format
            : (string) Formats::ofPlatform($certificate['params']['server_platform']));
    }

    /**
     * 証明書を ID またはシリアル番号で探す。
     *
     * @return array<string,mixed>
     */
    public function find(string $identifier): array
    {
        $certificate = $this->orders->certificate(self::id($identifier));
        if ($certificate === null) {
            $serial = strtoupper(str_replace(':', '', $identifier));
            $certificate = Orders::decode($this->app->db->row('SELECT * FROM certificates WHERE serial = ?', [$serial]));
        }
        if ($certificate === null || $this->orders->find($certificate['order_id'])['provider'] !== 'digicert') {
            throw ApiError::notFound('certificate');
        }
        $this->app->operation->orderId = $certificate['order_id'];
        return $certificate;
    }

    /**
     * サーバー証明書、中間、ルートの順に並べたもの。改行は CRLF。
     *
     * @param array<string,mixed> $certificate
     * @return array<int,array{subject_common_name:string, pem:string}>
     */
    public function chainOf(array $certificate): array
    {
        $chain = $this->app->ca->chain($certificate['issuer']);
        array_unshift($chain, ['name' => $certificate['common_name'], 'pem' => $certificate['pem']]);
        return array_map(static fn (array $item): array => [
            'subject_common_name' => $item['name'],
            'pem' => str_replace("\n", "\r\n", $item['pem']),
        ], $chain);
    }

    /**
     * 失効した証明書も取得できる。
     *
     * @param array<string,mixed> $certificate
     * @return array<string,mixed>
     */
    private function issued(array $certificate): array
    {
        if ($certificate['pem'] === null) {
            throw new ApiError(404, 'not_found|certificate', 'The certificate has not been issued yet.');
        }
        return $certificate;
    }

    /** @param array<string,mixed> $certificate */
    private function download(array $certificate, string $format): Response
    {
        $chain = $this->app->ca->chain($certificate['issuer']);
        return Formats::render($format, $certificate['common_name'], $certificate['pem'], $chain);
    }
}
//== lib/Digicert/Formats.php ==
<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Http\Response;
use CertMock\Pki\CertificateAuthority;
use CertMock\Pki\Der;
use CertMock\Util\Zip;

/**
 * 証明書のダウンロード形式と、サーバー種別ごとの既定の形式。
 * どの形式も、中身は PEM でエンコードされている。
 */
final class Formats
{
    private const ZIP = 'application/zip';
    private const PKCS7 = 'application/x-pkcs7-certificates';
    private const PEM = 'application/x-pem-file';

    /** 形式 => [Content-Type, 証明書ファイルの拡張子, ルートを含むか, 中間を含むか] */
    private const FORMATS = [
        'default' => [self::ZIP, 'crt', true, true],
        'default_pem' => [self::ZIP, 'crt', true, true],
        'default_cer' => [self::ZIP, 'cer', true, true],
        'apache' => [self::ZIP, 'crt', false, true],
        'cer' => [self::PKCS7, 'cer', true, true],
        'p7b' => [self::PKCS7, 'p7b', true, true],
        'pem_all' => [self::PEM, 'pem', true, true],
        'pem_noroot' => [self::PEM, 'pem', false, true],
        'pem_nointermediate' => [self::PEM, 'pem', false, false],
    ];

    /** server_platform.id => [名称, 形式] */
    private const PLATFORMS = [
        -1 => ['OTHER', 'default'],
        2 => ['Apache', 'apache'],
        7 => ['IBM HTTP Server', 'default_cer'],
        9 => ['Netscape iPlanet', 'default'],
        10 => ['Java Web Server (Javasoft / Sun)', 'p7b'],
        11 => ['Lotus Domino', 'default'],
        13 => ['Microsoft IIS 1.x to 4.x', 'default'],
        14 => ['Microsoft IIS 5 or 6', 'cer'],
        15 => ['Netscape Enterprise Server', 'default'],
        17 => ['Novell NetWare', 'cer'],
        18 => ['Oracle', 'default'],
        24 => ['Tomcat', 'p7b'],
        26 => ['WebStar', 'default'],
        28 => ['Zeus Web Server', 'default'],
        29 => ['Bea Weblogic 7 and older', 'pem_all'],
        30 => ['Cisco', 'default'],
        31 => ['F5 Big-IP', 'apache'],
        32 => ['F5 FirePass', 'apache'],
        33 => ['Juniper', 'default'],
        34 => ['Qmail', 'pem_all'],
        35 => ['SunOne', 'default'],
        36 => ['Microsoft Exchange Server 2007', 'cer'],
        37 => ['Microsoft Live Communications Server 2005', 'cer'],
        38 => ['Microsoft Office Communications Server 2007', 'cer'],
        39 => ['Citrix (Other)', 'pem_noroot'],
        40 => ['Microsoft IIS 7', 'cer'],
        41 => ['Barracuda', 'default'],
        42 => ['BEA Weblogic 8 & 9', 'p7b'],
        43 => ['cPanel', 'apache'],
        44 => ['Lighttpd', 'apache'],
        45 => ['nginx', 'pem_noroot'],
        46 => ['Citrix Access Essentials', 'default'],
        47 => ['Microsoft Exchange Server 2003', 'cer'],
        48 => ['Microsoft Exchange Server 2010', 'cer'],
        49 => ['Mac OS X Server', 'apache'],
        50 => ['Citrix Access Gateway 4.x', 'pem_noroot'],
        58 => ['Citrix Access Gateway 5.x and higher', 'apache'],
        59 => ['Microsoft Lync Server 2010', 'cer'],
        60 => ['Microsoft OCS R2', 'p7b'],
        62 => ['Microsoft Small Business Server 2008 & 2011', 'default'],
        65 => ['Novell iChain', 'default'],
        66 => ['Microsoft Forefront Unified Access Gateway', 'cer'],
        67 => ['Microsoft IIS 8', 'cer'],
        68 => ['Microsoft Exchange Server 2013', 'cer'],
        69 => ['Microsoft Lync Server 2013', 'cer'],
        70 => ['Microsoft IIS 10', 'cer'],
        71 => ['Microsoft Exchange Server 2016', 'cer'],
        72 => ['Microsoft', 'p7b'],
    ];

    public static function isPlatform(int $id): bool
    {
        return isset(self::PLATFORMS[$id]);
    }

    /** server_platform.id の既定の形式。存在しない ID なら null。 */
    public static function ofPlatform(int $id): ?string
    {
        return self::PLATFORMS[$id][1] ?? null;
    }

    /** @return array<string,mixed> 注文情報に含める server_platform */
    public static function platform(int $id): array
    {
        [$name, $format] = self::PLATFORMS[$id];
        return [
            'id' => $id,
            'name' => $name,
            'install_url' => 'http://www.digicert.com/SSL-certificate-installation.htm',
            'csr_url' => 'http://www.digicert.com/csr-creation.htm',
            'best_format' => $format,
        ];
    }

    /** @return array<int,array<string,mixed>> 製品情報に含める server_platforms */
    public static function platforms(): array
    {
        return array_map([self::class, 'platform'], array_keys(self::PLATFORMS));
    }

    /**
     * @param string $format FORMATS のキー
     * @param string $name 証明書のドメイン名
     * @param string $certificate サーバー証明書（PEM）
     * @param array<int,array{name:string, pem:string}> $chain 中間、ルートの順
     */
    public static function render(string $format, string $name, string $certificate, array $chain): Response
    {
        if (!isset(self::FORMATS[$format])) {
            throw ApiError::notFound('format');
        }
        [$type, $extension, $withRoot, $withIntermediate] = self::FORMATS[$format];
        $file = str_replace(['*', '.', ':'], ['star', '_', '_'], $name);
        $files = ["$file.$extension" => $certificate];
        if ($withIntermediate) {
            $files["DigiCertCA.$extension"] = $chain[0]['pem'];
        }
        if ($withRoot) {
            $files["TrustedRoot.$extension"] = $chain[1]['pem'];
        }
        if ($type === self::ZIP) {
            $extension = 'zip';
            $body = Zip::build($files);
        } elseif ($type === self::PKCS7) {
            $body = Der::toPem(CertificateAuthority::pkcs7(array_values($files)), 'PKCS7');
        } else {
            $body = implode('', $files);
        }
        return new Response(200, $body, [
            'Content-Type' => $type,
            'Content-Disposition' => "attachment; filename=\"$file.$extension\"",
        ]);
    }
}
//== lib/Digicert/Handler.php ==
<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Http\Request;
use CertMock\Http\Response;
use CertMock\Orders;
use CertMock\Services;
use CertMock\Util\Names;

/** 各エンドポイントの処理に共通する部分。 */
abstract class Handler
{
    /** すべてのリクエストは、この架空のユーザーが行ったものとして応答する */
    protected const USER = [
        'id' => 1001, 'first_name' => 'Mock', 'last_name' => 'User', 'email' => 'mock.user@example.com',
    ];
    protected const USER_DETAILS = self::USER + ['job_title' => 'Tester', 'telephone' => '555-555-0100'];
    protected const CONTAINER = ['id' => 1, 'name' => 'Mock Container', 'is_active' => true];

    protected const HTTP_METHODS = ['http-token', 'http-token-dynamic'];
    /** persistent-txt と ACME の方法（dns-01、http-01）には対応していない */
    private const DCV_METHODS = [
        'email', 'dns-txt-token', 'dns-cname-token', 'http-token', 'http-token-dynamic', 'http-dynamic', 'token-based',
    ];

    protected const DAY = 86400;

    protected Services $app;
    protected Orders $orders;
    protected Request $request;
    /** 伏せ字にした API キー */
    protected string $account;

    public function __construct(Services $app, Request $request, string $account)
    {
        $this->app = $app;
        $this->orders = $app->orders;
        $this->request = $request;
        $this->account = $account;
    }

    /** URL に書かれた ID。数字でなければ、存在しない ID として扱う。 */
    protected static function id(string $value): int
    {
        return preg_match('/^\d{1,18}$/D', $value) === 1 ? (int) $value : 0;
    }

    /**
     * 注文を ID で探す。主たる証明書の拇印とシリアル番号でも指定できる。
     *
     * @return array<string,mixed>
     */
    protected function order(string $identifier): array
    {
        $order = $this->orders->find(self::id($identifier));
        if ($order === null) {
            $order = Orders::decode($this->app->db->row(
                "SELECT orders.* FROM orders JOIN certificates ON certificates.id = orders.certificate_id
                 WHERE ? IN (certificates.thumbprint, certificates.serial)",
                [strtoupper($identifier)]
            ));
        }
        if ($order === null || $order['provider'] !== 'digicert') {
            throw ApiError::notFound('order');
        }
        $this->app->operation->orderId = $order['id'];
        return $order;
    }

    /**
     * 審査中（承認済み・未発行）の証明書。
     *
     * @param array<string,mixed> $order
     * @return array<string,mixed>
     */
    protected function pendingCertificate(array $order): array
    {
        $certificate = $this->orders->latestCertificate($order['id']);
        if ($certificate['status'] !== 'pending') {
            throw new ApiError(400, 'order_not_pending', 'The order is not pending validation.');
        }
        return $certificate;
    }

    /**
     * dcv_method を読む。
     *
     * @param array<int,string> $names 対象のドメイン名
     * @param string $default 空なら省略できない
     */
    protected static function dcvMethod(Input $input, string $validation, array $names, string $default = ''): string
    {
        $method = $input->choice('dcv_method', self::DCV_METHODS, $default, $default === '');
        if ($method === 'http-dynamic') {
            $method = 'http-token-dynamic'; // 同じ方法の別名
        }
        if ($validation === 'dv' && $method === 'http-token-dynamic') {
            $input->invalid('dcv_method', 'http-token-dynamic is not supported for DV certificates.');
        }
        if (in_array($method, self::HTTP_METHODS, true) && array_filter($names, [Names::class, 'isWildcard']) !== []) {
            $input->fail(
                'invalid_wildcard_dcv_method',
                'File-based DCV methods cannot be used to validate wildcard domain names.'
            );
        }
        return $method;
    }

    /** @return array{token:string, token_expires_at:int} 注文内の全ドメインに共通の乱数（有効期限は 30 日） */
    protected static function randomValue(): array
    {
        $token = '';
        for ($i = 0; $i < 32; $i++) {
            $token .= base_convert((string) random_int(0, 35), 10, 36);
        }
        return ['token' => $token, 'token_expires_at' => time() + 30 * self::DAY];
    }

    /**
     * dcv_token オブジェクト。
     *
     * @param array<string,mixed> $dcv
     * @return array<string,string>
     */
    protected static function token(array $dcv): array
    {
        $token = [
            'token' => $dcv['token'],
            'status' => $dcv['status'] === 'approved' ? 'active' : 'pending',
            'expiration_date' => self::iso($dcv['token_expires_at']),
        ];
        if ($dcv['method'] === 'dns-cname-token') {
            $token['verification_value'] = 'dcv.digicert.com';
        } elseif (in_array($dcv['method'], self::HTTP_METHODS, true)) {
            $token['http_token_url'] = self::httpTokenUrl($dcv);
        }
        return $token;
    }

    /** 乱数を書いたファイルを置く URL @param array<string,mixed> $dcv */
    public static function httpTokenUrl(array $dcv): string
    {
        // dynamic ではファイル名も注文ごとに変わる
        $file = $dcv['method'] === 'http-token-dynamic' ? substr(sha1($dcv['token']), 0, 16) : 'fileauth';
        return "http://{$dcv['dns_name']}/.well-known/pki-validation/$file.txt";
    }

    protected static function iso(int $time): string
    {
        return gmdate('Y-m-d\TH:i:s+00:00', $time);
    }

    protected static function noContent(): Response
    {
        return new Response(204);
    }

    /**
     * 一覧に limit と offset を適用する。
     *
     * @param array<int,mixed> $items
     * @return array{0:array<int,mixed>, 1:array{total:int, limit:int, offset:int}}
     */
    protected function paginate(array $items, int $max): array
    {
        $limit = (int) ($this->request->query['limit'] ?? 0);
        $limit = $limit > 0 ? min($limit, $max) : 1000;
        $offset = max(0, (int) ($this->request->query['offset'] ?? 0));
        return [
            array_slice($items, $offset, $limit),
            ['total' => count($items), 'limit' => $limit, 'offset' => $offset],
        ];
    }
}
//== lib/Digicert/Input.php ==
<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use ArrayObject;
use CertMock\Http\Request;

/**
 * JSON の本文を、型を確かめながら読む。
 * 複数の間違いを一度に報告できるよう、見つけた問題は溜めておき check() でまとめて投げる。
 */
final class Input
{
    /** @var array<string,mixed> */
    private array $values;
    /** 親オブジェクトからのパス。例: "certificate." */
    private string $path;
    /** @var ArrayObject<int,array{code:string, message:string}> 入れ子のオブジェクトと共有する */
    private ArrayObject $errors;

    /** @param array<string,mixed> $values */
    private function __construct(array $values, string $path, ArrayObject $errors)
    {
        $this->values = $values;
        $this->path = $path;
        $this->errors = $errors;
    }

    /** @param bool $required false なら本文を省略できる */
    public static function fromRequest(Request $request, bool $required = true): self
    {
        if (trim($request->body) === '') {
            if ($required) {
                throw new ApiError(400, 'missing_request_data', 'No body was sent with the request.');
            }
            return new self([], '', new ArrayObject());
        }
        if (stripos($request->contentType, 'xml') !== false) {
            throw new ApiError(400, 'bad_request_format', 'This mock server supports JSON only.');
        }
        $values = json_decode($request->body, true);
        if (!is_array($values)) {
            throw new ApiError(400, 'bad_request_format', 'The request body is not a valid JSON object.');
        }
        return new self($values, '', new ArrayObject());
    }

    public function has(string $name): bool
    {
        return isset($this->values[$name]) && $this->values[$name] !== '';
    }

    public function string(string $name, bool $required = false, int $max = 255): string
    {
        $value = $this->scalar($name, $required);
        if (self::length($value) > $max) {
            $this->invalid($name, "The value is too long (maximum is $max characters).");
        }
        return $value;
    }

    public function email(string $name, bool $required = false): string
    {
        $value = $this->string($name, $required);
        if ($value !== '' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            $this->fail('email_not_valid_email_format', "The email address $value is not valid.");
        }
        return $value;
    }

    /** 数値を表す文字列も受け付ける。 */
    public function int(string $name, bool $required = false): ?int
    {
        $value = $this->scalar($name, $required);
        if ($value === '') {
            return null;
        }
        if (!preg_match('/^-?\d{1,18}$/D', $value)) {
            $this->invalid($name, 'The value must be an integer.');
            return null;
        }
        return (int) $value;
    }

    /** true / false のほか、1 / 0 も受け付ける。 */
    public function bool(string $name): bool
    {
        $value = $this->scalar($name, false);
        if (!in_array(strtolower($value), ['', '0', '1', 'true', 'false'], true)) {
            $this->invalid($name, 'The value must be a boolean.');
        }
        return in_array(strtolower($value), ['1', 'true'], true);
    }

    /** @param array<int,string> $allowed */
    public function choice(string $name, array $allowed, string $default = '', bool $required = false): string
    {
        $value = $this->scalar($name, $required);
        if ($value === '') {
            return $default;
        }
        if (!in_array($value, $allowed, true)) {
            $this->invalid($name, 'Allowed values: ' . implode(', ', $allowed));
        }
        return $value;
    }

    /** YYYY-MM-DD を、その日の始まり（UTC）のタイムスタンプにする。 */
    public function date(string $name): ?int
    {
        $value = $this->scalar($name, false);
        if ($value === '') {
            return null;
        }
        $time = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            ? strtotime("$value 00:00:00 UTC")
            : false;
        if ($time === false) {
            $this->invalid($name, 'The value must be a date in the YYYY-MM-DD format.');
            return null;
        }
        return $time;
    }

    /** @return array<int,string> */
    public function strings(string $name): array
    {
        $values = $this->values[$name] ?? [];
        if (!is_array($values) || $values !== array_filter($values, 'is_string')) {
            $this->invalid($name, 'The value must be an array of strings.');
            return [];
        }
        return array_values(array_filter(array_map('trim', $values), 'strlen'));
    }

    /** 入れ子のオブジェクト。なければ空のオブジェクト。 */
    public function object(string $name, bool $required = false): self
    {
        $value = $this->values[$name] ?? null;
        if ($value === null && $required) {
            $this->missing($name);
        }
        if ($value !== null && !is_array($value)) {
            $this->invalid($name, 'The value must be an object.');
            $value = null;
        }
        return new self($value ?? [], "$this->path$name.", $this->errors);
    }

    /** @return array<int,self> */
    public function objects(string $name): array
    {
        $objects = [];
        $values = $this->values[$name] ?? [];
        foreach (is_array($values) ? array_values($values) : [$values] as $i => $value) {
            if (!is_array($value)) {
                $this->invalid($name, 'The value must be an array of objects.');
                return [];
            }
            $objects[] = new self($value, "$this->path{$name}[$i].", $this->errors);
        }
        return $objects;
    }

    /** 文字数（mbstring がなくても動くように正規表現で数える） */
    public static function length(string $value): int
    {
        return (int) preg_match_all('/./su', $value);
    }

    public function missing(string $name): void
    {
        $this->fail("required_param:$this->path$name", "The $this->path$name parameter is required.");
    }

    public function invalid(string $name, string $message): void
    {
        $this->fail("invalid_value:$this->path$name", $message);
    }

    public function fail(string $code, string $message): void
    {
        $this->errors->append(['code' => $code, 'message' => $message]);
    }

    /** ここまでに見つかった問題があれば投げる。 */
    public function check(): void
    {
        if (count($this->errors) > 0) {
            throw ApiError::many($this->errors->getArrayCopy());
        }
    }

    private function scalar(string $name, bool $required): string
    {
        $value = $this->values[$name] ?? '';
        if (is_bool($value)) {
            $value = $value ? '1' : '0';
        }
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            $this->invalid($name, 'The value has an invalid type.');
            return '';
        }
        $value = trim((string) $value);
        if ($value === '' && $required) {
            $this->missing($name);
        }
        return $value;
    }
}
//== lib/Digicert/OrderInfo.php ==
<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Http\Response;
use CertMock\Orders;
use CertMock\Pki\CertificateAuthority;
use CertMock\Util\Names;

/** 注文の参照。 */
final class OrderInfo extends Handler
{
    /** status-changes で一度に調べられる期間 */
    private const MAX_SECONDS = 7 * self::DAY;

    public function show(string $orderId): Response
    {
        return Response::json($this->details($this->order($orderId)));
    }

    /** 注文が増えても待たされないよう、絞り込みと並べ替えを先に済ませ、詳細は応答に載せる分だけを調べる。 */
    public function index(): Response
    {
        $rows = $this->app->db->all(
            "SELECT orders.*, certificates.common_name, certificates.dns_names
             FROM orders JOIN certificates ON certificates.id = orders.certificate_id
             WHERE orders.provider = 'digicert' ORDER BY orders.id"
        );
        $orders = array_values(array_filter(array_map([Orders::class, 'decode'], $rows), [$this, 'matchesFilters']));
        $sort = $this->request->query['sort'] ?? '';
        $key = is_string($sort) ? ltrim($sort, '-') : '';
        $column = ['id' => 'id', 'date_created' => 'created_at', 'status' => 'status'][$key] ?? null;
        if ($column !== null) {
            usort($orders, static fn (array $a, array $b): int => [$a[$column], $a['id']] <=> [$b[$column], $b['id']]);
            $orders = $sort === $key ? $orders : array_reverse($orders);
        }
        [$orders, $page] = $this->paginate($orders, 5000);
        $renewed = array_column($this->app->db->all(
            "SELECT renewal_of FROM orders WHERE renewal_of IS NOT NULL AND status NOT IN ('rejected', 'canceled')"
        ), 'renewal_of');
        $renewed = array_fill_keys($renewed, true);
        return Response::json([
            'orders' => array_map(fn (array $order): array => $this->listItem($order, isset($renewed[$order['id']])), $orders),
            'page' => $page,
        ]);
    }

    /** 指定した期間に状態が変わった注文。 */
    public function statusChanges(): Response
    {
        $query = $this->request->query;
        $range = $this->filters()['status_last_updated'] ?? '';
        if ($range !== '') {
            // 本物は MDT、モックは UTC として解釈する
            [$start, $end] = array_pad(explode('...', $range, 2), 2, '');
            $from = strtotime(trim($start) . ' UTC');
            $to = $end === '' ? time() : strtotime(trim($end) . (strlen(trim($end)) <= 10 ? ' 23:59:59 UTC' : ' UTC'));
            if ($from === false || $to === false) {
                throw new ApiError(400, 'invalid_value:status_last_updated', 'Use the format yyyy-MM-dd...yyyy-MM-dd.');
            }
        } elseif (isset($query['minutes']) || isset($query['seconds'])) {
            $to = time();
            $from = $to - 60 * (int) ($query['minutes'] ?? 0) - (int) ($query['seconds'] ?? 0);
        } else {
            throw new ApiError(400, 'required_param:minutes', 'Specify minutes, seconds or filters[status_last_updated].');
        }
        if ($to - $from > self::MAX_SECONDS) {
            throw new ApiError(400, 'time_frame_too_long');
        }
        $rows = $this->app->db->all(
            "SELECT id AS order_id, certificate_id, status FROM orders
             WHERE provider = 'digicert' AND status_changed_at BETWEEN ? AND ? ORDER BY status_changed_at DESC, id DESC",
            [$from, $to]
        );
        return Response::json($rows === [] ? new \stdClass() : ['orders' => $rows]);
    }

    public function reissues(string $orderId): Response
    {
        $order = $this->order($orderId);
        $list = [];
        foreach (array_reverse($this->orders->certificates($order['id'])) as $certificate) {
            if ($certificate['kind'] !== 'reissue') {
                continue;
            }
            $statuses = ['needs_approval' => 'pending', 'canceled' => 'rejected'];
            $item = ['id' => $certificate['id']];
            if ($certificate['pem'] !== null) {
                $item['thumbprint'] = $certificate['thumbprint'];
                $item['serial_number'] = strtolower($certificate['serial']);
            }
            $item['common_name'] = $certificate['common_name'];
            $item['dns_names'] = $certificate['dns_names'];
            $item['status'] = $statuses[$certificate['status']] ?? $certificate['status'];
            $item['date_created'] = self::iso($certificate['created_at']);
            if ($certificate['pem'] !== null) {
                $item['date_issued'] = self::iso($certificate['issued_at']);
                $item['valid_till'] = gmdate('Y-m-d', $certificate['valid_till']);
                $item['days_remaining'] = self::daysRemaining($certificate);
            }
            $item += [
                'csr' => self::crlf($certificate['csr']),
                'key_size' => $certificate['key_size'],
                'archived' => 0,
                'user_id' => self::USER['id'],
                'email' => self::USER['email'],
                'firstname' => self::USER['first_name'],
                'lastname' => self::USER['last_name'],
            ];
            if ($certificate['pem'] !== null) {
                $item += self::purchase($order, $certificate);
            }
            $list[] = $item;
        }
        return Response::json(['certificates' => $list]);
    }

    /** 組織認証とドメイン認証の進み具合。 */
    public function validation(string $orderId): Response
    {
        $order = $this->order($orderId);
        $certificate = $this->orders->latestCertificate($order['id']);
        $isDv = $order['validation'] === 'dv';
        $result = [
            'order_id' => (string) $order['id'],
            'order_status' => $order['status'],
            'order_name_scope' => $order['params']['certificate_dcv_scope'],
            'order_dcv_method' => $certificate['params']['dcv_method'],
        ];
        if (!$isDv) {
            $organizations = new Organizations($this->app, $this->request, $this->account);
            $organization = $organizations->summary($order['organization_id']);
            $result['organization_id'] = (string) $organization['id'];
            $result['organization_name'] = $organization['name'];
            $result['organization_validations'] = [$this->organizationValidation($order, $organizations)];
        }
        foreach ($this->orders->dcv($certificate['id']) as $dcv) {
            $isApproved = $dcv['status'] === 'approved';
            $item = $isDv ? [] : ['domain_id' => (string) $dcv['domain_id']];
            $item['status'] = $isApproved ? 'approved' : 'unapproved';
            if ($isDv || ($this->request->query['include_risk_check'] ?? '') === 'true') {
                $item['risk_status'] = 'pass';
            }
            if (!$isApproved) {
                // OV と EV では、注文と異なる方法がドメインに設定されているときだけ method を返す
                $hasMethod = $isDv || $dcv['method'] !== $certificate['params']['dcv_method'];
                $item += ($hasMethod ? ['method' => $dcv['method']] : []) + ['name_scope' => $dcv['domain_name']];
            }
            $host = Names::withoutWildcard($dcv['dns_name']);
            $result['dns_name_validations'][] = $item + [
                'dns_names' => [$dcv['dns_name']],
                'base_domain' => Names::isIp($host) ? $host : Names::registeredDomain($host),
            ];
        }
        return Response::json($result);
    }

    /**
     * 注文情報（GET order/certificate/{order_id}）。リクエスト情報にも含まれる。
     *
     * @param array<string,mixed> $order
     * @return array<string,mixed>
     */
    public function details(array $order): array
    {
        $params = $order['params'];
        $product = Products::find($order['product']);
        $certificate = $this->orders->certificate((int) $order['certificate_id']);
        $renewedBy = $this->renewedBy($order['id']);
        $reissues = array_filter(
            $this->orders->certificates($order['id']),
            static fn (array $row): bool => $row['kind'] === 'reissue' && $row['issued_at'] !== null
        );

        $info = [
            'id' => $order['id'],
            'certificate' => $this->certificate($order, $certificate),
            'status' => $order['status'],
            'is_renewal' => $order['renewal_of'] !== null,
            'is_renewed' => $renewedBy !== null,
        ];
        if ($order['renewal_of'] !== null) {
            $info['renewed_order_id'] = $order['renewal_of'];
        }
        if ($renewedBy !== null) {
            $info['was_renewed_by_order_id'] = $renewedBy;
        }
        $info['date_created'] = self::iso($order['created_at']);
        if ($order['organization_id'] !== null) {
            $info['organization'] = (new Organizations($this->app, $this->request, $this->account))
                ->summary($order['organization_id']);
        }
        $info['validity_years'] = $params['order_validity']['years'] ?? (int) ceil($order['term_days'] / 366);
        $info['order_validity'] = $params['order_validity'];
        if ($order['term_start'] !== null) {
            $info['order_valid_from'] = gmdate('Y-m-d', $order['term_start']);
            $info['order_valid_till'] = gmdate('Y-m-d', $order['term_end']);
        }
        $info += [
            'disable_renewal_notifications' => $params['disable_renewal_notifications'],
            'auto_renew' => $params['auto_renew'],
            'auto_reissue' => $params['auto_reissue'],
            'container' => self::container($order),
            'product' => ['name_id' => $product['id'], 'name' => $product['name'], 'type' => $product['type']]
                + ($order['validation'] === 'dv' ? [] : [
                    'validation_type' => $order['validation'],
                    'validation_name' => Products::VALIDATIONS[$order['validation']][0],
                    'validation_description' => Products::VALIDATIONS[$order['validation']][1],
                ])
                + ['csr_required' => true],
        ];
        foreach (['organization_contact', 'technical_contact'] as $type) {
            if (isset($params[$type])) {
                $contact = $params[$type];
                unset($contact['id']);
                $info[$type] = $contact + ['name' => "{$contact['first_name']} {$contact['last_name']}"];
            }
        }
        $info['user'] = self::USER;
        $info['purchased_dns_names'] = (int) self::purchase($order, $certificate)['purchased_dns_names'];
        $requests = $this->requests($order['id']);
        if ($requests !== []) {
            $info['requests'] = $requests;
        }
        $info += [
            'receipt_id' => (int) self::purchase($order, $certificate)['receipt_id'],
            'allow_duplicates' => $order['validation'] !== 'dv',
            'duplicates_count' => 0,
            'reissues_count' => count($reissues),
            'price' => (float) $order['price'],
            'currency' => 'USD',
            'user_assignments' => [self::USER_DETAILS],
            'is_out_of_contract' => false,
            'payment_method' => $params['payment_method'],
            'product_name_id' => $order['product'],
            'disable_issuance_email' => false,
            'dcv_method' => $certificate['params']['dcv_method'],
        ];
        foreach (['custom_fields', 'additional_emails', 'custom_renewal_message'] as $name) {
            if (isset($params[$name])) {
                $info[$name] = $params[$name];
            }
        }
        if ($order['external_number'] !== null) {
            $info['alternative_order_id'] = $order['external_number'];
        }
        $info += [
            'server_licenses' => $params['server_licenses'] ?? 1,
            'is_guest_access_enabled' => $params['enable_guest_access'],
            'is_multi_year_plan' => '1',
            'has_pending_request' => in_array('pending', array_column($requests, 'status'), true),
        ];
        if ($order['validation'] === 'ev') {
            $info['order_approval_complete'] = $order['org_status'] === 'approved';
        }
        $info['approver'] = $certificate['status'] === 'needs_approval' ? new \stdClass() : self::USER;
        $isPending = in_array($order['status'], ['needs_approval', 'pending', 'reissue_pending'], true);
        if ($isPending && ($this->request->query['include_caa_status'] ?? '') === 'true') {
            $names = $this->orders->latestCertificate($order['id'])['dns_names'];
            $info['caa_status_message'] = array_fill_keys($names, 'CAA check is not called yet');
        }
        return $info;
    }

    /** @param array<string,mixed> $order @return array{id:int, name:string, is_active:bool} */
    public static function container(array $order): array
    {
        return ['id' => $order['params']['container_id'] ?? self::CONTAINER['id']] + self::CONTAINER;
    }

    /**
     * 未発行なら ID や有効期間などは含まれない。
     *
     * @param array<string,mixed> $order
     * @param array<string,mixed> $certificate
     * @return array<string,mixed>
     */
    private function certificate(array $order, array $certificate): array
    {
        $isIssued = $certificate['pem'] !== null;
        $result = $certificate['status'] === 'needs_approval' ? [] : ['id' => $certificate['id']];
        if ($isIssued) {
            $result['thumbprint'] = $certificate['thumbprint'];
            $result['serial_number'] = strtolower($certificate['serial']);
        }
        $result += [
            'common_name' => $certificate['common_name'],
            'dns_names' => $certificate['dns_names'],
            'date_created' => self::iso($order['created_at']),
        ];
        if ($isIssued) {
            $result += [
                'date_issued' => self::iso($certificate['issued_at']),
                'valid_from' => gmdate('Y-m-d', $certificate['valid_from']),
                'valid_till' => gmdate('Y-m-d', $certificate['valid_till']),
                'days_remaining' => self::daysRemaining($certificate),
            ];
        }
        if (isset($certificate['params']['cert_validity'])) {
            $result['cert_validity'] = $certificate['params']['cert_validity'];
        }
        $result['csr'] = self::crlf($certificate['csr']);
        if ($order['organization_id'] !== null) {
            $result['organization'] = ['id' => $order['organization_id']];
        }
        $platform = $certificate['params']['server_platform'];
        if ($order['validation'] !== 'dv' || $platform !== -1) {
            $result['server_platform'] = Formats::platform($platform);
        }
        $issuer = "digicert-{$order['validation']}";
        $result += [
            'signature_hash' => $certificate['signature_hash'],
            'key_size' => $certificate['key_size'],
            'ca_cert' => [
                'id' => strtoupper(substr(sha1($issuer), 0, 16)),
                'name' => CertificateAuthority::names()[$issuer],
            ],
        ];
        return $isIssued ? $result + ['user_id' => self::USER['id']] + self::purchase($order, $certificate) : $result;
    }

    /** @return array<int,array<string,mixed>> */
    private function requests(int $orderId): array
    {
        $rows = $this->app->db->all('SELECT * FROM requests WHERE order_id = ? ORDER BY id', [$orderId]);
        return array_map(static fn (array $row): array => [
            'id' => $row['id'],
            'date' => self::iso($row['created_at']),
            'type' => $row['type'],
            'status' => $row['status'],
        ] + ($row['comments'] !== '' ? ['comments' => $row['comments']] : []), $rows);
    }

    private function renewedBy(int $orderId): ?int
    {
        $id = $this->app->db->value(
            "SELECT id FROM orders WHERE renewal_of = ? AND status NOT IN ('rejected', 'canceled')",
            [$orderId]
        );
        return $id === null ? null : (int) $id;
    }

    /** @param array<string,mixed> $order @return array<string,mixed> */
    private function listItem(array $order, bool $isRenewed): array
    {
        $certificate = $this->orders->certificate((int) $order['certificate_id']);
        $product = Products::find($order['product']);
        $organization = $order['organization_id'] === null
            ? []
            : (new Organizations($this->app, $this->request, $this->account))->summary($order['organization_id']);
        $reissues = (int) $this->app->db->value(
            "SELECT COUNT(*) FROM certificates WHERE order_id = ? AND kind = 'reissue' AND issued_at IS NOT NULL",
            [$order['id']]
        );
        $isIssued = $certificate['pem'] !== null;
        return [
            'id' => $order['id'],
            'certificate' => [
                'id' => $certificate['id'],
                'common_name' => $certificate['common_name'],
                'dns_names' => $certificate['dns_names'],
            ] + ($isIssued ? [
                'valid_till' => gmdate('Y-m-d', $certificate['valid_till']),
                'days_remaining' => self::daysRemaining($certificate),
            ] : []) + ['signature_hash' => $certificate['signature_hash']],
            'status' => $order['status'],
            'is_renewed' => $isRenewed,
            'date_created' => self::iso($order['created_at']),
            'organization' => array_intersect_key($organization, ['id' => 1, 'name' => 1]),
            'validity_years' => $order['params']['order_validity']['years'] ?? (int) ceil($order['term_days'] / 366),
            'disable_renewal_notifications' => $order['params']['disable_renewal_notifications'],
            'container' => array_intersect_key(self::container($order), ['id' => 1, 'name' => 1]),
            'product' => ['name_id' => $product['id'], 'name' => $product['name'], 'type' => $product['type']],
            'has_duplicates' => false,
            'has_reissues' => $reissues > 0,
            'reissues_count' => $reissues,
            'product_name_id' => $order['product'],
        ];
    }

    /** filters[...] に指定された値。 @return array<string,string> */
    private function filters(): array
    {
        $filters = $this->request->query['filters'] ?? [];
        return is_array($filters) ? array_filter($filters, 'is_string') : [];
    }

    /** filters[...] による絞り込み。対応していない項目は無視する。 @param array<string,mixed> $order index() で取り出した行 */
    private function matchesFilters(array $order): bool
    {
        $values = [
            'id' => [$order['id']],
            'status' => [$order['status']],
            'common_name' => [$order['common_name']],
            'domain_name' => array_merge([$order['common_name']], $order['dns_names']),
            'search' => [$order['common_name']],
            'product_name_id' => [$order['product']],
            'organization_id' => [$order['organization_id'] ?? ''],
            'certificate_id' => [$order['certificate_id']],
        ];
        foreach (array_intersect_key($this->filters(), $values) as $name => $filter) {
            $filter = strtolower($filter);
            $isPartial = strncmp($filter, '%', 1) === 0; // 先頭に % を付けると部分一致になる
            foreach ($values[$name] as $value) {
                $value = strtolower((string) $value);
                if ($isPartial ? strpos($value, substr($filter, 1)) !== false : $value === $filter) {
                    continue 2;
                }
            }
            return false;
        }
        return true;
    }

    /** @param array<string,mixed> $order @return array<string,mixed> */
    private function organizationValidation(array $order, Organizations $organizations): array
    {
        $isActive = $order['org_status'] === 'approved';
        $isEv = $order['validation'] === 'ev';
        [$name, $description] = Products::VALIDATIONS[$order['validation']];
        $validation = ['type' => $order['validation'], 'name' => $name, 'description' => $description];
        if ($isActive) {
            foreach ($organizations->validations($order['organization_id']) as $row) {
                if ($row['type'] === $order['validation'] && $row['status'] === 'active') {
                    $validation += ['date_created' => $row['date_created'], 'validated_until' => $row['validated_until']];
                }
            }
        }
        $validation['status'] = $isActive ? 'active' : 'pending';
        if ($isEv) {
            foreach ($organizations->contacts($order['organization_id'])['verified_contacts'] ?? [] as $contact) {
                $validation['verified_contacts'][] = [
                    'user_id' => (string) ($contact['id'] ?? 0),
                    'name' => "{$contact['first_name']} {$contact['last_name']}",
                ] + array_diff_key($contact, ['id' => 1]) + ['status' => $validation['status']];
            }
        }
        $steps = $isEv
            ? ['blacklist_fraud', 'operational_existence', 'place_of_business_verification', 'phone_number_verification',
                'approver_verification', 'approver_blacklist']
            : ['organization_type', 'organization_status', 'address_verification', 'blacklist_fraud', 'request_authenticity'];
        return $validation + ['verification_details' => array_fill_keys($steps, $isActive ? 'complete' : 'pending')];
    }

    /** 購入内容。 @return array{receipt_id:string, purchased_dns_names:string, purchased_wildcard_names:string} */
    private static function purchase(array $order, array $certificate): array
    {
        $wildcards = count(array_filter($certificate['dns_names'], [Names::class, 'isWildcard']));
        return [
            'receipt_id' => (string) ($order['id'] % 100000000 + 10000000),
            'purchased_dns_names' => (string) (count($certificate['dns_names']) - $wildcards),
            'purchased_wildcard_names' => (string) $wildcards,
        ];
    }

    /** @param array<string,mixed> $certificate */
    private static function daysRemaining(array $certificate): int
    {
        return max(0, intdiv($certificate['valid_till'] - time(), self::DAY));
    }

    private static function crlf(string $pem): string
    {
        return str_replace("\n", "\r\n", trim($pem));
    }
}
//== lib/Digicert/Ordering.php ==
<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Http\Response;
use CertMock\Pki\Csr;
use CertMock\Pki\CsrException;
use CertMock\Util\Names;

/** 証明書の注文と再発行、CSR の差し替え。 */
final class Ordering extends Handler
{
    private const MAX_ORDER_YEARS = 3;
    private const DCV_SCOPES = ['base_domain', 'fqdn'];

    public function create(string $productId): Response
    {
        $input = Input::fromRequest($this->request);
        $product = Products::find($productId === 'ssl' ? self::hintedProduct($input) : $productId);
        if ($product === null) {
            throw ApiError::notFound('product');
        }
        $validation = $product['validation'];
        $certificate = $this->certificate($input, $product);
        [$termDays, $termEnd] = $this->orderValidity($input->object('order_validity'), $input);
        $scope = $input->choice('certificate_dcv_scope', self::DCV_SCOPES, 'base_domain');
        $params = ['certificate_dcv_scope' => $scope] + $this->orderParams($input, $validation);
        $alternativeId = $input->string('alternative_order_id', false, 64);
        $comments = $input->string('comments', false, 65535);
        $skipsApproval = $input->bool('skip_approval');
        $dcv = $this->dcv($input, $certificate['dns_names'], $validation, $scope);
        $usesAuthKey = $validation === 'dv' && $input->bool('use_auth_key');
        if ($usesAuthKey) {
            $input->string('auth_key_id', true); // 再発行の仕様書には、この項目がない
        }
        $certificate['params'] += self::dcvParams($dcv[0]['method'], $usesAuthKey);
        $organizations = new Organizations($this->app, $this->request, $this->account);
        [$organization, $isNewOrganization] = $validation === 'dv'
            ? [null, false]
            : $organizations->forOrder($input, $validation);
        $input->check();

        $certificate['csr'] = self::csr($certificate['csr']);
        $renewalOf = $this->renewedOrder($input);
        if ($organization !== null) {
            $certificate['subject'] = self::subject($organization, $validation);
            foreach (['organization_contact', 'technical_contact'] as $type) {
                $params[$type] = $params[$type] ?? $organizations->contacts($organization['id'])[$type] ?? null;
            }
        }

        $isApproved = $skipsApproval || $this->app->settings->enabled('digicert_auto_approve');
        $order = $this->orders->create([
            'provider' => 'digicert',
            'account' => $this->account,
            'product' => $product['id'],
            'product_name' => $product['name'],
            'validation' => $validation,
            'kind' => $product['kind'],
            'organization_id' => $organization['id'] ?? null,
            'term_days' => $termDays,
            'term_end' => $termEnd,
            'price' => number_format($product['price'] * (int) ceil($termDays / 366), 2, '.', ''),
            'external_number' => $alternativeId !== '' ? $alternativeId : null,
            'renewal_of' => $renewalOf,
            'params' => array_filter($params, static fn ($value): bool => $value !== null),
        ], $certificate, $dcv, $isApproved, $organization !== null && Organizations::isValidated($organization, $validation));
        $this->app->operation->orderId = $order['id'];
        $certificateId = (int) $order['certificate_id'];

        $response = ['id' => $order['id']];
        if ($isNewOrganization) {
            $response['organization'] = ['id' => $organization['id']];
        }
        $approvals = new Approvals($this->app);
        if (!$skipsApproval) {
            $requestId = $approvals->open('new_request', $order['id'], $certificateId, $isApproved, $comments);
            $response['requests'] = [['id' => $requestId, 'status' => $isApproved ? 'approved' : 'pending']];
        }
        if ($isApproved) {
            $approvals->proceed($certificateId);
            $response += $this->approvedFields($certificateId, $validation);
        }
        return Response::json($response, 201);
    }

    public function reissue(string $orderId): Response
    {
        $order = $this->order($orderId);
        if ($order['status'] === 'reissue_pending') {
            throw new ApiError(400, 'pending_reissue', 'A previous reissue request is still pending for the order.');
        }
        if ($order['status'] !== 'issued') {
            throw new ApiError(400, 'order_not_eligible_for_reissue', "The order status is {$order['status']}.");
        }
        $input = Input::fromRequest($this->request);
        $product = Products::find($order['product']);
        $certificate = $this->certificate($input, $product, true);
        $scope = $input->choice('certificate_dcv_scope', self::DCV_SCOPES, $order['params']['certificate_dcv_scope']);
        $dcv = $this->dcv($input, $certificate['dns_names'], $order['validation'], $scope);
        $usesAuthKey = $order['validation'] === 'dv' && $input->bool('use_auth_key');
        $randomValue = $dcv[0]['token'] ?? null;
        $certificate['params'] += self::dcvParams($dcv[0]['method'], $usesAuthKey);
        $skipsApproval = $input->bool('skip_approval');
        $comments = $input->string('comments', false, 65535);
        $input->check();
        $certificate['csr'] = self::csr($certificate['csr']);
        $dcv = $this->reuseDcv($order['id'], $dcv);

        $certificate['subject'] = $this->orders->latestCertificate($order['id'])['subject'];
        $isApproved = $skipsApproval || $this->app->settings->enabled('digicert_auto_approve');
        $certificateId = $this->orders->reissue($order['id'], $certificate, $dcv, $isApproved);

        $response = ['id' => $order['id']];
        $approvals = new Approvals($this->app);
        if ($skipsApproval) {
            $response['certificate_id'] = $certificateId;
        } else {
            $requestId = $approvals->open('reissue', $order['id'], $certificateId, $isApproved, $comments);
            $response['requests'] = [['id' => $requestId]];
        }
        if ($isApproved) {
            $approvals->proceed($certificateId);
            if ($randomValue !== null) {
                $response['dcv_random_value'] = $randomValue;
            }
        }
        return Response::json($response, 201);
    }

    public function updateCsr(string $orderId): Response
    {
        $certificate = $this->pendingCertificate($this->order($orderId));
        $input = Input::fromRequest($this->request);
        $csr = $input->string('csr', true, 65535);
        $input->check();
        $dcv = array_map(static fn (array $row): array => [
            'base' => $row['domain_name'],
            'approved' => $row['status'] === 'approved',
        ] + $row, $this->orders->dcv($certificate['id']));
        $this->orders->amend($certificate['id'], ['csr' => self::csr($csr)] + $certificate, $dcv);
        return self::noContent();
    }

    /** 承認済みの注文の応答に加わる項目。 @return array<string,mixed> */
    private function approvedFields(int $certificateId, string $validation): array
    {
        $certificate = $this->orders->certificate($certificateId);
        $dcv = $this->orders->dcv($certificateId);
        $fields = [];
        if ($validation !== 'dv') {
            foreach ($dcv as $row) {
                $domain = ['id' => $row['domain_id'], 'name' => $row['domain_name'], 'dns_name' => $row['dns_name']];
                $fields['domains'][] = $domain + ($row['method'] === 'email' ? [] : ['dcv_token' => self::token($row)]);
            }
        }
        $fields['certificate_id'] = $certificateId;
        if ($certificate['status'] === 'issued') {
            $fields['certificate_chain'] = (new Certificates($this->app, $this->request, $this->account))
                ->chainOf($certificate);
        } elseif ($dcv[0]['method'] !== 'email') {
            $fields['dcv_random_value'] = $dcv[0]['token'];
        }
        return $fields;
    }

    /** order/certificate/ssl で使う製品。 */
    private static function hintedProduct(Input $input): string
    {
        $products = ['' => 'ssl_basic', 'ov' => 'ssl_basic', 'ev' => 'ssl_ev_basic'];
        $hint = $input->object('product')->string('type_hint');
        if (!isset($products[$hint])) {
            throw new ApiError(400, 'ambiguous_product', 'The product.type_hint value could not be used to determine a product.');
        }
        return $products[$hint];
    }

    /**
     * certificate オブジェクトを読む。
     *
     * @param array{id:string, validation:string, kind:string} $product
     * @return array<string,mixed> Orders に渡す証明書の内容（csr は文字列のまま）
     */
    private function certificate(Input $input, array $product, bool $isReissue = false): array
    {
        $object = $input->object('certificate');
        $commonName = strtolower($object->string('common_name', true));
        $names = array_map('strtolower', $object->strings('dns_names'));
        $csr = $object->string('csr', true, 65535);
        // GeoTrust DV SSL 以外の DV（RapidSSL など）の注文では、仕様書にこの項目がない
        $isGeoTrustDv = $product['id'] === 'ssl_dv_geotrust_flex';
        $hash = $object->choice(
            'signature_hash',
            $isGeoTrustDv ? ['sha256'] : ['sha256', 'sha384', 'sha512'],
            'sha256',
            $isReissue || $isGeoTrustDv || $product['validation'] !== 'dv'
        );
        $platform = $object->object('server_platform')->int('id', $object->has('server_platform')) ?? -1;
        if (!Formats::isPlatform($platform)) {
            $object->object('server_platform')->invalid('id', 'Unknown server platform ID.');
        }
        $params = ['server_platform' => $platform] + $this->certificateValidity($object->object('cert_validity'));
        $names = array_values(array_unique(array_merge([$commonName], $names)));
        if ($commonName !== '') {
            self::checkNames($object, $input, $names, $product);
        }
        return [
            'common_name' => $commonName, 'dns_names' => $names, 'csr' => $csr,
            'signature_hash' => $hash, 'params' => $params,
        ];
    }

    /** 名前などの値は CSR からは読み取らず、鍵だけを使う。 */
    private static function csr(string $text): Csr
    {
        try {
            $csr = Csr::parse($text);
        } catch (CsrException $e) {
            throw new ApiError(400, 'csr_invalid_cannot_parse', $e->getMessage());
        }
        $isSupported = $csr->keyType === 'RSA'
            ? $csr->keySize >= 2048 && $csr->keySize <= 8192
            : in_array($csr->keySize, [256, 384], true);
        if (!$isSupported) {
            throw new ApiError(400, 'csr_unsupported_key_size', 'The CSR uses an unsupported key size.');
        }
        return $csr;
    }

    /**
     * @param array<int,string> $names 先頭が common_name
     * @param array{validation:string, kind:string} $product
     */
    private static function checkNames(Input $certificate, Input $input, array $names, array $product): void
    {
        $isEv = $product['validation'] === 'ev';
        $allowsWildcard = !$isEv && in_array($product['kind'], ['flex', 'wildcard'], true);
        if (strlen($names[0]) > 64) {
            $input->fail('rfc5280_common_name_too_long', 'The common name must not exceed 64 characters.');
        }
        foreach ($names as $i => $name) {
            $param = $i === 0 ? 'common_name' : 'dns_names';
            if (Names::isIp($name)) {
                if ($isEv) {
                    $certificate->invalid($param, "$name: IP addresses are not allowed on EV certificates.");
                } elseif (!Names::isPublicIp($name)) {
                    $input->fail('internal_names_not_allowed', "$name is a reserved IP address.");
                }
            } elseif (strpos($name, '.') === false) {
                $input->fail('internal_names_not_allowed', "$name is an internal name.");
            } elseif (!Names::isFqdn(Names::withoutWildcard($name))) {
                if ($i === 0) {
                    $input->fail('rfc5280_common_name_invalid', "$name is not a valid domain name.");
                } else {
                    $certificate->invalid($param, "$name is not a valid domain name.");
                }
            } elseif (Names::isWildcard($name) && !$allowsWildcard) {
                $certificate->invalid($param, "$name: wildcard domain names are not allowed on this product.");
            }
        }

        if ($product['kind'] === 'single') {
            // example.com と www.example.com の組だけは追加料金なしで 1 枚にできる
            $other = strncmp($names[0], 'www.', 4) === 0 ? substr($names[0], 4) : 'www.' . $names[0];
            if (array_diff($names, [$names[0], $other]) !== []) {
                $input->fail('product_name_limit_exceeded', 'You have exceeded the number of names allowed on this product.');
            }
        } elseif ($product['kind'] === 'wildcard') {
            $base = Names::withoutWildcard($names[0]);
            if (!Names::isWildcard($names[0])) {
                $certificate->invalid('common_name', 'The common name must be a wildcard domain name.');
            }
            foreach ($names as $name) {
                if (Names::withoutWildcard($name) !== $base && substr($name, -strlen(".$base")) !== ".$base") {
                    $input->fail('other_domain_on_wildcard', "$name does not match the common name.");
                }
            }
        }
    }

    /**
     * 注文の有効期間。
     *
     * @return array{0:int, 1:int|null} [日数, 終了時刻（日付で指定された場合のみ）]
     */
    private function orderValidity(Input $object, Input $input): array
    {
        $today = intdiv(time(), self::DAY) * self::DAY;
        // 同じ日付までを含めるので 1 日加える（2026-01-10 から 1 年なら 2027-01-10 の終わりまで）
        $limit = intdiv(strtotime('+' . self::MAX_ORDER_YEARS . ' years', $today) - $today, self::DAY) + 1;
        if ($object->has('custom_expiration_date')) {
            $date = $object->date('custom_expiration_date') ?? $today;
            $days = intdiv($date - $today, self::DAY) + 1;
            if ($days < 1 || $days > $limit) {
                $object->invalid('custom_expiration_date', 'The date must be within three years from today.');
            }
            return [$days, $date + self::DAY - 1];
        }
        if ($object->has('days')) {
            $days = (int) $object->int('days');
            if ($days < 1 || $days > 1095) {
                $object->invalid('days', 'The value must be between 1 and 1095.');
            }
            return [$days, null];
        }
        if (!$object->has('years')) {
            $input->missing('order_validity');
            return [1, null];
        }
        $years = (int) $object->int('years');
        if ($years < 1 || $years > self::MAX_ORDER_YEARS) {
            $object->invalid('years', 'The value must be between 1 and ' . self::MAX_ORDER_YEARS . '.');
            $years = 1;
        }
        return [intdiv(strtotime("+$years years", $today) - $today, self::DAY) + 1, null];
    }

    /**
     * 証明書の有効期間。注文の有効期間より長い指定は、発行時に注文の終わりで打ち切られる。
     *
     * @return array<string,mixed> 証明書の params に加える項目
     */
    private function certificateValidity(Input $object): array
    {
        $limit = $this->app->settings->int('max_cert_days');
        if ($object->has('custom_expiration_date')) {
            $date = $object->date('custom_expiration_date') ?? time();
            $days = intdiv($date - intdiv(time(), self::DAY) * self::DAY, self::DAY) + 1;
            if ($days < 1 || $days > $limit) {
                $object->invalid('custom_expiration_date', "The date must be within $limit days.");
            }
            return [
                'valid_till' => $date + self::DAY - 1,
                'cert_validity' => ['custom_expiration_date' => gmdate('Y-m-d', $date)],
            ];
        }
        if ($object->has('days')) {
            $days = (int) $object->int('days');
            if ($days < 1 || $days > $limit) {
                $object->invalid('days', "The value must be between 1 and $limit.");
            }
            return ['validity_days' => $days, 'cert_validity' => ['days' => $days]];
        }
        if ($object->has('years')) {
            // 業界の上限が 1 年より短くなったため、指定できても上限の日数で発行される
            return ['cert_validity' => ['years' => $object->int('years')]];
        }
        return [];
    }

    /**
     * 注文情報でそのまま返すだけの項目。
     *
     * @return array<string,mixed>
     */
    private function orderParams(Input $input, string $validation): array
    {
        $validity = $input->object('order_validity');
        $params = [
            'order_validity' => [],
            'container_id' => $input->object('container')->int('id', $input->has('container')),
            'auto_renew' => $input->bool('auto_renew') ? 1 : 0,
            'auto_reissue' => $input->bool('auto_reissue') ? 1 : 0,
            'custom_renewal_message' => $input->string('custom_renewal_message', false, 65535) ?: null,
            'disable_renewal_notifications' => $input->bool('disable_renewal_notifications'),
            'enable_guest_access' => $input->bool('enable_guest_access'),
            'server_licenses' => $input->int('server_licenses'),
        ];
        foreach (['custom_expiration_date', 'days', 'years'] as $unit) {
            if ($validity->has($unit)) {
                $params['order_validity'] = [$unit => $unit === 'custom_expiration_date' ? $validity->string($unit) : $validity->int($unit)];
                break;
            }
        }

        $payment = $input->string('payment_method') ?: 'balance';
        if (!in_array($payment, ['balance', 'profile', 'card'], true)) {
            $input->fail('invalid_payment_method', 'The specified payment method is not enabled.');
        }
        if ($payment === 'card') {
            foreach (['number', 'expiration_month', 'expiration_year', 'cvv', 'cardholder_name'] as $name) {
                $input->object('credit_card')->string($name, true);
            }
            foreach (['address', 'city', 'country'] as $name) {
                $input->object('billing_address')->string($name, true);
            }
        }
        $params['payment_method'] = $payment === 'profile' ? 'card' : $payment;

        foreach ($input->strings('additional_emails') as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $input->fail('email_not_valid_email_format', "The email address $email is not valid.");
            }
            $params['additional_emails'][] = $email;
        }
        foreach ($input->objects('custom_fields') as $field) {
            $id = (int) $field->int('metadata_id', true);
            $value = $field->string('value', true, 65535);
            $params['custom_fields'][] = ['metadata_id' => $id, 'label' => "Custom field $id", 'value' => $value];
        }
        $required = array_merge(['first_name', 'last_name'], $validation === 'dv' ? ['telephone'] : []);
        foreach (['organization_contact', 'technical_contact'] as $type) {
            if ($input->has($type)) {
                $params[$type] = Organizations::contact($input->object($type), $required);
            }
        }
        return $params;
    }

    /** 更新元の注文 ID。新規の注文なら null。 */
    private function renewedOrder(Input $input): ?int
    {
        // 仕様書では、拇印の指定はルートにも certificate にも現れる
        $thumbprint = $input->string('renewed_thumbprint') ?: $input->object('certificate')->string('renewed_thumbprint');
        $id = $input->int('renewal_of_order_id');
        if ($id === null && $thumbprint === '') {
            return null;
        }
        $order = $this->order($id !== null ? (string) $id : str_replace([':', ' '], '', $thumbprint));
        $renewedBy = $this->app->db->value(
            "SELECT id FROM orders WHERE renewal_of = ? AND status NOT IN ('rejected', 'canceled')",
            [$order['id']]
        );
        if ($renewedBy !== null) {
            throw new ApiError(400, 'order_renewed_already', "The order has already been renewed by order $renewedBy.");
        }
        if (!in_array($order['status'], ['issued', 'reissue_pending', 'expired'], true)) {
            throw new ApiError(400, 'order_not_eligible_for_renewal', "The order status is {$order['status']}.");
        }
        return $order['id'];
    }

    /**
     * ドメイン認証の一覧を作る。
     *
     * @param array<int,string> $names
     * @return array<int,array<string,mixed>>
     */
    private function dcv(Input $input, array $names, string $validation, string $scope): array
    {
        $method = self::dcvMethod($input, $validation, $names, 'email');
        $emails = [];
        foreach ($input->objects('dcv_emails') as $entry) {
            $name = strtolower($entry->string('dns_name', true));
            $domain = strtolower($entry->string('email_domain', true));
            $emails[$name] = strtolower($entry->email('email')); // 省略すると 5 つのアドレスすべてに送る
            if ($name !== '' && !in_array($name, $names, true)) {
                $entry->invalid('dns_name', "$name is not on the order.");
            } elseif ($domain !== '' && substr('.' . Names::withoutWildcard($name), -strlen(".$domain")) !== ".$domain") {
                $entry->invalid('email_domain', "The value must be the base domain of $name.");
            }
        }
        $isHttp = in_array($method, self::HTTP_METHODS, true);
        $token = $method === 'email' ? [] : self::randomValue();
        $rows = [];
        foreach ($names as $name) {
            $host = Names::withoutWildcard($name);
            // ファイルによる認証は FQDN ごとに行う。それ以外は上位ドメインの認証で足りる
            $isExact = $isHttp || $scope === 'fqdn' || Names::isIp($name);
            $rows[] = [
                'base' => $isExact ? $host : Names::registeredDomain($host),
                'dns_name' => $name,
                'method' => $method,
                'email' => $method === 'email' ? $emails[$name] ?? '' : '',
            ] + $token;
        }
        return $rows;
    }

    /**
     * この注文で認証したことのあるドメインは、もう一度認証しなくてよい。以前の認証を、その方法と一緒に引き継ぐ。
     *
     * @param array<int,array<string,mixed>> $dcv
     * @return array<int,array<string,mixed>>
     */
    private function reuseDcv(int $orderId, array $dcv): array
    {
        $approved = $this->app->db->all(
            "SELECT domains.name AS base, dcv.dns_name, dcv.method, dcv.email, dcv.token, dcv.token_expires_at
             FROM dcv JOIN domains ON domains.id = dcv.domain_id
             JOIN certificates ON certificates.id = dcv.certificate_id
             WHERE certificates.order_id = ? AND dcv.status = 'approved' ORDER BY dcv.id",
            [$orderId]
        );
        $names = [];
        $domains = [];
        foreach ($approved as $row) {
            $names[$row['dns_name']] = $row;
            if (!in_array($row['method'], self::HTTP_METHODS, true)) {
                $domains[$row['base']] = $row; // ファイルによる認証だけは、確認した FQDN にしか通用しない
            }
        }
        foreach ($dcv as $i => $row) {
            $previous = $domains[$row['base']] ?? $names[$row['dns_name']] ?? null;
            if ($previous !== null) {
                $dcv[$i] = ['approved' => true, 'dns_name' => $row['dns_name']] + $previous;
            }
        }
        return $dcv;
    }

    /**
     * 認証方法と、AuthKey を使うか。AuthKey はメール以外の方法を指定したときだけ働き、認証を待たずに発行される。
     *
     * @return array<string,mixed> 証明書の params に加える項目
     */
    private static function dcvParams(string $method, bool $usesAuthKey): array
    {
        return ['dcv_method' => $method] + ($usesAuthKey && $method !== 'email' ? ['use_auth_key' => true] : []);
    }

    /**
     * 証明書の件名に載せる組織情報。
     *
     * @param array<string,mixed> $organization
     * @return array<string,string>
     */
    private static function subject(array $organization, string $validation): array
    {
        $country = strtoupper($organization['country']);
        $subject = [
            'C' => $country, 'ST' => $organization['state'], 'L' => $organization['city'],
            'O' => $organization['name'] . ($organization['assumed_name'] !== '' ? " ({$organization['assumed_name']})" : ''),
        ];
        if ($validation === 'ev') {
            // 本物では DigiCert の審査担当者が登記情報から補う項目
            $subject += [
                'businessCategory' => 'Private Organization', 'jurisdictionC' => $country,
                'serialNumber' => 'MOCK-' . $organization['id'],
            ];
        }
        return $subject;
    }
}
//== lib/Digicert/Organizations.php ==
<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Http\Response;
use CertMock\Log;
use CertMock\Util\Names;

/** 組織の登録と参照。 */
final class Organizations extends Handler
{
    /** 項目 => [必須か, 最大文字数] */
    private const FIELDS = [
        'name' => [true, 64], 'assumed_name' => [false, 64], 'address' => [true, 64], 'address2' => [false, 64],
        'city' => [true, 64], 'state' => [true, 64], 'zip' => [true, 40], 'country' => [true, 2],
        'telephone' => [true, 32],
    ];
    private const CONTACT_FIELDS = [
        'first_name' => 128, 'last_name' => 128, 'email' => 255, 'job_title' => 64, 'telephone' => 32,
        'telephone_extension' => 16,
    ];
    /** 応答に含める項目の順序 */
    private const ADDRESS = ['address', 'address2', 'zip', 'city', 'state', 'country', 'telephone'];
    /** 注文とは別に提出された認証が完了するまでの秒数（自動発行までの秒数が設定されていればそちらを使う） */
    private const VALIDATION_DELAYS = ['ov' => 30, 'ev' => 60];
    /** 知らない ID が注文に指定されたときの仮の住所 */
    private const PLACEHOLDER = [
        'address' => '1-1-1 Marunouchi', 'city' => 'Chiyoda-ku', 'state' => 'Tokyo', 'zip' => '100-0005',
        'country' => 'jp', 'telephone' => '03-0000-0000',
    ];

    public function create(): Response
    {
        $input = Input::fromRequest($this->request);
        $values = self::fields($input);
        $contacts = ['organization_contact' => self::contact($input->object('organization_contact'))];
        [$validations, $verified] = self::readValidations($input);
        $input->check();
        [$organization] = $this->register(
            $values,
            $contacts + $verified,
            $this->completions($validations, false),
            $input->bool('skip_duplicate_org_check')
        );
        return Response::json(['id' => $organization['id']], 201);
    }

    public function index(): Response
    {
        $rows = $this->app->db->all('SELECT * FROM organizations ORDER BY id');
        [$rows, $page] = $this->paginate($rows, 1000);
        $withValidation = ($this->request->query['include_validation'] ?? '') === 'true';
        $organizations = [];
        foreach ($rows as $row) {
            $details = self::details($row);
            unset($details['organization_contact']);
            $organizations[] = $details + ($withValidation ? ['validations' => self::validationList($row)] : []);
        }
        return Response::json(['organizations' => $organizations, 'page' => $page]);
    }

    public function show(string $id): Response
    {
        return Response::json(self::details($this->find(self::id($id))));
    }

    public function validation(string $id): Response
    {
        return Response::json(['validations' => self::validationList($this->find(self::id($id)))]);
    }

    /** 組織を認証に提出する。 */
    public function submit(string $id): Response
    {
        $organization = $this->find(self::id($id));
        $input = Input::fromRequest($this->request);
        [$validations, $verified] = self::readValidations($input);
        if ($validations === []) {
            $input->missing('validations');
        }
        $input->check();
        $this->save($organization, $verified, $this->completions($validations, false));
        return self::noContent();
    }

    /**
     * 注文に付ける組織を決める。
     *
     * @return array{0:array<string,mixed>, 1:bool} [組織, 新しく登録したか]
     */
    public function forOrder(Input $input, string $validation): array
    {
        $object = $input->object('organization');
        if (!$object->has('id') && !$object->has('name')) {
            $input->missing('organization');
        }
        $contacts = [];
        foreach ($object->objects('contacts') as $entry) {
            // ev_approver は verified_contact の旧名
            $types = ['organization_contact', 'technical_contact', 'verified_contact', 'ev_approver'];
            $type = $entry->choice('contact_type', $types, '', true);
            $contact = self::userOrContact($entry, 'user_id');
            if ($type === 'verified_contact' || $type === 'ev_approver') {
                $contacts['verified_contacts'][] = $contact;
            } else {
                $contacts[$type] = $contact;
            }
        }

        $existing = null;
        $values = [];
        $evSubmitted = false;
        if ($object->has('id')) {
            // 本番で使っている組織 ID をそのまま渡せるよう、知らない ID は（EV も提出済みの）仮の組織として扱う
            $id = $object->int('id') ?? 0;
            if ($id < 1) {
                $object->invalid('id', 'The value must be the ID of an organization.');
            }
            $existing = $this->row($id);
            $values = ['id' => $id, 'name' => "Mock Organization $id"] + self::PLACEHOLDER;
            $evSubmitted = $existing === null || array_key_exists('ev', self::decode($existing['validations']));
        } elseif ($object->has('name')) {
            $values = self::fields($object);
            if (!isset($contacts['organization_contact']) && $object->object('organization_contact')->has('email')) {
                $contacts['organization_contact'] = self::contact($object->object('organization_contact'));
            }
        }
        if ($validation === 'ev' && !$evSubmitted && !isset($contacts['verified_contacts'])) {
            $object->fail(
                'required_param:organization.contacts',
                'A verified_contact is required because the organization has not been submitted for EV validation.'
            );
        }
        $input->check();

        $submitted = $this->completions($validation === 'ev' ? ['ov', 'ev'] : ['ov'], true);
        if ($existing !== null) {
            return [$this->save($existing, $contacts, $submitted), false];
        }
        [$organization, $created] = $this->register(
            $values,
            $contacts,
            $submitted,
            $object->bool('skip_duplicate_org_check')
        );
        return [$organization, $created && !$object->has('id')];
    }

    /** 指定した種別の認証が済んでいるか。 @param array<string,mixed> $row */
    public static function isValidated(array $row, string $validation): bool
    {
        $completedAt = self::decode($row['validations'])[$validation] ?? null;
        return $completedAt !== null && $completedAt <= time();
    }

    /**
     * 連絡先を読む。
     *
     * @param array<int,string> $required email のほかに必須の項目
     * @return array<string,string>
     */
    public static function contact(Input $input, array $required = ['first_name', 'last_name']): array
    {
        $contact = [];
        foreach (self::CONTACT_FIELDS as $name => $max) {
            $value = $name === 'email'
                ? $input->email($name, true)
                : $input->string($name, in_array($name, $required, true), $max);
            if ($value !== '') {
                $contact[$name] = $value;
            }
        }
        return $contact;
    }

    /** 既存のユーザーの ID か、新しい連絡先。新しい連絡先では、役職と電話番号も必須になる。 @return array<string,mixed> */
    private static function userOrContact(Input $input, string $idName): array
    {
        return $input->has($idName)
            ? ['id' => $input->int($idName)] + self::USER_DETAILS
            : self::contact($input, ['first_name', 'last_name', 'job_title', 'telephone']);
    }

    /** 注文情報に含める organization。 @return array<string,mixed> */
    public function summary(int $id): array
    {
        $row = $this->find($id);
        return ['id' => $row['id'], 'name' => $row['name']]
            + ($row['assumed_name'] !== '' ? ['assumed_name' => $row['assumed_name']] : [])
            + ['display_name' => self::displayName($row), 'is_active' => true]
            + array_intersect_key($row, ['city' => 1, 'state' => 1, 'country' => 1, 'telephone' => 1]);
    }

    /** 組織に登録されている連絡先。 @return array<string,mixed> contact_type => 連絡先 */
    public function contacts(int $id): array
    {
        return self::decode($this->find($id)['contacts']);
    }

    /** @return array<int,array<string,mixed>> */
    public function validations(int $id): array
    {
        return self::validationList($this->find($id));
    }

    /** 認証に提出した種別と、その状態。 @return array<int,array<string,mixed>> */
    private static function validationList(array $row): array
    {
        $list = [];
        $contacts = self::decode($row['contacts']);
        foreach (self::decode($row['validations']) as $type => $completedAt) {
            [$name, $description] = Products::VALIDATIONS[$type];
            $validation = ['type' => $type, 'name' => $name, 'description' => $description];
            $isActive = self::isValidated($row, $type);
            if ($isActive) {
                $validation['date_created'] = self::iso($completedAt);
                $validation['validated_until'] = self::iso($completedAt + 397 * self::DAY);
            }
            $validation['status'] = $isActive ? 'active' : 'pending';
            if ($type === 'ev') {
                $validation['verified_users'] = array_map(static fn (array $user): array => array_intersect_key(
                    $user + ['id' => 0],
                    ['id' => 1, 'first_name' => 1, 'last_name' => 1]
                ), $contacts['verified_contacts'] ?? []);
            }
            $list[] = $validation;
        }
        return $list;
    }

    /** @return array<string,string> */
    private static function fields(Input $input): array
    {
        $values = [];
        foreach (self::FIELDS as $name => [$required, $max]) {
            $values[$name] = $input->string($name, $required, $max);
        }
        // 別名があれば「名称 (別名)」の形で証明書に載るため、記号の分を引いた長さに制限される
        if ($values['assumed_name'] !== '' && Input::length($values['name'] . $values['assumed_name']) > 61) {
            $input->fail('rfc5280_org_name_too_long', 'The combined length of name and assumed_name must not exceed 61.');
        }
        if ($values['country'] !== '' && !Names::isCountry($values['country'])) {
            $input->invalid('country', 'The value must be an ISO 3166-1 alpha-2 country code.');
        }
        $values['country'] = strtolower($values['country']);
        return $values;
    }

    /**
     * validations 配列を読む。OV / EV 以外の種別はモックでは扱わないので無視する。
     *
     * @return array{0:array<int,string>, 1:array<string,mixed>} [種別, 連絡先]
     */
    private static function readValidations(Input $input): array
    {
        $types = [];
        $verified = [];
        foreach ($input->objects('validations') as $entry) {
            $type = $entry->string('type', true);
            if (isset(Products::VALIDATIONS[$type])) {
                $types[] = $type;
            }
            foreach ($type === 'ev' ? $entry->objects('verified_users') : [] as $user) {
                $verified[] = self::userOrContact($user, 'id');
            }
            if ($type === 'ev' && $verified === []) {
                $entry->missing('verified_users');
            }
        }
        return [$types, $verified === [] ? [] : ['verified_contacts' => $verified]];
    }

    /**
     * 組織を登録する。同じ内容の組織がすでにあれば、もっとも古いものを使う。
     *
     * @param array<string,mixed> $values
     * @param array<string,mixed> $contacts
     * @param array<string,int|null> $validations 認証に提出する種別 => 完了する時刻
     * @return array{0:array<string,mixed>, 1:bool} [組織, 新しく登録したか]
     */
    private function register(array $values, array $contacts, array $validations, bool $force): array
    {
        $same = $this->app->db->row(
            'SELECT * FROM organizations WHERE name = :name AND assumed_name = :assumed_name AND address = :address
             AND city = :city AND state = :state AND country = :country ORDER BY id LIMIT 1',
            array_intersect_key($values, array_flip(['name', 'address', 'city', 'state', 'country']))
                + ['assumed_name' => $values['assumed_name'] ?? '']
        );
        if ($same !== null && !$force) {
            return [$this->save($same, $contacts, $validations), false];
        }
        $id = $this->app->db->insert('organizations', $values + ['created_at' => time()]);
        $detail = ['organization_id' => $id];
        $this->orders->audit('organization.create', "組織を登録しました（{$values['name']}）", null, null, $detail);
        return [$this->save($this->find($id), $contacts, $validations), true];
    }

    /**
     * 認証が完了する時刻を決める。
     *
     * @param array<int,string> $types 認証に提出する種別
     * @param bool $withOrder 注文に伴う提出か。注文の組織認証と同時に完了するので、時刻は決めない（null）
     * @return array<string,int|null> 種別 => 時刻
     */
    private function completions(array $types, bool $withOrder): array
    {
        $completions = [];
        foreach ($types as $type) {
            if ($this->app->settings->enabled('digicert_prevalidated')) {
                $completions[$type] = time();
            } elseif ($withOrder) {
                $completions[$type] = null;
            } else {
                $completions[$type] = time() + ($this->app->settings->issueDelay($type) ?? self::VALIDATION_DELAYS[$type]);
            }
        }
        return $completions;
    }

    /**
     * 連絡先を差し替え、まだ提出されていない種別を認証に提出する。
     * 注文に伴って提出しただけの種別（null）は、あらためて組織だけで提出すれば、注文の結果を待たずに完了する。
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed> $contacts
     * @param array<string,int|null> $validations 種別 => 完了する時刻
     * @return array<string,mixed>
     */
    private function save(array $row, array $contacts, array $validations): array
    {
        $submitted = self::decode($row['validations']);
        foreach ($validations as $type => $completedAt) {
            $submitted[$type] = $submitted[$type] ?? $completedAt;
        }
        $this->app->db->update('organizations', $row['id'], [
            'contacts' => Log::json($contacts + self::decode($row['contacts'])),
            'validations' => Log::json($submitted),
        ]);
        return $this->find($row['id']);
    }

    /** @return array<string,mixed> */
    private function find(int $id): array
    {
        $row = $this->row($id);
        if ($row === null) {
            throw ApiError::notFound('organization');
        }
        return $row;
    }

    /** @return array<string,mixed>|null */
    private function row(int $id): ?array
    {
        return $this->app->db->row('SELECT * FROM organizations WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed> */
    private static function decode(string $json): array
    {
        return (array) json_decode($json, true);
    }

    /** @param array<string,mixed> $row */
    private static function displayName(array $row): string
    {
        return $row['name'] . ($row['assumed_name'] !== '' ? " ({$row['assumed_name']})" : '');
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function details(array $row): array
    {
        $details = ['id' => $row['id'], 'status' => 'active', 'name' => $row['name']];
        if ($row['assumed_name'] !== '') {
            $details['assumed_name'] = $row['assumed_name'];
        }
        $details += ['display_name' => self::displayName($row), 'is_active' => true];
        foreach (self::ADDRESS as $name) {
            if ($row[$name] !== '') {
                $details[$name] = $row[$name];
            }
        }
        $details['container'] = ['id' => self::CONTAINER['id'], 'parent_id' => 0] + self::CONTAINER;
        $contact = self::decode($row['contacts'])['organization_contact'] ?? self::USER_DETAILS;
        return $details + ['organization_contact' => $contact + ['id' => 0]];
    }
}
//== lib/Digicert/Products.php ==
<?php
declare(strict_types=1);

namespace CertMock\Digicert;

/**
 * 注文できる製品。名称とグループは
 * https://dev.digicert.com/certcentral-apis/services-api/glossary.html の Product identifiers による。
 */
final class Products
{
    private const DV = 'dv_ssl_certificate';
    private const TLS = 'ssl_certificate';
    private const SECURE_SITE = 'securesite_ssl_certificate';

    /**
     * name_id => [名称, グループ, 認証種別, 種類, 1 年あたりの料金（架空の値）]
     * 種類の flex は、単一・複数ドメインとワイルドカードを自由に組み合わせられる製品。
     */
    private const TABLE = [
        'ssl_dv_geotrust_flex' => ['GeoTrust DV SSL', self::DV, 'dv', 'flex', 149],
        'ssl_dv_geotrust' => ['GeoTrust Standard DV SSL Certificate', self::DV, 'dv', 'single', 149],
        'ssl_dv_rapidssl' => ['RapidSSL Standard DV SSL Certificate', self::DV, 'dv', 'single', 59],
        'ssl_dv_thawte' => ['Thawte SSL123 DV', self::DV, 'dv', 'single', 149],
        'ssl_dv_ee' => ['Encryption Everywhere DV', self::DV, 'dv', 'single', 0],
        'wildcard_dv_geotrust' => ['GeoTrust Wildcard DV SSL Certificate', self::DV, 'dv', 'wildcard', 688],
        'wildcard_dv_rapidssl' => ['RapidSSL Wildcard DV SSL Certificate', self::DV, 'dv', 'wildcard', 249],
        'cloud_dv_geotrust' => ['GeoTrust Cloud DV', self::DV, 'dv', 'flex', 299],

        'ssl_basic' => ['Basic OV', self::TLS, 'ov', 'flex', 268],
        'ssl_plus' => ['Standard SSL Certificate', self::TLS, 'ov', 'single', 268],
        'ssl_multi_domain' => ['SSL Multi Domain Certificates', self::TLS, 'ov', 'multi', 399],
        'ssl_wildcard' => ['Wildcard Certificate', self::TLS, 'ov', 'wildcard', 999],
        'ssl_cloud_wildcard' => ['SSL Cloud Certificates', self::TLS, 'ov', 'flex', 999],
        'ssl_thawte_webserver' => ['Thawte SSL Webserver OV', self::TLS, 'ov', 'flex', 199],
        'ssl_geotrust_truebizid' => ['GeoTrust TrueBusiness ID OV', self::TLS, 'ov', 'flex', 199],
        'ssl_securesite' => ['Secure Site SSL', self::SECURE_SITE, 'ov', 'single', 399],
        'ssl_securesite_multi_domain' => ['Secure Site Multi-Domain SSL', self::SECURE_SITE, 'ov', 'multi', 599],
        'ssl_securesite_wildcard' => ['Secure Site Wildcard SSL', self::SECURE_SITE, 'ov', 'wildcard', 1999],
        'ssl_securesite_flex' => ['Secure Site OV', self::SECURE_SITE, 'ov', 'flex', 399],
        'ssl_securesite_pro' => ['Secure Site Pro SSL', self::SECURE_SITE, 'ov', 'flex', 995],

        'ssl_ev_basic' => ['Basic EV', self::TLS, 'ev', 'flex', 430],
        'ssl_ev_plus' => ['EV SSL Certificate', self::TLS, 'ev', 'single', 430],
        'ssl_ev_multi_domain' => ['SSL EV Multi Domain Certificate', self::TLS, 'ev', 'multi', 699],
        'ssl_ev_thawte_webserver' => ['Thawte SSL Webserver EV', self::TLS, 'ev', 'flex', 299],
        'ssl_ev_geotrust_truebizid' => ['GeoTrust TrueBusiness ID EV', self::TLS, 'ev', 'flex', 299],
        'ssl_ev_securesite' => ['Secure Site EV SSL', self::SECURE_SITE, 'ev', 'single', 995],
        'ssl_ev_securesite_multi_domain' => ['Secure Site EV Multi-Domain SSL', self::SECURE_SITE, 'ev', 'multi', 1495],
        'ssl_ev_securesite_flex' => ['Secure Site EV', self::SECURE_SITE, 'ev', 'flex', 995],
        'ssl_ev_securesite_pro' => ['Secure Site Pro EV SSL', self::SECURE_SITE, 'ev', 'flex', 1499],
    ];

    /** 認証種別 => [名称, 説明] */
    public const VALIDATIONS = [
        'ov' => ['OV', 'Normal Organization Validation'],
        'ev' => ['EV', 'Extended Organization Validation (EV)'],
    ];

    /**
     * @return array{id:string, name:string, group:string, type:string, validation:string, kind:string, price:int}|null
     */
    public static function find(string $id): ?array
    {
        if (!isset(self::TABLE[$id])) {
            return null;
        }
        [$name, $group, $validation, $kind, $price] = self::TABLE[$id];
        return [
            'id' => $id, 'name' => $name, 'group' => $group, 'type' => $group === self::DV ? self::DV : self::TLS,
            'validation' => $validation, 'kind' => $kind, 'price' => $price,
        ];
    }

    /** @return array<int,string> */
    public static function ids(): array
    {
        return array_keys(self::TABLE);
    }
}
//== lib/Digicert/Requests.php ==
<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Http\Response;

/** 承認リクエストの参照と処理、注文のキャンセル、失効。 */
final class Requests extends Handler
{
    private const REVOCATION_REASONS = [
        'unspecified', 'keyCompromise', 'affiliationChanged', 'superseded', 'cessationOfOperation',
    ];

    public function index(): Response
    {
        $rows = $this->app->db->all('SELECT * FROM requests ORDER BY id');
        [$rows, $page] = $this->paginate($rows, 1000);
        $requests = [];
        foreach ($rows as $row) {
            $order = $this->orders->find($row['order_id']);
            $product = Products::find($order['product']);
            $summary = [
                'id' => $order['id'],
                'certificate' => ['common_name' => $this->orders->certificate((int) $order['certificate_id'])['common_name']],
            ];
            if ($order['organization_id'] !== null) {
                $organization = (new Organizations($this->app, $this->request, $this->account))
                    ->summary($order['organization_id']);
                $summary['organization'] = ['id' => $organization['id'], 'name' => $organization['name']];
            }
            $container = OrderInfo::container($order);
            $summary['container'] = ['id' => $container['id'], 'name' => $container['name']];
            $summary['product'] = ['name_id' => $product['id'], 'name' => $product['name'], 'type' => $product['type']];
            $requests[] = self::summary($row) + ['requester' => self::USER, 'order' => $summary];
        }
        return Response::json(['requests' => $requests, 'page' => $page]);
    }

    public function show(string $requestId): Response
    {
        $row = $this->app->db->row('SELECT * FROM requests WHERE id = ?', [self::id($requestId)]);
        if ($row === null) {
            throw ApiError::notFound('request');
        }
        $order = $this->order((string) $row['order_id']);
        $result = self::summary($row);
        if ($row['status'] !== 'pending') {
            $result['date_processed'] = self::iso($row['processed_at']);
        }
        $result['requester'] = self::USER;
        if ($row['status'] !== 'pending') {
            $result += ['reviewer' => self::USER, 'processor' => self::USER];
        }
        $result['order'] = (new OrderInfo($this->app, $this->request, $this->account))->details($order);
        $result['comments'] = $row['comments'];
        if ($row['processor_comment'] !== '') {
            $result['processor_comment'] = $row['processor_comment'];
        }
        return Response::json($result);
    }

    public function updateStatus(string $requestId): Response
    {
        $input = Input::fromRequest($this->request);
        $status = $input->choice('status', ['submitted', 'pending', 'approved', 'rejected'], '', true);
        $comment = $input->string('processor_comment', false, 65535);
        $input->check();
        $orderId = $this->app->db->value('SELECT order_id FROM requests WHERE id = ?', [self::id($requestId)]);
        $this->app->operation->orderId = $orderId === null ? null : (int) $orderId;
        $approvals = new Approvals($this->app);
        if ($status === 'approved') {
            $approvals->approve(self::id($requestId), $comment);
        } elseif ($status === 'rejected') {
            $approvals->reject(self::id($requestId), $comment);
        } elseif ($orderId === null) {
            throw ApiError::notFound('request');
        }
        return self::noContent();
    }

    /** 注文または再発行のキャンセル。 */
    public function updateOrderStatus(string $orderId): Response
    {
        $order = $this->order($orderId);
        $input = Input::fromRequest($this->request);
        $status = strtolower($input->string('status', true)); // 仕様書の例には CANCELED も canceled もある
        $note = $input->string('note', false, 65535);
        if ($status === 'canceled' && $note === '') {
            $input->missing('note');
        }
        if (strpos($note, 'PRIVATE KEY-----') !== false) {
            $input->fail('note_contains_private_key', 'Never share private keys with any third party, including DigiCert.');
        }
        if (in_array($status, ['renewed', 'not_renewed'], true)) {
            $input->invalid('status', 'This status is for migrated orders only, and this mock server has none.');
        } elseif ($status !== '' && $status !== 'canceled') {
            $input->invalid('status', 'Allowed values: canceled, renewed, not_renewed');
        }
        $input->check();
        // 再発行は承認待ちでも取り消せる。新規注文の承認待ちは、リクエストの却下で取り消す
        if (!in_array($order['status'], ['pending', 'reissue_pending'], true)) {
            throw new ApiError(400, 'order_not_pending', "The order status is {$order['status']}.");
        }
        $this->orders->close($this->orders->latestCertificate($order['id'])['id'], 'canceled', $note);
        return self::noContent();
    }

    public function revokeOrder(string $orderId): Response
    {
        $order = $this->order($orderId);
        if (!in_array($order['status'], ['issued', 'expired'], true)) {
            throw new ApiError(400, 'order_not_eligible_for_revocation', "The order status is {$order['status']}.");
        }
        return $this->revoke($order, null);
    }

    /** 証明書 ID またはシリアル番号で指定した 1 枚だけを失効する。 */
    public function revokeCertificate(string $identifier): Response
    {
        $certificate = (new Certificates($this->app, $this->request, $this->account))->find($identifier);
        $order = $this->order((string) $certificate['order_id']);
        if ($order['status'] === 'reissue_pending') {
            throw new ApiError(400, 'pending_reissue', 'Certificates with a pending reissue cannot be revoked.');
        }
        if ($certificate['status'] !== 'issued') {
            throw new ApiError(
                400,
                'certificate_not_eligible_for_revocation',
                "The certificate status is {$certificate['status']}."
            );
        }
        return $this->revoke($order, $certificate['id']);
    }

    /** @param array<string,mixed> $order @param int|null $certificateId null なら注文全体 */
    private function revoke(array $order, ?int $certificateId): Response
    {
        $input = Input::fromRequest($this->request, false);
        $reason = $input->choice('revocation_reason', self::REVOCATION_REASONS, 'unspecified');
        // 仕様書の表では comment、例では comments
        $comments = $input->string('comments', false, 65535) ?: $input->string('comment', false, 65535);
        $skipsApproval = $input->bool('skip_approval');
        $input->check();

        $approvals = new Approvals($this->app);
        if ($skipsApproval) {
            $approvals->revoke($order['id'], $certificateId, $reason);
            return self::noContent();
        }
        $isApproved = $this->app->settings->enabled('digicert_auto_approve');
        $id = $approvals->open('revoke', $order['id'], $certificateId, $isApproved, $comments, $reason);
        if ($isApproved) {
            $approvals->revoke($order['id'], $certificateId, $reason);
        }
        $row = $this->app->db->row('SELECT * FROM requests WHERE id = ?', [$id]);
        return Response::json(self::summary($row) + ['requester' => self::USER, 'comments' => $comments], 201);
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function summary(array $row): array
    {
        return [
            'id' => $row['id'], 'date' => self::iso($row['created_at']), 'type' => $row['type'], 'status' => $row['status'],
        ];
    }
}
//== lib/Digicert/Validation.php ==
<?php
declare(strict_types=1);

namespace CertMock\Digicert;

use CertMock\Http\Response;
use CertMock\Log;
use CertMock\Util\Names;

/**
 * ドメイン認証の確認と、認証方法の変更。注文単位とドメイン単位の両方がある。
 *
 * モックは DNS や Web サーバーを実際には調べない。確認が成功するかどうかは設定（digicert_check_dcv_ok）で決まる。
 */
final class Validation extends Handler
{
    private const WRONG_METHOD = "This domain's DCV method is set incorrectly for this action.";
    /** 認証方法 => 確認できなかったときのエラー */
    private const FAILURES = [
        'dns-txt-token' => ['invalid_dns_txt', 'Could not find a valid TXT record for one or more domains.'],
        'dns-cname-token' => ['invalid_dns_cname', 'Requested domain does not have a valid cname.'],
        'http-token' => [
            'file_random_value_not_found',
            'Could not find the random value at the expected file location for one or more domains.',
        ],
        'http-token-dynamic' => [
            'file_random_value_not_found',
            'Could not find the random value at the expected file location for one or more domains.',
        ],
        'token-based' => ['invalid_dns_txt', 'Could not find a valid TXT record for one or more domains.'],
    ];

    // ---- 注文単位 ----

    public function checkOrder(string $orderId): Response
    {
        $order = $this->order($orderId);
        $certificate = $this->pendingCertificate($order);
        $rows = $this->orders->dcv($certificate['id']);
        $input = Input::fromRequest($this->request, false);
        $only = [];
        foreach ($input->objects('dns_name_validations') as $entry) {
            $name = strtolower($entry->string('dns_name', true));
            if (!in_array($name, $certificate['dns_names'], true)) {
                $entry->invalid('dns_name', "$name is not on the order.");
            }
            $only[] = $name;
        }
        $input->check();
        if ($only !== []) {
            $rows = array_values(array_filter($rows, static fn (array $row): bool => in_array($row['dns_name'], $only, true)));
        }
        $this->check($rows);
        return Response::json([
            'order_status' => $this->orders->find($order['id'])['status'],
            'certificate_id' => $certificate['id'],
            'dcv_status' => 'valid',
            'dns_name_validations' => array_map(static fn (array $row): array => [
                'dns_name' => $row['dns_name'], 'status' => 'approved',
            ], $rows),
        ]);
    }

    public function changeOrderMethod(string $orderId): Response
    {
        $order = $this->order($orderId);
        $certificate = $this->pendingCertificate($order);
        $input = Input::fromRequest($this->request);
        $method = self::dcvMethod($input, $order['validation'], $certificate['dns_names']);
        $input->check();
        $rows = $this->orders->dcv($certificate['id']);
        $token = $this->change($rows, $method, false);
        $this->app->db->update('certificates', $certificate['id'], [
            'params' => Log::json(['dcv_method' => $method] + $certificate['params']),
        ]);
        return $token === [] ? self::noContent() : self::orderToken($token);
    }

    /** 注文の乱数を返す。期限が切れていれば作り直す。 */
    public function orderRandomValue(string $orderId): Response
    {
        $certificate = $this->pendingCertificate($this->order($orderId));
        $rows = $this->orders->dcv($certificate['id']);
        self::requireToken($rows);
        return self::orderToken($this->change($rows, self::current($rows)['method'], false));
    }

    public function resendOrderEmails(string $orderId): Response
    {
        $certificate = $this->pendingCertificate($this->order($orderId));
        $rows = $this->orders->dcv($certificate['id']);
        $input = Input::fromRequest($this->request, false);
        self::requireEmail($rows);
        foreach ($input->objects('domain_approval_emails') as $entry) {
            $domain = strtolower($entry->string('domain', true));
            $email = strtolower($entry->email('email', true));
            $matched = array_filter($rows, static fn (array $row): bool => in_array(
                $domain,
                [$row['dns_name'], Names::withoutWildcard($row['dns_name']), $row['domain_name']],
                true
            ));
            if ($matched === []) {
                $entry->invalid('domain', "$domain is not on the order.");
            }
            foreach ($matched as $row) {
                $this->orders->changeDcv($row['id'], ['method' => 'email', 'email' => $email]);
            }
        }
        $input->check();
        $this->auditResend($certificate, $this->orders->dcv($certificate['id']));
        return self::noContent();
    }

    // ---- ドメイン単位 ----

    public function domain(string $domainId): Response
    {
        $rows = $this->domainRows($domainId);
        $latest = $rows[0];
        $isPending = $latest['status'] !== 'approved';
        $order = $this->orders->find($latest['order_id']);
        $query = $this->request->query;
        $result = [
            'id' => $latest['domain_id'],
            'is_active' => true,
            'status' => $isPending ? 'pending' : 'active',
            'is_pending_validation' => $isPending,
            'name' => $latest['domain_name'],
            'date_created' => self::iso($rows[count($rows) - 1]['created_at']),
        ];
        $organizations = new Organizations($this->app, $this->request, $this->account);
        if ($order['organization_id'] !== null) {
            $summary = $organizations->summary($order['organization_id']);
            $result['organization'] = ['id' => $summary['id'], 'status' => 'active', 'name' => $summary['name'],
                'display_name' => $summary['display_name'], 'is_active' => '1'];
            if (($query['include_validation'] ?? '') === 'true') {
                $result['validations'] = array_map(static function (array $row) use ($isPending): array {
                    unset($row['verified_users']);
                    return $row + ['dcv_status' => $isPending ? 'pending' : 'complete'];
                }, $organizations->validations($order['organization_id']));
            }
        }
        if (($query['include_dcv'] ?? '') === 'true') {
            $result['dcv_method'] = $latest['method'];
            if ($latest['method'] !== 'email') {
                $result['dcv_token'] = self::token($latest);
            }
            if (!$isPending) {
                $expires = $latest['approved_at'] + 199 * self::DAY;
                $result['dcv_approval_datetime'] = self::iso($latest['approved_at']);
                $result['dcv_expiration_datetime'] = self::iso($expires);
                $result['dcv_expiration'] = ['ev' => gmdate('Y-m-d', $expires), 'ov' => gmdate('Y-m-d', $expires)];
                $result['dcv_approval_method'] = $latest['method'];
            }
        }
        $result['container'] = ['id' => OrderInfo::container($order)['id'], 'name' => self::CONTAINER['name']];
        $result['base_domain'] = Names::isIp($latest['domain_name'])
            ? $latest['domain_name']
            : Names::registeredDomain($latest['domain_name']);
        return Response::json($result);
    }

    public function checkDomain(string $domainId): Response
    {
        $this->check($this->domainRows($domainId, true));
        return Response::json(['status' => 'active']);
    }

    public function changeDomainMethod(string $domainId): Response
    {
        $rows = $this->domainRows($domainId, true);
        $input = Input::fromRequest($this->request);
        $method = self::dcvMethod($input, 'ov', array_column($rows, 'dns_name'));
        $input->check();
        if (self::current($rows)['method'] === $method) {
            return Response::json(new \stdClass());
        }
        $this->change($rows, $method, false);
        $row = self::current($this->domainRows($domainId, true));
        return Response::json($method === 'email'
            ? ['validation_emails' => ['name_scope' => $row['domain_name'], 'base_emails' => self::baseEmails($row)]]
            : ['dcv_token' => self::token($row)]);
    }

    /** ドメインの乱数を作り直す。 */
    public function newDomainToken(string $domainId): Response
    {
        $rows = $this->domainRows($domainId, true);
        self::requireToken($rows);
        $this->change($rows, self::current($rows)['method'], true);
        $token = self::token(self::current($this->domainRows($domainId, true)));
        unset($token['status']);
        if (isset($token['http_token_url'])) {
            $token['verification_value'] = $token['http_token_url'];
        }
        return Response::json($token);
    }

    public function domainEmails(string $domainId): Response
    {
        $row = $this->domainRows($domainId)[0];
        return Response::json([
            'name_scope' => $row['domain_name'],
            'base_emails' => self::baseEmails($row),
            'dns_txt_emails' => [],
        ]);
    }

    public function resendDomainEmails(string $domainId): Response
    {
        $rows = $this->domainRows($domainId, true);
        self::requireEmail($rows);
        $this->auditResend($this->orders->certificate($rows[0]['certificate_id']), $rows);
        return self::noContent();
    }

    // ---- 共通の処理 ----

    /** @param array<int,array<string,mixed>> $rows 確認するドメイン認証 */
    private function check(array $rows): void
    {
        $certificateIds = array_unique(array_column($rows, 'certificate_id'));
        $rows = array_filter($rows, static fn (array $row): bool => $row['status'] !== 'approved');
        foreach ($rows as $row) {
            if ($row['method'] === 'email') {
                throw new ApiError(400, 'invalid_dns_method');
            }
            if (!$this->app->settings->enabled('digicert_check_dcv_ok') || $row['token_expires_at'] < time()) {
                throw new ApiError(400, ...self::FAILURES[$row['method']]);
            }
        }
        foreach ($rows as $row) {
            $this->orders->approveDomain($row['id']);
        }
        // 再発行では、以前の認証を引き継いで、確認するドメインが 1 つも残っていないことがある
        foreach ($certificateIds as $certificateId) {
            $this->orders->issueIfValidated($certificateId);
        }
    }

    /**
     * 未完了のドメイン認証の方法を変える。
     *
     * @param array<int,array<string,mixed>> $rows
     * @param bool $renew 使える乱数が残っていても作り直す
     * @return array<string,mixed> token と token_expires_at。メール認証なら空
     */
    private function change(array $rows, string $method, bool $renew): array
    {
        $token = [];
        if ($method !== 'email') {
            $current = self::current($rows);
            $isUsable = !$renew && $current['token'] !== '' && $current['token_expires_at'] > time();
            $token = $isUsable
                ? ['token' => $current['token'], 'token_expires_at' => $current['token_expires_at']]
                : self::randomValue();
        }
        foreach ($rows as $row) {
            $isSame = $row['method'] === $method && ($token === [] || $row['token'] === $token['token']);
            if ($row['status'] !== 'approved' && !$isSame) {
                $this->orders->changeDcv($row['id'], ['method' => $method] + $token);
            }
        }
        return $token;
    }

    /**
     * 状態を代表する 1 件。未完了のものがあれば、それを優先する。
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<string,mixed>
     */
    private static function current(array $rows): array
    {
        foreach ($rows as $row) {
            if ($row['status'] !== 'approved') {
                return $row;
            }
        }
        return $rows[0];
    }

    /**
     * ドメイン ID に対応するドメイン認証（新しい順）。
     *
     * @param bool $pendingOnly 審査中の証明書のものだけに絞る
     * @return array<int,array<string,mixed>> 1 件以上
     */
    private function domainRows(string $domainId, bool $pendingOnly = false): array
    {
        $rows = $this->app->db->all(
            "SELECT dcv.*, domains.name AS domain_name, certificates.order_id, certificates.created_at,
                 certificates.status AS certificate_status
             FROM dcv JOIN domains ON domains.id = dcv.domain_id
             JOIN certificates ON certificates.id = dcv.certificate_id
             JOIN orders ON orders.id = certificates.order_id
             WHERE dcv.domain_id = ? AND orders.provider = 'digicert' ORDER BY dcv.id DESC",
            [self::id($domainId)]
        );
        if ($rows === []) {
            throw ApiError::notFound('domain');
        }
        $pending = array_values(array_filter($rows, static fn (array $r): bool => $r['certificate_status'] === 'pending'));
        if ($pendingOnly && $pending === []) {
            throw new ApiError(400, 'domain_not_pending', 'The domain is not pending validation.');
        }
        $this->app->operation->orderId = ($pending[0] ?? $rows[0])['order_id'];
        return $pendingOnly ? $pending : $rows;
    }

    /** @param array<int,array<string,mixed>> $rows */
    private static function requireToken(array $rows): void
    {
        if (self::current($rows)['method'] === 'email') {
            throw new ApiError(400, 'invalid_dcv_method', self::WRONG_METHOD);
        }
    }

    /** @param array<int,array<string,mixed>> $rows */
    private static function requireEmail(array $rows): void
    {
        if (self::current($rows)['method'] !== 'email') {
            throw new ApiError(400, 'invalid_dcv_method', self::WRONG_METHOD);
        }
    }

    /** @param array<string,mixed> $row @return array<int,string> */
    private static function baseEmails(array $row): array
    {
        return array_map(
            static fn (string $mailbox): string => "$mailbox@{$row['domain_name']}",
            Names::DCV_MAILBOXES
        );
    }

    /** @param array<string,mixed> $token */
    private static function orderToken(array $token): Response
    {
        return Response::json([
            'dcv_random_value' => $token['token'],
            'expiration_date' => self::iso($token['token_expires_at']),
        ]);
    }

    /**
     * 実際のメールは送らず、送ったことだけを記録する。
     *
     * @param array<string,mixed> $certificate
     * @param array<int,array<string,mixed>> $rows
     */
    private function auditResend(array $certificate, array $rows): void
    {
        $recipients = [];
        foreach ($rows as $row) {
            if ($row['status'] !== 'approved') {
                $recipients[$row['dns_name']] = $row['email'] !== '' ? [$row['email']] : self::baseEmails($row);
            }
        }
        $this->orders->audit(
            'domain.resend_email',
            'ドメイン認証メールを再送しました（実際には送信しません）',
            $certificate['order_id'],
            $certificate['id'],
            ['recipients' => $recipients]
        );
    }
}
//== lib/Http/Request.php ==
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
//== lib/Http/Response.php ==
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
//== lib/Log.php ==
<?php
declare(strict_types=1);

namespace CertMock;

use CertMock\Http\Request;
use CertMock\Http\Response;
use CertMock\Util\Secrets;

/** HTTP ログ（リクエストとレスポンス）と監査ログ（状態を変えた操作）の書き込み。 */
final class Log
{
    /** 記録する本文の上限（バイト）。大きな本文が続いても、データベースが膨らみすぎないようにする */
    private const MAX_BODY = 1048576;

    private Db $db;
    private Settings $settings;

    public function __construct(Db $db, Settings $settings)
    {
        $this->db = $db;
        $this->settings = $settings;
    }

    /** 処理の前に記録しておき、途中で異常終了したリクエストも残るようにする。 */
    public function begin(Request $request, string $provider): int
    {
        $id = $this->db->insert('http_log', [
            'created_at' => sprintf('%.3F', microtime(true)),
            'provider' => $provider,
            'method' => $request->method,
            'uri' => Secrets::maskUri($request->uri),
            'remote_addr' => $request->remoteAddr,
            'request_headers' => self::json(Secrets::maskHeaders($request->headers)),
            'request_body' => self::body($request->body, [Secrets::class, 'maskBody']),
        ]);
        if ($id % 50 === 0) {
            $this->db->run('DELETE FROM http_log WHERE id <= ?', [$id - max(1, $this->settings->int('log_limit'))]);
        }
        return $id;
    }

    public function finish(Operation $operation, Response $response, float $startedAt): void
    {
        $this->db->update('http_log', (int) $operation->httpLogId, [
            'action' => $operation->action,
            'status' => $response->status,
            'result' => $operation->result,
            'response_headers' => self::json($response->headers),
            'response_body' => $response->status === 204 ? '' : self::body($response->body),
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'order_id' => $operation->orderId,
        ]);
    }

    /** @param array<string,mixed> $detail */
    public function audit(
        Operation $operation,
        string $action,
        string $message,
        ?int $orderId = null,
        ?int $certificateId = null,
        array $detail = []
    ): void {
        $this->db->insert('audit_log', [
            'created_at' => sprintf('%.3F', microtime(true)),
            'actor' => $operation->actor,
            'actor_name' => $operation->actorName,
            'action' => $action,
            'message' => $message,
            'order_id' => $orderId,
            'certificate_id' => $certificateId,
            'http_log_id' => $operation->httpLogId,
            'detail' => self::json($detail),
        ]);
    }

    /** @param mixed $value */
    public static function json($value): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
        return (string) json_encode($value === [] ? new \stdClass() : $value, $flags);
    }

    /** 記録する本文。上限を超えた分は捨てる。 @param (callable(string):string)|null $mask 秘密の値を伏せる処理 */
    private static function body(string $body, ?callable $mask = null): string
    {
        $length = strlen($body);
        $note = '';
        if ($length > self::MAX_BODY) {
            // 文字の途中で切ると、画面でバイナリとみなされる
            $body = (string) preg_replace('/[\xC0-\xFF][\x80-\xBF]{0,2}$/D', '', substr($body, 0, self::MAX_BODY));
            $note = "\n（これより後ろは記録していません。本文全体は " . number_format($length) . ' バイトです）';
        }
        return ($mask === null ? $body : $mask($body)) . $note;
    }
}
//== lib/Operation.php ==
<?php
declare(strict_types=1);

namespace CertMock;

/** いま誰が何をしているか。HTTP ログと監査ログを結び付けるために持ち回る。 */
final class Operation
{
    /** api | admin | system */
    public string $actor;
    /** ログイン名、API キー（伏せ字）、接続元 IP など */
    public string $actorName;
    public ?int $httpLogId = null;
    /** HTTP ログに残す API 名。例: AutoApplySSL, order.create */
    public string $action = '';
    /** HTTP ログに残す結果の要約。例: -4, not_found|order */
    public string $result = '';
    public ?int $orderId = null;

    public function __construct(string $actor, string $actorName = '')
    {
        $this->actor = $actor;
        $this->actorName = $actorName;
    }
}
//== lib/Orders.php ==
<?php
declare(strict_types=1);

namespace CertMock;

use CertMock\Pki\CertificateAuthority;
use CertMock\Pki\Csr;
use LogicException;
use PDOException;
use Throwable;

/**
 * 注文と証明書のライフサイクル。Sectigo と DigiCert の API、管理画面のすべてがここを通して状態を変える。
 *
 *   needs_approval → pending → issued → revoked / expired
 *         └──────────┴→ rejected / canceled
 *
 * 再発行中の注文は reissue_pending になり、発行・却下のどちらでも issued に戻る。
 * ただし Sectigo の注文は、元の証明書を失効したあとで再発行が却下されると revoked になる。
 * 書き込みはすべて呼び出し側のトランザクションの中で行う。
 */
final class Orders
{
    /** まだ発行されていない状態 */
    public const OPEN = ['needs_approval', 'pending'];
    /** 発行されずに終わった状態 */
    private const CLOSED = ['rejected', 'canceled'];

    private const JSON_COLUMNS = ['params', 'dns_names', 'subject'];
    private const DAY = 86400;

    private Db $db;
    private Settings $settings;
    private Log $log;
    private Operation $operation;
    private CertificateAuthority $ca;

    public function __construct(
        Db $db,
        Settings $settings,
        Log $log,
        Operation $operation,
        CertificateAuthority $ca
    ) {
        $this->db = $db;
        $this->settings = $settings;
        $this->log = $log;
        $this->operation = $operation;
        $this->ca = $ca;
    }

    // ---- 参照 ----

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return self::decode($this->db->row('SELECT * FROM orders WHERE id = ?', [$id]));
    }

    /** @return array<string,mixed>|null */
    public function certificate(int $id): ?array
    {
        return self::decode($this->db->row('SELECT * FROM certificates WHERE id = ?', [$id]));
    }

    /** 注文に属する証明書（古い順） @return array<int,array<string,mixed>> */
    public function certificates(int $orderId): array
    {
        $rows = $this->db->all('SELECT * FROM certificates WHERE order_id = ? ORDER BY sequence, id', [$orderId]);
        return array_map([self::class, 'decode'], $rows);
    }

    /**
     * もっとも新しい証明書。再発行の審査中ならその証明書。却下やキャンセルで終わった再発行は数えない。
     *
     * @return array<string,mixed>
     */
    public function latestCertificate(int $orderId): array
    {
        $certificates = $this->certificates($orderId);
        foreach (array_reverse($certificates) as $certificate) {
            if (!in_array($certificate['status'], self::CLOSED, true)) {
                return $certificate;
            }
        }
        return $certificates[0]; // 新規の注文そのものが却下やキャンセルで終わっている
    }

    /** @return array<int,array<string,mixed>> */
    public function dcv(int $certificateId): array
    {
        return $this->db->all(
            'SELECT dcv.*, domains.name AS domain_name FROM dcv JOIN domains ON domains.id = dcv.domain_id
             WHERE certificate_id = ? ORDER BY dcv.id',
            [$certificateId]
        );
    }

    /**
     * @param array<string,mixed>|null $row
     * @return array<string,mixed>|null
     */
    public static function decode(?array $row): ?array
    {
        foreach (self::JSON_COLUMNS as $column) {
            if (isset($row[$column])) {
                $values = json_decode((string) $row[$column], true);
                $row[$column] = is_array($values) ? $values : []; // 壊れた 1 件のせいで、一覧などを表示できなくならないように
            }
        }
        return $row;
    }

    // ---- 受付 ----

    /**
     * 新規注文を登録する。
     *
     * @param array<string,mixed> $order orders の列
     * @param array<string,mixed> $certificate certificates の列（csr は Csr オブジェクト）
     * @param array<int,array<string,mixed>> $dcv dcv の列（domain_id の代わりに base を渡す）
     * @return array<string,mixed> 登録した注文
     */
    public function create(array $order, array $certificate, array $dcv, bool $approved, bool $orgApproved = false): array
    {
        $now = time();
        $status = $approved ? 'pending' : 'needs_approval';
        $orderId = $this->db->insert('orders', [
            'status' => $status,
            'status_changed_at' => $now,
            'org_status' => $order['validation'] === 'dv' ? 'none' : ($orgApproved ? 'approved' : 'pending'),
            'params' => Log::json($order['params']),
            'created_at' => $now,
        ] + $order);
        $certificateId = $this->insertCertificate($orderId, 'new', 0, $status, $certificate, $dcv);
        $this->db->update('orders', $orderId, ['certificate_id' => $certificateId]);

        $name = $certificate['common_name'] !== '' ? $certificate['common_name'] : $certificate['dns_names'][0];
        $this->audit('order.create', "注文を受け付けました（{$order['product_name']} / {$name}）", $orderId, $certificateId);
        if ($approved) {
            $this->schedule($certificateId);
        }
        return $this->required($this->find($orderId));
    }

    /**
     * 発行済みの注文に再発行を登録する。
     *
     * @param array<string,mixed> $certificate
     * @param array<int,array<string,mixed>> $dcv
     */
    public function reissue(int $orderId, array $certificate, array $dcv, bool $approved): int
    {
        $sequence = 1 + (int) $this->db->value('SELECT MAX(sequence) FROM certificates WHERE order_id = ?', [$orderId]);
        $status = $approved ? 'pending' : 'needs_approval';
        $certificateId = $this->insertCertificate($orderId, 'reissue', $sequence, $status, $certificate, $dcv);
        $this->setOrderStatus($orderId, 'reissue_pending');
        $this->audit('certificate.reissue', "再発行を受け付けました（{$sequence} 回目）", $orderId, $certificateId);
        if ($approved) {
            $this->schedule($certificateId);
        }
        return $certificateId;
    }

    /**
     * 未発行の証明書の CSR や対象ドメインを差し替える（証明書 ID は変わらない）。
     *
     * @param array<string,mixed> $certificate
     * @param array<int,array<string,mixed>> $dcv
     */
    public function amend(int $certificateId, array $certificate, array $dcv): void
    {
        $current = $this->required($this->certificate($certificateId));
        $this->db->run('DELETE FROM dcv WHERE certificate_id = ?', [$certificateId]);
        $this->db->update('certificates', $certificateId, $this->certificateColumns($certificate));
        $this->insertDcv($certificateId, $dcv);
        $this->audit('certificate.amend', '未発行の証明書の内容を変更しました', $current['order_id'], $certificateId);
        if ($current['status'] === 'pending') {
            $this->schedule($certificateId);
        }
    }

    // ---- 審査 ----

    /** 承認待ちの証明書を審査（ドメイン認証・組織認証）に進める。 */
    public function startValidation(int $certificateId): void
    {
        $certificate = $this->required($this->certificate($certificateId));
        if ($certificate['status'] !== 'needs_approval') {
            return;
        }
        $this->db->update('certificates', $certificateId, ['status' => 'pending']);
        if ($certificate['kind'] === 'new') {
            $this->setOrderStatus($certificate['order_id'], 'pending');
        }
        $this->schedule($certificateId);
    }

    /**
     * ドメイン認証を完了させる。同じドメインの認証で足りる名前（example.com と www.example.com など）は、
     * まとめて認証済みになる。
     */
    public function approveDomain(int $dcvId): void
    {
        $dcv = $this->required($this->db->row('SELECT * FROM dcv WHERE id = ?', [$dcvId]));
        $certificate = $this->required($this->certificate($dcv['certificate_id']));
        $rows = $this->db->all(
            "SELECT * FROM dcv WHERE certificate_id = ? AND domain_id = ? AND status <> 'approved' ORDER BY id",
            [$certificate['id'], $dcv['domain_id']]
        );
        foreach ($rows as $row) {
            $this->db->update('dcv', $row['id'], ['status' => 'approved', 'approved_at' => time()]);
            $this->audit(
                'domain.approve',
                "ドメイン認証が完了しました（{$row['dns_name']} / {$row['method']}）",
                $certificate['order_id'],
                $certificate['id']
            );
        }
        $this->issueIfValidated($certificate['id']);
    }

    /** 未完了のドメイン認証の方法を変える。 @param array<string,mixed> $values method, email, token, token_expires_at */
    public function changeDcv(int $dcvId, array $values): void
    {
        $values += ['email' => '', 'token' => '', 'token_expires_at' => null];
        $this->db->update('dcv', $dcvId, $values);
        $dcv = $this->required($this->db->row('SELECT * FROM dcv WHERE id = ?', [$dcvId]));
        $certificate = $this->required($this->certificate($dcv['certificate_id']));
        $method = $dcv['method'] . ($dcv['email'] !== '' ? " / {$dcv['email']}" : '');
        $this->audit(
            'domain.change_method',
            "ドメイン認証の方法を変更しました（{$dcv['dns_name']} → {$method}）",
            $certificate['order_id'],
            $certificate['id']
        );
    }

    public function approveOrganization(int $orderId): void
    {
        $this->completeOrganization($this->required($this->find($orderId)));
        $this->issueIfValidated($this->latestCertificate($orderId)['id']);
    }

    /** @param array<string,mixed> $order */
    private function completeOrganization(array $order): void
    {
        if ($order['org_status'] !== 'pending') {
            return;
        }
        $this->db->update('orders', $order['id'], ['org_status' => 'approved']);
        $label = $order['validation'] === 'ev' ? 'EV 審査' : '組織認証';
        $this->audit('organization.approve', "{$label}が完了しました", $order['id']);
        if ($order['organization_id'] !== null) {
            // DigiCert の組織は、以後の注文でも認証済みとして扱われる（EV は OV を兼ねる）
            $organizationId = $order['organization_id'];
            $json = $this->db->value('SELECT validations FROM organizations WHERE id = ?', [$organizationId]);
            $validations = (array) json_decode((string) $json, true);
            foreach ($order['validation'] === 'ev' ? ['ov', 'ev'] : ['ov'] as $type) {
                $validations[$type] = min($validations[$type] ?? time(), time());
            }
            $this->db->update('organizations', $organizationId, ['validations' => Log::json($validations)]);
        }
    }

    /** ドメイン認証と組織認証がすべて済んでいれば発行する。 */
    public function issueIfValidated(int $certificateId): void
    {
        $certificate = $this->required($this->certificate($certificateId));
        $order = $this->required($this->find($certificate['order_id']));
        $pending = (int) $this->db->value(
            "SELECT COUNT(*) FROM dcv WHERE certificate_id = ? AND status <> 'approved'",
            [$certificateId]
        );
        if ($certificate['status'] === 'pending' && $pending === 0 && $order['org_status'] !== 'pending') {
            $this->issue($certificateId);
        }
    }

    // ---- 発行 ----

    /** 残っている認証をすべて完了扱いにして発行する。 */
    public function issue(int $certificateId): void
    {
        $certificate = $this->required($this->certificate($certificateId));
        $order = $this->required($this->find($certificate['order_id']));
        if (!in_array($certificate['status'], self::OPEN, true)) {
            throw new LogicException('未発行の証明書ではありません。');
        }
        if ($certificate['dns_names'] === []) {
            throw new LogicException('ドメイン名を読み取れません。');
        }
        $now = time();
        // 有効期間は両社とも日単位（00:00:00〜23:59:59 GMT）
        $from = intdiv($now, self::DAY) * self::DAY;
        $termStart = $order['term_start'] ?? $from;
        $termEnd = $order['term_end'] ?? $from + $order['term_days'] * self::DAY - 1;
        $params = $certificate['params'];
        $days = min($this->settings->int('max_cert_days'), $params['validity_days'] ?? PHP_INT_MAX);
        $till = min($from + $days * self::DAY - 1, $params['valid_till'] ?? PHP_INT_MAX, $termEnd);
        $till = max($from + self::DAY - 1, $till);

        $issuer = $order['provider'] . '-' . $order['validation'];
        $issued = $this->ca->issue(
            $issuer,
            $order['validation'],
            $certificate['subject'] + ($certificate['common_name'] !== '' ? ['CN' => $certificate['common_name']] : []),
            $certificate['dns_names'],
            Csr::parse($certificate['csr'])->spki,
            $from,
            $till,
            $certificate['signature_hash']
        );

        $this->completeOrganization($order);
        $this->db->run(
            "UPDATE dcv SET status = 'approved', approved_at = ? WHERE certificate_id = ? AND status <> 'approved'",
            [$now, $certificateId]
        );
        $this->db->run(
            "UPDATE requests SET status = 'approved', processed_at = ?
             WHERE certificate_id = ? AND type <> 'revoke' AND status = 'pending'",
            [$now, $certificateId]
        );
        $this->db->update('certificates', $certificateId, $issued + [
            'status' => 'issued', 'issuer' => $issuer, 'auto_issue_at' => null,
            'valid_from' => $from, 'valid_till' => $till, 'issued_at' => $now,
        ]);
        $this->db->update('orders', $order['id'], [
            'certificate_id' => $certificateId,
            'term_start' => $termStart,
            'term_end' => $termEnd,
        ]);
        $this->setOrderStatus($order['id'], 'issued');
        $period = gmdate('Y-m-d', $from) . ' 〜 ' . gmdate('Y-m-d', $till);
        $this->audit('certificate.issue', "証明書を発行しました（{$period}）", $order['id'], $certificateId, [
            'serial' => $issued['serial'], 'thumbprint' => $issued['thumbprint'],
        ]);
    }

    /**
     * 予定時刻を過ぎた自動発行と、契約期間の終了を反映する。
     * 常駐プロセスを持たないため、リクエストを受けるたびに呼び出す。
     */
    public function advance(): void
    {
        $now = time();
        $due = "SELECT id, order_id FROM certificates WHERE auto_issue_at <= ? AND status = 'pending' ORDER BY auto_issue_at, id";
        $expired = "SELECT id FROM orders WHERE status IN ('issued', 'reissue_pending') AND term_end < ?";
        if (!$this->db->row($due, [$now]) && !$this->db->row($expired, [$now])) {
            return; // 書き込みロックを取らずに済ませる
        }
        $requester = $this->operation;
        $this->operation = new Operation('system', '自動処理');
        try {
            $this->db->transaction(function () use ($due, $expired, $now): void {
                foreach ($this->db->all($due, [$now]) as $row) {
                    $this->issueScheduled($row['id'], $row['order_id']);
                }
                foreach ($this->db->all($expired, [$now]) as $row) {
                    $this->expire($row['id']);
                }
            });
        } finally {
            $this->operation = $requester;
        }
    }

    /** 予定時刻を過ぎた証明書を発行する。1 件の失敗で、ほかの注文や管理画面まで止めない。 */
    private function issueScheduled(int $certificateId, int $orderId): void
    {
        try {
            $this->db->savepoint(fn () => $this->issue($certificateId));
        } catch (PDOException $e) {
            throw $e; // この注文だけの問題ではない
        } catch (Throwable $e) {
            error_log("certmock: $e");
            $this->db->update('certificates', $certificateId, ['auto_issue_at' => null]);
            $this->audit(
                'certificate.issue_failed',
                "自動で発行できなかったため、手動での発行に切り替えました（{$e->getMessage()}）",
                $orderId,
                $certificateId
            );
        }
    }

    // ---- 終了 ----

    /**
     * 契約期間を終わらせる。期限が来る前に呼び出せば、期限切れになったときの動作を確認できる。
     * 審査中の再発行は取りやめる。
     */
    public function expire(int $orderId): void
    {
        $order = $this->required($this->find($orderId));
        if (!in_array($order['status'], ['issued', 'reissue_pending'], true)) {
            throw new LogicException('発行済みの注文ではありません。');
        }
        foreach ($this->certificates($orderId) as $certificate) {
            if (in_array($certificate['status'], self::OPEN, true)) {
                $this->close($certificate['id'], 'canceled', '契約期間の終了');
            }
        }
        $this->db->update('orders', $orderId, ['term_end' => min($order['term_end'], time() - 1)]);
        $this->setOrderStatus($orderId, 'expired');
        $this->audit('order.expire', '契約期間が終了しました', $orderId);
    }

    /** 未発行の証明書を却下（rejected）またはキャンセル（canceled）する。 */
    public function close(int $certificateId, string $status, string $reason = ''): void
    {
        $certificate = $this->required($this->certificate($certificateId));
        if (!in_array($certificate['status'], self::OPEN, true)) {
            throw new LogicException('未発行の証明書ではありません。');
        }
        $this->db->update('certificates', $certificateId, [
            'status' => $status, 'auto_issue_at' => null, 'closed_at' => time(), 'close_reason' => $reason,
        ]);
        $this->db->run(
            "UPDATE requests SET status = 'rejected', processor_comment = ?, processed_at = ?
             WHERE certificate_id = ? AND type <> 'revoke' AND status = 'pending'",
            [$reason, time(), $certificateId]
        );
        // 再発行だけを取りやめた場合、注文は元の証明書の状態に戻る
        $this->setOrderStatus(
            $certificate['order_id'],
            $certificate['kind'] === 'new' ? $status : $this->settledStatus($certificate['order_id'])
        );
        $what = $certificate['kind'] === 'new' ? '注文' : '再発行';
        $this->audit(
            'certificate.' . ($status === 'rejected' ? 'reject' : 'cancel'),
            $what . ($status === 'rejected' ? 'を却下しました' : 'をキャンセルしました'),
            $certificate['order_id'],
            $certificateId,
            $reason !== '' ? ['reason' => $reason] : []
        );
    }

    /** 発行済みの証明書を 1 枚だけ失効する。Sectigo では注文も終わることがある（settledStatus() を参照）。 */
    public function revoke(int $certificateId, string $reason = ''): void
    {
        $certificate = $this->required($this->certificate($certificateId));
        if ($certificate['status'] !== 'issued') {
            throw new LogicException('発行済みの証明書ではありません。');
        }
        $this->db->update('certificates', $certificateId, [
            'status' => 'revoked', 'closed_at' => time(), 'close_reason' => $reason,
        ]);
        $order = $this->required($this->find($certificate['order_id']));
        if ($order['status'] !== 'reissue_pending' && $this->settledStatus($order['id']) === 'revoked') {
            $this->setOrderStatus($order['id'], 'revoked');
        }
        $this->audit(
            'certificate.revoke',
            '証明書を失効しました',
            $certificate['order_id'],
            $certificateId,
            ['serial' => $certificate['serial']] + ($reason !== '' ? ['reason' => $reason] : [])
        );
    }

    /** 注文に含まれるすべての証明書を失効し、注文を終了する。 */
    public function revokeAll(int $orderId, string $reason = ''): void
    {
        foreach ($this->certificates($orderId) as $certificate) {
            if ($certificate['status'] === 'issued') {
                $this->revoke($certificate['id'], $reason);
            } elseif (in_array($certificate['status'], self::OPEN, true)) {
                $this->close($certificate['id'], 'canceled', $reason);
            }
        }
        $this->setOrderStatus($orderId, 'revoked');
    }

    // ---- 内部処理 ----

    /** @param array<string,mixed> $detail */
    public function audit(
        string $action,
        string $message,
        ?int $orderId = null,
        ?int $certificateId = null,
        array $detail = []
    ): void {
        $this->log->audit($this->operation, $action, $message, $orderId, $certificateId, $detail);
    }

    /**
     * 発行したことのある注文の、審査中の証明書がないときの状態。
     * Sectigo では、最後に発行した証明書を失効すると注文も終わる。DigiCert では注文は有効なままで、再発行できる。
     */
    private function settledStatus(int $orderId): string
    {
        $order = $this->required($this->find($orderId));
        $current = $this->required($this->certificate((int) $order['certificate_id']));
        return $order['provider'] === 'sectigo' && $current['status'] === 'revoked' ? 'revoked' : 'issued';
    }

    private function setOrderStatus(int $orderId, string $status): void
    {
        $this->db->run(
            'UPDATE orders SET status = ?, status_changed_at = ? WHERE id = ? AND status <> ?',
            [$status, time(), $orderId, $status]
        );
    }

    /** 自動発行の予定時刻を決める。組織認証が済んでいる再発行は、ドメイン認証だけの所要時間とみなす。 */
    private function schedule(int $certificateId): void
    {
        $certificate = $this->required($this->certificate($certificateId));
        $order = $this->required($this->find($certificate['order_id']));
        $delay = $this->settings->issueDelay($order['org_status'] === 'pending' ? $order['validation'] : 'dv');
        $this->db->update('certificates', $certificateId, ['auto_issue_at' => $delay === null ? null : time() + $delay]);
    }

    /**
     * @param array<string,mixed> $certificate
     * @param array<int,array<string,mixed>> $dcv
     */
    private function insertCertificate(
        int $orderId,
        string $kind,
        int $sequence,
        string $status,
        array $certificate,
        array $dcv
    ): int {
        $id = $this->db->insert('certificates', [
            'order_id' => $orderId, 'kind' => $kind, 'sequence' => $sequence, 'status' => $status, 'created_at' => time(),
        ] + $this->certificateColumns($certificate));
        $this->insertDcv($id, $dcv);
        return $id;
    }

    /** @param array<string,mixed> $certificate @return array<string,mixed> */
    private function certificateColumns(array $certificate): array
    {
        /** @var Csr $csr */
        $csr = $certificate['csr'];
        return [
            'common_name' => $certificate['common_name'],
            'dns_names' => json_encode(array_values($certificate['dns_names']), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'csr' => $csr->pem(),
            'csr_hash' => $csr->hash('sha256'),
            'key_hash' => $csr->keyHash(),
            'key_size' => $csr->keySize,
            'unique_value' => $certificate['unique_value'] ?? '',
            'signature_hash' => $certificate['signature_hash'] ?? 'sha256',
            'subject' => Log::json($certificate['subject'] ?? []),
            'params' => Log::json($certificate['params'] ?? []),
        ];
    }

    /** @param array<int,array<string,mixed>> $dcv */
    private function insertDcv(int $certificateId, array $dcv): void
    {
        foreach ($dcv as $row) {
            $approved = !empty($row['approved']);
            $this->db->insert('dcv', [
                'certificate_id' => $certificateId,
                'domain_id' => $this->domainId($row['base']),
                'dns_name' => $row['dns_name'],
                'method' => $row['method'],
                'email' => $row['email'] ?? '',
                'token' => $row['token'] ?? '',
                'token_expires_at' => $row['token_expires_at'] ?? null,
                'status' => $approved ? 'approved' : 'pending',
                'approved_at' => $approved ? time() : null,
            ]);
        }
    }

    /** ドメイン名ごとに一意の ID を振る（同じドメインなら注文をまたいで同じ ID）。 */
    private function domainId(string $name): int
    {
        $id = $this->db->value('SELECT id FROM domains WHERE name = ?', [$name]);
        return $id !== null ? (int) $id : $this->db->insert('domains', ['name' => $name]);
    }

    /**
     * @param array<string,mixed>|null $row
     * @return array<string,mixed>
     */
    private function required(?array $row): array
    {
        if ($row === null) {
            throw new LogicException('対象のデータが見つかりません。');
        }
        return $row;
    }
}
//== lib/Pki/CertificateAuthority.php ==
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
//== lib/Pki/Csr.php ==
<?php
declare(strict_types=1);

namespace CertMock\Pki;

use InvalidArgumentException;

/** PKCS#10 証明書署名要求。 */
final class Csr
{
    private const ATTRIBUTES = [
        '2.5.4.3' => 'CN', '2.5.4.5' => 'serialNumber', '2.5.4.6' => 'C', '2.5.4.7' => 'L', '2.5.4.8' => 'ST',
        '2.5.4.9' => 'STREET', '2.5.4.10' => 'O', '2.5.4.11' => 'OU', '2.5.4.17' => 'postalCode',
        '2.5.4.18' => 'postOfficeBox', '1.2.840.113549.1.9.1' => 'emailAddress',
    ];

    private const SIGNATURES = [
        '1.2.840.113549.1.1.4' => 'md5', '1.2.840.113549.1.1.5' => 'sha1', '1.2.840.113549.1.1.14' => 'sha224',
        '1.2.840.113549.1.1.11' => 'sha256', '1.2.840.113549.1.1.12' => 'sha384', '1.2.840.113549.1.1.13' => 'sha512',
        '1.2.840.10045.4.1' => 'sha1', '1.2.840.10045.4.3.1' => 'sha224', '1.2.840.10045.4.3.2' => 'sha256',
        '1.2.840.10045.4.3.3' => 'sha384', '1.2.840.10045.4.3.4' => 'sha512',
    ];

    private const CURVES = ['1.2.840.10045.3.1.7' => 256, '1.3.132.0.34' => 384, '1.3.132.0.35' => 521];

    public string $der;
    public string $spki;
    /** RSA | EC */
    public string $keyType;
    public int $keySize;
    public string $signatureHash;
    /** @var array<string,array<int,string>> 件名。属性名 => 値の配列 */
    public array $subject = [];
    /** @var array<int,string> SAN に含まれる DNS 名と IP アドレス */
    public array $names = [];

    private function __construct()
    {
    }

    /** ヘッダー行の有無を問わず PEM（Base64）の CSR を読む。 */
    public static function parse(string $input): self
    {
        $base64 = preg_match('/-----BEGIN [^-]+-----(.*?)(?:-----END|$)/s', $input, $m) ? $m[1] : $input;
        $der = base64_decode((string) preg_replace('/\s+/', '', $base64), true);
        if ($der === false || $der === '') {
            throw new CsrException(CsrException::BASE64);
        }

        $csr = new self();
        try {
            $offset = 0;
            $root = Der::read($der, $offset);
            $csr->der = $root['raw'];
            $parts = Der::children(Der::expect($root, Der::SEQUENCE));
            $info = Der::children(Der::expect($parts[0] ?? null, Der::SEQUENCE));
            Der::expect($info[0] ?? null, Der::INTEGER);
            $csr->readSubject(Der::expect($info[1] ?? null, Der::SEQUENCE));
            Der::expect($info[2] ?? null, Der::SEQUENCE);
            $csr->spki = $info[2]['raw'];
            if (isset($info[3])) {
                $csr->readAttributes(Der::expect($info[3], 0xa0));
            }
            $algorithm = Der::children(Der::expect($parts[1] ?? null, Der::SEQUENCE));
            $signatureOid = Der::decodeOid(Der::expect($algorithm[0] ?? null, Der::OID));
            $signature = substr(Der::expect($parts[2] ?? null, Der::BIT_STRING), 1);
            $csr->readPublicKey();
        } catch (InvalidArgumentException $e) {
            throw new CsrException(CsrException::DECODE, $e->getMessage());
        }

        $hash = self::SIGNATURES[$signatureOid] ?? null;
        if ($hash === null) {
            throw new CsrException(CsrException::ALGORITHM, "Unsupported signature algorithm $signatureOid");
        }
        $csr->signatureHash = $hash;
        if (@openssl_verify($parts[0]['raw'], $signature, Der::toPem($csr->spki, 'PUBLIC KEY'), $hash) !== 1) {
            while (openssl_error_string() !== false) {
                // エラーキューを空にする
            }
            throw new CsrException(CsrException::SIGNATURE);
        }
        return $csr;
    }

    public function pem(): string
    {
        return Der::toPem($this->der, 'CERTIFICATE REQUEST');
    }

    /** 件名の属性値（複数ある場合は先頭）。なければ空文字列。 */
    public function attribute(string $name): string
    {
        return $this->subject[$name][0] ?? '';
    }

    public function hash(string $algorithm): string
    {
        return hash($algorithm, $this->der);
    }

    public function keyHash(): string
    {
        return hash('sha256', $this->spki);
    }

    private function readSubject(string $name): void
    {
        foreach (Der::children($name) as $rdn) {
            foreach (Der::children(Der::expect($rdn, Der::SET)) as $attribute) {
                $pair = Der::children(Der::expect($attribute, Der::SEQUENCE));
                $oid = Der::decodeOid(Der::expect($pair[0] ?? null, Der::OID));
                if (isset(self::ATTRIBUTES[$oid], $pair[1])) {
                    $value = trim(Der::decodeString($pair[1]));
                    if ($value !== '') {
                        $this->subject[self::ATTRIBUTES[$oid]][] = $value;
                    }
                }
            }
        }
    }

    private function readAttributes(string $attributes): void
    {
        foreach (Der::children($attributes) as $attribute) {
            $pair = Der::children(Der::expect($attribute, Der::SEQUENCE));
            $oid = Der::decodeOid(Der::expect($pair[0] ?? null, Der::OID));
            // extensionRequest と、古い Windows が使う同等の属性
            if ($oid !== '1.2.840.113549.1.9.14' && $oid !== '1.3.6.1.4.1.311.2.1.14') {
                continue;
            }
            foreach (Der::children(Der::expect($pair[1] ?? null, Der::SET)) as $extensions) {
                foreach (Der::children(Der::expect($extensions, Der::SEQUENCE)) as $extension) {
                    $fields = Der::children(Der::expect($extension, Der::SEQUENCE));
                    if (Der::decodeOid(Der::expect($fields[0] ?? null, Der::OID)) === '2.5.29.17') {
                        $this->readSubjectAltName(Der::expect($fields[count($fields) - 1], Der::OCTET_STRING));
                    }
                }
            }
        }
    }

    private function readSubjectAltName(string $der): void
    {
        foreach (Der::children(Der::expect(Der::read($der), Der::SEQUENCE)) as $name) {
            if ($name['tag'] === 0x82) {
                $this->names[] = strtolower($name['content']);
            } elseif ($name['tag'] === 0x87 && in_array(strlen($name['content']), [4, 16], true)) {
                $this->names[] = (string) inet_ntop($name['content']);
            }
        }
    }

    private function readPublicKey(): void
    {
        $fields = Der::children(Der::expect(Der::read($this->spki), Der::SEQUENCE));
        $algorithm = Der::children(Der::expect($fields[0] ?? null, Der::SEQUENCE));
        $oid = Der::decodeOid(Der::expect($algorithm[0] ?? null, Der::OID));
        $key = substr(Der::expect($fields[1] ?? null, Der::BIT_STRING), 1);
        if ($oid === '1.2.840.113549.1.1.1') {
            $modulus = Der::children(Der::expect(Der::read($key), Der::SEQUENCE))[0] ?? null;
            $bytes = ltrim(Der::expect($modulus, Der::INTEGER), "\0");
            $this->keyType = 'RSA';
            $this->keySize = $bytes === '' ? 0 : (strlen($bytes) - 1) * 8 + strlen(decbin(ord($bytes[0])));
        } elseif ($oid === '1.2.840.10045.2.1') {
            $curve = isset($algorithm[1]) && $algorithm[1]['tag'] === Der::OID
                ? Der::decodeOid($algorithm[1]['content']) : '';
            $this->keyType = 'EC';
            $this->keySize = self::CURVES[$curve] ?? 0;
        } else {
            throw new CsrException(CsrException::ALGORITHM, "Unsupported public key algorithm $oid");
        }
    }
}
//== lib/Pki/CsrException.php ==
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
//== lib/Pki/Der.php ==
<?php
declare(strict_types=1);

namespace CertMock\Pki;

use InvalidArgumentException;

/**
 * ASN.1 DER の最小限の読み書き。
 *
 * PHP の openssl 拡張では CSR の SAN を読めず、証明書の件名・有効期間・シリアル番号も自由に決められないため、
 * モックに必要な範囲だけを自前で扱う。
 */
final class Der
{
    public const INTEGER = 0x02;
    public const BIT_STRING = 0x03;
    public const OCTET_STRING = 0x04;
    public const OID = 0x06;
    public const UTF8_STRING = 0x0c;
    public const PRINTABLE_STRING = 0x13;
    public const IA5_STRING = 0x16;
    public const UNIVERSAL_STRING = 0x1c;
    public const BMP_STRING = 0x1e;
    public const SEQUENCE = 0x30;
    public const SET = 0x31;

    // ---- 書き込み ----

    public static function tlv(int $tag, string $content): string
    {
        $length = strlen($content);
        if ($length < 0x80) {
            return chr($tag) . chr($length) . $content;
        }
        $bytes = ltrim(pack('N', $length), "\0");
        return chr($tag) . chr(0x80 | strlen($bytes)) . $bytes . $content;
    }

    public static function sequence(string ...$items): string
    {
        return self::tlv(self::SEQUENCE, implode('', $items));
    }

    public static function set(string ...$items): string
    {
        return self::tlv(self::SET, implode('', $items));
    }

    /** 符号なし整数（バイト列）を INTEGER にする。 */
    public static function unsigned(string $bytes): string
    {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '' || (ord($bytes[0]) & 0x80)) {
            $bytes = "\0" . $bytes;
        }
        return self::tlv(self::INTEGER, $bytes);
    }

    public static function integer(int $value): string
    {
        return self::unsigned(pack('N', $value));
    }

    public static function boolean(bool $value): string
    {
        return self::tlv(0x01, $value ? "\xff" : "\0");
    }

    public static function null(): string
    {
        return "\x05\x00";
    }

    public static function oid(string $dotted): string
    {
        $parts = array_map('intval', explode('.', $dotted));
        $out = chr($parts[0] * 40 + $parts[1]);
        foreach (array_slice($parts, 2) as $n) {
            $encoded = chr($n & 0x7f);
            while ($n >>= 7) {
                $encoded = chr(0x80 | ($n & 0x7f)) . $encoded;
            }
            $out .= $encoded;
        }
        return self::tlv(self::OID, $out);
    }

    public static function octets(string $bytes): string
    {
        return self::tlv(self::OCTET_STRING, $bytes);
    }

    public static function bits(string $bytes, int $unusedBits = 0): string
    {
        return self::tlv(self::BIT_STRING, chr($unusedBits) . $bytes);
    }

    /** RFC 5280: 2049 年までは UTCTime、以降は GeneralizedTime。 */
    public static function time(int $timestamp): string
    {
        return gmdate('Y', $timestamp) < '2050'
            ? self::tlv(0x17, gmdate('ymdHis\Z', $timestamp))
            : self::tlv(0x18, gmdate('YmdHis\Z', $timestamp));
    }

    public static function context(int $number, string $content, bool $constructed = true): string
    {
        return self::tlv(0x80 | ($constructed ? 0x20 : 0) | $number, $content);
    }

    // ---- 読み込み ----

    /**
     * $offset の位置から要素を 1 つ読み、$offset を次の要素へ進める。
     *
     * @return array{tag:int, content:string, raw:string}
     */
    public static function read(string $der, int &$offset = 0): array
    {
        $start = $offset;
        $total = strlen($der);
        if ($offset + 2 > $total) {
            throw new InvalidArgumentException('Unexpected end of DER data');
        }
        $tag = ord($der[$offset++]);
        if (($tag & 0x1f) === 0x1f) {
            throw new InvalidArgumentException('Multi-byte tags are not supported');
        }
        $length = ord($der[$offset++]);
        if ($length & 0x80) {
            $count = $length & 0x7f;
            if ($count === 0 || $count > 4 || $offset + $count > $total) {
                throw new InvalidArgumentException('Invalid DER length');
            }
            $length = 0;
            while ($count-- > 0) {
                $length = ($length << 8) | ord($der[$offset++]);
            }
        }
        if ($offset + $length > $total) {
            throw new InvalidArgumentException('DER element exceeds the available data');
        }
        $content = (string) substr($der, $offset, $length);
        $offset += $length;
        return ['tag' => $tag, 'content' => $content, 'raw' => (string) substr($der, $start, $offset - $start)];
    }

    /**
     * 構造型の中身をすべて読む。
     *
     * @return array<int,array{tag:int, content:string, raw:string}>
     */
    public static function children(string $content): array
    {
        $items = [];
        $offset = 0;
        while ($offset < strlen($content)) {
            $items[] = self::read($content, $offset);
        }
        return $items;
    }

    /** @param array{tag:int, content:string, raw:string}|null $element */
    public static function expect(?array $element, int $tag): string
    {
        if ($element === null || $element['tag'] !== $tag) {
            throw new InvalidArgumentException(sprintf('Expected DER tag 0x%02x', $tag));
        }
        return $element['content'];
    }

    public static function decodeOid(string $content): string
    {
        if ($content === '') {
            throw new InvalidArgumentException('Empty OID');
        }
        $numbers = [];
        $value = 0;
        foreach (str_split($content) as $char) {
            $byte = ord($char);
            $value = ($value << 7) | ($byte & 0x7f);
            if (!($byte & 0x80)) {
                $numbers[] = $value;
                $value = 0;
            }
        }
        $first = min(2, intdiv($numbers[0], 40));
        return implode('.', array_merge([$first, $numbers[0] - $first * 40], array_slice($numbers, 1)));
    }

    /** 文字列型を UTF-8 にする。 @param array{tag:int, content:string, raw:string} $element */
    public static function decodeString(array $element): string
    {
        $value = $element['content'];
        $format = [self::BMP_STRING => 'n*', self::UNIVERSAL_STRING => 'N*'][$element['tag']] ?? null;
        if ($value === '' || ($format === null && preg_match('//u', $value))) {
            return $value;
        }
        // 中身が Latin-1 の TeletexString も受け付ける。iconv や mbstring がなくても動くよう、文字参照を経由して変換する
        $codePoints = unpack($format ?? 'C*', $value) ?: [];
        return html_entity_decode('&#' . implode(';&#', $codePoints) . ';', ENT_QUOTES, 'UTF-8');
    }

    // ---- PEM ----

    public static function toPem(string $der, string $label, string $eol = "\n"): string
    {
        return "-----BEGIN $label-----$eol" . chunk_split(base64_encode($der), 64, $eol) . "-----END $label-----$eol";
    }

    public static function fromPem(string $pem): string
    {
        return (string) base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $pem), false);
    }
}
//== lib/Sectigo/Api.php ==
<?php
declare(strict_types=1);

namespace CertMock\Sectigo;

use CertMock\Http\Request;
use CertMock\Http\Response;
use CertMock\Services;
use CertMock\Util\Secrets;
use Throwable;

/** https://secure.trust-provider.com/products のモック。 */
final class Api
{
    /** saspSessionID や SID で接続した利用者の名前は、この後ろに ID の先頭を付けたものになる */
    public const SESSION = 'session ';

    private const TEXT_OR_FORM = ['0' => Reply::TEXT, '1' => Reply::FORM];
    private const FORM_ONLY = ['' => Reply::FORM];

    /** 操作ごとに異なるエラー文言（仕様書による） */
    private const UNNAMED_ARGUMENT = [-2 => 'Unrecognised argument!'];
    private const NEWER_WORDING = [
        -1 => 'Request was not made over HTTPS!', -2 => "'%s' is an unrecognized argument!",
    ];

    /** パス => [クラス, メソッド, 引数, responseFormat の値 => 形式（先頭が既定値）, エラー文言] */
    private const OPERATIONS = [
        '!AutoApplySSL' => [Enrollment::class, 'apply', Enrollment::APPLY_PARAMS, self::TEXT_OR_FORM, []],
        '!AutoReplaceSSL' => [
            Enrollment::class, 'replace', Enrollment::REPLACE_PARAMS, self::TEXT_OR_FORM,
            self::UNNAMED_ARGUMENT + [
                -18 => 'The Intranet Server Name may not be a Fully-Qualified Domain Name!',
                -19 => 'The Intranet Server Name may not be an Internet-accessible IP Address!',
            ],
        ],
        'download/CollectSSL' => [
            Certificates::class, 'collect', Certificates::COLLECT_PARAMS, self::TEXT_OR_FORM, self::UNNAMED_ARGUMENT,
        ],
        '!AutoRevokeSSL' => [
            Certificates::class, 'revoke', Certificates::REVOKE_PARAMS, self::TEXT_OR_FORM,
            self::UNNAMED_ARGUMENT + [
                -16 => 'Permission denied!',
                -20 => 'The certificate request has already been rejected!',
                -21 => 'The certificate has already been revoked!',
            ],
        ],
        '!GetDCVEmailAddressList' => [
            Validation::class, 'emailAddressList', Validation::EMAIL_LIST_PARAMS,
            ['1' => Reply::TEXT, '2' => Reply::JSON],
            self::UNNAMED_ARGUMENT + [-19 => 'The Domain Name may not be an Internet-accessible IP Address!'],
        ],
        '!AutoUpdateDCV' => [
            Validation::class, 'update', Validation::UPDATE_PARAMS, self::FORM_ONLY, self::NEWER_WORDING,
        ],
        '!ResendDCVEmail' => [
            Validation::class, 'resend', Validation::RESEND_PARAMS, self::FORM_ONLY, self::NEWER_WORDING,
        ],
        '!GetMDCDomainDetails' => [
            Validation::class, 'details', Validation::DETAILS_PARAMS, ['1' => Reply::FORM, '2' => Reply::JSON],
            self::NEWER_WORDING + [-16 => 'Permission denied!'],
        ],
    ];

    private Services $app;

    public function __construct(Services $app)
    {
        $this->app = $app;
    }

    public static function matches(string $path): bool
    {
        return strncmp($path, '/!', 2) === 0 || strncmp($path, '/download/', 10) === 0;
    }

    public function handle(Request $request): Response
    {
        $path = substr($request->path, 1);
        $this->app->operation->action = ltrim(basename($path), '!');
        if (!isset(self::OPERATIONS[$path])) {
            $this->app->operation->result = 'unknown';
            return Response::text("$path is not implemented by this mock server.\n", 404);
        }
        [$class, $method, $types, $formats, $messages] = self::OPERATIONS[$path];
        $format = (string) reset($formats);
        foreach ($request->post as $name => $value) {
            if (strcasecmp((string) $name, 'responseFormat') === 0 && is_string($value)) {
                $format = $formats[trim($value)] ?? $format; // エラーも指定された形式で返す
            }
        }
        try {
            return $this->app->db->transaction(function () use ($request, $class, $method, $types, $formats, $format): Response {
                $params = $this->authorize($request, $types, $formats);
                return (new $class($this->app, $params, $format, $this->app->operation->actorName))->$method();
            });
        } catch (ApiError $e) {
            $error = $e;
        } catch (Throwable $e) {
            error_log("certmock: $e");
            $error = new ApiError(-14);
        }
        $this->app->operation->result = (string) $error->getCode();
        return Reply::error($format, $error, $messages, $path === '!ResendDCVEmail');
    }

    /**
     * @param array<string,int|string> $types
     * @param array<int|string,string> $formats
     */
    private function authorize(Request $request, array $types, array $formats): Params
    {
        $settings = $this->app->settings;
        if ($settings->enabled('sectigo_require_https') && !$request->https) {
            throw new ApiError(-1);
        }
        if ($request->method !== 'POST') {
            throw new ApiError(-17);
        }
        $params = Params::read($request->post, $types);
        $login = $settings->get('sectigo_login');
        $session = $params->get('saspSessionID') . $params->get('SID');
        if ($session !== '') {
            // セッションを発行する API は再現していないので、認証情報を限定していないときだけ受け付ける
            if ($login !== '') {
                throw new ApiError(-16);
            }
            $this->app->operation->actorName = self::SESSION . substr($session, 0, 4);
        } else {
            $name = $params->need('loginName');
            $password = $params->need('loginPassword');
            if ($login !== '' && ($name !== $login || !Secrets::verify($password, $settings->get('sectigo_password_hash')))) {
                throw new ApiError(-16);
            }
            $this->app->operation->actorName = $name;
        }
        if ($params->has('responseFormat') && !isset($formats[$params->get('responseFormat')])) {
            throw new ApiError(-4, 'responseFormat');
        }
        return $params;
    }
}
//== lib/Sectigo/ApiError.php ==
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
//== lib/Sectigo/Certificates.php ==
<?php
declare(strict_types=1);

namespace CertMock\Sectigo;

use CertMock\Http\Response;
use CertMock\Pki\CertificateAuthority;
use CertMock\Pki\Der;
use CertMock\Util\Zip;

/** 証明書の取得（CollectSSL）と失効（AutoRevokeSSL）。 */
final class Certificates extends Handler
{
    public const COLLECT_PARAMS = self::LOGIN + [
        'orderNumber' => 128, 'certificateID' => Params::INT, 'baseOrderNumber' => Params::INT,
        'queryType' => Params::INT, 'responseType' => Params::INT, 'responseEncoding' => Params::INT,
        'responseFormat' => Params::INT, 'responseMimeType' => 128,
        'showValidityPeriod' => Params::FLAG, 'showFQDN' => Params::FLAG, 'showExtStatus' => Params::FLAG,
        'showMDCDomainDetails' => Params::FLAG, 'showMDCDomainDetails2' => Params::FLAG,
        'showStatusDetails' => Params::FLAG, 'behaviourVersion' => Params::INT,
    ];

    public const REVOKE_PARAMS = self::LOGIN + [
        'saspSessionID' => 16, 'orderNumber' => 128, 'certificateID' => Params::INT, 'serialNumber' => 64,
        'revocationReason' => 1024, 'codeReason' => Params::INT, 'test' => Params::FLAG, 'responseFormat' => Params::INT,
    ];

    private const REASONS = [
        '0' => 'unspecified', '1' => 'keyCompromise', '3' => 'affiliationChanged', '4' => 'superseded',
        '5' => 'cessationOfOperation',
    ];

    public function collect(): Response
    {
        $this->params->need('queryType');
        $queryType = $this->params->choice('queryType', ['0', '1', '2', '3'], '');
        $responseType = $this->params->choice('responseType', ['0', '1', '2', '3'], '3');
        if ($responseType !== '3' && in_array($queryType, ['2', '3'], true)) {
            throw new ApiError(-4, 'responseType');
        }
        $isBinary = $this->params->choice('responseEncoding', ['0', '1'], '0') === '1';
        if ($isBinary && ($queryType !== '1' || !in_array($responseType, ['0', '2'], true))) {
            throw new ApiError(-4, 'responseEncoding');
        }
        $mimeType = $this->params->get('responseMimeType') ?: 'text/plain';
        // 応答には利用者の書いた文字列も載るので、ブラウザーがページやスクリプトとして開く形式は断る
        if (!preg_match('#^[\w.+-]+/[\w.+-]+$#D', $mimeType) || preg_match('#html|xml|xsl|svg|script|^multipart/|^message/#i', $mimeType)) {
            throw new ApiError(-4, 'responseMimeType');
        }
        $this->params->choice('behaviourVersion', ['0', '1'], '0');

        [$order, $certificate] = $this->locate('orderNumber', 'certificateID', 'baseOrderNumber');
        $statuses = ['issued' => $queryType === '0' ? 1 : 2, 'revoked' => -21, 'rejected' => -20, 'canceled' => -20];
        $status = $statuses[$certificate['status']] ?? 0;
        $this->app->operation->result = (string) $status;

        $files = $status === 2 ? $this->files($certificate, $queryType, $responseType) : [];
        if ($isBinary && $status === 2) {
            return new Response(200, (string) reset($files), ['Content-Type' => $mimeType]);
        }
        if ($this->format === Reply::FORM) {
            return $this->collectForm($status, $order, $certificate, $files);
        }
        $response = Reply::text($this->collectText($status, $order, $certificate, $files));
        if ($status > 0) {
            $response->headers['Content-Type'] = $mimeType;
        }
        return $response;
    }

    /**
     * 項目の並び順は仕様書の 2.2 節のとおり。
     *
     * @param array<string,mixed> $order
     * @param array<string,mixed> $certificate
     * @param array<string,string|array<int,string>> $files
     * @return array<int,string|int>
     */
    private function collectText(int $status, array $order, array $certificate, array $files): array
    {
        $showPeriod = $status > 0 && $this->params->flag('showValidityPeriod');
        $lines = [$status];
        if ($status < 0) {
            $lines[] = (new ApiError($status))->describe();
        }
        if ($showPeriod) {
            $lines[] = gmdate('d/m/Y', $certificate['valid_from']) . ' ' . gmdate('d/m/Y', $certificate['valid_till']);
        }
        if ($status > 0 && $this->params->flag('showFQDN')) {
            $lines[] = self::fqdn($certificate);
        }
        foreach ($files as $name => $contents) {
            foreach ((array) $contents as $der) {
                $lines[] = $name === 'zipFile'
                    ? rtrim(chunk_split(base64_encode($der), 64, "\n"))
                    : rtrim(Der::toPem($der, $name === 'pkcs7' ? 'PKCS7' : 'CERTIFICATE'));
            }
        }
        if ($this->params->flag('showExtStatus')) {
            $lines[] = self::certificateStatus($certificate);
            $lines[] = self::validationStatus($order);
        }
        $details = $status === 0 && $order['kind'] === 'multi' ? $this->domainDetails($certificate) : null;
        if ($details !== null && $this->params->flag('showMDCDomainDetails')) {
            $lines[] = $details;
        }
        if ($this->params->flag('showStatusDetails')) {
            array_push($lines, ...array_values($this->statusDetails($order, $certificate)));
        }
        if ($details !== null && $this->params->flag('showMDCDomainDetails2')) {
            $lines[] = $details;
        }
        if ($status > 0) {
            $lines[] = 'Authorized'; // CAA レコードの確認結果
        }
        return array_merge($lines, $showPeriod ? array_values($this->productTerm($order)) : []);
    }

    /**
     * @param array<string,mixed> $order
     * @param array<string,mixed> $certificate
     * @param array<string,string|array<int,string>> $files
     */
    private function collectForm(int $status, array $order, array $certificate, array $files): Response
    {
        $fields = ['errorCode' => $status];
        if ($status < 0) {
            $fields['errorMessage'] = (new ApiError($status))->describe();
        }
        if ($status > 0 && $this->params->flag('showValidityPeriod')) {
            $fields += [
                'notBefore' => $certificate['valid_from'],
                'notAfter' => $certificate['valid_till'],
                'certificateDuration' => intdiv($certificate['valid_till'] - $certificate['valid_from'] + 1, 86400),
            ] + $this->productTerm($order);
        }
        if ($status > 0 && $this->params->flag('showFQDN')) {
            $fields['fqdn'] = self::fqdn($certificate);
        }
        foreach ($files as $name => $contents) {
            $encoded = [];
            foreach ((array) $contents as $der) {
                $encoded[] = rtrim(chunk_split(base64_encode($der), 64, "\n"));
            }
            $fields[$name] = $encoded;
        }
        if ($this->params->flag('showExtStatus')) {
            $fields['certificateStatus'] = self::certificateStatus($certificate);
            $fields['validationStatus'] = self::validationStatus($order);
        }
        if ($status === 0 && $order['kind'] === 'multi') {
            foreach (['showMDCDomainDetails' => 'mdcDomainDetails', 'showMDCDomainDetails2' => 'mdcDomainDetails2'] as $flag => $name) {
                if ($this->params->flag($flag)) {
                    $fields[$name] = $this->domainDetails($certificate);
                }
            }
        }
        if ($this->params->flag('showStatusDetails')) {
            $fields += $this->statusDetails($order, $certificate);
        }
        return Reply::form($fields + ($status > 0 ? ['caaStatus' => 'Authorized'] : []));
    }

    /**
     * 証明書のファイル（すべてバイナリ）。CA 証明書はルート、中間の順。
     *
     * @param array<string,mixed> $certificate
     * @return array<string,string|array<int,string>> URL エンコード形式での項目名 => 内容
     */
    private function files(array $certificate, string $queryType, string $responseType): array
    {
        $chain = array_reverse($this->app->ca->chain($certificate['issuer']));
        $pems = array_merge(array_column($chain, 'pem'), [$certificate['pem']]);
        if ($responseType === '0') {
            $entries = [];
            foreach ($chain as $ca) {
                $entries[preg_replace('/[^A-Za-z0-9]/', '', $ca['name']) . '.crt'] = $ca['pem'];
            }
            $entries[str_replace(['*', '.', ':'], ['STAR', '_', '_'], self::fqdn($certificate)) . '.crt'] = $certificate['pem'];
            return ['zipFile' => Zip::build($entries)];
        }
        if ($responseType === '1') {
            return ['netscapeCertificateSequence' => CertificateAuthority::netscapeSequence($pems)];
        }
        if ($responseType === '2') {
            return ['pkcs7' => CertificateAuthority::pkcs7($pems)];
        }
        $files = [
            'caCertificate' => array_map([Der::class, 'fromPem'], array_slice($pems, 0, -1)),
            'certificate' => Der::fromPem($certificate['pem']),
        ];
        if ($queryType === '2') {
            unset($files['caCertificate']);
        } elseif ($queryType === '3') {
            unset($files['certificate']);
        }
        return $files;
    }

    public function revoke(): Response
    {
        $code = $this->params->choice('codeReason', array_map('strval', array_keys(self::REASONS)), '0');
        [$order, $certificate] = $this->locate('orderNumber', 'certificateID', 'serialNumber');
        if ($order['status'] === 'reissue_pending' && $order['kind'] !== 'multi' && $this->params->has('orderNumber')) {
            // 再発行の審査中は、番号の指す審査中の証明書ではなく、差し替えられる側の有効な証明書を失効する
            $current = $this->orders->certificate((int) $order['certificate_id']);
            $certificate = $current['status'] === 'issued' ? $current : $certificate;
        }
        if ($certificate['status'] === 'revoked') {
            throw new ApiError(-21);
        }
        if (in_array($certificate['status'], ['rejected', 'canceled'], true)) {
            throw new ApiError(-20);
        }
        if ($this->params->flag('test')) {
            return $this->success(); // 失効できるかどうかだけを確かめる
        }
        $reason = rtrim(self::REASONS[$code] . ': ' . $this->params->get('revocationReason'), ': ');
        if ($certificate['status'] === 'issued') {
            $this->orders->revoke($certificate['id'], $reason);
        } else {
            $this->orders->close($certificate['id'], 'rejected', $reason);
        }
        return $this->success();
    }

    /** @param array<string,mixed> $certificate */
    private static function fqdn(array $certificate): string
    {
        return $certificate['common_name'] !== '' ? $certificate['common_name'] : $certificate['dns_names'][0];
    }

    /** 組織の審査状況 @param array<string,mixed> $order */
    private static function validationStatus(array $order): string
    {
        return $order['org_status'] === 'pending' ? 'Awaiting Legal Documents' : 'Complete';
    }

    /** @param array<string,mixed> $certificate */
    private function domainDetails(array $certificate): string
    {
        $details = [];
        foreach ($this->orders->dcv($certificate['id']) as $dcv) {
            $details[] = $dcv['dns_name'] . ' ' . ($dcv['status'] === 'approved' ? 'VALIDATED' : 'NOTVALIDATED');
        }
        return implode(', ', $details);
    }
}
//== lib/Sectigo/Enrollment.php ==
<?php
declare(strict_types=1);

namespace CertMock\Sectigo;

use CertMock\Http\Response;
use CertMock\Orders;
use CertMock\Pki\Csr;
use CertMock\Pki\CsrException;
use CertMock\Util\Names;

/** 証明書の注文（AutoApplySSL）と再発行（AutoReplaceSSL）。 */
final class Enrollment extends Handler
{
    private const PARAMS = self::LOGIN + [
        'saspSessionID' => 16, 'responseFormat' => Params::INT,
        'serverSoftware' => Params::INT, 'csr' => 32767, 'uniqueValue' => 20, 'signatureHash' => 64,
        'commonName' => 64, 'domainNames' => 32767, 'primaryDomainName' => 253, 'maxSubjectCNs' => Params::INT,
        'omitAdditionalFQDN' => Params::FLAG, 'caCertificateID' => Params::INT,
        // 組織情報
        'prioritiseCSRValues' => 1, 'organizationName' => -64, 'organizationalUnitName' => -64, 'postOfficeBox' => -40,
        'streetAddress1' => -128, 'streetAddress2' => -128, 'streetAddress3' => -128, 'localityName' => -128,
        'stateOrProvinceName' => -128, 'postalCode' => -40, 'countryName' => -2, 'dunsNumber' => -20,
        'companyNumber' => -64, 'joiLocalityName' => -128, 'joiStateOrProvinceName' => -128, 'joiCountryName' => -2,
        'assumedName' => -64, 'dateOfIncorporation' => 10,
        // ドメイン認証
        'dcvMethod' => 32, 'dcvEmailAddress' => -255, 'dcvEmailAddresses' => 32767, 'validationTokens' => 32767,
        'dcvTemplateID' => Params::INT,
        // 申請責任者と電話確認
        'appRepForename' => -64, 'appRepSurname' => -64, 'appRepEmailAddress' => -255, 'appRepTelephone' => -32,
        'appRepTitle' => -64, 'appRepFax' => -32, 'appRepOrganizationName' => -255,
        'appRepOrganizationalUnitName' => -64, 'appRepStreetAddress1' => -128, 'appRepStreetAddress2' => -128,
        'appRepStreetAddress3' => -128, 'appRepPostOfficeBox' => -128, 'appRepLocalityName' => -128,
        'appRepStateOrProvinceName' => -128, 'appRepPostalCode' => -40, 'appRepCountryName' => -2,
        'callbackMethod' => -1, 'isAppRepValidated' => Params::FLAG, 'isCallbackCompleted' => Params::FLAG,
        'callBackTemplateID' => Params::INT, 'languageName' => 32, 'IgnoreMasterAccount' => Params::FLAG,
        // 管理用
        'isCustomerValidated' => Params::FLAG, 'foreignOrderNumber' => -64, 'checkFONIsUnique' => Params::FLAG,
        'showCertificateID' => Params::FLAG, 'showCertificateState' => Params::FLAG,
        // eIDAS 証明書用（モックでは使わない）
        'organizationIdentifier' => 100, 'personalIdentifier' => 100, 'semanticsIdentifier' => 100,
        'ncaIdentifier' => 100, 'ncaName' => 100, 'accountServicingRole' => Params::FLAG,
        'paymentInitiationRole' => Params::FLAG, 'accountInformationRole' => Params::FLAG,
        'paymentServiceRole' => Params::FLAG,
    ];

    public const APPLY_PARAMS = self::PARAMS + [
        'product' => 64, 'years' => Params::INT, 'days' => Params::INT, 'servers' => Params::INT,
        'businessCategory' => -1, 'emailAddress' => -255, 'validationEmailAddress' => -255, 'contactEmailAddress' => -255,
        'maCreationTemplateID' => Params::INT, 'doAutoOV' => Params::FLAG, 'disableSWP' => Params::FLAG,
        'test' => Params::FLAG, 'idaEmailAddress' => -255, 'idaTelephoneNumber' => -32, 'idaFaxNumber' => -32,
    ];

    public const REPLACE_PARAMS = self::PARAMS + [
        'orderNumber' => 128, 'ignoreLateOrgDetailsChanges' => Params::FLAG, 'showValidityPeriod' => Params::FLAG,
        'showReplOrderNumber' => Params::FLAG,
        'exactOrder' => 32767, // 廃止済み。指定されても無視される
    ];

    private const SERVER_SOFTWARE_MAX = 36;
    private const SIGNATURE_HASHES = ['NO_PREFERENCE', 'INFER_FROM_CSR', 'PREFER_SHA2', 'PREFER_SHA1', 'REQUIRE_SHA2'];
    /** dcvEmailAddresses / validationTokens での表記 => 認証方法 */
    private const DCV_TOKENS = [
        'HTTPCSRHASH' => 'HTTP_CSR_HASH', 'HTTPSCSRHASH' => 'HTTPS_CSR_HASH',
        'CNAMECSRHASH' => 'CNAME_CSR_HASH', 'DNSTXTRNDVAL' => 'DNSTXT_RANDOM_VALUE',
    ];
    private const BUSINESS_CATEGORIES = ['b' => 'Private Organization', 'c' => 'Government Entity', 'd' => 'Business Entity'];

    /** 件名の属性 => [引数, CSR での属性名] */
    private const ORGANIZATION = [
        'O' => ['organizationName', 'O'], 'OU' => ['organizationalUnitName', 'OU'],
        'POBox' => ['postOfficeBox', 'postOfficeBox'], 'street' => ['streetAddress1', 'STREET'],
        'L' => ['localityName', 'L'], 'ST' => ['stateOrProvinceName', 'ST'],
        'postalCode' => ['postalCode', 'postalCode'], 'C' => ['countryName', 'C'],
    ];

    public function apply(): Response
    {
        $product = Products::parse($this->params->need('product'));
        $termDays = $this->termDays($product);
        $this->serverSoftware(true);
        if ($product['kind'] === 'wildcard' && !in_array((int) $this->params->need('servers'), range(1, 100), true)) {
            throw new ApiError(-4, 'servers');
        }
        $this->params->need('csr');
        $csr = $this->csr();
        [$commonName, $names] = $this->names($product['kind'], $product['validation'], $product['id'], $csr, null);
        $subject = $this->subject($csr, $product['validation'], null);
        $dcv = $this->dcv($product['kind'], $names, $commonName);
        $uniqueValue = $this->uniqueValue($csr, null);
        $this->checkForeignOrderNumber(null);
        $this->checkCallback();

        $years = (int) ceil($termDays / 366);
        $cost = $this->params->flag('test') ? 0 : $product['price'] * $years;
        $order = $this->orders->create([
            'provider' => 'sectigo',
            'account' => $this->account,
            'product' => (string) $product['id'],
            'product_name' => $product['name'],
            'validation' => $product['validation'],
            'kind' => $product['kind'],
            'term_days' => $termDays,
            'price' => number_format($cost, 2, '.', ''),
            'external_number' => $this->params->get('foreignOrderNumber'),
            'params' => $this->params->toArray(),
        ], [
            'common_name' => $commonName, 'dns_names' => $names, 'csr' => $csr,
            'unique_value' => $uniqueValue, 'subject' => $subject,
        ], $dcv, true);
        $this->app->operation->orderId = $order['id'];

        return $this->success([
            'orderNumber' => $order['id'],
            'totalCost' => $order['price'],
            'expectedDeliveryTime' => $this->expectedDeliveryTime($product['validation']),
        ] + $this->certificateFields((int) $order['certificate_id']));
    }

    public function replace(): Response
    {
        $this->params->need('orderNumber');
        // 枝番（1234repl#1）が付いていても、再発行の対象は注文全体
        [$order] = $this->locate('orderNumber');
        $previous = $this->orders->latestCertificate($order['id']);
        if ($order['status'] === 'expired') {
            throw new ApiError(-36);
        }
        if (!in_array($order['status'], ['pending', 'issued', 'reissue_pending'], true)) {
            throw new ApiError(-4, 'orderNumber');
        }
        $this->serverSoftware(false);

        $validation = $order['validation'];
        $csr = $this->params->has('csr') ? $this->csr() : Csr::parse($previous['csr']);
        [$commonName, $names] = $this->names($order['kind'], $validation, (int) $order['product'], $csr, $previous);
        $subject = $this->subject($csr, $validation, $previous['subject']);
        $certificate = [
            'common_name' => $commonName, 'dns_names' => $names, 'csr' => $csr,
            'unique_value' => $this->uniqueValue($csr, $previous), 'subject' => $subject,
        ];
        $dcv = $this->reuseDcv($order['id'], $csr, $this->dcv($order['kind'], $names, $commonName));
        $this->checkForeignOrderNumber($order);
        $this->checkCallback();

        if (in_array($previous['status'], Orders::OPEN, true)) {
            $this->orders->amend($previous['id'], $certificate, $dcv);
            $certificateId = $previous['id'];
        } else {
            $certificateId = $this->orders->reissue($order['id'], $certificate, $dcv, true);
        }
        if ($this->params->has('foreignOrderNumber')) {
            $this->app->db->update('orders', $order['id'], ['external_number' => $this->params->get('foreignOrderNumber')]);
        }

        // 組織認証が済んでいれば、残るのはドメイン認証だけ
        $hours = $this->expectedDeliveryTime($order['org_status'] === 'pending' ? $validation : 'dv');
        $fields = ['expectedDeliveryTime' => $hours] + $this->certificateFields($certificateId);
        if ($this->params->flag('showValidityPeriod')) {
            $fields += $this->productTerm($order);
        }
        if ($this->params->flag('showReplOrderNumber')) {
            $sequence = $this->orders->certificate($certificateId)['sequence'];
            $isNumbered = $order['kind'] === 'multi' && $sequence > 0;
            $fields['replOrderNumber'] = $order['id'] . ($isNumbered ? "repl#$sequence" : '');
        }
        return $this->success($fields);
    }

    /** @param array{id:int, name:string, validation:string, kind:string, price:int} $product */
    private function termDays(array $product): int
    {
        if ($product['id'] === Products::TRIAL) {
            return 90;
        }
        if ($this->params->has('days')) {
            return (int) $this->params->choice('days', ['365', '730', '1095', '1461', '1826'], '');
        }
        $this->params->need('years');
        return 365 * (int) $this->params->choice('years', ['1', '2', '3'], '');
    }

    private function serverSoftware(bool $required): void
    {
        if ($required) {
            $this->params->need('serverSoftware');
        }
        $value = (int) $this->params->get('serverSoftware');
        if ($this->params->has('serverSoftware') && $value !== -1 && ($value < 1 || $value > self::SERVER_SOFTWARE_MAX)) {
            throw new ApiError(-4, 'serverSoftware');
        }
        $this->params->choice('signatureHash', self::SIGNATURE_HASHES, 'NO_PREFERENCE');
    }

    private function csr(): Csr
    {
        try {
            $csr = Csr::parse($this->params->get('csr'));
        } catch (CsrException $e) {
            $codes = [
                CsrException::BASE64 => -9, CsrException::DECODE => -10,
                CsrException::ALGORITHM => -11, CsrException::SIGNATURE => -12,
            ];
            throw new ApiError($codes[$e->reason] ?? -10);
        }
        $supported = $csr->keyType === 'RSA'
            ? $csr->keySize >= 2048 && $csr->keySize <= 8192
            : in_array($csr->keySize, [256, 384], true);
        if (!$supported) {
            throw new ApiError(-13);
        }
        return $csr;
    }

    /**
     * 証明書の CN と SAN を決める。
     *
     * @param array<string,mixed>|null $previous 再発行なら直前の証明書
     * @return array{0:string, 1:array<int,string>} [CN（入れない場合は空）, SAN]
     */
    private function names(string $kind, string $validation, int $product, Csr $csr, ?array $previous): array
    {
        if ($kind === 'multi') {
            return $this->multiDomainNames($validation, $product, $csr, $previous);
        }
        $name = $csr->attribute('CN');
        if ($this->params->has('commonName')) {
            $name = $this->params->get('commonName');
        } elseif ($previous !== null && !$this->params->has('csr')) {
            $name = $previous['common_name'];
        }
        $name = strtolower($name);
        if ($name === '') {
            throw new ApiError(-8);
        }
        if ($kind === 'wildcard' && !Names::isWildcard($name)) {
            throw new ApiError(-6);
        }
        if ($kind === 'single' && strpos($name, '*') !== false) {
            throw new ApiError(-5);
        }
        $source = $this->params->has('commonName') ? 'commonName' : 'csr';
        if ($product === Products::INTRANET) {
            if (Names::isFqdn($name)) {
                throw new ApiError(-18);
            }
            if (Names::isPublicIp($name)) {
                throw new ApiError(-19);
            }
            if (!Names::isIp($name) && !Names::isHostName($name)) {
                throw new ApiError(-4, $source);
            }
            return [$name, [$name]];
        }
        if (Names::isIp($name)) {
            throw new ApiError(-35);
        }
        if (!Names::isFqdn(Names::withoutWildcard($name))) {
            throw new ApiError(-4, $source);
        }
        if ($this->params->flag('omitAdditionalFQDN')) {
            return [$name, [$name]];
        }
        if ($kind === 'wildcard') {
            return [$name, [$name, Names::withoutWildcard($name)]];
        }
        // example.com には www.example.com を、www.example.com には example.com を追加する
        $additional = strncmp($name, 'www.', 4) === 0 ? substr($name, 4) : 'www.' . $name;
        return [$name, Names::isFqdn($additional) ? [$name, $additional] : [$name]];
    }

    /**
     * @param array<string,mixed>|null $previous
     * @return array{0:string, 1:array<int,string>}
     */
    private function multiDomainNames(string $validation, int $product, Csr $csr, ?array $previous): array
    {
        $isUcc = in_array($product, Products::UCC, true);
        $names = $this->params->has('domainNames') ? $this->params->list('domainNames') : $csr->names;
        if ($names === [] && $previous !== null && !$this->params->has('csr')) {
            $names = $previous['dns_names'];
        }
        if ($names === []) {
            throw new ApiError(-3, 'domainNames');
        }
        $names = array_map('strtolower', $names);
        $source = $this->params->has('domainNames') ? 'domainNames' : 'csr';
        foreach ($names as $name) {
            if ($validation === 'ev' && Names::isWildcard($name)) {
                throw new ApiError(-5);
            }
            if ($validation === 'ev' && Names::isIp($name)) {
                throw new ApiError(-35);
            }
            if (!Names::isIp($name) && !Names::isFqdn(Names::withoutWildcard($name))) {
                throw new ApiError(-4, $source);
            }
        }

        $primary = strtolower($this->params->get('primaryDomainName'));
        if ($primary !== '' && !in_array($primary, $names, true)) {
            throw new ApiError(-4, 'primaryDomainName');
        }
        if ($primary === '' && $isUcc) {
            $primary = strtolower($csr->attribute('CN'));
            if ($primary !== '' && !Names::isFqdn(Names::withoutWildcard($primary))) {
                throw new ApiError(-4, 'csr');
            }
            // dcvEmailAddresses と domainNames の対応を崩さないよう、足りなければ末尾に加える
            $names[] = $primary;
        }
        $count = $this->params->choice('maxSubjectCNs', ['0', '1'], strlen($primary) > 64 ? '0' : '1');
        if ($count === '1' && $primary === '' && $this->params->has('maxSubjectCNs')) {
            throw new ApiError(-3, 'primaryDomainName');
        }
        return [$count === '1' ? $primary : '', array_values(array_unique(array_filter($names, 'strlen')))];
    }

    /**
     * 証明書の件名に載せる組織情報。CSR と引数のどちらを使うかは prioritiseCSRValues に従う。
     *
     * @param array<string,string>|null $previous 再発行なら直前の証明書の件名
     * @return array<string,string> DV では常に空
     */
    private function subject(Csr $csr, string $validation, ?array $previous): array
    {
        // 再発行では Y と N だけが有効
        $priority = strtoupper($this->params->has('prioritiseCSRValues') ? $this->params->get('prioritiseCSRValues') : 'Y');
        if (!in_array($priority, $previous === null ? ['Y', 'N', 'P', 'C'] : ['Y', 'N'], true)) {
            throw new ApiError(-4, 'prioritiseCSRValues');
        }
        $values = [];
        foreach (self::ORGANIZATION as $attribute => [$name, $csrName]) {
            $fromParam = $priority === 'C' ? '' : $this->params->get($name);
            $fromCsr = $priority === 'P' ? '' : $csr->attribute($csrName);
            $values[$attribute] = $priority === 'Y'
                ? ($fromCsr !== '' ? $fromCsr : $fromParam)
                : ($fromParam !== '' ? $fromParam : $fromCsr);
        }

        if ($previous === null) {
            $this->requireOrganization($values, $validation, $priority);
        }
        $countries = ['C' => $values['C'], 'joiCountryName' => $validation === 'ev' ? $this->params->get('joiCountryName') : ''];
        foreach ($countries as $country) {
            if ($country !== '' && !Names::isCountry($country)) {
                throw new ApiError(-7, $country);
            }
        }
        if ($validation === 'dv') {
            return [];
        }

        $subject = ['C' => strtoupper($values['C']), 'ST' => $values['ST'], 'L' => $values['L'], 'O' => $values['O']];
        if ($validation === 'ev') {
            $category = strtolower($this->params->get('businessCategory'));
            if ($category !== '' && !isset(self::BUSINESS_CATEGORIES[$category])) {
                throw new ApiError(-4, 'businessCategory');
            }
            $subject += [
                'businessCategory' => self::BUSINESS_CATEGORIES[$category] ?? ($previous === null ? self::BUSINESS_CATEGORIES['b'] : ''),
                'jurisdictionC' => strtoupper($this->params->get('joiCountryName')),
                'jurisdictionST' => $this->params->get('joiStateOrProvinceName'),
                'jurisdictionL' => $this->params->get('joiLocalityName'),
                'serialNumber' => $this->params->get('companyNumber'),
            ];
        }
        if ($previous !== null) {
            // 指定のない項目は直前の証明書の値を引き継ぐ
            $subject = $this->params->flag('ignoreLateOrgDetailsChanges')
                ? $previous
                : array_filter($subject, 'strlen') + $previous;
        }
        return array_filter($subject, 'strlen');
    }

    /** @param array<string,string> $values */
    private function requireOrganization(array $values, string $validation, string $priority): void
    {
        if ($validation === 'dv' && !$this->app->settings->enabled('sectigo_dv_requires_org')) {
            return;
        }
        foreach (['O', 'street', 'L', 'postalCode', 'C'] as $attribute) {
            // localityName と stateOrProvinceName はどちらか一方があればよい
            if ($values[$attribute] === '' && !($attribute === 'L' && $values['ST'] !== '')) {
                throw $priority === 'C' ? new ApiError(-8) : new ApiError(-3, self::ORGANIZATION[$attribute][0]);
            }
        }
        if ($validation === 'ev') {
            $this->params->need('joiCountryName');
            $this->params->need('companyNumber');
            $date = $this->params->get('dateOfIncorporation');
            if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
                throw new ApiError(-4, 'dateOfIncorporation');
            }
        }
    }

    /**
     * ドメイン認証の一覧を作る。
     *
     * @param array<int,string> $names
     * @return array<int,array<string,mixed>>
     */
    private function dcv(string $kind, array $names, string $commonName): array
    {
        $method = $this->params->choice('dcvMethod', self::DCV_METHODS, 'EMAIL');
        $param = 'dcvMethod';
        if ($kind === 'multi') {
            $param = $this->params->has('validationTokens') ? 'validationTokens' : 'dcvEmailAddresses';
            $choices = $this->multiDomainDcv($param, $names, $method);
        } else {
            $email = $method === 'EMAIL' ? strtolower($this->params->get('dcvEmailAddress')) : '';
            if ($email !== '' && !Names::isDcvEmail($email, $commonName)) {
                throw new ApiError(-4, 'dcvEmailAddress');
            }
            $choices = array_fill_keys($names, [$method, $email]);
        }
        $random = self::randomValue(); // 1 回の申請に含まれるすべてのドメインで共通
        $rows = [];
        foreach ($choices as $name => [$method, $email]) {
            $name = (string) $name; // 数字だけのホスト名は配列のキーで int になる
            if (Names::isWildcard($name) && strncmp($method, 'HTTP', 4) === 0) {
                throw new ApiError(-4, $param);
            }
            $rows[] = [
                'base' => Names::withoutWildcard($name), // *.example.com は example.com と一緒に認証される
                'dns_name' => $name, 'method' => $method, 'email' => $email,
            ] + ($method === 'DNSTXT_RANDOM_VALUE' ? $random : []);
        }
        return $rows;
    }

    /**
     * domainNames と同じ順に並んだ dcvEmailAddresses（または validationTokens）を読む。
     *
     * @param array<int,string> $names
     * @return array<string,array{0:string, 1:string}> ドメイン名 => [認証方法, メールアドレス]
     */
    private function multiDomainDcv(string $param, array $names, string $default): array
    {
        if ($this->params->has('dcvEmailAddresses') && $this->params->has('validationTokens')) {
            throw new ApiError(-4, 'validationTokens');
        }
        $choices = array_fill_keys($names, [$default, '']);
        $values = $this->params->list($param);
        if ($values === []) {
            return $choices;
        }
        // 全ドメインをまとめて指定する値。例: ALLHTTPCSRHASH
        $token = strtoupper($values[0]);
        if (count($values) === 1 && strncmp($token, 'ALL', 3) === 0 && isset(self::DCV_TOKENS[substr($token, 3)])) {
            return array_fill_keys($names, [self::DCV_TOKENS[substr($token, 3)], '']);
        }
        $requested = array_map('strtolower', $this->params->list('domainNames')) ?: $names;
        if (count($values) !== count($requested)) {
            throw new ApiError(-4, $param);
        }
        foreach ($requested as $i => $name) {
            // 単一ドメインの注文と違い、宛先に使えないアドレスでも注文は受け付けられる（メールが送られないだけ）
            $method = self::DCV_TOKENS[strtoupper($values[$i])] ?? null;
            $choices[$name] = $method !== null ? [$method, ''] : ['EMAIL', strtolower($values[$i])];
        }
        return $choices;
    }

    /**
     * 同じ鍵による再発行では、認証済みのドメインをもう一度認証しなくてよい。
     *
     * @param array<int,array<string,mixed>> $dcv
     * @return array<int,array<string,mixed>>
     */
    private function reuseDcv(int $orderId, Csr $csr, array $dcv): array
    {
        $approved = array_column($this->app->db->all(
            "SELECT dns_name FROM dcv JOIN certificates ON certificates.id = dcv.certificate_id
             WHERE order_id = ? AND key_hash = ? AND dcv.status = 'approved'",
            [$orderId, $csr->keyHash()]
        ), 'dns_name');
        foreach ($dcv as $i => $row) {
            $dcv[$i]['approved'] = in_array($row['dns_name'], $approved, true);
        }
        return $dcv;
    }

    /**
     * 認証トークンを一意にするための値。以前と同じ CSR が使われたのに指定がなければ生成して返す。
     *
     * @param array<string,mixed>|null $previous
     */
    private function uniqueValue(Csr $csr, ?array $previous): string
    {
        $value = $this->params->get('uniqueValue');
        if (!preg_match('/^[A-Za-z0-9]*$/D', $value)) {
            throw new ApiError(-4, 'uniqueValue');
        }
        $used = array_column($this->app->db->all(
            "SELECT unique_value FROM certificates JOIN orders ON orders.id = certificates.order_id
             WHERE provider = 'sectigo' AND csr_hash = ?",
            [$csr->hash('sha256')]
        ), 'unique_value');
        if ($value !== '') {
            if (in_array($value, $used, true)) {
                throw new ApiError(-55);
            }
            return $value;
        }
        return $used === [] ? '' : bin2hex(random_bytes(10));
    }

    /** @param array<string,mixed>|null $order 再発行ならその注文 */
    private function checkForeignOrderNumber(?array $order): void
    {
        $number = $this->params->get('foreignOrderNumber');
        if ($number === '' || !$this->params->flag('checkFONIsUnique')) {
            return;
        }
        $accounts = array_column($this->app->db->all(
            "SELECT DISTINCT account FROM orders WHERE provider = 'sectigo' AND external_number = ? AND id <> ?",
            [$number, $order['id'] ?? 0]
        ), 'account');
        if (array_filter($accounts, [$this, 'owns']) !== []) {
            throw new ApiError(-4, 'foreignOrderNumber');
        }
    }

    private function checkCallback(): void
    {
        if ($this->params->has('callbackMethod') && !preg_match('/^[TL]$/iD', $this->params->get('callbackMethod'))) {
            throw new ApiError(-4, 'callbackMethod');
        }
        if ($this->params->flag('isCallbackCompleted') && !$this->params->flag('isAppRepValidated')) {
            throw new ApiError(-4, 'isAppRepValidated');
        }
        $country = $this->params->get('appRepCountryName');
        if ($country !== '' && !Names::isCountry($country)) {
            throw new ApiError(-7, $country);
        }
    }

    /** 発行までの見込み時間（時間）。実際の待ち時間は管理画面の設定で決まる。 */
    private function expectedDeliveryTime(string $validation): int
    {
        if ($validation === 'dv') {
            return 1;
        }
        return $validation === 'ev' ? 240 : ($this->params->flag('isCustomerValidated') ? 24 : 48);
    }

    /** @return array<string,string|int> */
    private function certificateFields(int $certificateId): array
    {
        $certificate = $this->orders->certificate($certificateId);
        $fields = [];
        if ($this->params->flag('showCertificateID')) {
            $fields['certificateID'] = $certificateId;
        }
        if ($this->params->flag('showCertificateState')) {
            $fields['certificateStatus'] = self::certificateStatus($certificate);
        }
        if ($certificate['unique_value'] !== '') {
            $fields['uniqueValue'] = $certificate['unique_value'];
        }
        return $fields;
    }
}
//== lib/Sectigo/Handler.php ==
<?php
declare(strict_types=1);

namespace CertMock\Sectigo;

use CertMock\Http\Response;
use CertMock\Orders;
use CertMock\Services;

/** 各操作の処理に共通する部分。 */
abstract class Handler
{
    protected const LOGIN = ['loginName' => 64, 'loginPassword' => 128];

    protected const DCV_METHODS = ['EMAIL', 'HTTP_CSR_HASH', 'HTTPS_CSR_HASH', 'CNAME_CSR_HASH', 'DNSTXT_RANDOM_VALUE'];

    protected Services $app;
    protected Orders $orders;
    protected Params $params;
    /** Reply の形式 */
    protected string $format;
    /** 注文の持ち主（loginName） */
    protected string $account;

    public function __construct(Services $app, Params $params, string $format, string $account)
    {
        $this->app = $app;
        $this->orders = $app->orders;
        $this->params = $params;
        $this->format = $format;
        $this->account = $account;
    }

    /**
     * 注文番号などで指定された証明書を探す。見つからないものや他のアカウントのものは「引数が不正」として扱う。
     *
     * @param string ...$names 指定に使える引数。どれか 1 つは必須
     * @return array{0:array<string,mixed>, 1:array<string,mixed>} [注文, 証明書]
     */
    protected function locate(string ...$names): array
    {
        $given = array_values(array_filter($names, [$this->params, 'has']));
        if ($given === []) {
            throw new ApiError(-3, $names[0]);
        }
        $value = $this->params->get($given[0]);
        $order = null;
        $certificate = null;
        if ($given[0] === 'certificateID') {
            $certificate = $this->orders->certificate((int) $value);
        } elseif ($given[0] === 'serialNumber') {
            $serial = ltrim(strtoupper(str_replace(':', '', $value)), '0');
            $id = $this->app->db->value("SELECT id FROM certificates WHERE LTRIM(serial, '0') = ?", [$serial]);
            $certificate = $id === null ? null : $this->orders->certificate((int) $id);
        } elseif (preg_match('/^(\d{1,18})(?:repl#(\d{1,9}))?$/iD', $value, $m)) {
            $order = $this->orders->find((int) $m[1]);
            $certificate = $order === null ? null : $this->pick($order, $given[0], $m[2] ?? '');
        }
        $order = $order ?? ($certificate === null ? null : $this->orders->find($certificate['order_id']));
        if (
            $order === null || $certificate === null
            || $order['provider'] !== 'sectigo' || !$this->owns($order['account'])
        ) {
            throw new ApiError(-4, $given[0]);
        }
        $this->app->operation->orderId = $order['id'];
        return [$order, $certificate];
    }

    /** この利用者の注文か。セッションからは利用者を特定できないので、どちらかがセッションなら本人のものとみなす。 */
    protected function owns(string $account): bool
    {
        $isSession = static fn (string $name): bool => strncmp($name, Api::SESSION, strlen(Api::SESSION)) === 0;
        return $account === $this->account || $isSession($account) || $isSession($this->account);
    }

    /**
     * 注文番号が指す証明書。
     * マルチドメイン製品は再発行のたびに番号が増えるため（1234 → 1234repl#1）、枝番なしは最初の証明書を指す。
     * それ以外の製品は再発行しても番号が変わらず、常に最新の証明書を指す（却下された再発行は除く）。
     *
     * @param array<string,mixed> $order
     * @return array<string,mixed>|null
     */
    private function pick(array $order, string $name, string $replacement): ?array
    {
        if ($name === 'orderNumber' && $order['kind'] === 'multi') {
            foreach ($this->orders->certificates($order['id']) as $certificate) {
                if ($certificate['sequence'] === (int) $replacement) {
                    return $certificate;
                }
            }
            return null;
        }
        return $replacement === '' ? $this->orders->latestCertificate($order['id']) : null;
    }

    /** DNSTXT_RANDOM_VALUE で使う乱数と、その有効期限（30 日） @return array{token:string, token_expires_at:int} */
    protected static function randomValue(): array
    {
        return ['token' => base64_encode(random_bytes(16)), 'token_expires_at' => time() + 30 * 86400];
    }

    /** @param array<string,mixed> $certificate */
    protected static function certificateStatus(array $certificate): string
    {
        $names = ['pending' => 'Awaiting Validation', 'issued' => 'Issued', 'revoked' => 'Revoked'];
        return $names[$certificate['status']] ?? 'NO STATUS';
    }

    /**
     * 審査の進み具合。-1 = 不要、0 = 未完了、1 = 完了、2 = 進行中
     *
     * @param array<string,mixed> $order
     * @param array<string,mixed> $certificate
     * @return array<string,int>
     */
    protected function statusDetails(array $order, array $certificate): array
    {
        $dcv = in_array('pending', array_column($this->orders->dcv($certificate['id']), 'status'), true) ? 2 : 1;
        $approved = $order['org_status'] === 'approved';
        $ov = $order['validation'] === 'ov' ? ($approved ? 1 : 0) : -1;
        $ev = $order['validation'] === 'ev' ? ($approved ? 1 : 0) : -1;
        return [
            'csrStatus' => 1,
            'dcvStatus' => $dcv,
            'ovCallBackStatus' => $ov,
            'organizationValidationStatus' => $order['validation'] === 'dv' ? -1 : ($approved ? 1 : 2),
            'freeDVUPStatus' => -1,
            'evClickThroughStatus' => $ev,
            'brandValStatus' => -1,
            'evLegalExistence' => $ev,
            'evAssumedName' => $ev,
            'evPhysicalExistence' => $ev,
            'evOperationalExistence' => $ev,
            'evSignerApproverRequester' => $ev,
            'evSignerSecondApproval' => $ev,
            'maStatus' => -1,
        ];
    }

    /**
     * 契約期間（showValidityPeriod=Y）。まだ発行されていなければ空。
     *
     * @param array<string,mixed> $order
     * @return array<string,string|int>
     */
    protected function productTerm(array $order): array
    {
        if ($order['term_start'] === null) {
            return [];
        }
        if ($this->format === Reply::TEXT) {
            return ['productTerm' => $order['term_start'] . ' ' . $order['term_end']];
        }
        return [
            'productTermStartDate' => $order['term_start'],
            'productTermEndDate' => $order['term_end'],
            'productTermDuration' => intdiv($order['term_end'] - $order['term_start'] + 1, 86400),
        ];
    }

    /** 1 項目 1 行、または URL エンコード形式の成功応答 @param array<string,string|int> $fields */
    protected function success(array $fields = []): Response
    {
        $this->app->operation->result = '0';
        return $this->format === Reply::FORM
            ? Reply::form(['errorCode' => 0] + $fields)
            : Reply::text(array_merge([0], array_values($fields)));
    }
}
//== lib/Sectigo/Params.php ==
<?php
declare(strict_types=1);

namespace CertMock\Sectigo;

/** リクエストの引数。名前の大文字と小文字は区別しない。 */
final class Params
{
    /** 値の種類。整数の定義は最大長を表し、正なら超過はエラー、負なら超えた分を切り捨てる。 */
    public const FLAG = 'Y/N';
    public const INT = 'integer';

    /** @var array<string,string> 仕様書での表記 => 値 */
    private array $values = [];

    /**
     * @param array<int|string,mixed> $input
     * @param array<string,int|string> $types 仕様書での表記 => 値の種類
     */
    public static function read(array $input, array $types): self
    {
        $names = [];
        foreach (array_keys($types) as $name) {
            $names[strtolower($name)] = $name;
        }
        $params = new self();
        foreach ($input as $key => $value) {
            $name = $names[strtolower((string) $key)] ?? null;
            if ($name === null || !is_string($value)) {
                throw new ApiError(-2, (string) $key);
            }
            $params->values[$name] = $name === 'loginPassword' ? $value : trim($value);
        }
        foreach ($params->values as $name => $value) {
            $params->values[$name] = self::check($name, $value, $types[$name]);
        }
        return $params;
    }

    /** 指定された値。省略時と空文字列は区別せず、どちらも空文字列を返す。 */
    public function get(string $name): string
    {
        return $this->values[$name] ?? '';
    }

    public function has(string $name): bool
    {
        return $this->get($name) !== '';
    }

    public function need(string $name): string
    {
        if (!$this->has($name)) {
            throw new ApiError(-3, $name);
        }
        return $this->get($name);
    }

    public function flag(string $name): bool
    {
        return strtoupper($this->get($name)) === 'Y';
    }

    /**
     * 決められた値のどれかであることを確かめて返す。
     *
     * @param array<int,string> $allowed
     */
    public function choice(string $name, array $allowed, string $default): string
    {
        $value = $this->has($name) ? $this->get($name) : $default;
        if (!in_array($value, $allowed, true)) {
            throw new ApiError(-4, $name);
        }
        return $value;
    }

    /** カンマまたは空白で区切られた値 @return array<int,string> */
    public function list(string $name): array
    {
        return preg_split('/[\s,]+/', $this->get($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** @return array<string,string> 記録用。パスワードと CSR は含まない */
    public function toArray(): array
    {
        $omit = ['loginPassword' => 1, 'saspSessionID' => 1, 'SID' => 1, 'csr' => 1];
        return array_filter(array_diff_key($this->values, $omit), 'strlen');
    }

    /** @param int|string $type */
    private static function check(string $name, string $value, $type): string
    {
        if ($value === '') {
            return '';
        }
        if ($type === self::FLAG) {
            $valid = preg_match('/^[YN]$/iD', $value) === 1;
        } elseif ($type === self::INT) {
            $valid = preg_match('/^-?\d{1,18}$/D', $value) === 1;
        } else {
            $length = preg_match_all('/./us', $value) ?: strlen($value); // mbstring がなくても文字数を数える
            $valid = $type < 0 || $length <= $type;
            if ($type < 0 && $length > -$type) {
                $value = preg_match('/^.{' . -$type . '}/us', $value, $m) ? $m[0] : substr($value, 0, -$type);
            }
        }
        if (!$valid) {
            throw new ApiError(-4, $name);
        }
        return $value;
    }
}
//== lib/Sectigo/Products.php ==
<?php
declare(strict_types=1);

namespace CertMock\Sectigo;

/**
 * AutoApplySSL の product に指定できる製品。
 *
 * 契約によって使える製品コードが異なるので、足りないものは CERTIFICATES に行を足せばよい。
 * eIDAS 証明書（783〜792）は扱わない。
 */
final class Products
{
    public const TRIAL = 43;
    public const INTRANET = 44;
    /** Unified Communications Certificate。CSR の CN を主ドメインとして使う点が Multi-Domain と異なる */
    public const UCC = [361, 492];

    /** 製品コード => [名称, 認証種別, 種類, 1 年あたりの料金（架空の値）] */
    private const CERTIFICATES = [
        488 => ['COMODO SSL Certificate', 'dv', 'single', 50],
        489 => ['COMODO SSL Wildcard Certificate', 'dv', 'wildcard', 200],
        492 => ['COMODO SSL Unified Communications Certificate', 'dv', 'multi', 150],

        337 => ['COMODO EV SSL Certificate', 'ev', 'single', 250],
        410 => ['COMODO EV Multi-Domain SSL Certificate', 'ev', 'multi', 500],

        43 => ['Trial SSL Certificate', 'ov', 'single', 0],
        44 => ['Intranet SSL Certificate', 'ov', 'single', 40],
        24 => ['InstantSSL Certificate', 'ov', 'single', 100],
        34 => ['InstantSSL Pro Certificate', 'ov', 'single', 120],
        7 => ['PremiumSSL Certificate', 'ov', 'single', 150],
        35 => ['PremiumSSL Wildcard Certificate', 'ov', 'wildcard', 400],
        316 => ['PremiumSSL Legacy Certificate', 'ov', 'single', 150],
        322 => ['PremiumSSL Legacy Wildcard Certificate', 'ov', 'wildcard', 400],
        62 => ['EliteSSL Certificate', 'ov', 'single', 150],
        63 => ['GoldSSL Certificate', 'ov', 'single', 180],
        64 => ['PlatinumSSL Certificate', 'ov', 'single', 200],
        65 => ['PlatinumSSL Wildcard Certificate', 'ov', 'wildcard', 450],
        318 => ['PlatinumSSL Legacy Certificate', 'ov', 'single', 200],
        324 => ['PlatinumSSL Legacy Wildcard Certificate', 'ov', 'wildcard', 450],
        335 => ['Multi-Domain SSL Certificate', 'ov', 'multi', 300],
        361 => ['Unified Communications Certificate', 'ov', 'multi', 300],
        583 => ['SectigoSSL OV MDC', 'ov', 'multi', 300],

        510 => ['COMODO AMT SSL Certificate', 'ov', 'single', 150],
        511 => ['COMODO AMT SSL Wildcard Certificate', 'ov', 'wildcard', 400],
        512 => ['COMODO AMT SSL Multi-Domain Certificate', 'ov', 'multi', 300],
    ];

    /** 証明書に追加できる TrustLogo => 組み合わせられる証明書 */
    private const ADD_ONS = [
        490 => [488, 489],
        36 => [24, 34, 7, 35, 316, 322, 62, 63, 64, 65, 318, 324, 583],
        37 => [24, 34, 7, 35, 316, 322, 62, 63, 64, 65, 318, 324, 583],
    ];

    /**
     * カンマ区切りの製品コードを解釈する。証明書がちょうど 1 つ含まれていなければならない。
     *
     * @return array{id:int, name:string, validation:string, kind:string, price:int}
     */
    public static function parse(string $value): array
    {
        $ids = array_map('trim', explode(',', $value));
        $main = array_values(array_filter($ids, static fn (string $id): bool => isset(self::CERTIFICATES[$id])));
        $addOns = array_diff($ids, $main);
        foreach ($addOns as $addOn) {
            if (!in_array((int) ($main[0] ?? 0), self::ADD_ONS[$addOn] ?? [], true)) {
                throw new ApiError(-4, 'product');
            }
        }
        if (count($main) !== 1) {
            throw new ApiError(-4, 'product');
        }
        [$name, $validation, $kind, $price] = self::CERTIFICATES[$main[0]];
        return ['id' => (int) $main[0], 'name' => $name, 'validation' => $validation, 'kind' => $kind, 'price' => $price];
    }
}
//== lib/Sectigo/Reply.php ==
<?php
declare(strict_types=1);

namespace CertMock\Sectigo;

use CertMock\Http\Response;

/** 応答の組み立て。どの形式でも HTTP ステータスは常に 200。 */
final class Reply
{
    public const TEXT = 'text';
    public const FORM = 'form';
    public const JSON = 'json';

    /** 1 行に 1 項目ずつ並べる形式 @param array<int,string|int> $lines */
    public static function text(array $lines): Response
    {
        return Response::text(implode("\n", $lines) . "\n");
    }

    /**
     * URL エンコード形式。値が配列なら同じ名前で繰り返す。
     *
     * @param array<string,string|int|array<int,string>> $fields
     */
    public static function form(array $fields): Response
    {
        $pairs = [];
        foreach ($fields as $name => $values) {
            foreach ((array) $values as $value) {
                $pairs[] = urlencode((string) $name) . '=' . urlencode((string) $value);
            }
        }
        return new Response(200, implode('&', $pairs), ['Content-Type' => 'application/x-www-form-urlencoded']);
    }

    /** @param array<string,mixed> $data */
    public static function json(array $data): Response
    {
        return self::jsonDocument($data, 0, null, null);
    }

    /** @param array<int,string> $overrides この操作だけ異なるエラー文言 */
    public static function error(string $format, ApiError $error, array $overrides, bool $withItem): Response
    {
        $message = $error->describe($overrides);
        if ($format === self::FORM) {
            $item = $withItem && in_array($error->getCode(), [-2, -3, -4], true) ? ['errorItem' => $error->item] : [];
            return self::form(['errorCode' => $error->getCode(), 'errorMessage' => $message] + $item);
        }
        if ($format === self::JSON) {
            return self::jsonDocument(null, $error->getCode(), $message, $error->item !== '' ? $error->item : null);
        }
        return self::text([$error->getCode(), $message]);
    }

    /** @param array<string,mixed>|null $data */
    private static function jsonDocument(?array $data, int $code, ?string $description, ?string $item): Response
    {
        $response = Response::json([
            'data' => $data,
            'error' => ['code' => $code, 'description' => $description, 'item' => $item],
        ]);
        $response->headers['Content-Type'] = 'application/json; charset=UTF-8';
        return $response;
    }
}
//== lib/Sectigo/Validation.php ==
<?php
declare(strict_types=1);

namespace CertMock\Sectigo;

use CertMock\Http\Response;
use CertMock\Orders;
use CertMock\Util\Names;

/** ドメイン認証（DCV）に関する操作。 */
final class Validation extends Handler
{
    public const EMAIL_LIST_PARAMS = self::LOGIN + [
        'saspSessionID' => 16, 'domainName' => 255, 'responseFormat' => Params::INT,
    ];

    public const UPDATE_PARAMS = self::LOGIN + [
        'orderNumber' => 128, 'baseOrderNumber' => Params::INT, 'domainName' => 255, 'newMethod' => 32,
        'newDCVEmailAddress' => 255, 'dcvTemplateID' => Params::INT,
        // 仕様書では 255 文字と 32 文字だが、複数ドメインの指定にはそれより長い値が必要になる
        'domainNames' => 32767, 'newMethods' => 32767, 'newDCVEmailAddresses' => 32767,
    ];

    public const RESEND_PARAMS = self::LOGIN + [
        'orderNumber' => 128, 'baseOrderNumber' => Params::INT, 'dcvEmailAddress' => 255, 'dcvTemplateID' => Params::INT,
    ];

    public const DETAILS_PARAMS = self::LOGIN + [
        'SID' => 16, 'orderNumber' => 128, 'showStatusDetails' => Params::FLAG, 'responseFormat' => Params::INT,
    ];

    private const METHOD_NAMES = [
        'HTTP_CSR_HASH' => 'HTTP CSR Hash', 'HTTPS_CSR_HASH' => 'HTTPS CSR Hash', 'CNAME_CSR_HASH' => 'CNAME CSR Hash',
        'DNSTXT_RANDOM_VALUE' => 'DNS TXT Random Value',
    ];

    /** !GetDCVEmailAddressList */
    public function emailAddressList(): Response
    {
        $name = strtolower(Names::withoutWildcard($this->params->need('domainName')));
        if (Names::isPublicIp($name)) {
            throw new ApiError(-19);
        }
        if (Names::isIp($name) || preg_match('/^[a-z0-9-]+$/D', $name)) {
            throw new ApiError(-37);
        }
        if (!Names::isFqdn($name)) {
            throw new ApiError(-4, 'domainName');
        }
        $this->app->operation->result = '0';
        $emails = Names::dcvEmails($name);
        if ($this->format === Reply::JSON) {
            $levels = [];
            foreach ($emails as $level => $addresses) {
                $levels["level{$level}_email"] = $addresses;
            }
            return Reply::json(['domain_name' => Names::registeredDomain($name)] + $levels);
        }
        $lines = ['0', "domain_name\t" . Names::registeredDomain($name)];
        foreach ($emails as $level => $addresses) {
            foreach ($addresses as $address) {
                $lines[] = "level{$level}_email\t$address";
            }
        }
        return Reply::text($lines);
    }

    /** !AutoUpdateDCV */
    public function update(): Response
    {
        [$order, $certificate] = $this->locateOpen();
        $rows = [];
        $pending = [];
        foreach ($this->orders->dcv($certificate['id']) as $dcv) {
            $rows[$dcv['dns_name']] = $dcv;
            if ($dcv['status'] !== 'approved') {
                $pending[] = $dcv['dns_name'];
            }
        }
        foreach ($this->requestedChanges($order, $pending) as [$name, $method, $email]) {
            $name = strtolower($name);
            $isList = $this->params->has('domainNames');
            if (!isset($rows[$name])) {
                throw new ApiError(-4, $isList ? 'domainNames' : 'domainName');
            }
            if (!in_array($method, self::DCV_METHODS, true)) {
                throw new ApiError(-4, $isList ? 'newMethods' : 'newMethod');
            }
            if ($rows[$name]['status'] === 'approved') {
                throw new ApiError(-47);
            }
            if (Names::isWildcard($name) && strncmp($method, 'HTTP', 4) === 0) {
                throw new ApiError(-126);
            }
            if ($method === 'EMAIL' && !Names::isDcvEmail($email, $name)) {
                throw new ApiError($email === '' ? -3 : -4, $isList ? 'newDCVEmailAddresses' : 'newDCVEmailAddress');
            }
            $values = ['method' => $method];
            if ($method === 'EMAIL') {
                $values['email'] = strtolower($email);
            } elseif ($method === 'DNSTXT_RANDOM_VALUE') {
                $values += self::randomValue();
            }
            $this->orders->changeDcv($rows[$name]['id'], $values);
        }
        return $this->successful();
    }

    /** !ResendDCVEmail */
    public function resend(): Response
    {
        [$order, $certificate] = $this->locateOpen();
        $email = strtolower($this->params->get('dcvEmailAddress'));
        $sent = [];
        foreach ($this->orders->dcv($certificate['id']) as $dcv) {
            if ($dcv['status'] === 'approved') {
                continue;
            }
            if ($email !== '' && Names::isDcvEmail($email, $dcv['dns_name'])) {
                $this->orders->changeDcv($dcv['id'], ['method' => 'EMAIL', 'email' => $email]);
                $sent[] = $email;
            } elseif ($email === '' && $dcv['method'] === 'EMAIL') {
                if ($dcv['email'] === '') {
                    throw new ApiError(-3, 'dcvEmailAddress'); // 一度も宛先が指定されていない
                }
                $sent[] = $dcv['email'];
            }
        }
        if ($email !== '' && $sent === []) {
            throw new ApiError(-4, 'dcvEmailAddress');
        }
        $this->orders->audit(
            'domain.resend_email',
            $sent === []
                ? 'ドメイン認証の再確認を受け付けました'
                : 'ドメイン認証メールの再送を受け付けました（モックは送信しません）',
            $order['id'],
            $certificate['id'],
            $sent === [] ? [] : ['to' => array_values(array_unique($sent))]
        );
        return $this->successful();
    }

    /** !GetMDCDomainDetails */
    public function details(): Response
    {
        [$order, $certificate] = $this->locate('orderNumber');
        $domains = [];
        foreach ($this->orders->dcv($certificate['id']) as $dcv) {
            $isEmail = $dcv['method'] === 'EMAIL';
            $domains[] = [
                'domainName' => $dcv['dns_name'],
                'dcvMethod' => $isEmail ? $dcv['email'] : self::METHOD_NAMES[$dcv['method']],
                'dcvStatus' => $dcv['status'] === 'approved' ? 'Validated' : ($isEmail ? 'Email Sent' : 'Selected'),
            ];
        }
        $details = [];
        if ($this->params->flag('showStatusDetails')) {
            foreach ($this->statusDetails($order, $certificate) as $name => $value) {
                $details[$name === 'dcvStatus' ? 'dcvStatusCode' : $name] = $value;
            }
            unset($details['brandValStatus'], $details['maStatus']);
        }
        $this->app->operation->result = '0';
        if ($this->format === Reply::JSON) {
            return Reply::json(['domains' => $domains] + $details);
        }
        $fields = ['errorCode' => 0];
        foreach ($domains as $i => $domain) {
            foreach ($domain as $name => $value) {
                $fields[($i + 1) . '_' . $name] = $value;
            }
        }
        return Reply::form($fields + $details);
    }

    /** 未発行の証明書だけを対象とする。 @return array{0:array<string,mixed>, 1:array<string,mixed>} */
    private function locateOpen(): array
    {
        [$order, $certificate] = $this->locate('orderNumber', 'baseOrderNumber');
        if (!in_array($certificate['status'], Orders::OPEN, true)) {
            throw new ApiError(-4, 'orderNumber');
        }
        return [$order, $certificate];
    }

    /**
     * @param array<string,mixed> $order
     * @param array<int,string> $pending 認証が済んでいないドメイン。マルチドメイン以外では、これらすべてが対象になる
     * @return array<int,array{0:string, 1:string, 2:string}> [ドメイン, 新しい方法, メールアドレス]
     */
    private function requestedChanges(array $order, array $pending): array
    {
        if ($order['kind'] !== 'multi') {
            $method = $this->params->need('newMethod');
            if ($pending === []) {
                throw new ApiError(-47);
            }
            return array_map(
                fn (string $name): array => [$name, $method, $this->params->get('newDCVEmailAddress')],
                $pending
            );
        }
        if (!$this->params->has('domainNames')) {
            return [[
                $this->params->need('domainName'), $this->params->need('newMethod'), $this->params->get('newDCVEmailAddress'),
            ]];
        }
        $this->params->need('newMethods');
        $domains = $this->params->list('domainNames');
        $methods = $this->params->list('newMethods');
        // メールアドレスは、方法が EMAIL のドメインの分だけを順に並べる
        $emails = $this->params->list('newDCVEmailAddresses');
        if (count($methods) !== count($domains)) {
            throw new ApiError(-4, 'newMethods');
        }
        if (count($emails) > count(array_keys($methods, 'EMAIL', true))) {
            throw new ApiError(-4, 'newDCVEmailAddresses');
        }
        $changes = [];
        foreach ($domains as $i => $domain) {
            $changes[] = [$domain, $methods[$i], $methods[$i] === 'EMAIL' ? (string) array_shift($emails) : ''];
        }
        return $changes;
    }

    private function successful(): Response
    {
        $this->app->operation->result = '0';
        return Reply::form(['errorCode' => 0, 'errorMessage' => 'Successful']);
    }
}
//== lib/Services.php ==
<?php
declare(strict_types=1);

namespace CertMock;

use CertMock\Pki\CertificateAuthority;

/** 1 リクエストの処理に使う部品をまとめたもの。 */
final class Services
{
    public Db $db;
    public Operation $operation;
    public Settings $settings;
    public Log $log;
    public CertificateAuthority $ca;
    public Orders $orders;

    public function __construct(Operation $operation)
    {
        $this->db = Db::open();
        $this->operation = $operation;
        $this->settings = new Settings($this->db);
        $this->log = new Log($this->db, $this->settings);
        $this->ca = new CertificateAuthority($this->db);
        $this->orders = new Orders($this->db, $this->settings, $this->log, $operation, $this->ca);
    }
}
//== lib/Settings.php ==
<?php
declare(strict_types=1);

namespace CertMock;

/** 管理画面から変更できる動作設定。 */
final class Settings
{
    /** 設定名 => 初期値 */
    public const DEFAULTS = [
        // 受付（承認）から自動発行までの秒数。空なら自動発行せず、管理画面の操作を待つ
        'issue_delay_dv' => '',
        'issue_delay_ov' => '',
        'issue_delay_ev' => '',
        // 証明書 1 枚の最大有効日数（2026 年の業界上限に合わせた両社の上限値）
        'max_cert_days' => '199',
        // HTTP ログの保存件数
        'log_limit' => '5000',

        // 空なら、空でない任意の認証情報を受け付ける
        'sectigo_login' => '',
        'sectigo_password_hash' => '',
        'sectigo_require_https' => '0',
        // 仕様書どおり、DV でも組織情報（organizationName など）を必須にする
        'sectigo_dv_requires_org' => '1',

        'digicert_api_key_hash' => '',
        // CertCentral の「承認者からの申請を自動承認する」に相当
        'digicert_auto_approve' => '0',
        // 組織とドメインを事前認証済みとして扱い、承認が不要なら即時発行する
        'digicert_prevalidated' => '0',
        // check-dcv の結果（1 = 確認できた、0 = 確認できない）
        'digicert_check_dcv_ok' => '1',
    ];

    private Db $db;
    /** @var array<string,string> */
    private array $values;

    public function __construct(Db $db)
    {
        $this->db = $db;
        $this->values = self::DEFAULTS;
        foreach ($db->all('SELECT name, value FROM settings') as $row) {
            if (isset(self::DEFAULTS[$row['name']])) {
                $this->values[$row['name']] = (string) $row['value'];
            }
        }
    }

    public function get(string $name): string
    {
        return $this->values[$name];
    }

    public function int(string $name): int
    {
        return (int) $this->values[$name];
    }

    public function enabled(string $name): bool
    {
        return $this->values[$name] === '1';
    }

    /** 自動発行までの秒数。null なら手動発行。 */
    public function issueDelay(string $validation): ?int
    {
        $value = $this->values['issue_delay_' . $validation];
        return $value === '' ? null : max(0, (int) $value);
    }

    public function set(string $name, string $value): void
    {
        $this->db->run('INSERT OR REPLACE INTO settings (name, value) VALUES (?, ?)', [$name, $value]);
        $this->values[$name] = $value;
    }

    /** 管理画面のフォームに埋め込む秘密の値。最初に使うときに作る。 */
    public function adminToken(): string
    {
        $select = "SELECT value FROM settings WHERE name = 'admin_token'";
        $token = $this->db->value($select);
        if ($token === null) {
            // 同時に作られたときは、先に保存されたほうを使う
            $this->db->run("INSERT OR IGNORE INTO settings (name, value) VALUES ('admin_token', ?)", [bin2hex(random_bytes(16))]);
            $token = (string) $this->db->value($select);
        }
        return $token;
    }
}
//== lib/Util/Names.php ==
<?php
declare(strict_types=1);

namespace CertMock\Util;

/** ドメイン名まわりの判定。 */
final class Names
{
    /** ドメイン認証メールの宛先として使えるローカル部（CA/Browser Forum Baseline Requirements 3.2.2.4.4） */
    public const DCV_MAILBOXES = ['admin', 'administrator', 'hostmaster', 'postmaster', 'webmaster'];

    /** 国別 TLD の下で公的なサフィックスとして使われるラベル（co.jp, com.au など） */
    private const SECOND_LEVEL = [
        'ac', 'ad', 'co', 'com', 'ed', 'edu', 'go', 'gob', 'gov', 'gr', 'gv', 'id', 'lg', 'ltd', 'me', 'mil',
        'ne', 'net', 'nhs', 'or', 'org', 'plc', 'sch',
    ];

    /** 都道府県型・地域型 JP ドメイン */
    private const JP_REGIONS = [
        'aichi', 'akita', 'aomori', 'chiba', 'ehime', 'fukui', 'fukuoka', 'fukushima', 'gifu', 'gunma', 'hiroshima',
        'hokkaido', 'hyogo', 'ibaraki', 'ishikawa', 'iwate', 'kagawa', 'kagoshima', 'kanagawa', 'kochi', 'kumamoto',
        'kyoto', 'mie', 'miyagi', 'miyazaki', 'nagano', 'nagasaki', 'nara', 'niigata', 'oita', 'okayama', 'okinawa',
        'osaka', 'saga', 'saitama', 'shiga', 'shimane', 'shizuoka', 'tochigi', 'tokushima', 'tokyo', 'tottori',
        'toyama', 'wakayama', 'yamagata', 'yamaguchi', 'yamanashi',
    ];

    public static function isIp(string $name): bool
    {
        return filter_var($name, FILTER_VALIDATE_IP) !== false;
    }

    public static function isPublicIp(string $name): bool
    {
        return filter_var($name, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    public static function isWildcard(string $name): bool
    {
        return strncmp($name, '*.', 2) === 0;
    }

    public static function withoutWildcard(string $name): string
    {
        return self::isWildcard($name) ? substr($name, 2) : $name;
    }

    /** 公開 DNS で使える FQDN か（ワイルドカードは含まない。国際化ドメインは Punycode で渡すこと）。 */
    public static function isFqdn(string $name): bool
    {
        return strlen($name) <= 253
            && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/iD', $name) === 1;
    }

    /** 社内ネットワークで使うサーバーの名前として扱えるか（server01 など。公開 DNS では使えない _ も認める）。 */
    public static function isHostName(string $name): bool
    {
        return strlen($name) <= 253 && preg_match('/^[a-z0-9_-]{1,63}(?:\.[a-z0-9_-]{1,63})*$/iD', $name) === 1;
    }

    /**
     * レジストリに登録される単位のドメイン（www.example.co.jp → example.co.jp）。
     * 本物は Public Suffix List で判定するが、モックでは主要な形だけを見分ける。
     */
    public static function registeredDomain(string $name): string
    {
        $labels = explode('.', strtolower(self::withoutWildcard($name)));
        $count = count($labels);
        if ($count <= 2) {
            return implode('.', $labels);
        }
        [$second, $tld] = array_slice($labels, -2);
        $isSuffix = strlen($tld) === 2
            && (in_array($second, self::SECOND_LEVEL, true) || ($tld === 'jp' && in_array($second, self::JP_REGIONS, true)));
        return implode('.', array_slice($labels, $isSuffix ? -3 : -2));
    }

    /**
     * ドメイン認証メールの宛先候補。キーはドメインの階層（example.com なら 2）。
     *
     * @return array<int,array<int,string>>
     */
    public static function dcvEmails(string $name): array
    {
        $labels = explode('.', strtolower(self::withoutWildcard($name)));
        $emails = [];
        $lowest = min(count($labels), max(2, substr_count(self::registeredDomain($name), '.') + 1));
        for ($level = $lowest; $level <= count($labels); $level++) {
            $domain = implode('.', array_slice($labels, -$level));
            foreach (self::DCV_MAILBOXES as $mailbox) {
                $emails[$level][] = $mailbox . '@' . $domain;
            }
        }
        return $emails;
    }

    public static function isDcvEmail(string $email, string $name): bool
    {
        return in_array(strtolower($email), array_merge(...array_values(self::dcvEmails($name))), true);
    }

    /** ISO 3166-1 alpha-2 の国コードか。 */
    public static function isCountry(string $code): bool
    {
        $codes = 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW '
            . 'BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ '
            . 'FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ '
            . 'IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH '
            . 'MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL '
            . 'PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD '
            . 'TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW';
        return strlen($code) === 2 && strpos(" $codes ", ' ' . strtoupper($code) . ' ') !== false;
    }
}
//== lib/Util/Secrets.php ==
<?php
declare(strict_types=1);

namespace CertMock\Util;

/**
 * パスワードや API キーなど、秘密の値の扱い。
 *
 * 本番の認証情報を設定したままモックに接続しても残らないよう、ログには伏せ字にして書く。
 */
final class Secrets
{
    private const MASK = '********';
    /** 値を伏せる項目の名前。書き間違えた名前（loginPasswd など）でも残らないよう、広めに取る */
    private const FIELD = '/pass|secret|session|(?:api|dev|access|private)[-_]?key|^(?:sid|cv[vc]2?)$/i';
    private const HEADER = '/auth|cookie|key|pass|secret|session|signature|token/i';
    /** 以前の版が保存したハッシュと見分けるための印 */
    private const HASH_PREFIX = 'sha256:';

    /** 保存用のハッシュ。bcrypt は先頭の 72 バイトしか見ないので、先に SHA-256 で短くしておく。 */
    public static function hash(string $secret): string
    {
        return self::HASH_PREFIX . password_hash(hash('sha256', $secret), PASSWORD_DEFAULT);
    }

    public static function verify(string $secret, string $hash): bool
    {
        $length = strlen(self::HASH_PREFIX);
        return strncmp($hash, self::HASH_PREFIX, $length) === 0
            ? password_verify(hash('sha256', $secret), substr($hash, $length))
            : password_verify($secret, $hash);
    }

    /** どのキーかを見分けられるよう、十分に長い値は先頭 4 文字だけ残す。空の値は、指定がなかったと分かるように空のままにする。 */
    public static function mask(string $secret): string
    {
        return $secret === '' ? '' : (strlen($secret) >= 16 ? substr($secret, 0, 4) : '') . self::MASK;
    }

    /**
     * @param array<string,string> $headers
     * @return array<string,string>
     */
    public static function maskHeaders(array $headers): array
    {
        foreach ($headers as $name => $value) {
            // Referer のように、URL の引数を含むヘッダーもある
            $headers[$name] = preg_match(self::HEADER, (string) $name) === 1 ? self::mask($value) : self::maskUri($value);
        }
        return $headers;
    }

    public static function maskUri(string $uri): string
    {
        return self::orNotice(self::maskPairs($uri));
    }

    /** 本文の形式は、Content-Type の付け間違いに左右されないよう、内容から見分ける。 */
    public static function maskBody(string $body): string
    {
        if (stripos($body, 'Content-Disposition:') !== false && preg_match('/^--[^\r\n]++/m', $body, $m) === 1) {
            return self::maskMultipart($body, $m[0]);
        }
        if (preg_match('/^\s*+[{\[]/', $body) === 1) {
            $data = json_decode($body, false, 512, JSON_BIGINT_AS_STRING);
            if ($data !== null) {
                $count = 0;
                $data = self::maskValue($data, '', false, $count);
                $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
                return $count === 0 ? $body : self::orNotice(json_encode($data, $flags) ?: null);
            }
        }
        $text = self::maskMarkup($body);
        return self::orNotice($text === null ? null : self::maskPairs($text));
    }

    /** name=value を & でつないだもの（フォームの本文、URL の引数）。 */
    private static function maskPairs(string $text): ?string
    {
        $pairs = explode('&', $text);
        foreach ($pairs as $i => $pair) {
            // 名前の始まりを (?<!…) で限るのは、長い本文を何度も調べ直さないため
            if (preg_match_all('~(?<![^=?#/;\s])[^=?#/;\s]++(?==.)~s', $pair, $names, PREG_OFFSET_CAPTURE) === false) {
                return null;
            }
            foreach ($names[0] as [$name, $offset]) {
                if (self::isSecret(urldecode($name))) {
                    $pairs[$i] = substr($pair, 0, $offset + strlen($name) + 1) . self::MASK;
                    break;
                }
            }
        }
        return implode('&', $pairs);
    }

    private static function maskMultipart(string $body, string $delimiter): string
    {
        $parts = explode($delimiter, $body);
        foreach ($parts as $i => $part) {
            if (preg_match('/\r?\n\r?\n/', $part, $m, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }
            $head = substr($part, 0, $m[0][1] + strlen($m[0][0]));
            $isSecret = preg_match('/\bname="?([^";\r\n]++)/i', $head, $m) === 1 && self::isSecret($m[1]);
            if ($isSecret && trim(substr($part, strlen($head))) !== '') {
                $parts[$i] = $head . self::MASK . "\r\n";
            }
        }
        return implode($delimiter, $parts);
    }

    /**
     * JSON の値を、入れ子の中まで調べて伏せる。
     *
     * @param mixed $value
     * @param int $count 伏せた数を加える
     * @return mixed
     */
    private static function maskValue($value, string $name, bool $isInCard, int &$count)
    {
        if ($value !== null && $value !== '' && self::isSecret($name, $isInCard)) {
            $count++;
            return self::MASK;
        }
        if (is_array($value) || is_object($value)) {
            $isInCard = $isInCard || strcasecmp($name, 'credit_card') === 0;
            foreach ($value as $key => $item) {
                $masked = self::maskValue($item, (string) $key, $isInCard, $count);
                if (is_array($value)) {
                    $value[$key] = $masked;
                } else {
                    $value->$key = $masked;
                }
            }
        }
        return $value;
    }

    /** 途中で切れた JSON や XML など、解釈できない本文。名前のすぐ後ろにある値を、文字列のまま探して伏せる。 */
    private static function maskMarkup(string $text): ?string
    {
        $hasCard = stripos($text, 'credit_card') !== false;
        $string = '(?<!\\\\)"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+'; // 閉じる引用符の手前まで
        $text = preg_replace_callback(
            "/($string\")(\\s*+:\\s*+)(?:$string\"?|[^\\s\",{}\\[\\]]++)/s",
            static function (array $m) use ($hasCard): string {
                $name = json_decode($m[1]);
                $isSecret = self::isSecret(is_string($name) ? $name : trim($m[1], '"'), $hasCard);
                return $isSecret ? "$m[1]$m[2]\"" . self::MASK . '"' : $m[0];
            },
            $text
        );
        return $text === null ? null : preg_replace_callback(
            '#(<([\w.:-]++)(?:\s[^<>]*+)?>)[^<]++#',
            static fn (array $m): string => self::isSecret($m[2], $hasCard) ? $m[1] . self::MASK : $m[0],
            $text
        );
    }

    /** @param bool $isInCard クレジットカードの情報の中か。カード番号の項目名は、ただの number なので */
    private static function isSecret(string $name, bool $isInCard = false): bool
    {
        return preg_match(self::FIELD, $name) === 1 || ($isInCard && strcasecmp($name, 'number') === 0);
    }

    /** 正規表現の上限などで処理できなかった場合に、秘密の値を残すことも、黙って空にすることもしない。 */
    private static function orNotice(?string $text): string
    {
        return $text ?? '（秘密の値を伏せられなかったため、記録していません）';
    }
}
//== lib/Util/Zip.php ==
<?php
declare(strict_types=1);

namespace CertMock\Util;

/** 無圧縮の ZIP を作る（ext-zip や一時ファイルに依存しないため）。 */
final class Zip
{
    /** @param array<string,string> $files ファイル名 => 内容 */
    public static function build(array $files): string
    {
        $body = '';
        $directory = '';
        $time = (int) gmdate('H') << 11 | (int) gmdate('i') << 5 | intdiv((int) gmdate('s'), 2);
        $date = ((int) gmdate('Y') - 1980) << 9 | (int) gmdate('n') << 5 | (int) gmdate('j');
        foreach ($files as $name => $content) {
            $entry = pack('vvvvvVVVvv', 20, 0, 0, $time, $date, crc32($content), strlen($content), strlen($content), strlen($name), 0);
            $directory .= "PK\x01\x02" . pack('v', 20) . $entry . pack('vvvVV', 0, 0, 0, 0, strlen($body)) . $name;
            $body .= "PK\x03\x04" . $entry . $name . $content;
        }
        return $body . $directory
            . "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($files), count($files), strlen($directory), strlen($body), 0);
    }
}
//== lib/bootstrap.php ==
<?php
/*
 * オートローダーと実行環境の確認。
 * 古い PHP でもエラーを読める形で返せるよう、このファイルだけは古い文法で書く。
 */

error_reporting(E_ALL);
ini_set('display_errors', '0'); // 警告が API の応答本文に混ざるのを防ぐ
ini_set('log_errors', '1');
ini_set('html_errors', '0');

$certMockProblems = array();
if (PHP_VERSION_ID < 70400) {
    $certMockProblems[] = 'PHP 7.4 or later is required (running ' . PHP_VERSION . ').';
}
foreach (array('json', 'openssl', 'pdo_sqlite') as $certMockExtension) {
    if (!extension_loaded($certMockExtension)) {
        $certMockProblems[] = 'PHP extension "' . $certMockExtension . '" is not loaded.';
    }
}
if (headers_sent()) { // 出力バッファーが無効で、1 行目の shebang がすでに送られている
    $certMockProblems[] = 'The first line (#!/usr/bin/env php) was sent as output. Delete that line, or set output_buffering = 4096 in php.ini.';
}
if ($certMockProblems) {
    $certMockMessage = "Mock server cannot start:\n- " . implode("\n- ", $certMockProblems) . "\n";
    if (PHP_SAPI === 'cli') {
        echo "Status: 500 Internal Server Error\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n";
    } elseif (!headers_sent()) {
        header('Content-Type: text/plain; charset=UTF-8', true, 500);
    }
    echo $certMockMessage;
    exit(1);
}
unset($certMockProblems, $certMockExtension);

// モックの設置場所。データはこの下の data/ に保存する。build/index.cgi では、先に定義してある。
if (!defined('CERTMOCK_DIR')) {
    define('CERTMOCK_DIR', dirname(__DIR__));
}

// 時刻はすべて UTC で扱い、管理画面の表示だけ現地時刻に直す。
define('CERTMOCK_LOCAL_TIMEZONE', ini_get('date.timezone') ? date_default_timezone_get() : 'Asia/Tokyo');
date_default_timezone_set('UTC');

spl_autoload_register(function ($class) {
    if (strncmp($class, 'CertMock\\', 9) === 0) {
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, 9)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
//== lib/schema.sql ==
-- 注文番号・証明書 ID・リクエスト ID などを取り違えたときに気付けるよう、採番の開始値を種類ごとに変えている。

-- 注文（Sectigo / DigiCert 共通）
CREATE TABLE orders (
    id                INTEGER PRIMARY KEY AUTOINCREMENT,
    provider          TEXT    NOT NULL,              -- sectigo | digicert
    account           TEXT    NOT NULL,              -- loginName、または API キーを伏せ字にしたもの
    product           TEXT    NOT NULL,              -- 製品コード（488, ssl_basic など）
    product_name      TEXT    NOT NULL,
    validation        TEXT    NOT NULL,              -- dv | ov | ev
    kind              TEXT    NOT NULL,              -- single | wildcard | multi | flex（組み合わせ自由）
    status            TEXT    NOT NULL,              -- needs_approval | pending | reissue_pending | issued | rejected | revoked | canceled | expired
    status_changed_at INTEGER NOT NULL,
    certificate_id    INTEGER,                       -- 現在有効な（未発行なら審査中の）証明書
    organization_id   INTEGER,                       -- DigiCert の組織
    org_status        TEXT    NOT NULL,              -- none（DV） | pending | approved
    term_days         INTEGER NOT NULL,              -- 契約期間
    term_start        INTEGER,                       -- 契約期間は最初の発行時に確定する
    term_end          INTEGER,
    price             TEXT    NOT NULL DEFAULT '0.00',
    external_number   TEXT,                          -- foreignOrderNumber / alternative_order_id
    renewal_of        INTEGER,                       -- 更新元の注文
    params            TEXT    NOT NULL,              -- 注文時のパラメーター（JSON）
    created_at        INTEGER NOT NULL
);
CREATE INDEX orders_status ON orders (provider, status);

-- 証明書（新規・再発行ごとに 1 行）
CREATE TABLE certificates (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    order_id       INTEGER NOT NULL REFERENCES orders (id),
    kind           TEXT    NOT NULL,                 -- new | reissue
    sequence       INTEGER NOT NULL DEFAULT 0,       -- 注文内で何回目の再発行か（0 = 新規）
    status         TEXT    NOT NULL,                 -- needs_approval | pending | issued | rejected | revoked | canceled
    common_name    TEXT    NOT NULL,                 -- 証明書に CN を入れない場合は空
    dns_names      TEXT    NOT NULL,                 -- 証明書の SAN（JSON 配列）
    csr            TEXT    NOT NULL,
    csr_hash       TEXT    NOT NULL,                 -- DER 形式の CSR の SHA-256
    key_hash       TEXT    NOT NULL,                 -- 公開鍵（SPKI）の SHA-256
    key_size       INTEGER NOT NULL,
    unique_value   TEXT    NOT NULL DEFAULT '',
    signature_hash TEXT    NOT NULL DEFAULT 'sha256',
    subject        TEXT    NOT NULL DEFAULT '{}',    -- 証明書に載せる組織情報（JSON）
    params         TEXT    NOT NULL DEFAULT '{}',
    auto_issue_at  INTEGER,                          -- 自動発行の予定時刻（NULL = 手動）
    issuer         TEXT,                             -- 発行した中間 CA
    pem            TEXT,
    serial         TEXT,
    thumbprint     TEXT,
    valid_from     INTEGER,
    valid_till     INTEGER,
    created_at     INTEGER NOT NULL,
    issued_at      INTEGER,
    closed_at      INTEGER,                          -- 失効・却下・キャンセルの時刻
    close_reason   TEXT
);
CREATE INDEX certificates_order ON certificates (order_id);
CREATE INDEX certificates_csr ON certificates (csr_hash);
CREATE INDEX certificates_auto_issue ON certificates (auto_issue_at) WHERE auto_issue_at IS NOT NULL;

-- 認証するドメイン（DigiCert の domain id）。サブドメインは上位ドメインの認証で足りることがある
CREATE TABLE domains (
    id   INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE
);

-- 証明書に含まれる FQDN ごとのドメイン認証（DCV）
CREATE TABLE dcv (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    certificate_id   INTEGER NOT NULL REFERENCES certificates (id),
    domain_id        INTEGER NOT NULL REFERENCES domains (id),
    dns_name         TEXT    NOT NULL,
    method           TEXT    NOT NULL,               -- 各 API での表記（EMAIL, dns-txt-token など）
    email            TEXT    NOT NULL DEFAULT '',
    token            TEXT    NOT NULL DEFAULT '',
    token_expires_at INTEGER,
    status           TEXT    NOT NULL,               -- pending | approved
    approved_at      INTEGER
);
CREATE INDEX dcv_certificate ON dcv (certificate_id);

-- DigiCert の承認リクエスト
CREATE TABLE requests (
    id                INTEGER PRIMARY KEY AUTOINCREMENT,
    order_id          INTEGER NOT NULL REFERENCES orders (id),
    certificate_id    INTEGER,                       -- NULL = 注文全体（revoke）
    type              TEXT    NOT NULL,              -- new_request | reissue | revoke
    status            TEXT    NOT NULL,              -- pending | approved | rejected
    revocation_reason TEXT    NOT NULL DEFAULT '',
    comments          TEXT    NOT NULL DEFAULT '',
    processor_comment TEXT    NOT NULL DEFAULT '',
    created_at        INTEGER NOT NULL,
    processed_at      INTEGER
);
CREATE INDEX requests_order ON requests (order_id);

-- DigiCert の組織
CREATE TABLE organizations (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    name         TEXT    NOT NULL,
    assumed_name TEXT    NOT NULL DEFAULT '',
    address      TEXT    NOT NULL DEFAULT '',
    address2     TEXT    NOT NULL DEFAULT '',
    city         TEXT    NOT NULL DEFAULT '',
    state        TEXT    NOT NULL DEFAULT '',
    zip          TEXT    NOT NULL DEFAULT '',
    country      TEXT    NOT NULL DEFAULT '',
    telephone    TEXT    NOT NULL DEFAULT '',
    contacts     TEXT    NOT NULL DEFAULT '{}',      -- 連絡先（JSON）。キーは API の contact_type
    validations  TEXT    NOT NULL DEFAULT '{}',      -- 提出した認証の種別と、完了する時刻（JSON。null = 手動）
    created_at   INTEGER NOT NULL
);

-- モック認証局の証明書と秘密鍵（初回利用時に生成）
CREATE TABLE authorities (
    name        TEXT PRIMARY KEY,
    certificate TEXT NOT NULL,
    private_key TEXT NOT NULL
);

CREATE TABLE settings (
    name  TEXT PRIMARY KEY,
    value TEXT NOT NULL
);

-- HTTP リクエストとレスポンス
CREATE TABLE http_log (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    created_at       REAL    NOT NULL,
    provider         TEXT    NOT NULL,
    action           TEXT    NOT NULL DEFAULT '',    -- AutoApplySSL、order.create など
    method           TEXT    NOT NULL,
    uri              TEXT    NOT NULL,
    remote_addr      TEXT    NOT NULL,
    request_headers  TEXT    NOT NULL,
    request_body     BLOB    NOT NULL,
    status           INTEGER,                        -- NULL = 応答を返す前に異常終了した
    result           TEXT    NOT NULL DEFAULT '',    -- エラーコードなど結果の要約
    response_headers TEXT    NOT NULL DEFAULT '{}',
    response_body    BLOB    NOT NULL DEFAULT '',
    duration_ms      INTEGER,
    order_id         INTEGER
);
CREATE INDEX http_log_order ON http_log (order_id);

-- 注文の状態変化や管理操作の記録
CREATE TABLE audit_log (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    created_at     REAL    NOT NULL,
    actor          TEXT    NOT NULL,                 -- api | admin | system
    actor_name     TEXT    NOT NULL DEFAULT '',      -- アカウント名、または接続元 IP
    action         TEXT    NOT NULL,                 -- order.create など
    message        TEXT    NOT NULL,
    order_id       INTEGER,
    certificate_id INTEGER,
    http_log_id    INTEGER,
    detail         TEXT    NOT NULL DEFAULT '{}'
);
CREATE INDEX audit_log_order ON audit_log (order_id);

INSERT INTO sqlite_sequence (name, seq) VALUES
    ('orders', 100000000), ('certificates', 200000000), ('requests', 300000000),
    ('organizations', 400000), ('domains', 500000);
