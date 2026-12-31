<?php
declare(strict_types=1);

include 'config/db.php';
include 'includes/helpers.php';
include 'includes/layout.php';

require_admin();

// --- 1. Koneksi database & proses tambah pelanggan baru (POST) ---
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $address = trim($_POST['address'] ?? '');

    if ($name === '' || $phone === '') {
        set_flash('danger', 'Nama dan No. HP pelanggan wajib diisi.');
    } else {
        $stmt = $pdo->prepare(
            'INSERT INTO customers (name, phone, email, address, created_at) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$name, $phone, $email, $address, date('Y-m-d H:i:s')]);
        set_flash('success', "Pelanggan '{$name}' berhasil ditambahkan.");
    }
    redirect('customers.php');
}

// --- 2. Query daftar pelanggan beserta ringkasan jumlah servis & total transaksi ---
$customers = $pdo->query("
    SELECT c.*,
           COUNT(s.id) AS total_services,
           SUM(CASE WHEN s.status IN ('Diterima','Diagnosa','Menunggu Sparepart','Proses Servis','Selesai') THEN 1 ELSE 0 END) AS active_services,
           COALESCE(SUM(CASE WHEN s.status IN ('Selesai','Diambil') THEN s.final_cost ELSE 0 END), 0) AS total_spent
    FROM customers c
    LEFT JOIN services s ON s.customer_id = c.id
    GROUP BY c.id
    ORDER BY total_services DESC, c.name ASC
")->fetchAll();

// --- 3. Render halaman tabel pelanggan & form tambah pelanggan ---
render_header('Data Pelanggan', 'customers');
?>

<div class="dashboard-grid">
    <section class="card">
        <div class="card-header">
            <div>
                <h2>Daftar Pelanggan GRAFIKOM</h2>
                <p class="muted">Klik "Lihat Riwayat" untuk melihat semua riwayat servis per pelanggan.</p>
            </div>
        </div>

        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Nama Pelanggan</th>
                        <th>Kontak &amp; Alamat</th>
                        <th>Total Servis</th>
                        <th>Sedang Aktif</th>
                        <th>Total Transaksi</th>
                        <th>Riwayat</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($customers as $c): ?>
                        <tr>
                            <td>
                                <strong><?= e($c['name']) ?></strong>
                                <div class="cell-sub">Terdaftar: <?= format_date($c['created_at']) ?></div>
                            </td>
                            <td>
                                <div><?= e($c['phone']) ?></div>
                                <?php if ($c['email'] !== ''): ?>
                                    <div class="cell-sub"><?= e($c['email']) ?></div>
                                <?php endif; ?>
                                <?php if ($c['address'] !== ''): ?>
                                    <div class="cell-sub"><?= e($c['address']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><strong><?= (int)$c['total_services'] ?>x</strong></td>
                            <td><?= (int)$c['active_services'] ?></td>
                            <td><?= rupiah((int)$c['total_spent']) ?></td>
                            <td>
                                <a href="history.php?customer_id=<?= (int)$c['id'] ?>" class="btn btn-secondary btn-sm">
                                    Lihat Riwayat
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <aside class="card">
        <div class="card-header">
            <div>
                <h2>Tambah Pelanggan Baru</h2>
                <p class="muted">Simpan kontak pelanggan ke database.</p>
            </div>
        </div>

        <form method="POST" action="customers.php">
            <div class="form-group">
                <label for="name">Nama Lengkap *</label>
                <input type="text" id="name" name="name" required placeholder="Nama pelanggan">
            </div>
            <div class="form-group">
                <label for="phone">No. HP / WhatsApp *</label>
                <input type="text" id="phone" name="phone" required placeholder="08xxxxxxxxxx">
            </div>
            <div class="form-group">
                <label for="email">Email (Opsional)</label>
                <input type="email" id="email" name="email" placeholder="email@contoh.com">
            </div>
            <div class="form-group">
                <label for="address">Alamat (Opsional)</label>
                <textarea id="address" name="address" rows="2" placeholder="Alamat lengkap"></textarea>
            </div>
            <button type="submit" class="btn btn-primary btn-block">Simpan Pelanggan</button>
        </form>
    </aside>
</div>

<?php render_footer(); ?>
