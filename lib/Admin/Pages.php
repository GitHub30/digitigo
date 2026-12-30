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
            'endpoints' => $this->endpoints(),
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

    /** API の入口になるファイルを探し、その URL を返す（ファイル名は自由に変えられるため）。 @return array<int,string> */
    private function endpoints(): array
    {
        $root = dirname(__DIR__, 2);
        $base = ($this->request->https ? 'https' : 'http') . '://' . $this->request->host
            . rtrim(str_replace('\\', '/', dirname($this->request->scriptName)), '/');
        $urls = [];
        foreach ((array) scandir($root) as $file) {
            $path = "$root/$file";
            if (is_file($path) && strpos((string) @file_get_contents($path, false, null, 0, 4096), 'CertMock\\App::run(') !== false) {
                $urls[] = "$base/$file";
            }
        }
        return $urls;
    }
}
