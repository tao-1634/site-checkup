<?php
// メールの部品
// 送り方（VPSから直接送るか、外部のサービスを使うか）は未決定なので、
// 設定の mail.enabled が false の間は、送らずにファイルに書くだけにしてある。
declare(strict_types=1);

function send_mail(string $to, string $subject, string $body): void
{
    if (config('mail.enabled', false) === true) {
        mb_language('Japanese');
        mb_internal_encoding('UTF-8');
        $from = (string)config('mail.from', '');
        $headers = $from !== '' ? 'From: ' . $from : '';
        if (!mb_send_mail($to, $subject, $body, $headers)) {
            error_log("メールを送れませんでした：{$subject}");
        }
        return;
    }
    $log = (string)config('mail.log_file', var_dir() . '/mail.log');
    $text = '==== ' . now() . " ====\nTo: {$to}\nSubject: {$subject}\n\n{$body}\n\n";
    file_put_contents($log, $text, FILE_APPEND | LOCK_EX);
}
