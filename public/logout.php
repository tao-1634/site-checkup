<?php
// ログアウト（POSTだけ受け付ける。リンクを踏ませてログアウトさせるいたずらを防ぐため）
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
start_session();
require_post();
csrf_check();

$_SESSION = [];
$p = session_get_cookie_params();
setcookie(session_name(), '', [
    'expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax',
]);
session_destroy();
redirect('login.php');
