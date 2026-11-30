<?php
// どのページ・どのcronでも最初に読みこむファイル。
// 設定を読んで、部品（関数）をまとめて読みこむ。
declare(strict_types=1);

const APP_ROOT = __DIR__ . '/..';

/** 設定の値を取り出す。config('http.timeout') のように「.」で区切って指定する */
function config(string $key, mixed $default = null): mixed
{
    static $config = null;
    if ($config === null) {
        $file = APP_ROOT . '/config/config.php';
        if (!is_file($file)) {
            http_response_code(500);
            exit("config/config.php がありません。config/config.sample.php をコピーして作ってください。\n");
        }
        $config = require $file;
    }
    $value = $config;
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

date_default_timezone_set((string)config('timezone', 'Asia/Tokyo'));

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/view.php';
require_once __DIR__ . '/safe_http.php';
require_once __DIR__ . '/uptime.php';
require_once __DIR__ . '/eol.php';
require_once __DIR__ . '/advice.php';
require_once __DIR__ . '/diagnose.php';
require_once __DIR__ . '/character.php';
require_once __DIR__ . '/notify.php';

/** var/ フォルダ（ロックやログを置く場所）のパスを返す。なければ作る */
function var_dir(): string
{
    $dir = APP_ROOT . '/var';
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    return $dir;
}

/** cron用：コマンドラインから動かしたときだけ続ける（ブラウザから呼ばれても動かない） */
function cli_only(): void
{
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
}

/**
 * cron用：同じ処理が2つ同時に動かないようにする（多重起動の防止）。
 * 前の処理が終わっていなければ、何もせずに終わる。
 * 戻り値のファイルハンドルは、処理が終わるまで変数に入れておくこと（閉じるとロックが外れる）。
 */
function acquire_lock(string $name)
{
    $fp = fopen(var_dir() . "/{$name}.lock", 'c');
    if ($fp === false || !flock($fp, LOCK_EX | LOCK_NB)) {
        fwrite(STDERR, "前回の {$name} がまだ動いているので、今回は何もしません。\n");
        exit(0);
    }
    return $fp;
}
