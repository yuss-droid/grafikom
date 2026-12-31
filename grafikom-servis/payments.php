<?php
declare(strict_types=1);

include 'config/db.php';
include 'includes/helpers.php';
include 'includes/layout.php';

require_admin();

// --- 1. Koneksi database & proses catat pembayaran servis (POST) ---
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $serviceId = (int)($_POST['service_id'] ?? 0);
    $amount = max(0, (int)preg_replace('/\D/', '', (string)($_POST['amount'] ?? '0')));
    $note = trim($_POST['note'] ?? '');
    $now = date('Y-m-d H:i:s');

    $pdo->beginTransaction();
    try {
        if ($serviceId <= 0 || $amount <= 0) {
            throw new RuntimeException('Pilih tiket dan masukkan jumlah pembayaran yang valid.');
        }
        $stmtService = $pdo->prepare('SELECT id, status, final_cost, ticket_code FROM services WHERE id = ? FOR UPDATE');
        $stmtService->execute([$serviceId]);
        $service = $stmtService->fetch();
        if (!$service || $service['status'] === 'Dibatalkan') {
            throw new RuntimeException('Tiket tidak ditemukan atau sudah dibatalkan.');
        }
        $stmtPaid = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM service_payments WHERE service_id = ?');
        $stmtPaid->execute([$serviceId]);
        $paidTotal = (int)$stmtPaid->fetchColumn();
        $balance = (int)$service['final_cost'] - $paidTotal;
        if ($balance <= 0 || $amount > $balance) {
            throw new RuntimeException('Pembayaran melebihi sisa tagihan atau tagihan sudah lunas.');
        }

        $stmtPayment = $pdo->prepare(
            'INSERT INTO service_payments (service_id, amount, note, created_at) VALUES (?, ?, ?, ?)'
        );
        $stmtPayment->execute([$serviceId, $amount, $note, $now]);
        $stmtLog = $pdo->prepare(
            'INSERT INTO service_logs (service_id, status, note, actor, created_at) VALUES (?, ?, ?, ?, ?)'
        );
        $stmtLog->execute([
            $serviceId,
            $service['status'],
            'Pembayaran diterima sebesar ' . rupiah($amount) . '. Sisa tagihan: ' . rupiah($balance - $amount) . '.',
            'Admin',
            $now,
        ]);
        $pdo->commit();
        set_flash('success', 'Pembayaran untuk tiket ' . $service['ticket_code'] . ' berhasil dicatat.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('danger', 'Gagal mencatat pembayaran: ' . $e->getMessage());
    }

    redirect('payments.php');
}

// --- 2. Query daftar tiket bertagihan beserta total pembayaran & sisa tagihan ---
$services = $pdo->query("
    SELECT s.id, s.ticket_code, s.status, s.final_cost, c.name AS customer_name,
           COALESCE((SELECT SUM(p.amount) FROM service_payments p WHERE p.service_id = s.id), 0) AS paid_total
    FROM services s
    JOIN customers c ON c.id = s.customer_id
    WHERE s.final_cost > 0
       OR EXISTS (SELECT 1 FROM service_payments p WHERE p.service_id = s.id)
    ORDER BY (s.final_cost - COALESCE((SELECT SUM(p.amount) FROM service_payments p WHERE p.service_id = s.id), 0)) DESC,
             s.updated_at DESC
")->fetchAll();

$totalOutstanding = 0;
foreach ($services as $service) {
    if ($service['status'] !== 'Dibatalkan') {
        $totalOutstanding += max(0, (int)$service['final_cost'] - (int)$service['paid_total']);
    }
}

// --- 3. Render halaman pembayaran servis ---
render_header('Pembayaran Servis', 'payments');
?>

<section class="summary-strip">
    <div class="summary-item">
        <span class="summary-label">Tiket dengan Tagihan</span>
        <strong><?= count($services) ?> Tiket</strong>
    </div>
    <div class="summary-item">
        <span class="summary-label">Total Sisa Tagihan</span>
        <strong><?= rupiah($totalOutstanding) ?></strong>
    </div>
</section>

<section class="card">
    <div class="card-header">
        <div>
            <h2>Tagihan &amp; Pembayaran</h2>
            <p class="muted">Catat pembayaran penuh atau sebagian. Jumlah tidak boleh melebihi sisa tagihan.</p>
        </div>
    </div>

    <?php if (empty($services)): ?>
        <div class="empty-state"><p>Belum ada tiket dengan biaya akhir.</p></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr><th>Tiket &amp; Pelanggan</th><th>Status Servis</th><th>Total Tagihan</th><th>Dibayar</th><th>Sisa</th><th>Status Pembayaran</th><th>Catat Pembayaran</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($services as $service): ?>
                        <?php
                        $balance = max(0, (int)$service['final_cost'] - (int)$service['paid_total']);
                        $paymentStatus = $service['status'] === 'Dibatalkan'
                            ? 'Servis dibatalkan'
                            : ($balance === 0 && (int)$service['final_cost'] > 0
                                ? 'Lunas'
                                : ((int)$service['paid_total'] > 0 ? 'Dibayar sebagian' : 'Belum dibayar'));
                        ?>
                        <tr>
                            <td>
                                <a class="ticket-link" href="detail.php?id=<?= (int)$service['id'] ?>"><?= e($service['ticket_code']) ?></a>
                                <div class="cell-sub"><?= e($service['customer_name']) ?></div>
                            </td>
                            <td><span class="badge badge-<?= status_slug($service['status']) ?>"><?= e($service['status']) ?></span></td>
                            <td><?= rupiah((int)$service['final_cost']) ?></td>
                            <td><?= rupiah((int)$service['paid_total']) ?></td>
                            <td><strong><?= rupiah($balance) ?></strong></td>
                            <td><?= e($paymentStatus) ?></td>
                            <td>
                                <?php if ($balance > 0 && $service['status'] !== 'Dibatalkan'): ?>
                                    <form method="POST" action="payments.php">
                                        <input type="hidden" name="service_id" value="<?= (int)$service['id'] ?>">
                                        <div class="form-group">
                                            <label for="amount-<?= (int)$service['id'] ?>">Jumlah (Rp)</label>
                                            <input type="text" id="amount-<?= (int)$service['id'] ?>" name="amount" inputmode="decimal" required placeholder="Contoh: 150.000">
                                        </div>
                                        <div class="form-group">
                                            <label for="note-<?= (int)$service['id'] ?>">Catatan</label>
                                            <input type="text" id="note-<?= (int)$service['id'] ?>" name="note" maxlength="500" placeholder="Opsional">
                                        </div>
                                        <button type="submit" class="btn btn-primary btn-sm">Simpan Pembayaran</button>
                                    </form>
                                <?php else: ?>
                                    <a href="detail.php?id=<?= (int)$service['id'] ?>">Lihat detail</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php render_footer(); ?>
