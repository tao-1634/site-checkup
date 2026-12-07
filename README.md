# サイトの健康診断（コード）

自分でサイトを運営する人向けに、**死活監視**と**更新・設定の健康診断**を自動で行い、やさしい言葉で知らせるWebサイト。
設計は [設計.md](設計.md) を参照。

- 状態：自分のPC（ローカル）で書いて、動作を確認した段階。サーバー（さくらのVPS）にはまだ置いていない
- 動作確認した環境：Windows 11 / XAMPP の PHP 8.2.12 / MariaDB 10.4.32（XAMPP付属。試験用に別のフォルダとポートで起動）／2026-11-24
- 本番の予定：Ubuntu Server 24.04 LTS / Apache / PHP 8.3 / MySQL 8.4 LTS（2026-11-24 に MySQL に決定。Ubuntu 標準の 8.0 はサポートが終わっているので、MySQL 公式の APT リポジトリから 8.4 を入れる予定。24.04 で入れられるかは構築のときに確かめる）
  - SQL は MariaDB でも動くように書いてある（自分の PC の確認は XAMPP の MariaDB で行った）

---

## フォルダの構成

```text
site-checkup/
├─ public/        ← Apache の公開フォルダ（DocumentRoot）にするのはここだけ
│   ├─ login.php / register.php / logout.php   ログイン・新規登録・ログアウト
│   ├─ forgot.php / reset.php   パスワードの再設定（メールでリンクを送る）
│   ├─ index.php        サイト一覧（状態、A〜E判定、キャラの一言）
│   ├─ site_add.php     サイトの登録
│   ├─ site_verify.php  所有の確認
│   ├─ site.php         サイト詳細（稼働率、応答時間のグラフ、指摘と直し方）
│   ├─ scan_request.php 「今すぐ診断」
│   ├─ site_delete.php  サイトの削除
│   ├─ settings.php     通知の設定
│   └─ style.css
├─ src/           ← 部品（関数）。外からは見えない場所
│   ├─ bootstrap.php    最初に読みこむファイル（設定、ロック）
│   ├─ db.php           DBにつなぐ（Web画面用・cron用でユーザーを分ける）
│   ├─ view.php         エスケープ、セッション、CSRF対策、ページの上と下
│   ├─ safe_http.php    外のサイトに安全にアクセスする（SSRF対策）★一番大事
│   ├─ uptime.php       死活監視の判定、状態が変わったときの通知
│   ├─ diagnose.php     健康診断、A〜E判定
│   ├─ eol.php          サポート期限・WordPressのバージョンの取得と判定
│   ├─ advice.php       指摘ごとの「なぜ危ない・どう直す」の文
│   ├─ character.php    キャラのセリフ
│   └─ notify.php       メール（mail.enabled が true なら送る。false ならファイルに書くだけ）
├─ cron/          ← cron で動かすスクリプト（ブラウザからは動かない）
│   ├─ check.php        5分ごと：死活監視
│   ├─ scan.php         5分ごと：診断が必要なサイトだけ診断する
│   ├─ update_cache.php 1日1回：サポート期限とWordPressの一覧を取ってくる
│   ├─ cleanup.php      1日1回：30日より古い監視結果を消す
│   └─ weekly.php       週1回：まとめメール
├─ sql/
│   ├─ schema.sql       テーブルを作る
│   └─ users.sample.sql DBユーザー（Web画面用・cron用）を作る見本
├─ config/
│   └─ config.sample.php 設定の見本（コピーして config.php を作る）
└─ var/           ← 動かすと自動でできる（ロックファイル、メールのログ）
```

---

## 自分のPC（XAMPP）で動かす手順

1. XAMPP のコントロールパネルで **MySQL**（中身は MariaDB）を起動する
2. DBとテーブルを作る（PowerShell で）

   ```powershell
   C:\xampp\mysql\bin\mysql.exe -u root -e "CREATE DATABASE checkup CHARACTER SET utf8mb4"
   ```

   ```powershell
   Get-Content sql\schema.sql -Encoding UTF8 | C:\xampp\mysql\bin\mysql.exe -u root checkup
   ```

3. `sql/users.sample.sql` をコピーして、`CHANGE_ME_WEB` と `CHANGE_ME_CRON` を自分で作ったパスワードに置きかえ、実行する
4. `config/config.sample.php` をコピーして `config/config.php` を作り、3. のパスワードを書く
   - 自分のPCの中のサイトで試すときだけ、`'dev_allowed_hosts' => ['localhost']` にする
5. Web画面を起動する

   ```powershell
   C:\xampp\php\php.exe -S localhost:8080 -t public
   ```

6. ブラウザで `http://localhost:8080/register.php` を開いて登録する
7. cron の代わりに、手で動かす

   ```powershell
   C:\xampp\php\php.exe cron\update_cache.php
   ```

   ```powershell
   C:\xampp\php\php.exe cron\check.php
   ```

   ```powershell
   C:\xampp\php\php.exe cron\scan.php
   ```

> `config/config.php` にはパスワードが入るので、共有しない・スライドに写さない。

---

## 本番（さくらのVPS）に置くときに気をつけること

- **Apache の DocumentRoot は `public/` にする**。`src/`、`config/`、`cron/`、`sql/` は外から見えないようにする
- `config.php` の `dev_allowed_hosts` は**必ず空 `[]`**（空でないと SSRF 対策に穴があく）
- `php.ini` で `display_errors = Off`（エラーの中身を外に見せない）、`expose_php = Off`
- HTTPS にして、Apache で `Strict-Transport-Security` を付ける（このサイト自身がA判定を取るため）
- `var/` は Apache から書きこめて、外からは見えない場所にする
- crontab の例（Apache とは別の、cron 用の Linux ユーザーで動かす）

  ```text
  */5 * * * * php /var/www/checkup/cron/check.php
  */5 * * * * php /var/www/checkup/cron/scan.php
  15 3 * * * php /var/www/checkup/cron/update_cache.php
  30 3 * * * php /var/www/checkup/cron/cleanup.php
  0 9 * * 1 php /var/www/checkup/cron/weekly.php
  ```

---

## メールの送信（Gmail ＋ msmtp）

さくらのVPSは、外向きの25番ポートがふさがれている（OP25B）。ドメインもないので、VPSから直接は送らない。
**サイト専用の Gmail アカウント**から、587番ポート（ログインしてから送る入口）で送ってもらう。

```text
PHP（mb_send_mail） → msmtp（VPSの中の小さな中継ソフト） → smtp.gmail.com:587 → 相手のメールボックス
```

### 1. Gmail の準備（本人がブラウザでやる）
1. サイト専用の Gmail アカウントを作る（ふだん使いのアカウントは使わない）
2. 2段階認証をオンにする
3. 「アプリパスワード」を発行する。16文字のパスワードが出るので、そのまま 3. で使う
   - アプリパスワードは記録・スライド・Notion に書かない。Google のパスワードを変えると無効になる

### 2. msmtp を入れる（VPSで）
```bash
sudo apt install msmtp ca-certificates
```

### 3. `/etc/msmtprc` を作る（パスワードの部分は本人が入力する）
```text
defaults
auth           on
tls            on
tls_trust_file /etc/ssl/certs/ca-certificates.crt
syslog         LOG_MAIL

account        gmail
host           smtp.gmail.com
port           587
from           （サイト専用のGmailアドレス）
user           （同じアドレス）
password       （アプリパスワード）

account default : gmail
```

パスワードが入るので、読める人をしぼる（Apache の www-data と cron のユーザーだけが読めるグループにする）。
```bash
sudo groupadd mailsend
sudo usermod -aG mailsend www-data
sudo usermod -aG mailsend （cron用のユーザー）
sudo chown root:mailsend /etc/msmtprc
sudo chmod 640 /etc/msmtprc
```

### 4. PHP が msmtp を使うようにする
`/etc/php/8.3/apache2/conf.d/99-msmtp.ini` と `/etc/php/8.3/cli/conf.d/99-msmtp.ini` に1行書く。
```ini
sendmail_path = "/usr/bin/msmtp -t"
```
```bash
sudo systemctl restart apache2
```

### 5. `config/config.php` を変える
- `mail.enabled` を `true`、`mail.from` を Gmail のアドレスにする
- `base_url` を本番のURLにする（パスワード再設定のリンクに使う）

### 6. 試す
1. 自分のアドレスあてに、msmtp だけで送ってみる
2. 届いたら、サイトの「パスワードを忘れたとき」から送ってみる
3. 届かないときは `journalctl -t msmtp` でエラーを見る（535 ならアプリパスワードの間違い）

### 気をつけること
- 1日に送れる数には上限がある。個人の Gmail は 1日500通 とよく書かれているが、Google 自身のページでは確認できていない（未確認）。この授業で使う量なら足りるはず（推測）
- 送り主は Gmail のアドレスになる。受け取った側で迷惑メールに入ることがある

---

## 動作確認でやったこと（2026-11-24、上の環境で）

| 確かめたこと | 結果 |
|---|---|
| SSRF対策：内部のアドレス（127.0.0.1、10.x、192.168.x、169.254.169.254、::1、::ffff:127.0.0.1 など14個）を拒否、普通のアドレスは許可 | 全部 期待どおり |
| SSRF対策：file://、gopher://、ユーザー名入りのURL、存在しないドメインを拒否 | 全部 期待どおり |
| 新規登録 → ログイン → サイト登録 | 動いた |
| CSRFトークンなしで送ると拒否 | 400 で拒否 |
| 所有の確認：ファイルなし／中身が違う／正しい、1分に1回の制限 | 全部 期待どおり |
| 死活監視：1回失敗 → 「様子見」、2回続けて失敗 → 「異常」＋メール（ログ）、戻ったら「正常に戻りました」 | 期待どおり |
| 健康診断：古いWordPress（7.1.4）・古いPHP（8.1.2）に見せかけた試験用サイト | E判定。insecure、サポート終了、ヘッダー不足などを指摘 |
| 健康診断：example.com（試験用の公開ドメイン） | D判定。証明書の期限を読めた。http→https の転送なし、HSTSなしなどを指摘 |
| 別の利用者のサイトの詳細を開く | 404（見られない） |
| ログインを6回まちがえる | 6回目で止まる |
| 「今すぐ診断」の1時間制限、cron での受付と実行 | 期待どおり |
| サポート期限の取得（endoflife.date 7製品、WordPress 1009件） | 取得できた |

※ 判定の点数（A〜E）、「遅い」の3秒、ログインの回数制限などの数字は、すべて仮。

---

## まだやっていないこと

- メールの実際の送信：送り方は Gmail ＋ msmtp に決めた（2026-12-07）。VPSでの設定と、実際に届くかの確認はまだ
- パスワード再設定：コードは書いた（2026-12-07）。画面での動作確認はまだ
- 本番（Ubuntu 24.04 のVPS）での動作確認、DBユーザーの権限で CASCADE の削除が通るかの確認
- Apache の `Server` ヘッダーに、Ubuntu / AlmaLinux の名前が実際にどう出るかの確認
- キャラの見た目、デザイン
- AIのAPIでセリフを作る（あとで足したいこと）
