<?php
declare(strict_types=1);

include 'config/db.php';
include 'includes/helpers.php';
include 'includes/layout.php';

require_admin();

// --- 1. Koneksi database & query daftar tiket untuk pemeriksaan ---
$pdo = get_db();
$q = trim($_GET['q'] ?? '');
$sql = "
    SELECT s.id, s.ticket_code, s.device_type, s.brand_model, s.complaint,
           s.inspection_notes, s.status, s.created_at, c.name AS customer_name
    FROM services s
    JOIN customers c ON c.id = s.customer_id
    WHERE s.status <> 'Dibatalkan'
";
$params = [];
if ($q !== '') {
    $sql .= " AND (s.ticket_code LIKE ? OR c.name LIKE ? OR s.brand_model LIKE ? OR s.serial_number LIKE ?)";
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like, $like);
}
$sql .= ' ORDER BY (s.inspection_notes = \'\') DESC, s.updated_at DESC, s.id DESC';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$services = $stmt->fetchAll();

// --- 2. Render halaman daftar pemeriksaan perangkat ---
render_header('Pemeriksaan Perangkat', 'inspection');
?>

<section class="card">
    <div class="card-header">
        <div>
            <h2>Daftar Pemeriksaan</h2>
            <p class="muted">Buka tiket untuk mencatat kondisi perangkat, hasil pengecekan, dan diagnosa teknisi.</p>
        </div>
        <a href="create.php" class="btn btn-primary btn-sm">+ Pendaftaran Servis</a>
    </div>

    <form method="GET" action="inspection.php" class="quick-search">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Cari tiket, pelanggan, atau perangkat..." aria-label="Cari tiket pemeriksaan">
        <button type="submit" class="btn btn-secondary">Cari</button>
        <?php if ($q !== ''): ?>
            <a href="inspection.php" class="btn btn-secondary">Reset</a>
        <?php endif; ?>
    </form>

    <?php if (empty($services)): ?>
        <div class="empty-state"><p>Tidak ada tiket yang cocok.</p></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr><th>Tiket</th><th>Pelanggan</th><th>Perangkat &amp; Keluhan</th><th>Status Pemeriksaan</th><th>Status Servis</th><th>Aksi</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($services as $service): ?>
                        <tr>
                            <td>
                                <a class="ticket-link" href="detail.php?id=<?= (int)$service['id'] ?>#inspection">
                                    <?= e($service['ticket_code']) ?>
                                </a>
                                <div class="cell-sub"><?= format_date($service['created_at']) ?></div>
                            </td>
                            <td><?= e($service['customer_name']) ?></td>
                            <td>
                                <strong><?= e($service['device_type']) ?> — <?= e($service['brand_model']) ?></strong>
                                <div class="cell-sub truncate"><?= e($service['complaint']) ?></div>
                            </td>
                            <td><?= $service['inspection_notes'] !== '' ? 'Sudah diperiksa' : 'Belum diperiksa' ?></td>
                            <td><span class="badge badge-<?= status_slug($service['status']) ?>"><?= e($service['status']) ?></span></td>
                            <td><a href="detail.php?id=<?= (int)$service['id'] ?>#inspection" class="btn btn-secondary btn-sm">Periksa / Update</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php render_footer(); ?>
