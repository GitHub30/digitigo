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
