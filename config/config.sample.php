<?php
// 設定ファイルの見本。
// これをコピーして config/config.php を作り、値を書きかえて使う。
// config.php にはDBのパスワードが入るので、公開ディレクトリ（public/）の外に置き、共有もしない。

return [
    'app_name' => 'サイトの健康診断',
    'timezone' => 'Asia/Tokyo',

    'db' => [
        'dsn'  => 'mysql:host=127.0.0.1;port=3306;dbname=checkup;charset=utf8mb4',
        // Web画面用のDBユーザー（できることを少なくしてある）
        'web'  => ['user' => 'checkup_web',  'pass' => 'CHANGE_ME_WEB'],
        // cron用のDBユーザー
        'cron' => ['user' => 'checkup_cron', 'pass' => 'CHANGE_ME_CRON'],
    ],

    // 外のサイトにアクセスするときの設定（SSRF対策の一部）
    'http' => [
        'user_agent'      => 'SiteCheckup/0.1 (site health check)',
        'connect_timeout' => 5,        // 秒
        'timeout'         => 10,       // 秒
        'max_bytes'       => 1048576,  // 受け取る大きさの上限（1MB）
        'max_redirects'   => 3,        // 転送を追う回数の上限
    ],

    // 応答がこれ以上かかったら「遅い」（ミリ秒。3秒は仮）
    'slow_ms' => 3000,

    // このサイトのURL（最後の / なし）。パスワード再設定のメールに入れるリンクに使う。
    // 届いたアクセスの Host ヘッダーは使わない（書きかえられると、偽のサイトへのリンクを送らされるため）
    'base_url' => 'http://localhost/site-checkup/public',

    // メール。enabled が false の間は送らずに、log_file に書くだけ
    // true にすると mb_send_mail で送る。サーバーでは msmtp を通して Gmail から送る（README の「メールの送信」）
    'mail' => [
        'enabled'  => false,
        'from'     => '',   // msmtp で送るときは、msmtp に設定した Gmail のアドレスと同じにする
        'log_file' => __DIR__ . '/../var/mail.log',
    ],

    // 開発用：ここに書いたホスト名だけ、内部のアドレス（127.0.0.1 など）へのアクセスを許す。
    // 自分のPCで試すときに ['localhost'] にする。
    // 本番では必ず空 [] にすること。空でないと SSRF 対策に穴があく。
    'dev_allowed_hosts' => [],
];
