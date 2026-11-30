<?php
// 画面を作るための部品（エスケープ、セッション、CSRF、ページの上と下）
declare(strict_types=1);

/** 画面に出す文字は必ずこれを通す（XSS対策） */
function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $path): never
{
    header('Location: ' . $path);
    exit;
}

/** フォームの値を文字列で取り出す（配列や、UTF-8 として正しくない文字が送られてきたら空文字にする） */
function post_str(string $key): string
{
    $v = $_POST[$key] ?? '';
    return (is_string($v) && mb_check_encoding($v, 'UTF-8')) ? trim($v) : '';
}

function get_int(string $key): int
{
    $v = $_GET[$key] ?? '';
    return (is_string($v) && ctype_digit($v)) ? (int)$v : 0;
}

function require_post(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        exit('POST で送ってください。');
    }
}

/* ---------- セッションとログイン ---------- */

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    ini_set('session.use_strict_mode', '1');   // 知らないセッションIDを受け付けない
    session_name('KENSHIN');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $https,   // HTTPSのときだけ Secure を付ける（自分のPCで試すときは http なので）
        'httponly' => true,     // JavaScript から Cookie を読めないようにする
        'samesite' => 'Lax',
    ]);
    session_start();
}

function current_user_id(): ?int
{
    return isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
}

/** ログインしていなければログイン画面へ。ログインしていればユーザーIDを返す */
function require_login(): int
{
    $id = current_user_id();
    if ($id === null) {
        redirect('login.php');
    }
    return $id;
}

/** ログインに成功したときに呼ぶ */
function login_as(int $userId): void
{
    session_regenerate_id(true); // セッションIDを作り直す（セッション固定攻撃の対策）
    $_SESSION['user_id'] = $userId;
    unset($_SESSION['csrf']);
}

/** 次の画面で1回だけ出すメッセージ */
function flash(?string $message = null): ?string
{
    if ($message !== null) {
        $_SESSION['flash'] = $message;
        return null;
    }
    $m = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return is_string($m) ? $m : null;
}

/* ---------- CSRF対策 ---------- */

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

/** POSTで送られたトークンが、セッションのものと一致するか確かめる */
function csrf_check(): void
{
    $sent = $_POST['csrf'] ?? '';
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(400);
        exit('ページの有効期限が切れました。前の画面に戻って、読み込み直してからもう一度送ってください。');
    }
}

/* ---------- ページの上と下 ---------- */

function page_header(string $title): void
{
    // このサイト自身もセキュリティのヘッダーを付ける（自分で自分を診断したときにA判定を取るため）
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; frame-ancestors 'none'; form-action 'self'; base-uri 'self'");

    $app = (string)config('app_name');
    $loggedIn = current_user_id() !== null;
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . h($title) . ' | ' . h($app) . '</title>';
    echo '<link rel="stylesheet" href="style.css"></head><body>';
    echo '<header class="top"><a class="brand" href="index.php">🩺 ' . h($app) . '</a>';
    if ($loggedIn) {
        echo '<nav><a href="index.php">サイト一覧</a><a href="site_add.php">サイトを追加</a><a href="settings.php">通知の設定</a>';
        echo '<form method="post" action="logout.php" class="inline">' . csrf_field() . '<button class="link">ログアウト</button></form></nav>';
    }
    echo '</header><main>';
    $f = flash();
    if ($f !== null) {
        echo '<p class="flash">' . h($f) . '</p>';
    }
}

function page_footer(): void
{
    echo '</main><footer>外から見える情報だけで診断しています。攻撃のような検査はしません。</footer></body></html>';
}
