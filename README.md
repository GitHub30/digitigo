# 証明書 API モックサーバー

DigiCert CertCentral Services API と Sectigo（trust-provider.com）の API の代わりに使えるモックサーバーです。DV・OV・EV 証明書の注文から、認証、発行、再発行、失効までを、認証局に接続せずに確認できます。

- 2 つの API と管理画面を、1 つのファイル [`build/index.cgi`](build/index.cgi) にまとめています。Web サーバーに置くだけで動き、ファイル名も設置場所も自由に変えられます。
- 証明書は、送られた CSR をもとにモック認証局が実際に署名したものです。Web サーバーに設定して接続を試すこともできます。
- 管理画面（`index.cgi/admin`）で、リクエストとレスポンスのログ、監査ログを確認できます。審査の完了や却下、失効などの操作もできます。

## すぐに試す

PHP 7.4 以降と、拡張モジュールの json、openssl、pdo_sqlite が必要です。PHP がない場合は、[GitHub Codespaces](#github-codespaces-で動かす) でも試せます。

```bash
php -S 127.0.0.1:8080 router.php
```

- API: `http://127.0.0.1:8080/index.cgi`
- 管理画面: `http://127.0.0.1:8080/index.cgi/admin`

クライアントに設定している URL を、次のように置き換えてください。どちらも同じ URL になります。

| 本物の URL | モックの URL |
| --- | --- |
| `https://www.digicert.com/services/v2` | `http://127.0.0.1:8080/index.cgi` |
| `https://secure.trust-provider.com/products` | `http://127.0.0.1:8080/index.cgi` |

認証情報は、空でなければ何でも受け付けます（管理画面で限定できます）。

### 例: Sectigo で DV 証明書を取得する

```bash
openssl req -new -newkey rsa:2048 -nodes -keyout example.key -out example.csr -subj '/CN=www.example.com'
```

```bash
curl 'http://127.0.0.1:8080/index.cgi/!AutoApplySSL' \
  -d loginName=test -d loginPassword=test \
  -d product=488 -d days=365 -d serverSoftware=-1 -d dcvMethod=CNAME_CSR_HASH \
  -d organizationName=Example -d streetAddress1=1-1-1 -d localityName=Chiyoda-ku \
  -d postalCode=100-0001 -d countryName=JP \
  --data-urlencode csr@example.csr
```

応答は、上から順に結果、注文番号、料金、発行までの目安（時間）です。

```
0
100000001
50.00
1
```

この時点では審査中です。管理画面で[この注文](http://127.0.0.1:8080/index.cgi/admin?page=order&id=100000001)を開き、「すべて完了にして発行する」を押すと発行されます。発行したら、注文番号を指定して受け取ります。

```bash
curl 'http://127.0.0.1:8080/index.cgi/download/CollectSSL' \
  -d loginName=test -d loginPassword=test \
  -d orderNumber=100000001 -d queryType=1
```

### 例: DigiCert で OV 証明書を注文する

```bash
curl http://127.0.0.1:8080/index.cgi/order/certificate/ssl_basic \
  -H 'X-DC-DEVKEY: test' -H 'Content-Type: application/json' -d @- <<JSON
{
  "certificate": {
    "common_name": "www.example.com",
    "dns_names": ["example.com"],
    "csr": "$(awk '{printf "%s\\n", $0}' example.csr)",
    "signature_hash": "sha256"
  },
  "organization": {
    "name": "Example K.K.",
    "address": "1-1-1 Marunouchi",
    "city": "Chiyoda-ku",
    "state": "Tokyo",
    "zip": "100-0005",
    "country": "jp",
    "telephone": "03-1234-5678",
    "contacts": [{
      "contact_type": "organization_contact",
      "first_name": "Taro",
      "last_name": "Yamada",
      "job_title": "Manager",
      "telephone": "03-1234-5678",
      "email": "taro@example.com"
    }]
  },
  "order_validity": {"years": 1},
  "dcv_method": "dns-cname-token",
  "skip_approval": true
}
JSON
```

応答の `id` が注文 ID です。同じように[管理画面](http://127.0.0.1:8080/index.cgi/admin?page=order&id=100000002)で発行すると、次の 2 つで状態の確認と受け取りができます。

```bash
curl http://127.0.0.1:8080/index.cgi/order/certificate/100000002 -H 'X-DC-DEVKEY: test'
```

```bash
curl http://127.0.0.1:8080/index.cgi/certificate/download/order/100000002/format/pem_all -H 'X-DC-DEVKEY: test'
```

## 発行までの流れ

注文は「審査中」で始まり、時間がたっても自動では発行されません。管理画面の「注文」から注文を開き、「すべて完了にして発行する」を押すと発行されます。再発行も同じです。

ドメイン認証と組織認証は、1 つずつ完了にすることもできます。すべて完了すると発行されます。DigiCert では、`check-dcv` を呼んだときもドメイン認証が完了し、ほかに残っている認証がなければ発行されます。モックが DNS、Web サーバー、メールを実際に確認することはありません。

DigiCert では、`skip_approval` を指定しない注文、再発行、失効は承認待ちで止まります。管理画面か `PUT /request/{request_id}/status` で承認すると先へ進みます。自動で承認する設定もあります。

試したい状況ごとの操作は次のとおりです。

| 試したいこと | 操作 |
| --- | --- |
| 時間がたったら自動で発行する | 「設定」で DV・OV・EV の秒数を入力する。組織認証が済んでいる OV・EV の注文と再発行には、DV の秒数を使う |
| 注文と同時に発行する（DigiCert） | OV・EV は「設定」で「事前に認証済みとして扱う」を有効にする。DV は `use_auth_key` と `auth_key_id`、メール以外の `dcv_method` を指定する |
| 審査の却下、キャンセル | 注文の画面で「審査で却下する」「キャンセルする」（キャンセルは DigiCert のみ） |
| 失効、期限切れ | 注文の画面で「失効する」「期限切れにする」 |
| ドメイン認証の失敗（DigiCert） | 「設定」で「DCV の確認を成功させる」を外し、`check-dcv` を呼ぶ |
| 認証情報の誤り | 「設定」で loginName と loginPassword、API キーを限定する |

## Web サーバーに設置する

`build/index.cgi` を、公開するディレクトリにコピーします。必要なのはこの 1 ファイルだけです。

```bash
cp build/index.cgi /var/www/html/foo/bar/
```

`index.cgi` は、`index.php`、`mock.php`、`dummy.cgi` などに名前を変えられます。管理画面の URL は、どの名前でも後ろに `/admin` を付けたものです。Web サーバーがなくても、`php -S 127.0.0.1:8080 index.cgi` で動かせます。

データは、同じ場所に `data/` を自動で作って保存します。Web サーバーの実行ユーザーが書き込めないディレクトリでは一時ディレクトリに保存し、管理画面に警告を表示します。その場合は、`data/` を用意してください。実行ユーザーが `www-data` なら、次のようにします。

```bash
sudo install -d -o www-data /var/www/html/foo/bar/data
```

### Apache で CGI として動かす

`index.cgi` に実行権限を付けます。

```bash
chmod 755 /var/www/html/foo/bar/index.cgi
```

`.cgi` を CGI として実行するように設定します。

```apache
<Directory "/var/www/html/foo/bar">
  Options +ExecCGI
  AddHandler cgi-script .cgi
</Directory>
```

### Apache の mod_php や PHP-FPM で動かす

`index.cgi` の名前を `index.php` などに変えれば、ほかの `.php` と同じように動きます。`.cgi` のまま動かす場合は、`.cgi` も PHP で処理するように設定してください。PHP-FPM では、プールの設定に `security.limit_extensions = .php .cgi` も必要です。

### nginx と PHP-FPM で動かす

```nginx
location ^~ /foo/bar/data/ {
  return 404;
}
location ~ ^(/foo/bar/[^/]+\.(?:php|cgi))(/.*)?$ {
  include fastcgi_params;
  fastcgi_param SCRIPT_FILENAME $document_root$1;
  fastcgi_param SCRIPT_NAME $1;
  fastcgi_param PATH_INFO $2;
  fastcgi_pass unix:/run/php/php-fpm.sock;
}
```

`.cgi` のまま動かす場合は、PHP-FPM のプールの設定に `security.limit_extensions = .php .cgi` を加えてください。

### GitHub Codespaces で動かす

リポジトリの「Code」→「Codespaces」→「Create codespace on main」を押すと、Apache と PHP のインストール、`build/index.cgi` の設置、Apache の起動までが自動で行われます（設定は [`.devcontainer/`](.devcontainer/)）。

準備ができると通知が出るので、「Open in Browser」を押すと管理画面が開きます。通知がないときは、ターミナルに表示される URL か、「PORTS」タブにある 8080 番の URL を開いてください。

「すぐに試す」の例は、`openssl` のコマンドから先を、Codespace のターミナルでそのまま実行できます。

Codespace の外から接続する方法は 2 つあります。

- **自分の PC から接続する**: PC で次のコマンドを実行している間は、`http://127.0.0.1:8080/index.cgi` で接続できます（[GitHub CLI](https://cli.github.com/) が必要です）。デスクトップ版の VS Code で Codespace を開いている間も、同じ URL で接続できます。

  ```bash
  gh codespace ports forward 8080:8080
  ```

- **ほかのサーバーからも接続する**: 「PORTS」タブで 8080 番を右クリックし、「Port Visibility」を「Public」にします。接続先は、管理画面に表示される URL です。URL を知っている人は誰でも管理画面を操作できるので、使い終わったら「Private」に戻してください。

Codespace は、30 分間操作しないと停止します（初期設定の場合）。再開すると、データを残したまま Apache が起動し、ポートは「Private」に戻ります。コンテナーを作り直す（Rebuild）と、データは消えます。

`lib/` を変更したときは、`build/index.cgi` を作り直してコピーすると反映されます。

```bash
php build.php && cp build/index.cgi /var/www/html/
```

### 公開範囲を制限する

管理画面には認証がありません。接続できる人は誰でも、ログの閲覧、証明書の発行や失効、データの削除ができるので、関係者だけが接続できる場所に置いてください。

`data/` には、ログとモック認証局の秘密鍵が入っています。Apache では、データベースのファイル名が `.ht` で始まるので、初期設定のままで公開されません。ほかの Web サーバーを使う場合と、以前の版で作った `data/mock.sqlite` を使い続ける場合は、`data/` への接続を拒否してください。

## 管理画面（index.cgi/admin）

| ページ | 内容 |
| --- | --- |
| ダッシュボード | 接続先の URL、注文の件数、最近のログ |
| HTTP ログ | リクエストとレスポンスのヘッダーと本文。API、結果、注文番号、キーワードで絞り込める |
| 監査ログ | 注文、承認、認証、発行、失効など、状態を変えた操作と、その操作元（API、管理画面、自動処理） |
| 注文 | 注文ごとの状態、ドメイン認証の内容、証明書。承認、発行、却下、失効などの操作 |
| 設定 | 自動で発行するまでの時間、認証情報の限定、モック認証局の証明書、データの削除 |

loginPassword、API キー、Cookie、カード番号などは、伏せ字にして記録します。本文は、先頭の 1 MB までを記録します。

データは SQLite の `data/.ht.mock.sqlite` に保存します。以前の版で作った `data/mock.sqlite` があれば、それを使い続けます。保存先は環境変数 `MOCK_DATA_DIR` で変えられます。`data/` を削除すると、設定とモック認証局も含めて最初の状態に戻ります。

モック認証局のルート証明書は「設定」からダウンロードできます。このモックを使える人なら誰でも、任意のドメインの証明書を発行できます。登録するのはテスト環境だけにし、本番環境や普段使う端末には登録しないでください。

## 対応している API

### Sectigo

| パス | 内容 |
| --- | --- |
| `!AutoApplySSL` | 注文 |
| `!AutoReplaceSSL` | 再発行 |
| `download/CollectSSL` | 状態の確認、証明書の取得 |
| `!AutoRevokeSSL` | 失効、発行前の取り下げ |
| `!GetDCVEmailAddressList` | ドメイン認証に使えるメールアドレスの一覧 |
| `!AutoUpdateDCV` | ドメイン認証の方法の変更 |
| `!ResendDCVEmail` | ドメイン認証メールの再送 |
| `!GetMDCDomainDetails` | マルチドメイン証明書の認証状況 |

使える製品コードは次のとおりです。ほかの製品コードを使う場合は、`lib/Sectigo/Products.php` の表に行を足し、[`build/index.cgi` を作り直して](#コードを変更する)ください。

| 種別 | 製品コード |
| --- | --- |
| DV | 488、489（ワイルドカード）、492（マルチドメイン） |
| OV | 7、24、34、43、44、62、63、64、316、318、510、35・65・322・324・511（ワイルドカード）、335・361・512・583（マルチドメイン） |
| EV | 337、410（マルチドメイン） |

### DigiCert

| メソッド | パス | 内容 |
| --- | --- | --- |
| POST | `order/certificate/{product_name_id}` | 注文、更新 |
| GET | `order/certificate` | 注文の一覧 |
| GET | `order/certificate/status-changes` | 状態が変わった注文の一覧 |
| GET | `order/certificate/{order_id}` | 注文の情報 |
| POST | `order/certificate/{order_id}/reissue` | 再発行 |
| GET | `order/certificate/{order_id}/reissue` | 再発行の一覧 |
| POST | `order/certificate/{order_id}/csr` | CSR の差し替え |
| PUT | `order/certificate/{order_id}/resend-emails` | 認証メールの再送 |
| PUT | `order/certificate/{order_id}/check-dcv` | ドメイン認証の確認 |
| PUT | `order/certificate/{order_id}/dcv-method` | ドメイン認証の方法の変更 |
| PUT | `order/certificate/{order_id}/dcv-random-value` | 認証用の値の再生成 |
| GET | `order/certificate/{order_id}/validation` | 認証状況 |
| PUT | `order/certificate/{order_id}/status` | 注文や再発行のキャンセル |
| PUT | `order/certificate/{order_id}/revoke` | 注文全体の失効 |
| PUT | `certificate/{certificate_id}/revoke` | 証明書の失効 |
| GET | `certificate/{certificate_id}/chain` | 証明書チェーン |
| GET | `certificate/{certificate_id}/download/platform` | ダウンロード。末尾に `/{platform}` も指定できる |
| GET | `certificate/{certificate_id}/download/format/{format}` | 形式を指定してダウンロード |
| GET | `certificate/download/order/{order_id}` | 注文 ID でダウンロード。末尾に `/format/{format}` も指定できる |
| GET | `request`、`request/{request_id}` | 承認リクエストの一覧と情報 |
| PUT | `request/{request_id}/status` | リクエストの承認、却下 |
| GET、POST | `organization` | 組織の一覧、登録 |
| GET | `organization/{organization_id}` | 組織の情報 |
| GET、POST | `organization/{organization_id}/validation` | 組織認証の状況、申請 |
| GET | `domain/{domain_id}` | ドメインの情報 |
| POST | `domain/{domain_id}/dcv/token` | 認証用の値の再生成 |
| PUT | `domain/{domain_id}/dcv/method` | 認証方法の変更 |
| PUT | `domain/{domain_id}/dcv/validate-token` | ドメイン認証の確認 |
| GET、PUT | `domain/{domain_id}/dcv/emails` | 認証メールの宛先、再送 |
| GET | `product`、`product/{product_name_id}` | 製品の一覧と情報 |

`ssl_basic`、`ssl_securesite_flex`、`ssl_ev_securesite_flex`、`ssl_dv_geotrust_flex` など 29 製品を注文できます。一覧は `GET product` か `lib/Digicert/Products.php` で確認できます。

### 対応していないもの

- Sectigo: 上の表にない操作。HTTP 404 を返します。
- DigiCert: 複製証明書（duplicate）、ドメインの登録と一覧、注文のメモ、EV の承認メールの再送、ユーザーの管理、TLS 以外の証明書、XML と CSV の応答、`dcv_method` の `persistent-txt`・`dns-01`・`http-01`。対応していないパスには、HTTP 404 と `not_found|route` を返します。

## 本物と違うかもしれない点

仕様書に明記がないため、モックで決めた動作です。本物と食い違う可能性があるので、これらに依存する処理は本番でも確認してください。

### 共通

- 証明書の有効期間は、契約の残り日数と 199 日（設定で変更可）の短いほうです。契約期間は、最初の発行日から数えます。
- 再発行しても、前の証明書は失効しません。
- 料金はすべて架空の値です。

### Sectigo

- エラーは、HTTPS（-1）、GET での呼び出し（-17）、引数の名前と値（-2、-4）、認証情報（-3、-16）、残りの引数の順に調べます。空の引数は、省略したものとして扱います。
- `days` に指定できるのは 365、730、1095、1461、1826 だけです。
- DV でも `organizationName` などの組織情報が必要です。仕様書どおりの動作ですが、設定で省略できるようにも変えられます。
- `www` の有無を補った名前や、ワイルドカードの元のドメインも証明書に加え、それぞれにドメイン認証を求めます。`omitAdditionalFQDN=Y` を指定すると加えません。
- 再発行した証明書は、単一ドメインとワイルドカードでは元の注文番号で、マルチドメインでは `100000001repl#1` のような番号で取得します。単一ドメインとワイルドカードの再発行が却下されると、注文番号で取得できるのは元の証明書に戻ります。
- 最後に発行した証明書を失効すると、注文も終わります。再発行の審査中に注文番号を指定して失効すると、発行済みの証明書だけが失効し、審査は続きます。
- `saspSessionID` や `SID` で接続すると、利用者を特定できないため、どの loginName の注文も操作できます。その接続で受け付けた注文は、どの loginName からも操作できます。
- `responseMimeType` には、HTML、XML、スクリプトなど、ブラウザーがページとして開く形式を指定できません。
- `!GetDCVEmailAddressList` は、admin、administrator、hostmaster、postmaster、webmaster の 5 つを返します。WHOIS のアドレスは返しません。

### DigiCert

- どの API キーで接続しても、同じアカウントとして扱います。
- 登録していない `organization.id` を指定すると、仮の組織を作って受け付けます。
- 組織だけを先に認証に申請した場合は、30 秒（EV は 60 秒）で認証済みになります。「設定」で OV・EV の秒数を入力していれば、その時間になります。注文と一緒に提出した組織は、その注文の組織認証が完了したときに認証済みになります。
- 一度認証が済んだ組織は、次の注文から組織認証を省略します。ドメイン認証は注文ごとに必要ですが、同じ注文の再発行では、認証済みのドメインを省略します。ただし、ファイルによる認証（`http-token` など）は、確認した名前にしか引き継ぎません。
- 更新を受け付ける期間（期限の 90 日前から）は確認しません。
- 次のエラーコードは文書で確認できなかったため、モックで決めたものです: `access_denied|invalid_api_key`、`order_not_eligible_for_reissue`、`order_not_eligible_for_revocation`、`certificate_not_eligible_for_revocation`、`domain_not_pending`、`not_found|` で始まるもの、`internal_server_error`。

## うまく動かないとき

**`#!/usr/bin/env php` と `The first line … was sent as output` が表示される**
mod_php か PHP-FPM で、出力バッファーが無効になっています（`php.ini` のない Docker の公式イメージなど）。`index.cgi` の 1 行目を削除するか、`php.ini` で `output_buffering = 4096` を設定してください。1 行目が必要なのは、CGI として動かすときだけです。

**`.cgi` の中身がそのまま表示される、またはダウンロードされる**
Web サーバーが `.cgi` を実行していません。「Web サーバーに設置する」の設定を確認するか、名前を `index.php` に変えてください。

**CGI で 500 Internal Server Error になる**
`index.cgi` に実行権限があるか確認してください。Web サーバーから `php` が見つからない場合は、1 行目を `#!/usr/bin/php` のような絶対パスに変えてください。

**データが消える、管理画面に一時ディレクトリの警告が出る**
`data/` を作れないか、`data/` に書き込めないため、一時ディレクトリに保存しています。Web サーバーの実行ユーザーが書き込める `data/` を用意してください。

**「mock.sqlite を読み書きできません」と表示される**
`php -S` で試したあとに Apache で動かすなど、別のユーザーが作ったデータベースを使おうとしています。`data/` の所有者を変えるか、不要なら `data/` を削除してください。

## コードを変更する

`build/index.cgi` は、`lib/` を 1 つのファイルにまとめたものです。直接は編集せず、`lib/` を変更してから作り直してください。

```bash
php build.php
```

「すぐに試す」の `router.php` は `lib/` を直接使うので、作り直さなくても変更を確かめられます。`index.cgi`、`lib/`、`data/`、`.htaccess`、`.user.ini` をまとめて Web サーバーに置いても動きますが、その場合は `lib/` と `data/` への接続を拒否してください（Apache で `AllowOverride All` なら、付属の `.htaccess` が拒否します）。

## テスト

`tests/run.php` は、一時ディレクトリに複製したモックを起動し、注文から失効までの動作を確かめます。

```bash
php tests/run.php
```

`build/index.cgi` に対して、同じテストを実行することもできます。

```bash
php tests/run.php build/index.cgi
```

設置したモックを確かめるには、URL を指定します。設定を初期値に戻し、テスト用の注文を追加するので、普段の動作確認とは別の環境で実行してください。

```bash
php tests/run.php http://localhost/foo/bar/index.cgi
```

PHP 7.4、8.3、8.5 の内蔵サーバーと、PHP 8.3 を使った Apache（CGI、mod_php、PHP-FPM、php-cgi）、nginx と PHP-FPM で確認しています。Windows では確認していません。

## 資料

- [Sectigo の API 仕様書](https://secure.sectigo.com/api/pdf/latest/)（AutoApplySSL、AutoReplaceSSL、CollectSSL など）
- [DigiCert CertCentral Services API](https://dev.digicert.com/certcentral-apis/services-api.html)
