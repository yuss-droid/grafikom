<?php
declare(strict_types=1);

// --- 1. Daftar pilihan status servis & jenis perangkat ---
const SERVICE_STATUSES = [
    'Diterima',
    'Diagnosa',
    'Menunggu Sparepart',
    'Proses Servis',
    'Selesai',
    'Diambil',
    'Dibatalkan',
];

const DEVICE_TYPES = [
    'Laptop',
    'PC Desktop',
    'All-in-One',
    'Printer',
    'Monitor',
    'Lainnya',
];

// --- 2. Helper keamanan output (XSS), format Rupiah, tanggal & badge ---
function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function rupiah(int $amount): string
{
    return 'Rp ' . number_format($amount, 0, ',', '.');
}

function format_date(?string $datetime): string
{
    if (!$datetime) {
        return '-';
    }
    $ts = strtotime($datetime);
    if ($ts === false) {
        return e($datetime);
    }
    return date('d M Y, H:i', $ts);
}

function status_slug(string $status): string
{
    return match ($status) {
        'Diterima' => 'received',
        'Diagnosa' => 'diagnosing',
        'Menunggu Sparepart' => 'waiting',
        'Proses Servis' => 'progress',
        'Selesai' => 'done',
        'Diambil' => 'picked',
        'Dibatalkan' => 'cancelled',
        default => 'received',
    };
}

// --- 3. Generator kode tiket otomatis (GRF-YYYYMM-XXX) ---
function generate_ticket_code(PDO $pdo): string
{
    $prefix = 'GRF-' . date('Ym') . '-';
    $stmt = $pdo->prepare('SELECT ticket_code FROM services WHERE ticket_code LIKE ? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$prefix . '%']);
    $last = $stmt->fetchColumn();

    $nextNum = 1;
    if (is_string($last) && preg_match('/-(\d+)$/', $last, $m)) {
        $nextNum = (int)$m[1] + 1;
    }
    return $prefix . str_pad((string)$nextNum, 3, '0', STR_PAD_LEFT);
}

// --- 4. Manajemen session, notifikasi flash & redirect ---
function start_session_once(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
}

function set_flash(string $type, string $message): void
{
    start_session_once();
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function get_flash(): ?array
{
    start_session_once();
    if (!isset($_SESSION['flash'])) {
        return null;
    }
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $flash;
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

// --- 5. Autentikasi admin (session-based, tanpa JavaScript) ---
function is_admin_logged_in(): bool
{
    start_session_once();
    return !empty($_SESSION['admin_id']);
}

function require_admin(): void
{
    if (!is_admin_logged_in()) {
        set_flash('danger', 'Silakan login sebagai admin untuk mengakses halaman manajemen.');
        redirect('login.php');
    }
}
