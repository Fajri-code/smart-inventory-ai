<?php
require_once __DIR__ . '/includes/auth.php';
require_login();
require_once __DIR__ . '/config/koneksi.php';

$flashError = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_error']);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SmartInventory — Tambah Barang</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;700&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/dashboard.css">
    <link rel="stylesheet" href="assets/css/inventaris.css">
</head>
<body>
<div class="wrapper">
    <?php include 'includes/sidebar.php'; ?>
    <div class="content">
        <div class="page-header-alt">
            <div class="header-text">
                <h1>Tambah Barang</h1>
                <p>Tambahkan master barang baru ke inventaris</p>
            </div>
        </div>

        <?php if ($flashError): ?>
            <div style="background:#fef2f2;border:1px solid #fecaca;color:#991b1b;padding:12px 16px;border-radius:10px;margin-bottom:16px;">
                <?= e($flashError) ?>
            </div>
        <?php endif; ?>

        <div class="table-container" style="padding:24px;max-width:560px;">
            <form method="POST" action="simpan.php">
                <?= csrf_field() ?>
                <label class="form-label">Nama Barang</label>
                <input type="text" name="nama" class="form-input" placeholder="Nama Barang" required style="margin-bottom:14px;">

                <label class="form-label">SKU (Opsional, Unik)</label>
                <input type="text" name="sku" class="form-input" placeholder="Contoh: SKU-001" style="margin-bottom:14px;">

                <label class="form-label">Jumlah Awal</label>
                <input type="number" name="jumlah" min="0" class="form-input" placeholder="Jumlah" required style="margin-bottom:14px;">

                <label class="form-label">Status Awal</label>
                <select name="status" class="form-input" style="margin-bottom:14px;">
                    <option value="Available">Available</option>
                    <option value="On Hold">On Hold</option>
                    <option value="Reject">Reject</option>
                </select>

                <label class="form-label">Lokasi</label>
                <input type="text" name="lokasi" class="form-input" placeholder="Contoh: Gudang A - Rak 1" style="margin-bottom:14px;">

                <label class="form-label">Catatan</label>
                <input type="text" name="catatan" class="form-input" placeholder="Catatan tambahan..." style="margin-bottom:20px;">

                <div style="display:flex;gap:10px;">
                    <a href="inventaris.php" class="btn-modal-cancel" style="text-decoration:none;display:inline-flex;align-items:center;">Batal</a>
                    <button type="submit" class="btn-modal-confirm confirm-blue">Simpan</button>
                </div>
            </form>
        </div>
    </div>
</div>
</body>
</html>
