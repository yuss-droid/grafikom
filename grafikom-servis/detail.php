<?php
declare(strict_types=1);

include 'config/db.php';
include 'includes/helpers.php';
include 'includes/layout.php';

require_admin();

// --- 1. Koneksi database & validasi ID tiket dari URL/Form ---
$pdo = get_db();
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);

if ($id <= 0) {
    set_flash('danger', 'ID tiket servis tidak valid.');
    redirect('index.php');
}

// --- 2. Proses seluruh aksi POST (hapus tiket, update servis, tambah/batal sparepart) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'update';

    // 2a. Hapus tiket permanen & kembalikan stok sparepart yang terpakai
    if ($action === 'delete') {
        $pdo->beginTransaction();
        try {
            $stmtParts = $pdo->prepare('SELECT * FROM service_parts WHERE service_id = ? AND reversed_at IS NULL FOR UPDATE');
            $stmtParts->execute([$id]);
            foreach ($stmtParts->fetchAll() as $part) {
                $stmtStock = $pdo->prepare('UPDATE spareparts SET stock = stock + ?, updated_at = ? WHERE id = ?');
                $stmtStock->execute([$part['quantity'], date('Y-m-d H:i:s'), $part['sparepart_id']]);
                $stmtMovement = $pdo->prepare(
                    'INSERT INTO stock_movements (sparepart_id, service_id, movement_type, quantity, note, created_at) VALUES (?, ?, ?, ?, ?, ?)'
                );
                $stmtMovement->execute([
                    $part['sparepart_id'],
                    $id,
                    'pengembalian',
                    $part['quantity'],
                    'Pengembalian karena tiket servis dihapus',
                    date('Y-m-d H:i:s'),
                ]);
            }
            $stmtDel = $pdo->prepare('DELETE FROM services WHERE id = ?');
            $stmtDel->execute([$id]);
            $pdo->commit();
            set_flash('success', 'Tiket servis berhasil dihapus dan stok sparepart dikembalikan.');
        } catch (Throwable $e) {
            $pdo->rollBack();
            set_flash('danger', 'Gagal menghapus tiket: ' . $e->getMessage());
        }
        redirect('history.php');
    }

    // 2b. Update status, pemeriksaan, diagnosa, tindakan, biaya & catat log
    if ($action === 'update') {
        $newStatus = $_POST['status'] ?? 'Diterima';
        if (!in_array($newStatus, SERVICE_STATUSES, true)) {
            $newStatus = 'Diterima';
        }
        $technician = trim($_POST['technician'] ?? '');
        $inspectionNotes = trim($_POST['inspection_notes'] ?? '');
        $diagnosis = trim($_POST['diagnosis'] ?? '');
        $actionTaken = trim($_POST['action_taken'] ?? '');
        $estimatedCost = max(0, (int)preg_replace('/\D/', '', (string)($_POST['estimated_cost'] ?? '0')));
        $finalCost = max(0, (int)preg_replace('/\D/', '', (string)($_POST['final_cost'] ?? '0')));
        $logNote = trim($_POST['log_note'] ?? '');
        $actor = trim($_POST['actor'] ?? '') ?: ($technician ?: 'Admin');

        $now = date('Y-m-d H:i:s');
        $pdo->beginTransaction();
        try {
            $stmtCurrent = $pdo->prepare('SELECT final_cost, completed_at FROM services WHERE id = ? FOR UPDATE');
            $stmtCurrent->execute([$id]);
            $currentService = $stmtCurrent->fetch();
            if (!$currentService) {
                throw new RuntimeException('Tiket servis tidak ditemukan.');
            }
            $stmtUsedParts = $pdo->prepare('SELECT COALESCE(SUM(total_price), 0) FROM service_parts WHERE service_id = ? AND reversed_at IS NULL');
            $stmtUsedParts->execute([$id]);
            $activePartsTotal = (int)$stmtUsedParts->fetchColumn();
            $stmtPaid = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM service_payments WHERE service_id = ?');
            $stmtPaid->execute([$id]);
            $paidTotal = (int)$stmtPaid->fetchColumn();
            if ($finalCost < $activePartsTotal) {
                throw new RuntimeException('Biaya akhir tidak boleh lebih kecil dari total sparepart yang sudah dipakai.');
            }
            if ($finalCost < $paidTotal) {
                throw new RuntimeException('Biaya akhir tidak boleh lebih kecil dari jumlah pembayaran yang sudah diterima.');
            }

            $completedAt = in_array($newStatus, ['Selesai', 'Diambil'], true)
                ? ($currentService['completed_at'] ?: $now)
                : null;
            $stmtUpd = $pdo->prepare("
                UPDATE services
                SET status = ?, technician = ?, inspection_notes = ?, diagnosis = ?, action_taken = ?,
                    estimated_cost = ?, final_cost = ?, updated_at = ?, completed_at = ?
                WHERE id = ?
            ");
            $stmtUpd->execute([
                $newStatus,
                $technician,
                $inspectionNotes,
                $diagnosis,
                $actionTaken,
                $estimatedCost,
                $finalCost,
                $now,
                $completedAt,
                $id,
            ]);

            if ($logNote === '') {
                $logNote = "Status diperbarui menjadi '{$newStatus}'.";
            }
            $stmtLog = $pdo->prepare(
                'INSERT INTO service_logs (service_id, status, note, actor, created_at) VALUES (?, ?, ?, ?, ?)'
            );
            $stmtLog->execute([$id, $newStatus, $logNote, $actor, $now]);

            $pdo->commit();
            set_flash('success', 'Perubahan servis & riwayat log berhasil disimpan.');
        } catch (Throwable $e) {
            $pdo->rollBack();
            set_flash('danger', 'Gagal memperbarui tiket: ' . $e->getMessage());
        }

        redirect('detail.php?id=' . $id);
    }

    // 2c. Catat pemakaian sparepart, kurangi stok & tambah ke biaya akhir
    if ($action === 'add_part') {
        $partId = (int)($_POST['sparepart_id'] ?? 0);
        $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
        $now = date('Y-m-d H:i:s');
        $pdo->beginTransaction();
        try {
            if ($partId <= 0 || $quantity === false || $quantity <= 0) {
                throw new RuntimeException('Pilih sparepart dan jumlah pemakaian yang valid.');
            }
            $stmtService = $pdo->prepare('SELECT final_cost, status FROM services WHERE id = ? FOR UPDATE');
            $stmtService->execute([$id]);
            $currentService = $stmtService->fetch();
            if (!$currentService) {
                throw new RuntimeException('Tiket servis tidak ditemukan.');
            }
            $stmtPart = $pdo->prepare('SELECT * FROM spareparts WHERE id = ? FOR UPDATE');
            $stmtPart->execute([$partId]);
            $part = $stmtPart->fetch();
            if (!$part || (int)$part['stock'] < $quantity) {
                throw new RuntimeException('Sparepart tidak ditemukan atau stok tidak mencukupi.');
            }
            $unitPrice = (int)$part['unit_price'];
            if ($unitPrice > 0 && $quantity > intdiv(PHP_INT_MAX, $unitPrice)) {
                throw new RuntimeException('Total harga sparepart melebihi kapasitas penyimpanan.');
            }
            $totalPrice = $unitPrice * $quantity;
            if ((int)$currentService['final_cost'] > PHP_INT_MAX - $totalPrice) {
                throw new RuntimeException('Total biaya servis melebihi kapasitas penyimpanan.');
            }

            $stmtStock = $pdo->prepare('UPDATE spareparts SET stock = stock - ?, updated_at = ? WHERE id = ?');
            $stmtStock->execute([$quantity, $now, $partId]);
            $stmtUsage = $pdo->prepare(
                'INSERT INTO service_parts (service_id, sparepart_id, quantity, unit_price, total_price, created_at) VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmtUsage->execute([$id, $partId, $quantity, $unitPrice, $totalPrice, $now]);
            $stmtMovement = $pdo->prepare(
                'INSERT INTO stock_movements (sparepart_id, service_id, movement_type, quantity, note, created_at) VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmtMovement->execute([$partId, $id, 'keluar_servis', $quantity, 'Pemakaian pada tiket servis', $now]);
            $stmtCost = $pdo->prepare('UPDATE services SET final_cost = final_cost + ?, updated_at = ? WHERE id = ?');
            $stmtCost->execute([$totalPrice, $now, $id]);
            $stmtLog = $pdo->prepare(
                'INSERT INTO service_logs (service_id, status, note, actor, created_at) VALUES (?, ?, ?, ?, ?)'
            );
            $stmtLog->execute([$id, $currentService['status'], "Pemakaian {$quantity} {$part['name']} (" . rupiah($totalPrice) . ').', 'Admin', $now]);
            $pdo->commit();
            set_flash('success', 'Pemakaian sparepart dicatat, stok diperbarui, dan biaya servis ditambahkan.');
        } catch (Throwable $e) {
            $pdo->rollBack();
            set_flash('danger', 'Gagal mencatat sparepart: ' . $e->getMessage());
        }
        redirect('detail.php?id=' . $id . '#spareparts');
    }

    // 2d. Batalkan pemakaian sparepart, kembalikan stok & kurangi biaya akhir
    if ($action === 'reverse_part') {
        $usageId = (int)($_POST['usage_id'] ?? 0);
        $now = date('Y-m-d H:i:s');
        $pdo->beginTransaction();
        try {
            $stmtService = $pdo->prepare('SELECT final_cost, status FROM services WHERE id = ? FOR UPDATE');
            $stmtService->execute([$id]);
            $currentService = $stmtService->fetch();
            $stmtUsage = $pdo->prepare(
                'SELECT * FROM service_parts WHERE id = ? AND service_id = ? AND reversed_at IS NULL FOR UPDATE'
            );
            $stmtUsage->execute([$usageId, $id]);
            $usage = $stmtUsage->fetch();
            if (!$currentService || !$usage) {
                throw new RuntimeException('Pemakaian sparepart tidak ditemukan atau sudah dibatalkan.');
            }
            $stmtPaid = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM service_payments WHERE service_id = ?');
            $stmtPaid->execute([$id]);
            if ((int)$currentService['final_cost'] - (int)$usage['total_price'] < (int)$stmtPaid->fetchColumn()) {
                throw new RuntimeException('Pemakaian tidak dapat dibatalkan karena biaya akhir akan lebih kecil dari pembayaran.');
            }

            $stmtStock = $pdo->prepare('UPDATE spareparts SET stock = stock + ?, updated_at = ? WHERE id = ?');
            $stmtStock->execute([$usage['quantity'], $now, $usage['sparepart_id']]);
            $stmtReverse = $pdo->prepare('UPDATE service_parts SET reversed_at = ? WHERE id = ?');
            $stmtReverse->execute([$now, $usageId]);
            $stmtMovement = $pdo->prepare(
                'INSERT INTO stock_movements (sparepart_id, service_id, movement_type, quantity, note, created_at) VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmtMovement->execute([$usage['sparepart_id'], $id, 'pengembalian', $usage['quantity'], 'Pembatalan pemakaian sparepart', $now]);
            $stmtCost = $pdo->prepare('UPDATE services SET final_cost = final_cost - ?, updated_at = ? WHERE id = ?');
            $stmtCost->execute([$usage['total_price'], $now, $id]);
            $stmtLog = $pdo->prepare(
                'INSERT INTO service_logs (service_id, status, note, actor, created_at) VALUES (?, ?, ?, ?, ?)'
            );
            $stmtLog->execute([$id, $currentService['status'], 'Pemakaian sparepart dibatalkan dan biaya dikurangi.', 'Admin', $now]);
            $pdo->commit();
            set_flash('success', 'Pemakaian dibatalkan dan stok sparepart dikembalikan.');
        } catch (Throwable $e) {
            $pdo->rollBack();
            set_flash('danger', 'Gagal membatalkan pemakaian: ' . $e->getMessage());
        }
        redirect('detail.php?id=' . $id . '#spareparts');
    }
}

// --- 3. Ambil data detail tiket, log aktivitas, sparepart & riwayat pembayaran ---
$stmt = $pdo->prepare("
    SELECT s.*, c.name AS customer_name, c.phone AS customer_phone,
           c.email AS customer_email, c.address AS customer_address
    FROM services s
    JOIN customers c ON c.id = s.customer_id
    WHERE s.id = ?
");
$stmt->execute([$id]);
$service = $stmt->fetch();

if (!$service) {
    set_flash('danger', 'Tiket servis tidak ditemukan.');
    redirect('history.php');
}

$stmtLogs = $pdo->prepare('SELECT * FROM service_logs WHERE service_id = ? ORDER BY created_at DESC, id DESC');
$stmtLogs->execute([$id]);
$logs = $stmtLogs->fetchAll();

$stmtParts = $pdo->prepare("
    SELECT sp.*, p.name AS sparepart_name
    FROM service_parts sp
    JOIN spareparts p ON p.id = sp.sparepart_id
    WHERE sp.service_id = ?
    ORDER BY sp.created_at DESC, sp.id DESC
");
$stmtParts->execute([$id]);
$serviceParts = $stmtParts->fetchAll();
$availableParts = $pdo->query('SELECT id, name, stock, unit_price FROM spareparts WHERE stock > 0 ORDER BY name ASC')->fetchAll();
$stmtPayments = $pdo->prepare('SELECT * FROM service_payments WHERE service_id = ? ORDER BY created_at DESC, id DESC');
$stmtPayments->execute([$id]);
$payments = $stmtPayments->fetchAll();
$paidTotal = array_sum(array_map(static fn(array $payment): int => (int)$payment['amount'], $payments));
$balance = max(0, (int)$service['final_cost'] - $paidTotal);

// --- 4. Render tampilan detail tiket, form update, sparepart, pembayaran & timeline ---
render_header('Detail Tiket ' . $service['ticket_code'], 'repair');
?>

<div class="detail-topbar">
    <a href="history.php" class="btn btn-secondary btn-sm">&larr; Kembali ke Riwayat</a>
    <span class="badge badge-<?= status_slug($service['status']) ?> badge-lg">
        Status: <?= e($service['status']) ?>
    </span>
</div>

<div class="detail-grid">
    <div class="detail-main">
        <section class="card">
            <div class="card-header">
                <div>
                    <h2>Informasi Tiket <?= e($service['ticket_code']) ?></h2>
                    <p class="muted">Masuk: <?= format_date($service['created_at']) ?> &bull; Terakhir diupdate: <?= format_date($service['updated_at']) ?></p>
                </div>
            </div>

            <div class="info-grid">
                <div class="info-box">
                    <h3>Data Pelanggan</h3>
                    <dl class="dl-list">
                        <dt>Nama</dt>
                        <dd>
                            <a href="history.php?customer_id=<?= (int)$service['customer_id'] ?>" class="text-link">
                                <strong><?= e($service['customer_name']) ?></strong>
                            </a>
                        </dd>
                        <dt>No. HP / WA</dt>
                        <dd><?= e($service['customer_phone']) ?></dd>
                        <dt>Email</dt>
                        <dd><?= e($service['customer_email'] ?: '-') ?></dd>
                        <dt>Alamat</dt>
                        <dd><?= e($service['customer_address'] ?: '-') ?></dd>
                    </dl>
                </div>

                <div class="info-box">
                    <h3>Data Perangkat</h3>
                    <dl class="dl-list">
                        <dt>Jenis</dt>
                        <dd><?= e($service['device_type']) ?></dd>
                        <dt>Merk / Model</dt>
                        <dd><strong><?= e($service['brand_model']) ?></strong></dd>
                        <dt>Serial Number</dt>
                        <dd><?= e($service['serial_number'] ?: '-') ?></dd>
                        <dt>Kelengkapan</dt>
                        <dd><?= e($service['accessories'] ?: '-') ?></dd>
                    </dl>
                </div>
            </div>

            <div class="detail-blocks">
                <div class="detail-block">
                    <h4>Keluhan Awal</h4>
                    <p><?= nl2br(e($service['complaint'])) ?></p>
                </div>
                <div class="detail-block">
                    <h4>Hasil Pemeriksaan Perangkat</h4>
                    <p><?= $service['inspection_notes'] !== '' ? nl2br(e($service['inspection_notes'])) : '<span class="muted">Belum ada hasil pemeriksaan.</span>' ?></p>
                </div>
                <div class="detail-block">
                    <h4>Hasil Diagnosa Teknisi</h4>
                    <p><?= $service['diagnosis'] !== '' ? nl2br(e($service['diagnosis'])) : '<span class="muted">Belum ada catatan diagnosa.</span>' ?></p>
                </div>
                <div class="detail-block">
                    <h4>Tindakan &amp; Penggantian Sparepart</h4>
                    <p><?= $service['action_taken'] !== '' ? nl2br(e($service['action_taken'])) : '<span class="muted">Belum ada tindakan tercatat.</span>' ?></p>
                </div>
            </div>

            <div class="cost-strip">
                <div>
                    <span class="muted">Teknisi</span>
                    <strong><?= e($service['technician'] ?: 'Belum ditentukan') ?></strong>
                </div>
                <div>
                    <span class="muted">Estimasi Biaya</span>
                    <strong><?= rupiah((int)$service['estimated_cost']) ?></strong>
                </div>
                <div>
                    <span class="muted">Total Tagihan</span>
                    <strong class="cost-final"><?= rupiah((int)$service['final_cost']) ?></strong>
                </div>
                <div>
                    <span class="muted">Sudah Dibayar</span>
                    <strong><?= rupiah($paidTotal) ?></strong>
                </div>
                <div>
                    <span class="muted">Sisa Tagihan</span>
                    <strong><?= rupiah($balance) ?></strong>
                </div>
            </div>
        </section>

        <section class="card" id="inspection">
            <div class="card-header">
                <div>
                    <h2>Pemeriksaan &amp; Proses Perbaikan</h2>
                    <p class="muted">Setiap pembaruan otomatis tercatat ke dalam Riwayat Aktivitas tiket.</p>
                </div>
            </div>

            <form method="POST" action="detail.php">
                <input type="hidden" name="id" value="<?= (int)$service['id'] ?>">
                <input type="hidden" name="action" value="update">

                <div class="form-grid">
                    <div class="form-group">
                        <label for="status">Status Servis</label>
                        <select id="status" name="status">
                            <?php foreach (SERVICE_STATUSES as $st): ?>
                                <option value="<?= e($st) ?>" <?= $service['status'] === $st ? 'selected' : '' ?>><?= e($st) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="technician">Teknisi</label>
                        <input type="text" id="technician" name="technician" value="<?= e($service['technician']) ?>">
                    </div>
                    <div class="form-group">
                        <label for="estimated_cost">Estimasi Biaya (Rp)</label>
                        <input type="text" id="estimated_cost" name="estimated_cost" inputmode="decimal" value="<?= (int)$service['estimated_cost'] ?>" placeholder="Contoh: 1.500.000">
                    </div>
                    <div class="form-group">
                        <label for="final_cost">Biaya Akhir (Rp)</label>
                        <input type="text" id="final_cost" name="final_cost" inputmode="decimal" value="<?= (int)$service['final_cost'] ?>" placeholder="Contoh: 1.500.000">
                    </div>
                </div>

                <div class="form-group">
                    <label for="inspection_notes">Hasil Pemeriksaan Perangkat</label>
                    <textarea id="inspection_notes" name="inspection_notes" rows="3" placeholder="Catat kondisi fisik, hasil pengecekan, dan komponen yang diperiksa"><?= e($service['inspection_notes']) ?></textarea>
                </div>

                <div class="form-group">
                    <label for="diagnosis">Diagnosa Kerusakan</label>
                    <textarea id="diagnosis" name="diagnosis" rows="2"><?= e($service['diagnosis']) ?></textarea>
                </div>

                <div class="form-group">
                    <label for="action_taken">Tindakan Perbaikan / Sparepart</label>
                    <textarea id="action_taken" name="action_taken" rows="2"><?= e($service['action_taken']) ?></textarea>
                </div>

                <div class="form-grid">
                    <div class="form-group">
                        <label for="log_note">Catatan Riwayat Log (Opsional)</label>
                        <input type="text" id="log_note" name="log_note" placeholder="Contoh: Sparepart sudah tiba dan dipasang">
                    </div>
                    <div class="form-group">
                        <label for="actor">Dicatat Oleh</label>
                        <input type="text" id="actor" name="actor" value="<?= e($service['technician'] ?: 'Admin') ?>">
                    </div>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary">Simpan Perubahan</button>
                </div>
            </form>

            <details class="danger-zone">
                <summary>Hapus Tiket Servis Ini</summary>
                <div class="danger-box">
                    <p>Menghapus tiket <strong><?= e($service['ticket_code']) ?></strong> akan menghapus riwayat servis dan pembayaran. Stok sparepart yang dipakai akan dikembalikan.</p>
                    <form method="POST" action="detail.php">
                        <input type="hidden" name="id" value="<?= (int)$service['id'] ?>">
                        <input type="hidden" name="action" value="delete">
                        <button type="submit" class="btn btn-danger btn-sm">Ya, Hapus Permanen</button>
                    </form>
                </div>
            </details>
        </section>

        <section class="card" id="spareparts">
            <div class="card-header">
                <div>
                    <h2>Manajemen Sparepart</h2>
                    <p class="muted">Pemakaian mengurangi stok dan otomatis menambahkan harga sparepart ke total tagihan.</p>
                </div>
                <a href="spareparts.php" class="btn btn-secondary btn-sm">Kelola Stok</a>
            </div>

            <?php if (!empty($availableParts)): ?>
                <form method="POST" action="detail.php">
                    <input type="hidden" name="id" value="<?= (int)$service['id'] ?>">
                    <input type="hidden" name="action" value="add_part">
                    <div class="form-grid">
                        <div class="form-group">
                            <label for="sparepart_id">Sparepart</label>
                            <select id="sparepart_id" name="sparepart_id" required>
                                <?php foreach ($availableParts as $part): ?>
                                    <option value="<?= (int)$part['id'] ?>">
                                        <?= e($part['name']) ?> — Stok <?= (int)$part['stock'] ?> — <?= rupiah((int)$part['unit_price']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="quantity">Jumlah Dipakai</label>
                            <input type="number" id="quantity" name="quantity" min="1" step="1" required>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary">Catat Pemakaian</button>
                </form>
            <?php else: ?>
                <p class="muted">Belum ada sparepart yang memiliki stok. <a href="spareparts.php">Tambah stok sparepart</a>.</p>
            <?php endif; ?>

            <?php if (!empty($serviceParts)): ?>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Sparepart</th>
                                <th>Jumlah</th>
                                <th>Harga</th>
                                <th>Subtotal</th>
                                <th>Status</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($serviceParts as $part): ?>
                                <tr>
                                    <td><?= e($part['sparepart_name']) ?></td>
                                    <td><?= (int)$part['quantity'] ?></td>
                                    <td><?= rupiah((int)$part['unit_price']) ?></td>
                                    <td><?= rupiah((int)$part['total_price']) ?></td>
                                    <td><?= $part['reversed_at'] ? 'Dibatalkan' : 'Dipakai' ?></td>
                                    <td>
                                        <?php if (!$part['reversed_at']): ?>
                                            <form method="POST" action="detail.php">
                                                <input type="hidden" name="id" value="<?= (int)$service['id'] ?>">
                                                <input type="hidden" name="action" value="reverse_part">
                                                <input type="hidden" name="usage_id" value="<?= (int)$part['id'] ?>">
                                                <button type="submit" class="btn btn-secondary btn-sm">Batalkan</button>
                                            </form>
                                        <?php else: ?>
                                            <?= format_date($part['reversed_at']) ?>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section class="card">
            <div class="card-header">
                <div>
                    <h2>Pembayaran Servis</h2>
                    <p class="muted">Status: <?= $balance === 0 && (int)$service['final_cost'] > 0 ? 'Lunas' : ($paidTotal > 0 ? 'Dibayar sebagian' : 'Belum dibayar') ?></p>
                </div>
                <a href="payments.php" class="btn btn-secondary btn-sm">Kelola Pembayaran</a>
            </div>
            <?php if (empty($payments)): ?>
                <p class="muted">Belum ada pembayaran tercatat.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr><th>Tanggal</th><th>Jumlah</th><th>Catatan</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($payments as $payment): ?>
                                <tr>
                                    <td><?= format_date($payment['created_at']) ?></td>
                                    <td><?= rupiah((int)$payment['amount']) ?></td>
                                    <td><?= e($payment['note'] ?: '-') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </div>

    <aside class="card">
        <div class="card-header">
            <div>
                <h2>Riwayat Aktivitas Tiket</h2>
                <p class="muted">Kronologi lengkap penanganan unit ini.</p>
            </div>
        </div>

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
    </aside>
</div>

<?php render_footer(); ?>
