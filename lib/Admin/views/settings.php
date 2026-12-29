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
