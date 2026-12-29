<?php
declare(strict_types=1);

namespace CertMock\Admin;

use CertMock\Digicert\ApiError;
use CertMock\Digicert\Approvals;
use CertMock\Http\Request;
use CertMock\Orders;
use CertMock\Services;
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
            return $this->app->db->transaction(fn (): array => $this->$method());
        } catch (LogicException $e) {
            if ($e instanceof InvalidArgumentException) {
                throw $e;
            }
            // 画面を開いている間に、自動発行や API の操作で状態が変わっていた場合
            throw new InvalidArgumentException("状態が変わったため実行できませんでした。{$e->getMessage()}");
        } catch (ApiError $e) {
            throw new InvalidArgumentException("状態が変わったため実行できませんでした。（{$e->errors[0]['message']}）");
        }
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

    /** 証明書を 1 枚だけ失効する。Sectigo では、最新の証明書を失効すると注文も終わる。 */
    private function revoke(): array
    {
        $certificate = $this->orders->certificate($this->id());
        if ($certificate === null) {
            throw new InvalidArgumentException('証明書が見つかりません。');
        }
        $order = $this->orders->find($certificate['order_id']);
        $closesOrder = $order['provider'] === 'sectigo'
            && $this->orders->latestCertificate($order['id'])['id'] === $certificate['id'];
        $this->orders->revoke($certificate['id'], $closesOrder, $this->input('comment'));
        return self::orderPage($order['id']);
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
            if ($delay !== '' && !preg_match('/^\d{1,8}$/', $delay)) {
                throw new InvalidArgumentException("{$label} の発行までの秒数は 0 以上の整数で入力してください。");
            }
            $values["issue_delay_$validation"] = $delay;
        }
        foreach (['max_cert_days' => '証明書の最大有効日数', 'log_limit' => 'HTTP ログの保存件数'] as $name => $label) {
            $number = $this->input($name);
            if (!preg_match('/^[1-9]\d{0,6}$/', $number)) {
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
            $values['sectigo_password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        } elseif ($settings->get('sectigo_password_hash') === '') {
            throw new InvalidArgumentException('loginName を限定する場合は、loginPassword も入力してください。');
        }
        $key = $this->input('digicert_api_key');
        if ($this->input('digicert_any_key') === '1') {
            $values['digicert_api_key_hash'] = '';
        } elseif ($key !== '') {
            $values['digicert_api_key_hash'] = password_hash($key, PASSWORD_DEFAULT);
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
