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
