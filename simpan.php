<?php
require_once __DIR__ . '/includes/auth.php';
require_login();
require_once __DIR__ . '/config/koneksi.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: inventaris.php");
    exit;
}

if (!verify_csrf($_POST['csrf_token'] ?? '')) {
    $_SESSION['flash_error'] = 'Token keamanan tidak valid.';
    header("Location: tambah_barang.php");
    exit;
}

$nama   = trim($_POST['nama'] ?? '');
$sku    = trim($_POST['sku'] ?? '');
$jumlah = $_POST['jumlah'] ?? '';
$statusInput = $_POST['status'] ?? 'Available';
$lokasi = trim($_POST['lokasi'] ?? '');
$catatan = trim($_POST['catatan'] ?? '');

$allowedStatus = ['Available', 'On Hold', 'Reject', 'Habis'];
if ($nama === '' || $jumlah === '' || !is_numeric($jumlah) || (int)$jumlah < 0 || !in_array($statusInput, $allowedStatus, true)) {
    $_SESSION['flash_error'] = 'Input tidak valid. Pastikan nama dan jumlah (>= 0) diisi dengan benar.';
    header("Location: tambah_barang.php");
    exit;
}

$jumlah = (int)$jumlah;
$status = resolve_db_stock_status($jumlah, $statusInput);
$skuParam = ($sku !== '') ? $sku : null;

// Cek duplikasi SKU jika diisi
if ($skuParam !== null) {
    $cek = $conn->prepare("SELECT id FROM barang WHERE sku = ? LIMIT 1");
    $cek->bind_param('s', $skuParam);
    $cek->execute();
    if ($cek->get_result()->num_rows > 0) {
        $cek->close();
        $_SESSION['flash_error'] = 'SKU sudah terdaftar di inventaris.';
        header("Location: tambah_barang.php");
        exit;
    }
    $cek->close();
}

$jumlahBaik = ($status === 'Reject') ? 0 : $jumlah;
$jumlahReject = ($status === 'Reject') ? $jumlah : 0;

$stmt = $conn->prepare("INSERT INTO barang (nama, sku, jumlah, jumlah_baik, jumlah_reject, status, lokasi) VALUES (?, ?, ?, ?, ?, ?, ?)");
$stmt->bind_param('ssiiiss', $nama, $skuParam, $jumlah, $jumlahBaik, $jumlahReject, $status, $lokasi);
$stmt->execute();
$stmt->close();

$_SESSION['flash_success'] = 'Barang baru berhasil ditambahkan ke inventaris.';
header("Location: inventaris.php");
exit;
