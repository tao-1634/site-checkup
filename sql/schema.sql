-- サイトの健康診断：テーブルを作るSQL
-- MariaDB でも MySQL でも動くように書いてある（どちらを使うかは未決定のため）。
-- 使い方：mysql -u root -p checkup < sql/schema.sql

SET NAMES utf8mb4;

-- 利用者
CREATE TABLE IF NOT EXISTS users (
  id             INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  email          VARCHAR(255)  NOT NULL,
  password_hash  VARCHAR(255)  NOT NULL,            -- password_hash() の結果。パスワードそのものは保存しない
  notify_change  TINYINT(1)    NOT NULL DEFAULT 1,  -- 状態が変わったときにメールを送るか
  notify_weekly  TINYINT(1)    NOT NULL DEFAULT 1,  -- 週1回のまとめを送るか
  created_at     DATETIME      NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 登録されたサイト
CREATE TABLE IF NOT EXISTS sites (
  id                INT UNSIGNED   NOT NULL AUTO_INCREMENT,
  user_id           INT UNSIGNED   NOT NULL,
  name              VARCHAR(100)   NOT NULL,
  url               VARCHAR(2048)  NOT NULL,
  keyword           VARCHAR(100)   NULL,
  verify_token      CHAR(32)       NOT NULL,          -- 所有確認の文字列
  verified_at       DATETIME       NULL,              -- NULL の間はチェックしない
  verify_tried_at   DATETIME       NULL,              -- 最後に「確認する」を押した時刻（1分に1回までにするため）
  notified_state    ENUM('ok','slow','fail') NULL,    -- 最後にメールで知らせた状態
  scan_requested_at DATETIME       NULL,              -- 「今すぐ診断」が押された時刻。cronが拾って診断する
  created_at        DATETIME       NOT NULL,
  PRIMARY KEY (id),
  KEY idx_sites_user (user_id),
  CONSTRAINT fk_sites_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 5分ごとの死活監視の結果
CREATE TABLE IF NOT EXISTS checks (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  site_id      INT UNSIGNED    NOT NULL,
  checked_at   DATETIME        NOT NULL,
  status_code  SMALLINT        NULL,      -- つながらなかったら NULL
  response_ms  INT             NULL,
  keyword_ok   TINYINT(1)      NULL,      -- キーワードを指定していなければ NULL
  result       ENUM('ok','slow','fail') NOT NULL,
  PRIMARY KEY (id),
  KEY idx_checks_site_time (site_id, checked_at),
  CONSTRAINT fk_checks_site FOREIGN KEY (site_id) REFERENCES sites (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 1日1回の健康診断の結果
CREATE TABLE IF NOT EXISTS scans (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  site_id          INT UNSIGNED    NOT NULL,
  scanned_at       DATETIME        NOT NULL,
  cert_expires_at  DATETIME        NULL,
  server_header    VARCHAR(255)    NULL,
  powered_by       VARCHAR(255)    NULL,
  generator        VARCHAR(255)    NULL,
  grade            CHAR(1)         NOT NULL,  -- A〜E
  PRIMARY KEY (id),
  KEY idx_scans_site_time (site_id, scanned_at),
  CONSTRAINT fk_scans_site FOREIGN KEY (site_id) REFERENCES sites (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 診断の指摘（1件ずつ）
-- level の 'info' は設計書にない追加。「お知らせだけで、点数は引かない」指摘に使う
CREATE TABLE IF NOT EXISTS findings (
  id       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  scan_id  BIGINT UNSIGNED NOT NULL,
  kind     VARCHAR(50)     NOT NULL,
  level    ENUM('high','mid','low','info') NOT NULL,
  message  VARCHAR(500)    NOT NULL,
  PRIMARY KEY (id),
  KEY idx_findings_scan (scan_id),
  CONSTRAINT fk_findings_scan FOREIGN KEY (scan_id) REFERENCES scans (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ログインの失敗の記録（回数制限に使う）
CREATE TABLE IF NOT EXISTS login_attempts (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  email         VARCHAR(255)    NOT NULL,
  ip            VARCHAR(45)     NOT NULL,   -- IPv6 も入る長さ
  attempted_at  DATETIME        NOT NULL,
  PRIMARY KEY (id),
  KEY idx_attempts_email (email, attempted_at),
  KEY idx_attempts_ip (ip, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- endoflife.date のキャッシュ（1日1回更新）
CREATE TABLE IF NOT EXISTS eol_cache (
  product         VARCHAR(50)   NOT NULL,
  cycle           VARCHAR(20)   NOT NULL,
  is_eol          TINYINT(1)    NOT NULL,
  eol_date        DATE          NULL,      -- 分からなければ NULL
  eol_label       VARCHAR(100)  NULL,      -- 'Security Support' など。製品ごとに意味が違う
  latest_version  VARCHAR(30)   NULL,      -- 参考として表示するだけ。判定には使わない（バックポートがあるため）
  fetched_at      DATETIME      NOT NULL,
  PRIMARY KEY (product, cycle)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- WordPress stable-check のキャッシュ（1日1回、まるごと入れ替える）
CREATE TABLE IF NOT EXISTS wp_versions (
  version     VARCHAR(20)   NOT NULL,
  status      ENUM('latest','outdated','insecure') NOT NULL,
  fetched_at  DATETIME      NOT NULL,
  PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- パスワード再設定の受付（2026-12-07 追加）
-- トークンそのものは保存せず、SHA-256 のハッシュだけを保存する（DBが漏れても、そのままでは使えないようにするため）
CREATE TABLE IF NOT EXISTS password_resets (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id       INT UNSIGNED    NOT NULL,
  token_hash    CHAR(64)        NOT NULL,   -- hash('sha256', トークン)
  requested_ip  VARCHAR(45)     NOT NULL,
  created_at    DATETIME        NOT NULL,
  expires_at    DATETIME        NOT NULL,   -- 30分で切れる（仮）
  used_at       DATETIME        NULL,       -- 使った、または新しい受付で無効にした時刻
  PRIMARY KEY (id),
  UNIQUE KEY uq_resets_token (token_hash),
  KEY idx_resets_user (user_id, created_at),
  KEY idx_resets_ip (requested_ip, created_at),
  CONSTRAINT fk_resets_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
