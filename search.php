<?php
require_once __DIR__ . '/includes/auth.php';
require_login(true);
require_once __DIR__ . '/config/koneksi.php';

header('Content-Type: application/json; charset=utf-8');

$q = trim($_GET['q'] ?? '');

if (mb_strlen($q) < 2) {
    echo json_encode([]);
    exit;
}

$like = '%' . $q . '%';
$results = [];

// Cari di tabel barang (inventaris)
if ($stmt = $conn->prepare("SELECT id, nama, sku, jumlah, status FROM barang WHERE nama LIKE ? OR sku LIKE ? LIMIT 5")) {
    $stmt->bind_param('ss', $like, $like);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $display = get_stock_display((int)$row['jumlah'], (string)$row['status']);
        $results[] = [
            'type'  => 'inventaris',
            'label' => $row['nama'],
            'sub'   => 'SKU: ' . ($row['sku'] ?: '-') . ' · Stok: ' . (int)$row['jumlah'],
            'badge' => $display['label'],
            'url'   => 'inventaris.php',
        ];
    }
    $stmt->close();
}

// Cari di tabel barang_masuk
if ($stmt = $conn->prepare("SELECT no_penerimaan, nama_barang, supplier, status FROM barang_masuk WHERE nama_barang LIKE ? OR no_penerimaan LIKE ? OR supplier LIKE ? LIMIT 5")) {
    $stmt->bind_param('sss', $like, $like, $like);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $results[] = [
            'type'  => 'masuk',
            'label' => $row['nama_barang'],
            'sub'   => 'No: ' . $row['no_penerimaan'] . ' · ' . $row['supplier'],
            'badge' => $row['status'],
            'url'   => 'barang_masuk.php',
        ];
    }
    $stmt->close();
}

// Cari di tabel barang_keluar
if ($stmt = $conn->prepare("SELECT nama_barang, sku, tujuan, status FROM barang_keluar WHERE nama_barang LIKE ? OR tujuan LIKE ? LIMIT 5")) {
    $stmt->bind_param('ss', $like, $like);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $results[] = [
            'type'  => 'keluar',
            'label' => $row['nama_barang'],
            'sub'   => 'Tujuan: ' . $row['tujuan'],
            'badge' => $row['status'],
            'url'   => 'barang_keluar.php',
        ];
    }
    $stmt->close();
}

echo json_encode($results);
