<?php
declare(strict_types=1);

include 'config/db.php';
include 'includes/helpers.php';
include 'includes/layout.php';

require_admin();

// --- 1. Koneksi database & ambil seluruh parameter filter/pencarian (GET) ---
$pdo = get_db();

$q = trim($_GET['q'] ?? '');
$status = $_GET['status'] ?? '';
$deviceType = $_GET['device_type'] ?? '';
$customerId = (int)($_GET['customer_id'] ?? 0);
$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo = trim($_GET['date_to'] ?? '');

$customerFilterName = null;
if ($customerId > 0) {
    $stmtCust = $pdo->prepare('SELECT name, phone FROM customers WHERE id = ?');
    $stmtCust->execute([$customerId]);
    $custRow = $stmtCust->fetch();
    if ($custRow) {
        $customerFilterName = $custRow['name'] . ' (' . $custRow['phone'] . ')';
    } else {
        $customerId = 0;
    }
}

// --- 2. Bangun kondisi WHERE dinamis & eksekusi query riwayat servis ---
$where = ['1=1'];
$params = [];

if ($q !== '') {
    $where[] = "(s.ticket_code LIKE ? OR c.name LIKE ? OR c.phone LIKE ? OR s.brand_model LIKE ? OR s.serial_number LIKE ? OR s.complaint LIKE ?)";
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like, $like, $like, $like);
}

if ($status !== '' && in_array($status, SERVICE_STATUSES, true)) {
    $where[] = 's.status = ?';
    $params[] = $status;
}

if ($deviceType !== '' && in_array($deviceType, DEVICE_TYPES, true)) {
    $where[] = 's.device_type = ?';
    $params[] = $deviceType;
}

if ($customerId > 0) {
    $where[] = 's.customer_id = ?';
    $params[] = $customerId;
}

if ($dateFrom !== '') {
    $where[] = 'date(s.created_at) >= date(?)';
    $params[] = $dateFrom;
}

if ($dateTo !== '') {
    $where[] = 'date(s.created_at) <= date(?)';
    $params[] = $dateTo;
}

$whereSql = implode(' AND ', $where);

$sql = "
    SELECT s.*, c.name AS customer_name, c.phone AS customer_phone,
           (SELECT COUNT(*) FROM service_logs l WHERE l.service_id = s.id) AS log_count
    FROM services s
    JOIN customers c ON c.id = s.customer_id
    WHERE {$whereSql}
    ORDER BY s.created_at DESC, s.id DESC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$records = $stmt->fetchAll();

// --- 3. Hitung ringkasan total tiket, selesai/diambil & total biaya akhir ---
$totalTickets = count($records);
$completedCount = 0;
$totalCost = 0;
foreach ($records as $r) {
    if (in_array($r['status'], ['Selesai', 'Diambil'], true)) {
        $completedCount++;
        $totalCost += (int)$r['final_cost'];
    }
}

// --- 4. Render halaman filter, strip ringkasan & tabel riwayat servis ---
render_header('Riwayat Servis', 'history');
?>

<?php if ($customerFilterName !== null): ?>
    <div class="alert alert-info">
        Menampilkan riwayat servis untuk pelanggan: <strong><?= e($customerFilterName) ?></strong>
        &mdash; <a href="history.php">Tampilkan semua pelanggan</a>
    </div>
<?php endif; ?>

<section class="card">
    <form method="GET" action="history.php" class="filter-form">
        <?php if ($customerId > 0): ?>
            <input type="hidden" name="customer_id" value="<?= $customerId ?>">
        <?php endif; ?>
        <div class="filter-grid">
            <div class="form-group">
                <label for="q">Kata Kunci</label>
                <input type="search" id="q" name="q" value="<?= e($q) ?>" placeholder="Tiket, nama, HP, merk, SN...">
            </div>
            <div class="form-group">
                <label for="status">Status</label>
                <select id="status" name="status">
                    <option value="">Semua Status</option>
                    <?php foreach (SERVICE_STATUSES as $st): ?>
                        <option value="<?= e($st) ?>" <?= $status === $st ? 'selected' : '' ?>><?= e($st) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="device_type">Jenis Perangkat</label>
                <select id="device_type" name="device_type">
                    <option value="">Semua Perangkat</option>
                    <?php foreach (DEVICE_TYPES as $dt): ?>
                        <option value="<?= e($dt) ?>" <?= $deviceType === $dt ? 'selected' : '' ?>><?= e($dt) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="date_from">Dari Tanggal</label>
                <input type="date" id="date_from" name="date_from" value="<?= e($dateFrom) ?>">
            </div>
            <div class="form-group">
                <label for="date_to">Sampai Tanggal</label>
                <input type="date" id="date_to" name="date_to" value="<?= e($dateTo) ?>">
            </div>
        </div>
        <div class="filter-actions">
            <button type="submit" class="btn btn-primary">Terapkan Filter</button>
            <a href="history.php" class="btn btn-secondary">Reset</a>
        </div>
    </form>
</section>

<section class="summary-strip">
    <div class="summary-item">
        <span class="summary-label">Total Data Ditemukan</span>
        <strong><?= $totalTickets ?> Tiket</strong>
    </div>
    <div class="summary-item">
        <span class="summary-label">Selesai / Diambil</span>
        <strong><?= $completedCount ?> Tiket</strong>
    </div>
    <div class="summary-item">
        <span class="summary-label">Total Biaya Akhir</span>
        <strong><?= rupiah($totalCost) ?></strong>
    </div>
</section>

<section class="card">
    <div class="card-header">
        <div>
            <h2>Daftar Riwayat Servis</h2>
            <p class="muted">Klik kode tiket atau tombol Detail untuk melihat kronologi perbaikan lengkap.</p>
        </div>
    </div>

    <?php if (empty($records)): ?>
        <div class="empty-state">
            <p>Tidak ada riwayat servis yang cocok dengan pencarian Anda.</p>
            <a href="history.php" class="btn btn-secondary">Reset Filter</a>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Kode Tiket &amp; Masuk</th>
                        <th>Pelanggan</th>
                        <th>Perangkat &amp; SN</th>
                        <th>Keluhan &amp; Tindakan</th>
                        <th>Teknisi</th>
                        <th>Status</th>
                        <th>Biaya</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($records as $row): ?>
                        <tr>
                            <td>
                                <a href="detail.php?id=<?= (int)$row['id'] ?>" class="ticket-link">
                                    <?= e($row['ticket_code']) ?>
                                </a>
                                <div class="cell-sub"><?= format_date($row['created_at']) ?></div>
                                <div class="cell-sub"><?= (int)$row['log_count'] ?> catatan log</div>
                            </td>
                            <td>
                                <a href="history.php?customer_id=<?= (int)$row['customer_id'] ?>" class="text-link">
                                    <strong><?= e($row['customer_name']) ?></strong>
                                </a>
                                <div class="cell-sub"><?= e($row['customer_phone']) ?></div>
                            </td>
                            <td>
                                <strong><?= e($row['device_type']) ?></strong><br>
                                <?= e($row['brand_model']) ?>
                                <?php if ($row['serial_number'] !== ''): ?>
                                    <div class="cell-sub">SN: <?= e($row['serial_number']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="truncate"><strong>Keluhan:</strong> <?= e($row['complaint']) ?></div>
                                <?php if ($row['action_taken'] !== ''): ?>
                                    <div class="cell-sub truncate"><strong>Tindakan:</strong> <?= e($row['action_taken']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?= e($row['technician'] ?: '-') ?></td>
                            <td>
                                <span class="badge badge-<?= status_slug($row['status']) ?>">
                                    <?= e($row['status']) ?>
                                </span>
                                <?php if ($row['completed_at']): ?>
                                    <div class="cell-sub">Selesai: <?= format_date($row['completed_at']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ((int)$row['final_cost'] > 0): ?>
                                    <strong><?= rupiah((int)$row['final_cost']) ?></strong>
                                    <div class="cell-sub">Est: <?= rupiah((int)$row['estimated_cost']) ?></div>
                                <?php else: ?>
                                    <span>Est: <?= rupiah((int)$row['estimated_cost']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <a href="detail.php?id=<?= (int)$row['id'] ?>" class="btn btn-secondary btn-sm">Detail</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php render_footer(); ?>
