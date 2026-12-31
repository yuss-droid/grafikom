<?php
declare(strict_types=1);

include 'config/db.php';
include 'includes/helpers.php';
include 'includes/layout.php';

require_admin();

// --- 1. Koneksi database & proses aksi sparepart (POST) ---
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $now = date('Y-m-d H:i:s');

    try {
        // 1a. Tambah sparepart baru beserta log stok awal
        if ($action === 'create') {
            $name = trim($_POST['name'] ?? '');
            $sku = trim($_POST['sku'] ?? '');
            $stock = filter_var($_POST['stock'] ?? null, FILTER_VALIDATE_INT);
            $unitPrice = max(0, (int)preg_replace('/\D/', '', (string)($_POST['unit_price'] ?? '0')));
            if ($name === '' || $stock === false || $stock < 0) {
                throw new RuntimeException('Nama sparepart dan jumlah stok awal yang valid wajib diisi.');
            }

            $pdo->beginTransaction();
            $stmt = $pdo->prepare(
                'INSERT INTO spareparts (name, sku, stock, unit_price, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([$name, $sku, $stock, $unitPrice, $now, $now]);
            $partId = (int)$pdo->lastInsertId();
            if ($stock > 0) {
                $movement = $pdo->prepare(
                    'INSERT INTO stock_movements (sparepart_id, movement_type, quantity, note, created_at) VALUES (?, ?, ?, ?, ?)'
                );
                $movement->execute([$partId, 'stok_masuk', $stock, 'Stok awal', $now]);
            }
            $pdo->commit();
            set_flash('success', 'Sparepart berhasil ditambahkan.');
        // 1b. Perbarui nama, SKU, dan harga unit sparepart
        } elseif ($action === 'update') {
            $partId = (int)($_POST['sparepart_id'] ?? 0);
            $name = trim($_POST['name'] ?? '');
            $sku = trim($_POST['sku'] ?? '');
            $unitPrice = max(0, (int)preg_replace('/\D/', '', (string)($_POST['unit_price'] ?? '0')));
            if ($partId <= 0 || $name === '') {
                throw new RuntimeException('Data sparepart tidak valid.');
            }
            $stmt = $pdo->prepare('UPDATE spareparts SET name = ?, sku = ?, unit_price = ?, updated_at = ? WHERE id = ?');
            $stmt->execute([$name, $sku, $unitPrice, $now, $partId]);
            set_flash('success', 'Data sparepart berhasil diperbarui.');
        // 1c. Catat stok masuk atau stok keluar dengan penguncian baris (FOR UPDATE)
        } elseif (in_array($action, ['stock_in', 'stock_out'], true)) {
            $partId = (int)($_POST['sparepart_id'] ?? 0);
            $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
            $note = trim($_POST['note'] ?? '');
            if ($partId <= 0 || $quantity === false || $quantity <= 0) {
                throw new RuntimeException('Pilih sparepart dan jumlah stok yang valid.');
            }

            $pdo->beginTransaction();
            $stmtPart = $pdo->prepare('SELECT stock FROM spareparts WHERE id = ? FOR UPDATE');
            $stmtPart->execute([$partId]);
            $part = $stmtPart->fetch();
            if (!$part) {
                throw new RuntimeException('Sparepart tidak ditemukan.');
            }
            if ($action === 'stock_out' && (int)$part['stock'] < $quantity) {
                throw new RuntimeException('Stok keluar melebihi stok yang tersedia.');
            }
            $operator = $action === 'stock_in' ? '+' : '-';
            $movementType = $action === 'stock_in' ? 'stok_masuk' : 'stok_keluar';
            $stmtUpdate = $pdo->prepare("UPDATE spareparts SET stock = stock {$operator} ?, updated_at = ? WHERE id = ?");
            $stmtUpdate->execute([$quantity, $now, $partId]);
            $stmtMovement = $pdo->prepare(
                'INSERT INTO stock_movements (sparepart_id, movement_type, quantity, note, created_at) VALUES (?, ?, ?, ?, ?)'
            );
            $stmtMovement->execute([$partId, $movementType, $quantity, $note, $now]);
            $pdo->commit();
            set_flash('success', $action === 'stock_in' ? 'Stok masuk berhasil dicatat.' : 'Stok keluar berhasil dicatat.');
        } else {
            throw new RuntimeException('Aksi sparepart tidak dikenal.');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('danger', 'Gagal menyimpan data sparepart: ' . $e->getMessage());
    }

    redirect('spareparts.php');
}

// --- 2. Query daftar stok sparepart & 30 riwayat pergerakan stok terakhir ---
$parts = $pdo->query('SELECT * FROM spareparts ORDER BY name ASC')->fetchAll();
$movements = $pdo->query("
    SELECT m.*, p.name AS sparepart_name, s.ticket_code
    FROM stock_movements m
    JOIN spareparts p ON p.id = m.sparepart_id
    LEFT JOIN services s ON s.id = m.service_id
    ORDER BY m.created_at DESC, m.id DESC
    LIMIT 30
")->fetchAll();

// --- 3. Render halaman manajemen sparepart ---
render_header('Manajemen Sparepart', 'spareparts');
?>

<section class="card">
    <div class="card-header">
        <div>
            <h2>Tambah Sparepart</h2>
            <p class="muted">Stok awal akan tercatat sebagai pergerakan stok masuk.</p>
        </div>
    </div>
    <form method="POST" action="spareparts.php">
        <input type="hidden" name="action" value="create">
        <div class="form-grid">
            <div class="form-group">
                <label for="name">Nama Sparepart *</label>
                <input type="text" id="name" name="name" required>
            </div>
            <div class="form-group">
                <label for="sku">Kode / SKU</label>
                <input type="text" id="sku" name="sku">
            </div>
            <div class="form-group">
                <label for="stock">Stok Awal</label>
                <input type="number" id="stock" name="stock" min="0" step="1" value="0">
            </div>
            <div class="form-group">
                <label for="unit_price">Harga per Unit (Rp)</label>
                <input type="text" id="unit_price" name="unit_price" inputmode="decimal" value="0" placeholder="Contoh: 150.000">
            </div>
        </div>
        <button type="submit" class="btn btn-primary">Tambah Sparepart</button>
    </form>
</section>

<section class="card">
    <div class="card-header">
        <div>
            <h2>Daftar Stok</h2>
            <p class="muted">Harga unit digunakan saat sparepart dicatat pada tiket servis.</p>
        </div>
    </div>
    <?php if (empty($parts)): ?>
        <div class="empty-state"><p>Belum ada data sparepart.</p></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr><th>Perbarui Data Sparepart</th><th>Stok</th><th>Harga Unit</th><th colspan="2">Stok Masuk / Keluar</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($parts as $part): ?>
                        <tr>
                            <td>
                                <form method="POST" action="spareparts.php" class="inline-form">
                                    <input type="hidden" name="action" value="update">
                                    <input type="hidden" name="sparepart_id" value="<?= (int)$part['id'] ?>">
                                    <div class="form-group">
                                        <label for="name-<?= (int)$part['id'] ?>">Nama</label>
                                        <input type="text" id="name-<?= (int)$part['id'] ?>" name="name" value="<?= e($part['name']) ?>" required>
                                    </div>
                                    <div class="form-group">
                                        <label for="sku-<?= (int)$part['id'] ?>">Kode / SKU</label>
                                        <input type="text" id="sku-<?= (int)$part['id'] ?>" name="sku" value="<?= e($part['sku']) ?>">
                                    </div>
                                    <div class="form-group">
                                        <label for="price-<?= (int)$part['id'] ?>">Harga Unit (Rp)</label>
                                        <input type="text" id="price-<?= (int)$part['id'] ?>" name="unit_price" inputmode="decimal" value="<?= (int)$part['unit_price'] ?>">
                                    </div>
                                    <button type="submit" class="btn btn-secondary btn-sm">Simpan Data</button>
                                </form>
                            </td>
                            <td><strong><?= (int)$part['stock'] ?></strong></td>
                            <td><?= rupiah((int)$part['unit_price']) ?></td>
                            <td colspan="2">
                                <div class="form-grid">
                                    <?php foreach (['stock_in' => 'Stok Masuk', 'stock_out' => 'Stok Keluar'] as $action => $label): ?>
                                        <form method="POST" action="spareparts.php">
                                            <input type="hidden" name="action" value="<?= e($action) ?>">
                                            <input type="hidden" name="sparepart_id" value="<?= (int)$part['id'] ?>">
                                            <div class="form-group">
                                                <label for="<?= e($action) ?>-<?= (int)$part['id'] ?>"><?= e($label) ?></label>
                                                <input type="number" id="<?= e($action) ?>-<?= (int)$part['id'] ?>" name="quantity" min="1" step="1" required>
                                            </div>
                                            <div class="form-group">
                                                <input type="text" name="note" placeholder="Catatan (opsional)" aria-label="Catatan <?= e($label) ?>">
                                            </div>
                                            <button type="submit" class="btn btn-secondary btn-sm"><?= e($label) ?></button>
                                        </form>
                                    <?php endforeach; ?>
                                </div>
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
            <h2>Riwayat Pergerakan Stok</h2>
            <p class="muted">30 perubahan stok terakhir, termasuk pemakaian dan pengembalian pada tiket servis.</p>
        </div>
    </div>
    <?php if (empty($movements)): ?>
        <p class="muted">Belum ada pergerakan stok.</p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr><th>Tanggal</th><th>Sparepart</th><th>Jenis Pergerakan</th><th>Jumlah</th><th>Tiket / Catatan</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($movements as $movement): ?>
                        <tr>
                            <td><?= format_date($movement['created_at']) ?></td>
                            <td><?= e($movement['sparepart_name']) ?></td>
                            <td><?= e(str_replace('_', ' ', ucfirst($movement['movement_type']))) ?></td>
                            <td><?= (int)$movement['quantity'] ?></td>
                            <td>
                                <?= $movement['ticket_code'] ? '<a href="detail.php?id=' . (int)$movement['service_id'] . '">' . e($movement['ticket_code']) . '</a> — ' : '' ?>
                                <?= e($movement['note'] ?: '-') ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php render_footer(); ?>
