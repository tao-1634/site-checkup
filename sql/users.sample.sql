-- DBユーザーを2つ作るSQLの見本（設計書 7章「権限」）
-- CHANGE_ME_WEB と CHANGE_ME_CRON は、自分で作った長いパスワードに置きかえてから実行する。
-- 置きかえたファイルは共有しない（パスワードが入るため）。
-- 'localhost' は「同じサーバーの中からだけ接続できる」という意味。

CREATE USER IF NOT EXISTS 'checkup_web'@'localhost'  IDENTIFIED BY 'CHANGE_ME_WEB';
CREATE USER IF NOT EXISTS 'checkup_cron'@'localhost' IDENTIFIED BY 'CHANGE_ME_CRON';

-- ■ Web画面用：利用者とサイトの読み書き、結果は読むだけ
GRANT SELECT, INSERT, UPDATE          ON checkup.users          TO 'checkup_web'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE  ON checkup.sites          TO 'checkup_web'@'localhost';
GRANT SELECT                          ON checkup.checks         TO 'checkup_web'@'localhost';
GRANT SELECT                          ON checkup.scans          TO 'checkup_web'@'localhost';
GRANT SELECT                          ON checkup.findings       TO 'checkup_web'@'localhost';
GRANT SELECT, INSERT, DELETE          ON checkup.login_attempts TO 'checkup_web'@'localhost';
GRANT SELECT                          ON checkup.eol_cache      TO 'checkup_web'@'localhost';
GRANT SELECT                          ON checkup.wp_versions    TO 'checkup_web'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE  ON checkup.password_resets TO 'checkup_web'@'localhost';  -- 2026-12-07 追加

-- ■ cron用：結果の書き込み。sites は決まった列だけ更新できる
GRANT SELECT                          ON checkup.users          TO 'checkup_cron'@'localhost';
GRANT SELECT                          ON checkup.sites          TO 'checkup_cron'@'localhost';
GRANT UPDATE (notified_state, scan_requested_at) ON checkup.sites TO 'checkup_cron'@'localhost';
GRANT SELECT, INSERT, DELETE          ON checkup.checks         TO 'checkup_cron'@'localhost';
GRANT SELECT, INSERT                  ON checkup.scans          TO 'checkup_cron'@'localhost';
GRANT SELECT, INSERT                  ON checkup.findings       TO 'checkup_cron'@'localhost';
GRANT SELECT, INSERT, UPDATE          ON checkup.eol_cache      TO 'checkup_cron'@'localhost';
GRANT SELECT, INSERT, DELETE          ON checkup.wp_versions    TO 'checkup_cron'@'localhost';
