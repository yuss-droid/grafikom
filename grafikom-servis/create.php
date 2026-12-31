<?php
declare(strict_types=1);

include 'config/db.php';
include 'includes/helpers.php';
include 'includes/layout.php';

require_admin();

// --- 1. Koneksi database & ambil daftar pelanggan untuk dropdown ---
$pdo = get_db();
$errors = [];

$customers = $pdo->query('SELECT id, name, phone FROM customers ORDER BY name ASC')->fetchAll();

// --- 2. Siapkan nilai form & proses simpan pendaftaran (POST) ---
$form = [
    'existing_customer_id' => $_POST['existing_customer_id'] ?? '',
    'customer_name' => trim($_POST['customer_name'] ?? ''),
    'customer_phone' => trim($_POST['customer_phone'] ?? ''),
    'customer_email' => trim($_POST['customer_email'] ?? ''),
    'customer_address' => trim($_POST['customer_address'] ?? ''),
    'device_type' => $_POST['device_type'] ?? 'Laptop',
    'brand_model' => trim($_POST['brand_model'] ?? ''),
    'serial_number' => trim($_POST['serial_number'] ?? ''),
    'accessories' => trim($_POST['accessories'] ?? ''),
    'complaint' => trim($_POST['complaint'] ?? ''),
    'technician' => trim($_POST['technician'] ?? ''),
    'estimated_cost' => (string)($_POST['estimated_cost'] ?? '0'),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $customerId = (int)$form['existing_customer_id'];

    if ($customerId <= 0) {
        if ($form['customer_name'] === '') {
            $errors[] = 'Pilih pelanggan yang sudah ada atau isi Nama Pelanggan baru.';
        }
        if ($form['customer_phone'] === '') {
            $errors[] = 'Nomor HP/WhatsApp pelanggan baru wajib diisi.';
        }
    }

    if (!in_array($form['device_type'], DEVICE_TYPES, true)) {
        $errors[] = 'Jenis perangkat tidak valid.';
    }
    if ($form['brand_model'] === '') {
        $errors[] = 'Merk & tipe perangkat wajib diisi.';
    }
    if ($form['complaint'] === '') {
        $errors[] = 'Keluhan awal wajib diisi.';
    }

    $estimatedCost = max(0, (int)preg_replace('/\D/', '', $form['estimated_cost']));

    if (empty($errors)) {
        // --- 3. Transaksi database: simpan pelanggan baru (jika perlu), tiket & log awal ---
        $now = date('Y-m-d H:i:s');
        $pdo->beginTransaction();
        try {
            if ($customerId <= 0) {
                $stmtCust = $pdo->prepare(
                    'INSERT INTO customers (name, phone, email, address, created_at) VALUES (?, ?, ?, ?, ?)'
                );
                $stmtCust->execute([
                    $form['customer_name'],
                    $form['customer_phone'],
                    $form['customer_email'],
                    $form['customer_address'],
                    $now,
                ]);
                $customerId = (int)$pdo->lastInsertId();
            }

            $ticketCode = generate_ticket_code($pdo);
            $stmtSrv = $pdo->prepare("
                INSERT INTO services (
                    ticket_code, customer_id, device_type, brand_model, serial_number,
                    accessories, complaint, technician, status, estimated_cost,
                    final_cost, created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Diterima', ?, 0, ?, ?)
            ");
            $stmtSrv->execute([
                $ticketCode,
                $customerId,
                $form['device_type'],
                $form['brand_model'],
                $form['serial_number'],
                $form['accessories'],
                $form['complaint'],
                $form['technician'],
                $estimatedCost,
                $now,
                $now,
            ]);
            $serviceId = (int)$pdo->lastInsertId();

            $stmtLog = $pdo->prepare(
                'INSERT INTO service_logs (service_id, status, note, actor, created_at) VALUES (?, ?, ?, ?, ?)'
            );
            $stmtLog->execute([
                $serviceId,
                'Diterima',
                'Unit diterima di loket servis GRAFIKOM. Keluhan: ' . $form['complaint'],
                'Admin',
                $now,
            ]);

            $pdo->commit();
            set_flash('success', "Tiket servis {$ticketCode} berhasil dibuat!");
            redirect('detail.php?id=' . $serviceId);
        } catch (Throwable $e) {
            $pdo->rollBack();
            $errors[] = 'Gagal menyimpan data: ' . $e->getMessage();
        }
    }
}

// --- 4. Render tampilan form pendaftaran servis ---
render_header('Pendaftaran Servis', 'registration');
?>

<?php if (!empty($errors)): ?>
    <div class="alert alert-danger">
        <strong>Periksa kembali input Anda:</strong>
        <ul>
            <?php foreach ($errors as $err): ?>
                <li><?= e($err) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<form method="POST" action="create.php" class="card form-card">
    <div class="form-section">
        <h2>1. Data Pelanggan</h2>
        <p class="muted">Pilih pelanggan lama atau daftarkan pelanggan baru. <a href="customers.php">Lihat data pelanggan</a>.</p>

        <div class="form-group">
            <label for="existing_customer_id">Pilih Pelanggan Terdaftar (Opsional)</label>
            <select id="existing_customer_id" name="existing_customer_id">
                <option value="">-- Pelanggan Baru (Isi Form di Bawah) --</option>
                <?php foreach ($customers as $c): ?>
                    <option value="<?= (int)$c['id'] ?>" <?= (string)$c['id'] === (string)$form['existing_customer_id'] ? 'selected' : '' ?>>
                        <?= e($c['name']) ?> (<?= e($c['phone']) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-grid">
            <div class="form-group">
                <label for="customer_name">Nama Pelanggan Baru</label>
                <input type="text" id="customer_name" name="customer_name" value="<?= e($form['customer_name']) ?>" placeholder="Contoh: Rina Kartika">
            </div>
            <div class="form-group">
                <label for="customer_phone">No. HP / WhatsApp</label>
                <input type="text" id="customer_phone" name="customer_phone" value="<?= e($form['customer_phone']) ?>" placeholder="Contoh: 08123456789">
            </div>
            <div class="form-group">
                <label for="customer_email">Email (Opsional)</label>
                <input type="email" id="customer_email" name="customer_email" value="<?= e($form['customer_email']) ?>" placeholder="nama@email.com">
            </div>
            <div class="form-group">
                <label for="customer_address">Alamat (Opsional)</label>
                <input type="text" id="customer_address" name="customer_address" value="<?= e($form['customer_address']) ?>" placeholder="Alamat singkat">
            </div>
        </div>
    </div>

    <div class="form-section">
        <h2>2. Data Perangkat &amp; Keluhan</h2>
        <div class="form-grid">
            <div class="form-group">
                <label for="device_type">Jenis Perangkat *</label>
                <select id="device_type" name="device_type" required>
                    <?php foreach (DEVICE_TYPES as $dt): ?>
                        <option value="<?= e($dt) ?>" <?= $form['device_type'] === $dt ? 'selected' : '' ?>><?= e($dt) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="brand_model">Merk &amp; Tipe / Model *</label>
                <input type="text" id="brand_model" name="brand_model" value="<?= e($form['brand_model']) ?>" required placeholder="Contoh: ASUS ROG Strix G15">
            </div>
            <div class="form-group">
                <label for="serial_number">Serial Number (SN)</label>
                <input type="text" id="serial_number" name="serial_number" value="<?= e($form['serial_number']) ?>" placeholder="Opsional">
            </div>
            <div class="form-group">
                <label for="accessories">Kelengkapan Unit</label>
                <input type="text" id="accessories" name="accessories" value="<?= e($form['accessories']) ?>" placeholder="Contoh: Charger, Tas, Mouse">
            </div>
            <div class="form-group">
                <label for="technician">Teknisi Penanggung Jawab</label>
                <input type="text" id="technician" name="technician" value="<?= e($form['technician']) ?>" placeholder="Contoh: Rizky / Dimas / Fajar">
            </div>
            <div class="form-group">
                <label for="estimated_cost">Estimasi Biaya (Rp)</label>
                <input type="text" id="estimated_cost" name="estimated_cost" inputmode="decimal" value="<?= e($form['estimated_cost']) ?>" placeholder="Contoh: 1.500.000">
            </div>
        </div>

        <div class="form-group">
            <label for="complaint">Keluhan Awal / Kerusakan *</label>
            <textarea id="complaint" name="complaint" rows="3" required placeholder="Jelaskan keluhan pelanggan secara detail..."><?= e($form['complaint']) ?></textarea>
        </div>
    </div>

    <div class="form-actions">
        <a href="index.php" class="btn btn-secondary">Batal</a>
        <button type="submit" class="btn btn-primary">Simpan &amp; Buat Tiket Servis</button>
    </div>
</form>

<?php render_footer(); ?>
