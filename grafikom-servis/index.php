<?php
declare(strict_types=1);

include 'config/db.php';
include 'includes/helpers.php';
include 'includes/layout.php';

require_admin();

// --- 1. Koneksi database & filter status dari URL ---
$pdo = get_db();

$activeStatuses = ['Diterima', 'Diagnosa', 'Menunggu Sparepart', 'Proses Servis', 'Selesai'];
$filterStatus = $_GET['status'] ?? '';

// --- 2. Query statistik KPI untuk 4 kartu dashboard ---
$stats = [
    'active' => (int)$pdo->query("SELECT COUNT(*) FROM services WHERE status IN ('Diterima','Diagnosa','Menunggu Sparepart','Proses Servis')")->fetchColumn(),
    'waiting' => (int)$pdo->query("SELECT COUNT(*) FROM services WHERE status = 'Menunggu Sparepart'")->fetchColumn(),
    'ready' => (int)$pdo->query("SELECT COUNT(*) FROM services WHERE status = 'Selesai'")->fetchColumn(),
    'revenue' => (int)$pdo->query('SELECT COALESCE(SUM(amount), 0) FROM service_payments')->fetchColumn(),
];

// --- 3. Query daftar antrian servis aktif (+ filter status jika dipilih) ---
$sql = "
    SELECT s.*, c.name AS customer_name, c.phone AS customer_phone
    FROM services s
    JOIN customers c ON c.id = s.customer_id
    WHERE s.status IN ('Diterima', 'Diagnosa', 'Menunggu Sparepart', 'Proses Servis', 'Selesai')
";
$params = [];

if ($filterStatus !== '' && in_array($filterStatus, $activeStatuses, true)) {
    $sql .= " AND s.status = ?";
    $params[] = $filterStatus;
}

$sql .= " ORDER BY s.updated_at DESC, s.id DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$activeServices = $stmt->fetchAll();

// --- 4. Query 6 log aktivitas servis terbaru untuk panel kanan ---
$recentLogs = $pdo->query("
    SELECT l.*, s.ticket_code, s.brand_model
    FROM service_logs l
    JOIN services s ON s.id = l.service_id
    ORDER BY l.created_at DESC, l.id DESC
    LIMIT 6
")->fetchAll();

// --- 5. Render tampilan dashboard (KPI, tabel antrian & timeline aktivitas) ---
render_header('Proses Perbaikan & Status Servis', 'repair');
?>

<section class="kpi-grid">
    <div class="kpi-card">
        <div class="kpi-label">Dalam Pengerjaan</div>
        <div class="kpi-value"><?= $stats['active'] ?></div>
        <div class="kpi-sub">Diterima, Diagnosa, Proses</div>
    </div>
    <div class="kpi-card kpi-warn">
        <div class="kpi-label">Menunggu Sparepart</div>
        <div class="kpi-value"><?= $stats['waiting'] ?></div>
        <div class="kpi-sub">Perlu tindak lanjut part</div>
    </div>
    <div class="kpi-card kpi-success">
        <div class="kpi-label">Siap Diambil</div>
        <div class="kpi-value"><?= $stats['ready'] ?></div>
        <div class="kpi-sub">Status Selesai di bengkel</div>
    </div>
    <div class="kpi-card kpi-accent">
        <div class="kpi-label">Pembayaran Diterima</div>
        <div class="kpi-value"><?= rupiah($stats['revenue']) ?></div>
        <div class="kpi-sub">Akumulasi pembayaran yang dicatat</div>
    </div>
</section>

<div class="dashboard-grid">
    <section class="card">
        <div class="card-header">
            <div>
                <h2>Antrian Perbaikan</h2>
                <p class="muted">Daftar perangkat yang sedang ditangani atau menunggu diambil.</p>
            </div>
            <a href="history.php" class="btn btn-secondary btn-sm">Lihat Semua Riwayat &rarr;</a>
        </div>

        <div class="filter-pills">
            <a href="index.php" class="pill <?= $filterStatus === '' ? 'active' : '' ?>">Semua Aktif</a>
            <?php foreach ($activeStatuses as $st): ?>
                <a href="index.php?status=<?= urlencode($st) ?>" class="pill <?= $filterStatus === $st ? 'active' : '' ?>">
                    <?= e($st) ?>
                </a>
            <?php endforeach; ?>
        </div>

        <?php if (empty($activeServices)): ?>
            <div class="empty-state">
                <p>Tidak ada antrian servis untuk filter ini.</p>
                <a href="create.php" class="btn btn-primary">+ Tambah Servis Baru</a>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Kode Tiket</th>
                            <th>Pelanggan</th>
                            <th>Perangkat &amp; Keluhan</th>
                            <th>Teknisi</th>
                            <th>Status</th>
                            <th>Estimasi</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($activeServices as $row): ?>
                            <tr>
                                <td>
                                    <a href="detail.php?id=<?= (int)$row['id'] ?>" class="ticket-link">
                                        <?= e($row['ticket_code']) ?>
                                    </a>
                                    <div class="cell-sub"><?= format_date($row['created_at']) ?></div>
                                </td>
                                <td>
                                    <strong><?= e($row['customer_name']) ?></strong>
                                    <div class="cell-sub"><?= e($row['customer_phone']) ?></div>
                                </td>
                                <td>
                                    <strong><?= e($row['device_type']) ?></strong> &mdash; <?= e($row['brand_model']) ?>
                                    <div class="cell-sub truncate"><?= e($row['complaint']) ?></div>
                                </td>
                                <td><?= e($row['technician'] ?: '-') ?></td>
                                <td>
                                    <span class="badge badge-<?= status_slug($row['status']) ?>">
                                        <?= e($row['status']) ?>
                                    </span>
                                </td>
                                <td><?= rupiah((int)$row['estimated_cost']) ?></td>
                                <td>
                                    <a href="detail.php?id=<?= (int)$row['id'] ?>" class="btn btn-secondary btn-sm">Detail / Update</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <aside class="card">
        <div class="card-header">
            <div>
                <h2>Aktivitas Terbaru</h2>
                <p class="muted">Log perubahan status servis terkini.</p>
            </div>
        </div>
        <div class="timeline">
            <?php foreach ($recentLogs as $log): ?>
                <div class="timeline-item">
                    <div class="timeline-dot badge-<?= status_slug($log['status']) ?>"></div>
                    <div class="timeline-body">
                        <div class="timeline-head">
                            <a href="detail.php?id=<?= (int)$log['service_id'] ?>" class="ticket-link">
                                <?= e($log['ticket_code']) ?>
                            </a>
                            <span class="badge badge-<?= status_slug($log['status']) ?>"><?= e($log['status']) ?></span>
                        </div>
                        <div class="timeline-device"><?= e($log['brand_model']) ?></div>
                        <p class="timeline-note"><?= e($log['note']) ?></p>
                        <div class="timeline-meta">Oleh <?= e($log['actor']) ?> &bull; <?= format_date($log['created_at']) ?></div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </aside>
</div>

<?php render_footer(); ?>
