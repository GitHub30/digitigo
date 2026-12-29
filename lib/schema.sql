-- 注文番号・証明書 ID・リクエスト ID などを取り違えたときに気付けるよう、採番の開始値を種類ごとに変えている。

-- 注文（Sectigo / DigiCert 共通）
CREATE TABLE orders (
    id                INTEGER PRIMARY KEY AUTOINCREMENT,
    provider          TEXT    NOT NULL,              -- sectigo | digicert
    account           TEXT    NOT NULL,              -- loginName、または API キーを伏せ字にしたもの
    product           TEXT    NOT NULL,              -- 製品コード（488, ssl_basic など）
    product_name      TEXT    NOT NULL,
    validation        TEXT    NOT NULL,              -- dv | ov | ev
    kind              TEXT    NOT NULL,              -- single | wildcard | multi | flex（組み合わせ自由）
    status            TEXT    NOT NULL,              -- needs_approval | pending | reissue_pending | issued | rejected | revoked | canceled | expired
    status_changed_at INTEGER NOT NULL,
    certificate_id    INTEGER,                       -- 現在有効な（未発行なら審査中の）証明書
    organization_id   INTEGER,                       -- DigiCert の組織
    org_status        TEXT    NOT NULL,              -- none（DV） | pending | approved
    term_days         INTEGER NOT NULL,              -- 契約期間
    term_start        INTEGER,                       -- 契約期間は最初の発行時に確定する
    term_end          INTEGER,
    price             TEXT    NOT NULL DEFAULT '0.00',
    external_number   TEXT,                          -- foreignOrderNumber / alternative_order_id
    renewal_of        INTEGER,                       -- 更新元の注文
    params            TEXT    NOT NULL,              -- 注文時のパラメーター（JSON）
    created_at        INTEGER NOT NULL
);
CREATE INDEX orders_status ON orders (provider, status);

-- 証明書（新規・再発行ごとに 1 行）
CREATE TABLE certificates (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    order_id       INTEGER NOT NULL REFERENCES orders (id),
    kind           TEXT    NOT NULL,                 -- new | reissue
    sequence       INTEGER NOT NULL DEFAULT 0,       -- 注文内で何回目の再発行か（0 = 新規）
    status         TEXT    NOT NULL,                 -- needs_approval | pending | issued | rejected | revoked | canceled
    common_name    TEXT    NOT NULL,                 -- 証明書に CN を入れない場合は空
    dns_names      TEXT    NOT NULL,                 -- 証明書の SAN（JSON 配列）
    csr            TEXT    NOT NULL,
    csr_hash       TEXT    NOT NULL,                 -- DER 形式の CSR の SHA-256
    key_hash       TEXT    NOT NULL,                 -- 公開鍵（SPKI）の SHA-256
    key_size       INTEGER NOT NULL,
    unique_value   TEXT    NOT NULL DEFAULT '',
    signature_hash TEXT    NOT NULL DEFAULT 'sha256',
    subject        TEXT    NOT NULL DEFAULT '{}',    -- 証明書に載せる組織情報（JSON）
    params         TEXT    NOT NULL DEFAULT '{}',
    auto_issue_at  INTEGER,                          -- 自動発行の予定時刻（NULL = 手動）
    issuer         TEXT,                             -- 発行した中間 CA
    pem            TEXT,
    serial         TEXT,
    thumbprint     TEXT,
    valid_from     INTEGER,
    valid_till     INTEGER,
    created_at     INTEGER NOT NULL,
    issued_at      INTEGER,
    closed_at      INTEGER,                          -- 失効・却下・キャンセルの時刻
    close_reason   TEXT
);
CREATE INDEX certificates_order ON certificates (order_id);
CREATE INDEX certificates_csr ON certificates (csr_hash);
CREATE INDEX certificates_auto_issue ON certificates (auto_issue_at) WHERE auto_issue_at IS NOT NULL;

-- 認証するドメイン（DigiCert の domain id）。サブドメインは上位ドメインの認証で足りることがある
CREATE TABLE domains (
    id   INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE
);

-- 証明書に含まれる FQDN ごとのドメイン認証（DCV）
CREATE TABLE dcv (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    certificate_id   INTEGER NOT NULL REFERENCES certificates (id),
    domain_id        INTEGER NOT NULL REFERENCES domains (id),
    dns_name         TEXT    NOT NULL,
    method           TEXT    NOT NULL,               -- 各 API での表記（EMAIL, dns-txt-token など）
    email            TEXT    NOT NULL DEFAULT '',
    token            TEXT    NOT NULL DEFAULT '',
    token_expires_at INTEGER,
    status           TEXT    NOT NULL,               -- pending | approved
    approved_at      INTEGER
);
CREATE INDEX dcv_certificate ON dcv (certificate_id);

-- DigiCert の承認リクエスト
CREATE TABLE requests (
    id                INTEGER PRIMARY KEY AUTOINCREMENT,
    order_id          INTEGER NOT NULL REFERENCES orders (id),
    certificate_id    INTEGER,                       -- NULL = 注文全体（revoke）
    type              TEXT    NOT NULL,              -- new_request | reissue | revoke
    status            TEXT    NOT NULL,              -- pending | approved | rejected
    revocation_reason TEXT    NOT NULL DEFAULT '',
    comments          TEXT    NOT NULL DEFAULT '',
    processor_comment TEXT    NOT NULL DEFAULT '',
    created_at        INTEGER NOT NULL,
    processed_at      INTEGER
);
CREATE INDEX requests_order ON requests (order_id);

-- DigiCert の組織
CREATE TABLE organizations (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    name         TEXT    NOT NULL,
    assumed_name TEXT    NOT NULL DEFAULT '',
    address      TEXT    NOT NULL DEFAULT '',
    address2     TEXT    NOT NULL DEFAULT '',
    city         TEXT    NOT NULL DEFAULT '',
    state        TEXT    NOT NULL DEFAULT '',
    zip          TEXT    NOT NULL DEFAULT '',
    country      TEXT    NOT NULL DEFAULT '',
    telephone    TEXT    NOT NULL DEFAULT '',
    contacts     TEXT    NOT NULL DEFAULT '{}',      -- 連絡先（JSON）。キーは API の contact_type
    validations  TEXT    NOT NULL DEFAULT '{}',      -- 提出した認証の種別と、完了する時刻（JSON。null = 手動）
    created_at   INTEGER NOT NULL
);

-- モック認証局の証明書と秘密鍵（初回利用時に生成）
CREATE TABLE authorities (
    name        TEXT PRIMARY KEY,
    certificate TEXT NOT NULL,
    private_key TEXT NOT NULL
);

CREATE TABLE settings (
    name  TEXT PRIMARY KEY,
    value TEXT NOT NULL
);

-- HTTP リクエストとレスポンス
CREATE TABLE http_log (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    created_at       REAL    NOT NULL,
    provider         TEXT    NOT NULL,
    action           TEXT    NOT NULL DEFAULT '',    -- AutoApplySSL、order.create など
    method           TEXT    NOT NULL,
    uri              TEXT    NOT NULL,
    remote_addr      TEXT    NOT NULL,
    request_headers  TEXT    NOT NULL,
    request_body     BLOB    NOT NULL,
    status           INTEGER,                        -- NULL = 応答を返す前に異常終了した
    result           TEXT    NOT NULL DEFAULT '',    -- エラーコードなど結果の要約
    response_headers TEXT    NOT NULL DEFAULT '{}',
    response_body    BLOB    NOT NULL DEFAULT '',
    duration_ms      INTEGER,
    order_id         INTEGER
);
CREATE INDEX http_log_order ON http_log (order_id);

-- 注文の状態変化や管理操作の記録
CREATE TABLE audit_log (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    created_at     REAL    NOT NULL,
    actor          TEXT    NOT NULL,                 -- api | admin | system
    actor_name     TEXT    NOT NULL DEFAULT '',      -- アカウント名、または接続元 IP
    action         TEXT    NOT NULL,                 -- order.create など
    message        TEXT    NOT NULL,
    order_id       INTEGER,
    certificate_id INTEGER,
    http_log_id    INTEGER,
    detail         TEXT    NOT NULL DEFAULT '{}'
);
CREATE INDEX audit_log_order ON audit_log (order_id);

INSERT INTO sqlite_sequence (name, seq) VALUES
    ('orders', 100000000), ('certificates', 200000000), ('requests', 300000000),
    ('organizations', 400000), ('domains', 500000);
