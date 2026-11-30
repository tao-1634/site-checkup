-- DBユーザーを2つ作るSQLの見本（設計書 7章「権限」）
-- CHANGE_ME_WEB と CHANGE_ME_CRON は、自分で作った長いパスワードに置きかえてから実行する。
-- 置きかえたファイルは共有しない（パスワードが入るため）。
-- 'localhost' は「同じサーバーの中からだけ接続できる」という意味。

CREATE USER IF NOT EXISTS 'kenshin_web'@'localhost'  IDENTIFIED BY 'CHANGE_ME_WEB';
CREATE USER IF NOT EXISTS 'kenshin_cron'@'localhost' IDENTIFIED BY 'CHANGE_ME_CRON';

-- ■ Web画面用：利用者とサイトの読み書き、結果は読むだけ
GRANT SELECT, INSERT, UPDATE          ON kenshin.users          TO 'kenshin_web'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE  ON kenshin.sites          TO 'kenshin_web'@'localhost';
GRANT SELECT                          ON kenshin.checks         TO 'kenshin_web'@'localhost';
GRANT SELECT                          ON kenshin.scans          TO 'kenshin_web'@'localhost';
GRANT SELECT                          ON kenshin.findings       TO 'kenshin_web'@'localhost';
GRANT SELECT, INSERT, DELETE          ON kenshin.login_attempts TO 'kenshin_web'@'localhost';
GRANT SELECT                          ON kenshin.eol_cache      TO 'kenshin_web'@'localhost';
GRANT SELECT                          ON kenshin.wp_versions    TO 'kenshin_web'@'localhost';

-- ■ cron用：結果の書き込み。sites は決まった列だけ更新できる
GRANT SELECT                          ON kenshin.users          TO 'kenshin_cron'@'localhost';
GRANT SELECT                          ON kenshin.sites          TO 'kenshin_cron'@'localhost';
GRANT UPDATE (notified_state, scan_requested_at) ON kenshin.sites TO 'kenshin_cron'@'localhost';
GRANT SELECT, INSERT, DELETE          ON kenshin.checks         TO 'kenshin_cron'@'localhost';
GRANT SELECT, INSERT                  ON kenshin.scans          TO 'kenshin_cron'@'localhost';
GRANT SELECT, INSERT                  ON kenshin.findings       TO 'kenshin_cron'@'localhost';
GRANT SELECT, INSERT, UPDATE          ON kenshin.eol_cache      TO 'kenshin_cron'@'localhost';
GRANT SELECT, INSERT, DELETE          ON kenshin.wp_versions    TO 'kenshin_cron'@'localhost';
