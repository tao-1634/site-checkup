<?php
// データベースにつなぐ部品
declare(strict_types=1);

/**
 * DBにつなぐ。$role は 'web'（Web画面用）か 'cron'（cron用）。
 * 役割ごとに別のDBユーザーでつなぐので、Web画面からは結果を書きかえられない。
 */
function db(string $role = 'web'): PDO
{
    static $connections = [];
    if (!in_array($role, ['web', 'cron'], true)) {
        throw new InvalidArgumentException('role は web か cron です');
    }
    if (!isset($connections[$role])) {
        $connections[$role] = new PDO(
            (string)config('db.dsn'),
            (string)config("db.{$role}.user"),
            (string)config("db.{$role}.pass"),
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // エラーは例外にする
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,                  // 本物のプリペアドステートメントを使う
            ]
        );
    }
    return $connections[$role];
}

/** 今の日時（DBに入れる形） */
function now(): string
{
    return date('Y-m-d H:i:s');
}

/** ◯秒前の日時（DBに入れる形） */
function ago(int $seconds): string
{
    return date('Y-m-d H:i:s', time() - $seconds);
}
