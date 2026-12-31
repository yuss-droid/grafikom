<?php
declare(strict_types=1);

include 'includes/helpers.php';

// --- Hapus sesi admin & arahkan kembali ke halaman login ---
start_session_once();
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}
session_destroy();

set_flash('success', 'Anda telah keluar dari panel admin.');
redirect('login.php');
