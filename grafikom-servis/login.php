<?php
declare(strict_types=1);

include 'config/db.php';
include 'includes/helpers.php';

// --- 1. Jika sudah login, langsung arahkan ke dashboard admin ---
if (is_admin_logged_in()) {
    redirect('index.php');
}

$pdo = get_db();
$username = trim($_POST['username'] ?? '');
$error = '';

// --- 2. Proses verifikasi username & password admin (POST) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $password = (string)($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $error = 'Username dan password wajib diisi.';
    } else {
        $stmt = $pdo->prepare('SELECT id, username, password_hash, display_name FROM admins WHERE username = ? LIMIT 1');
        $stmt->execute([$username]);
        $admin = $stmt->fetch();

        if ($admin && password_verify($password, $admin['password_hash'])) {
            start_session_once();
            session_regenerate_id(true);
            $_SESSION['admin_id'] = (int)$admin['id'];
            $_SESSION['admin_username'] = $admin['username'];
            $_SESSION['admin_name'] = $admin['display_name'];
            set_flash('success', 'Selamat datang, ' . $admin['display_name'] . '.');
            redirect('index.php');
        } else {
            $error = 'Username atau password salah.';
        }
    }
}

$flash = get_flash();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login Admin — GRAFIKOM Servis</title>
    <link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/assets/style.css') ?>">
</head>
<body class="login-body">
    <div class="login-card card">
        <div class="login-brand">
            <div class="brand-mark">G</div>
            <div>
                <div class="brand-name" style="color: var(--text);">GRAFIKOM</div>
                <div class="brand-sub">Login Panel Admin Servis</div>
            </div>
        </div>

        <?php if ($flash): ?>
            <div class="alert alert-<?= e($flash['type']) ?>"><?= e($flash['message']) ?></div>
        <?php endif; ?>

        <?php if ($error !== ''): ?>
            <div class="alert alert-danger"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="POST" action="login.php" autocomplete="off">
            <div class="form-group">
                <label for="username">Username</label>
                <input type="text" id="username" name="username" value="<?= e($username) ?>" required autofocus autocomplete="off" placeholder="Masukkan username">
            </div>
            <div class="form-group">
                <label for="password">Password</label>
                <input type="password" id="password" name="password" required autocomplete="new-password" placeholder="Masukkan password">
            </div>
            <button type="submit" class="btn btn-primary btn-block">Masuk ke Panel Admin</button>
        </form>

        <div class="login-footer">
            <a href="tracking.php">Cek Status Service Online</a>
        </div>
    </div>
</body>
</html>
