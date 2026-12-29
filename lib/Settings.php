<?php
declare(strict_types=1);

namespace CertMock;

/** admin.php から変更できる動作設定。 */
final class Settings
{
    /** 設定名 => 初期値 */
    public const DEFAULTS = [
        // 受付（承認）から自動発行までの秒数。空なら自動発行せず、admin.php の操作を待つ
        'issue_delay_dv' => '10',
        'issue_delay_ov' => '30',
        'issue_delay_ev' => '60',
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
}
