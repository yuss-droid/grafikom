<?php
declare(strict_types=1);

include 'config/db.php';
include 'includes/helpers.php';

// --- 1. Koneksi database & ambil parameter pencarian (Nama + No. HP) ---
$pdo = get_db();

$customerName = trim($_GET['name'] ?? '');
$phoneInput = trim($_GET['phone'] ?? '');
$phoneDigits = preg_replace('/\D/', '', $phoneInput);

$searched = ($customerName !== '' || $phoneInput !== '');
$errorMsg = '';
$services = [];
$logsByService = [];
$paidByService = [];

// --- 2. Validasi input & query semua tiket servis milik pelanggan tersebut ---
if ($searched) {
    if ($customerName === '' || $phoneDigits === '') {
        $errorMsg = 'Masukkan Nama Pelanggan dan Nomor HP/WhatsApp yang terdaftar untuk memantau status servis.';
    } else {
        $stmt = $pdo->prepare("
            SELECT s.*, c.name AS customer_name, c.phone AS customer_phone
            FROM services s
            JOIN customers c ON c.id = s.customer_id
            WHERE LOWER(c.name) LIKE ?
              AND REPLACE(REPLACE(REPLACE(REPLACE(c.phone, ' ', ''), '-', ''), '+', ''), '.', '') = ?
            ORDER BY s.created_at DESC, s.id DESC
        ");
        $stmt->execute(['%' . mb_strtolower($customerName, 'UTF-8') . '%', $phoneDigits]);
        $services = $stmt->fetchAll();

        if (empty($services)) {
            $errorMsg = 'Data servis tidak ditemukan. Pastikan Nama dan Nomor HP sesuai dengan data pendaftaran.';
        } else {
            $stmtLogs = $pdo->prepare('SELECT status, note, actor, created_at FROM service_logs WHERE service_id = ? ORDER BY created_at DESC, id DESC');
            $stmtPaid = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM service_payments WHERE service_id = ?');

            foreach ($services as $srv) {
                $sid = (int)$srv['id'];
                $stmtLogs->execute([$sid]);
                $logsByService[$sid] = $stmtLogs->fetchAll();

                $stmtPaid->execute([$sid]);
                $paidByService[$sid] = (int)$stmtPaid->fetchColumn();
            }
        }
    }
}

$steps = ['Diterima', 'Diagnosa', 'Menunggu Sparepart', 'Proses Servis', 'Selesai', 'Diambil'];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cek Status Servis Online — GRAFIKOM</title>
    <link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/assets/style.css') ?>">
</head>
<body class="tracking-body">
    <header class="tracking-header">
        <div class="tracking-container tracking-header-inner">
            <div class="brand tracking-brand">
                <div class="brand-mark">G</div>
                <div>
                    <div class="brand-name">GRAFIKOM</div>
                    <div class="brand-sub">Pemantauan Servis Online Pelanggan</div>
                </div>
            </div>
            <a href="login.php" class="btn btn-secondary btn-sm">Keluar</a>
        </div>
    </header>

    <main class="tracking-container tracking-main">
        <!-- 3. Form pencarian status servis cukup dengan Nama & No. HP -->
        <section class="card tracking-search-card">
            <div class="card-header">
                <div>
                    <h1>Cek Status Servis Perangkat Anda</h1>
                    <p class="muted">Masukkan Nama dan Nomor HP/WhatsApp yang digunakan saat pendaftaran servis.</p>
                </div>
            </div>

            <form method="GET" action="tracking.php">
                <div class="form-grid">
                    <div class="form-group">
                        <label for="name">Nama Pelanggan *</label>
                        <input type="text" id="name" name="name" value="<?= e($customerName) ?>" required placeholder="Contoh: Budi Santoso">
                    </div>
                    <div class="form-group">
                        <label for="phone">No. HP / WhatsApp *</label>
                        <input type="text" id="phone" name="phone" value="<?= e($phoneInput) ?>" required placeholder="Contoh: 081234567890">
                    </div>
                </div>
                <div class="form-actions">
                    <?php if ($searched): ?>
                        <a href="tracking.php" class="btn btn-secondary">Reset</a>
                    <?php endif; ?>
                    <button type="submit" class="btn btn-primary">Lacak Status Servis</button>
                </div>
            </form>
        </section>

        <?php if ($errorMsg !== ''): ?>
            <div class="alert alert-danger"><?= e($errorMsg) ?></div>
        <?php endif; ?>

        <!-- 4. Hasil pemantauan semua tiket servis pelanggan -->
        <?php if (!empty($services)): ?>
            <div class="alert alert-info">
                Ditemukan <strong><?= count($services) ?></strong> riwayat servis untuk nomor <strong><?= e($phoneInput) ?></strong>.
            </div>

            <?php foreach ($services as $service): ?>
                <?php
                $sid = (int)$service['id'];
                $finalCost = (int)$service['final_cost'];
                $paidTotal = $paidByService[$sid] ?? 0;
                $balance = max(0, $finalCost - $paidTotal);
                $logs = $logsByService[$sid] ?? [];
                $currentStepIndex = array_search($service['status'], $steps, true);
                ?>
                <section class="card">
                    <div class="card-header">
                        <div>
                            <h2>Tiket <?= e($service['ticket_code']) ?> &mdash; <?= e($service['brand_model']) ?></h2>
                            <p class="muted">
                                Pelanggan: <strong><?= e($service['customer_name']) ?></strong> &bull;
                                Masuk: <?= format_date($service['created_at']) ?> &bull;
                                Update Terakhir: <?= format_date($service['updated_at']) ?>
                            </p>
                        </div>
                        <span class="badge badge-<?= status_slug($service['status']) ?> badge-lg">
                            <?= e($service['status']) ?>
                        </span>
                    </div>

                    <?php if ($service['status'] === 'Dibatalkan'): ?>
                        <div class="alert alert-danger">
                            Servis pada tiket ini berstatus <strong>Dibatalkan</strong>. Silakan hubungi teknisi/admin GRAFIKOM untuk informasi lebih lanjut.
                        </div>
                    <?php else: ?>
                        <div class="progress-steps" aria-label="Tahapan Servis">
                            <?php foreach ($steps as $idx => $stepLabel): ?>
                                <?php
                                $stepClass = 'pending';
                                if ($currentStepIndex !== false) {
                                    if ($idx < $currentStepIndex) {
                                        $stepClass = 'completed';
                                    } elseif ($idx === $currentStepIndex) {
                                        $stepClass = 'current';
                                    }
                                }
                                ?>
                                <div class="progress-step <?= $stepClass ?>">
                                    <div class="step-dot"><?= $idx + 1 ?></div>
                                    <div class="step-label"><?= e($stepLabel) ?></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <div class="info-grid">
                        <div class="info-box">
                            <h3>Informasi Perangkat</h3>
                            <dl class="dl-list">
                                <dt>Jenis</dt>
                                <dd><?= e($service['device_type']) ?></dd>
                                <dt>Merk / Model</dt>
                                <dd><strong><?= e($service['brand_model']) ?></strong></dd>
                                <dt>Serial Number</dt>
                                <dd><?= e($service['serial_number'] ?: '-') ?></dd>
                                <dt>Kelengkapan</dt>
                                <dd><?= e($service['accessories'] ?: '-') ?></dd>
                                <dt>Teknisi</dt>
                                <dd><?= e($service['technician'] ?: 'Belum ditentukan') ?></dd>
                            </dl>
                        </div>

                        <div class="info-box">
                            <h3>Ringkasan Biaya</h3>
                            <dl class="dl-list">
                                <dt>Estimasi Awal</dt>
                                <dd><?= rupiah((int)$service['estimated_cost']) ?></dd>
                                <dt>Total Tagihan</dt>
                                <dd><strong class="cost-final"><?= rupiah($finalCost) ?></strong></dd>
                                <dt>Sudah Dibayar</dt>
                                <dd><?= rupiah($paidTotal) ?></dd>
                                <dt>Sisa Tagihan</dt>
                                <dd><strong><?= rupiah($balance) ?></strong></dd>
                                <dt>Tgl Selesai</dt>
                                <dd><?= format_date($service['completed_at']) ?></dd>
                            </dl>
                        </div>
                    </div>

                    <div class="detail-blocks">
                        <div class="detail-block">
                            <h4>Keluhan Awal</h4>
                            <p><?= nl2br(e($service['complaint'])) ?></p>
                        </div>
                        <?php if ($service['inspection_notes'] !== ''): ?>
                            <div class="detail-block">
                                <h4>Hasil Pemeriksaan Perangkat</h4>
                                <p><?= nl2br(e($service['inspection_notes'])) ?></p>
                            </div>
                        <?php endif; ?>
                        <?php if ($service['diagnosis'] !== ''): ?>
                            <div class="detail-block">
                                <h4>Diagnosa Teknisi</h4>
                                <p><?= nl2br(e($service['diagnosis'])) ?></p>
                            </div>
                        <?php endif; ?>
                        <?php if ($service['action_taken'] !== ''): ?>
                            <div class="detail-block">
                                <h4>Tindakan Perbaikan</h4>
                                <p><?= nl2br(e($service['action_taken'])) ?></p>
                            </div>
                        <?php endif; ?>
                    </div>

                    <details open style="margin-top: 14px;">
                        <summary style="cursor: pointer; font-weight: 600; margin-bottom: 12px;">
                            Riwayat Progres Pengerjaan (<?= count($logs) ?> catatan)
                        </summary>
                        <?php if (empty($logs)): ?>
                            <p class="muted">Belum ada catatan progres.</p>
                        <?php else: ?>
                            <div class="timeline">
                                <?php foreach ($logs as $log): ?>
                                    <div class="timeline-item">
                                        <div class="timeline-dot badge-<?= status_slug($log['status']) ?>"></div>
                                        <div class="timeline-body">
                                            <div class="timeline-head">
                                                <span class="badge badge-<?= status_slug($log['status']) ?>"><?= e($log['status']) ?></span>
                                            </div>
                                            <p class="timeline-note"><?= e($log['note']) ?></p>
                                            <div class="timeline-meta">Oleh <?= e($log['actor']) ?> &bull; <?= format_date($log['created_at']) ?></div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </details>
                </section>
            <?php endforeach; ?>
        <?php endif; ?>
    </main>

    <footer class="app-footer tracking-footer">
        <div class="tracking-container tracking-footer-inner">
            <span>&copy; <?= date('Y') ?> GRAFIKOM Computer &amp; Laptop Service Center</span>
            <span>Pemantauan Servis Online</span>
        </div>
    </footer>
</body>
</html>
