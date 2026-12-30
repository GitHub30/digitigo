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
