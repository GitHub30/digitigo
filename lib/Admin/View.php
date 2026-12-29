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
