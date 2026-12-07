<?php
// メールの部品
// 送り方は「msmtp を通して Gmail（SMTP、587番ポート）から送る」に決めた（2026-12-07）。
// PHP からは mb_send_mail を呼ぶだけ。PHP の sendmail_path を msmtp に向けておく（README の「メールの送信」）。
// 設定の mail.enabled が false の間は、送らずにファイル（var/mail.log）に書くだけ。
declare(strict_types=1);

/** メールを1通送る。送れたら（またはログに書けたら）true */
function send_mail(string $to, string $subject, string $body): bool
{
    // 宛先と件名に改行が入っていたら送らない（ヘッダーを書き足される「メールヘッダーインジェクション」の対策）
    if (preg_match('/[\r\n]/', $to . $subject) === 1 || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
        error_log('メールの宛先か件名がおかしいので送りませんでした');
        return false;
    }

    if (config('mail.enabled', false) === true) {
        mb_language('uni');            // 本文を UTF-8 で送る（'Japanese' だと ISO-2022-JP になり、使えない漢字がある）
        mb_internal_encoding('UTF-8');
        $from = (string)config('mail.from', '');
        $headers = $from !== '' && preg_match('/[\r\n]/', $from) !== 1 ? 'From: ' . $from : '';
        $ok = mb_send_mail($to, $subject, $body, $headers);
        if (!$ok) {
            // 宛先は書かない（ログにメールアドレスを残さないため）
            error_log("メールを送れませんでした：{$subject}");
        }
        return $ok;
    }

    $log = (string)config('mail.log_file', var_dir() . '/mail.log');
    $text = '==== ' . now() . " ====\nTo: {$to}\nSubject: {$subject}\n\n{$body}\n\n";
    return file_put_contents($log, $text, FILE_APPEND | LOCK_EX) !== false;
}
