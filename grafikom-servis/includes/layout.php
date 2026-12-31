<?php
declare(strict_types=1);

// --- 1. Template header, sidebar navigasi, topbar & flash message ---
function render_header(string $title, string $activeNav = 'dashboard'): void
{
    $flash = get_flash();
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> — GRAFIKOM Servis</title>
    <link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/../assets/style.css') ?>">
</head>
<body>
    <div class="app-shell">
        <aside class="sidebar">
            <div class="brand">
                <div class="brand-mark">G</div>
                <div>
                    <div class="brand-name">GRAFIKOM</div>
                    <div class="brand-sub">Sistem Manajemen Servis Komputer &amp; Laptop</div>
                </div>
            </div>

            <nav class="nav-menu" aria-label="Navigasi Utama">
                <a href="create.php" class="nav-link <?= $activeNav === 'registration' ? 'active' : '' ?>">
                    <span class="nav-icon">&#43;</span>
                    <span>Pendaftaran Servis</span>
                </a>
                <a href="inspection.php" class="nav-link <?= $activeNav === 'inspection' ? 'active' : '' ?>">
                    <span class="nav-icon">&#9745;</span>
                    <span>Pemeriksaan Perangkat</span>
                </a>
                <a href="index.php" class="nav-link <?= $activeNav === 'repair' ? 'active' : '' ?>">
                    <span class="nav-icon">&#9635;</span>
                    <span>Proses Perbaikan &amp; Status Servis</span>
                </a>
                <a href="spareparts.php" class="nav-link <?= $activeNav === 'spareparts' ? 'active' : '' ?>">
                    <span class="nav-icon">&#9881;</span>
                    <span>Manajemen Sparepart</span>
                </a>
                <a href="payments.php" class="nav-link <?= $activeNav === 'payments' ? 'active' : '' ?>">
                    <span class="nav-icon">&#36;</span>
                    <span>Pembayaran Servis</span>
                </a>
                <a href="history.php" class="nav-link <?= $activeNav === 'history' ? 'active' : '' ?>">
                    <span class="nav-icon">&#128337;</span>
                    <span>Riwayat Servis</span>
                </a>
            </nav>

            <div class="sidebar-footer">
                <div class="badge-zero-js">Sistem Servis Komputer &amp; Laptop</div>
                <small>Kelola servis dalam satu tempat</small>
            </div>
        </aside>

        <div class="main-wrap">
            <header class="topbar">
                <div>
                    <h1 class="page-title"><?= e($title) ?></h1>
                </div>
                <div class="topbar-actions">
                    <form action="history.php" method="GET" class="quick-search">
                        <input type="search" name="q" placeholder="Cari tiket, nama, HP, merk..." aria-label="Pencarian cepat">
                        <button type="submit" class="btn btn-secondary">Cari</button>
                    </form>
                    <a href="create.php" class="btn btn-primary">+ Pendaftaran Servis</a>
                    <a href="logout.php" class="btn btn-secondary">Keluar (<?= e($_SESSION['admin_name'] ?? 'Admin') ?>)</a>
                </div>
            </header>

            <main class="content">
                <?php if ($flash): ?>
                    <div class="alert alert-<?= e($flash['type']) ?>">
                        <?= e($flash['message']) ?>
                    </div>
                <?php endif; ?>
    <?php
}

// --- 2. Template penutup halaman (footer) ---
function render_footer(): void
{
    ?>
            </main>
            <footer class="app-footer">
                <span>&copy; <?= date('Y') ?> GRAFIKOM Computer &amp; Laptop Service Center</span>
                <span>Sistem Manajemen Servis Komputer &amp; Laptop</span>
            </footer>
        </div>
    </div>
</body>
</html>
    <?php
}
