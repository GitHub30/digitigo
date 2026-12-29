<?php
declare(strict_types=1);

namespace CertMock;

use CertMock\Http\Request;
use CertMock\Http\Response;

/** HTTP ログ（リクエストとレスポンス）と監査ログ（状態を変えた操作）の書き込み。 */
final class Log
{
    private const MASK = '********';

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
            'uri' => self::maskBody($request->uri),
            'remote_addr' => $request->remoteAddr,
            'request_headers' => self::json(self::maskHeaders($request->headers)),
            'request_body' => self::maskBody($request->body),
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
            'response_body' => $response->status === 204 ? '' : $response->body,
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

    /**
     * 本番の認証情報を設定したままモックに接続しても残らないよう、秘密の値は保存前に伏せる。
     *
     * @param array<string,string> $headers
     * @return array<string,string>
     */
    private static function maskHeaders(array $headers): array
    {
        foreach (['x-dc-devkey', 'authorization', 'cookie'] as $name) {
            if (isset($headers[$name])) {
                $headers[$name] = self::maskSecret($headers[$name]);
            }
        }
        return $headers;
    }

    /** どのキーかを見分けられるよう、十分に長い値は先頭 4 文字だけ残す。 */
    public static function maskSecret(string $secret): string
    {
        return (strlen($secret) >= 16 ? substr($secret, 0, 4) : '') . self::MASK;
    }

    private static function maskBody(string $body): string
    {
        return (string) preg_replace(
            [
                '/(\b(?:loginPassword|saspSessionID|SID)=)[^&\s]*/i',
                '/(name="(?:loginPassword|saspSessionID|SID)"\r\n(?:[^\r\n]+\r\n)*\r\n)[^\r\n]*/i',
                '/("(?:loginPassword|cvv)"\s*:\s*)(?:"(?:[^"\\\\]|\\\\.)*"|\d+)/i',
                '/("credit_card"\s*:\s*\{[^{}]*?"number"\s*:\s*)(?:"[^"]*"|\d+)/i',
            ],
            ['$1' . self::MASK, '$1' . self::MASK, '$1"' . self::MASK . '"', '$1"' . self::MASK . '"'],
            $body
        );
    }
}
