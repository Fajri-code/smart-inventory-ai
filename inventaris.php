<?php
require_once __DIR__ . '/includes/auth.php';
require_login();

$statusFilter = $_GET['status'] ?? '';
require_once __DIR__ . '/config/koneksi.php';
require_once __DIR__ . '/ai.php';

$toast = $_SESSION['toast'] ?? '';
$toastType = $_SESSION['toast_type'] ?? '';
unset($_SESSION['toast'], $_SESSION['toast_type']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['toast'] = "Token keamanan tidak valid. Silakan muat ulang halaman.";
        $_SESSION['toast_type'] = 'error';
        header("Location: inventaris.php" . ($statusFilter !== '' ? '?status=' . urlencode($statusFilter) : ''));
        exit;
    }

    // ================= EDIT STOK =================
    if (isset($_POST['edit_stok'])) {
        $id     = intval($_POST['id'] ?? 0);
        $jumlah = $_POST['jumlah_baru'] ?? '';
        $lokasi = trim($_POST['lokasi_baru'] ?? '');

        if ($id <= 0 || $jumlah === '' || !is_numeric($jumlah) || intval($jumlah) < 0) {
            $_SESSION['toast'] = "Input tidak valid.\nPeriksa kembali jumlah yang dimasukkan.";
            $_SESSION['toast_type'] = 'error';
        } else {
            $jumlah = intval($jumlah);
            $conn->begin_transaction();
            try {
                $cek = $conn->prepare("SELECT status FROM barang WHERE id = ? FOR UPDATE");
                $cek->bind_param("i", $id);
                $cek->execute();
                $row = $cek->get_result()->fetch_assoc();
                $cek->close();

                if (!$row) {
                    throw new RuntimeException("Barang tidak ditemukan.");
                }

                $status_baru = resolve_db_stock_status($jumlah, ($row['status'] === 'On Hold' && $jumlah > 0) ? 'On Hold' : 'Available');
                $stmt = $conn->prepare("UPDATE barang SET jumlah = ?, jumlah_baik = ?, status = ?, lokasi = ? WHERE id = ?");
                $stmt->bind_param("iissi", $jumlah, $jumlah, $status_baru, $lokasi, $id);
                $stmt->execute();
                $stmt->close();

                $conn->commit();
                $_SESSION['toast'] = "Stok dan lokasi berhasil diperbarui.";
                $_SESSION['toast_type'] = 'success';
            } catch (Throwable $ex) {
                $conn->rollback();
                error_log('[inventaris edit_stok] ' . $ex->getMessage());
                $_SESSION['toast'] = "Gagal memperbarui stok barang.";
                $_SESSION['toast_type'] = 'error';
            }
        }
        header("Location: inventaris.php");
        exit;
    }

    // ================= TAMBAH STOK =================
    if (isset($_POST['tambah_stok'])) {
        $id     = intval($_POST['id'] ?? 0);
        $tambah = $_POST['tambah'] ?? '';

        if ($id <= 0 || $tambah === '' || !is_numeric($tambah) || intval($tambah) <= 0) {
            $_SESSION['toast'] = "Input tidak valid.\nPeriksa kembali jumlah yang dimasukkan.";
            $_SESSION['toast_type'] = 'error';
        } else {
            $tambah = intval($tambah);
            $conn->begin_transaction();
            try {
                $cek = $conn->prepare("SELECT jumlah, jumlah_baik, status FROM barang WHERE id = ? FOR UPDATE");
                $cek->bind_param("i", $id);
                $cek->execute();
                $row = $cek->get_result()->fetch_assoc();
                $cek->close();

                if (!$row) {
                    throw new RuntimeException("Barang tidak ditemukan.");
                }

                $newJumlah = (int)$row['jumlah'] + $tambah;
                $newBaik   = (int)$row['jumlah_baik'] + $tambah;
                $newStatus = resolve_db_stock_status($newJumlah, $row['status'] === 'On Hold' ? 'On Hold' : 'Available');

                $stmt = $conn->prepare("UPDATE barang SET jumlah = ?, jumlah_baik = ?, status = ? WHERE id = ?");
                $stmt->bind_param("iisi", $newJumlah, $newBaik, $newStatus, $id);
                $stmt->execute();
                $stmt->close();

                $conn->commit();
                $_SESSION['toast'] = "Stok berhasil ditambahkan.\nData inventaris telah diperbarui.";
                $_SESSION['toast_type'] = 'success';
            } catch (Throwable $ex) {
                $conn->rollback();
                error_log('[inventaris tambah_stok] ' . $ex->getMessage());
                $_SESSION['toast'] = "Gagal menambahkan stok barang.";
                $_SESSION['toast_type'] = 'error';
            }
        }
        header("Location: inventaris.php");
        exit;
    }

    // ================= REJECT =================
    if (isset($_POST['reject_barang'])) {
        $id            = intval($_POST['id'] ?? 0);
        $jumlah_reject = $_POST['jumlah_reject'] ?? '';
        $alasan        = trim($_POST['alasan_reject'] ?? '');
        if ($alasan === '') {
            $alasan = 'Rusak di gudang';
        }

        if ($id <= 0 || $jumlah_reject === '' || !is_numeric($jumlah_reject) || intval($jumlah_reject) <= 0) {
            $_SESSION['toast'] = "Input tidak valid.\nPeriksa kembali jumlah yang dimasukkan.";
            $_SESSION['toast_type'] = 'error';
        } else {
            $jumlah_reject = intval($jumlah_reject);
            $conn->begin_transaction();
            try {
                $stmt_cek = $conn->prepare("SELECT jumlah, nama, sku, status FROM barang WHERE id = ? FOR UPDATE");
                $stmt_cek->bind_param("i", $id);
                $stmt_cek->execute();
                $barang = $stmt_cek->get_result()->fetch_assoc();
                $stmt_cek->close();

                if (!$barang) {
                    throw new RuntimeException("Barang tidak ditemukan.");
                }

                if ($jumlah_reject > (int)$barang['jumlah']) {
                    $conn->rollback();
                    $_SESSION['toast'] = "Jumlah reject melebihi stok tersedia.\nSilakan masukkan angka yang benar.";
                    $_SESSION['toast_type'] = 'error';
                } else {
                    $sisa = (int)$barang['jumlah'] - $jumlah_reject;
                    $status_baru = resolve_db_stock_status($sisa, $barang['status']);

                    $stmt_upd = $conn->prepare("UPDATE barang SET jumlah = ?, jumlah_baik = ?, jumlah_reject = jumlah_reject + ?, status = ? WHERE id = ?");
                    $stmt_upd->bind_param("iiisi", $sisa, $sisa, $jumlah_reject, $status_baru, $id);
                    $stmt_upd->execute();
                    $stmt_upd->close();

                    $nama   = $barang['nama'];
                    $sku    = $barang['sku'] ?? '';
                    $sumber = 'inventaris';

                    $stmt_rej = $conn->prepare("INSERT INTO barang_reject (nama_barang, sku, jumlah, sumber, alasan) VALUES (?, ?, ?, ?, ?)");
                    $stmt_rej->bind_param("ssiss", $nama, $sku, $jumlah_reject, $sumber, $alasan);
                    $stmt_rej->execute();
                    $stmt_rej->close();

                    $conn->commit();
                    $_SESSION['toast'] = "$jumlah_reject unit ditandai rusak.\nStok dikurangi dari inventaris.";
                    $_SESSION['toast_type'] = 'reject';
                }
            } catch (Throwable $ex) {
                $conn->rollback();
                error_log('[inventaris reject_barang] ' . $ex->getMessage());
                $_SESSION['toast'] = "Gagal memproses barang reject.";
                $_SESSION['toast_type'] = 'error';
            }
        }
        header("Location: inventaris.php");
        exit;
    }

    // ================= ON HOLD =================
    if (isset($_POST['onhold_barang'])) {
        $id = intval($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmt = $conn->prepare("UPDATE barang SET status = 'On Hold' WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $stmt->close();

            $_SESSION['toast'] = "Barang dipindahkan ke status On Hold.";
            $_SESSION['toast_type'] = 'success';
        }
        header("Location: inventaris.php");
        exit;
    }

    // ================= HAPUS =================
    if (isset($_POST['hapus_barang'])) {
        $id = intval($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmt = $conn->prepare("DELETE FROM barang WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $stmt->close();

            $_SESSION['toast'] = "Barang berhasil dihapus dari inventaris.";
            $_SESSION['toast_type'] = 'success';
        }
        header("Location: inventaris.php");
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="dicoding:email" content="refifjrn14@gmail.com">
    <title>SmartInventory | Manajemen Inventaris</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;700&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/dashboard.css">
    <link rel="stylesheet" href="assets/css/inventaris.css">
</head>
<body>

<div class="wrapper">

    <!-- SIDEBAR -->
    <?php include 'includes/sidebar.php'; ?>

    <!-- CONTENT -->
    <div class="content">

        <div class="page-header-alt">
            <div class="header-text">
                <h1>Manajemen Inventaris</h1>
                <p>Lacak dan kelola semua barang inventaris</p>
            </div>
        </div>

        <!-- FILTER & SEARCH -->
        <div class="table-controls">
            <div class="search-box">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
                </svg>
                <input type="text" id="searchInput" placeholder="Cari berdasarkan nama atau SKU...">
            </div>
            <div class="filter-group">
                <a href="inventaris.php"                   class="filter-tab <?= ($statusFilter == '')          ? 'active' : '' ?>">Semua</a>
                <a href="inventaris.php?status=Available"  class="filter-tab <?= ($statusFilter == 'Available') ? 'active' : '' ?>">Available</a>
                <a href="inventaris.php?status=Low Stock"  class="filter-tab <?= ($statusFilter == 'Low Stock') ? 'active' : '' ?>">Low Stock</a>
                <a href="inventaris.php?status=On Hold"    class="filter-tab <?= ($statusFilter == 'On Hold')   ? 'active' : '' ?>">On Hold</a>
                <a href="inventaris.php?status=Habis"      class="filter-tab <?= ($statusFilter == 'Habis')     ? 'active' : '' ?>">Out of Stock</a>
                <a href="inventaris.php?status=Reject"     class="filter-tab <?= ($statusFilter == 'Reject')    ? 'active' : '' ?>">Reject</a>
            </div>
            <div class="action-buttons">
                <button class="btn-outline">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>
                    Filter
                </button>
                <button class="btn-outline">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    Ekspor
                </button>
            </div>
        </div>

        <!-- TABLE -->
        <div class="table-container">
            <table class="inventory-table">
                <thead>
                    <tr>
                        <th>Nama Barang</th>
                        <th>SKU</th>
                        <th>Jumlah</th>
                        <th>Status</th>
                        <th>Lokasi</th>
                        <th>Catatan</th>
                        <th>Dibuat</th>
                        <th>Update Terakhir</th>
                        <th style="text-align:center">Aksi</th>
                    </tr>
                </thead>
                <tbody id="tableBody">
                <?php
                if ($statusFilter === 'Low Stock') {
                    $data = $conn->query("SELECT * FROM barang WHERE jumlah > 0 AND jumlah <= 5 AND status NOT IN ('On Hold', 'Reject') ORDER BY id DESC");
                } elseif ($statusFilter === 'Habis') {
                    $data = $conn->query("SELECT * FROM barang WHERE jumlah <= 0 OR status = 'Habis' ORDER BY id DESC");
                } elseif ($statusFilter !== '') {
                    $stmt = $conn->prepare("SELECT * FROM barang WHERE status = ? ORDER BY id DESC");
                    $stmt->bind_param("s", $statusFilter);
                    $stmt->execute();
                    $data = $stmt->get_result();
                } else {
                    $data = $conn->query("SELECT * FROM barang ORDER BY id DESC");
                }

                while($row = $data->fetch_assoc()):
                    $displayStatus = get_stock_display((int)$row['jumlah'], (string)$row['status']);
                    $status      = $displayStatus['label'];
                    $statusClass = $displayStatus['class'];
                    $displaySku  = !empty($row['sku']) ? $row['sku'] : 'BRG-' . $row['id'];
                    $namaEsc     = e($row['nama']);
                ?>
                <tr data-nama="<?= strtolower($namaEsc) ?>"
                    data-sku="<?= strtolower(e($displaySku)) ?>">
                    <td><div class="item-name"><?= $namaEsc ?></div></td>
                    <td class="text-sku"><?= e($displaySku) ?></td>
                    <td><span class="qty-mono"><?= (int)$row['jumlah'] ?></span></td>
                    <td><span class="badge <?= e($statusClass) ?>"><?= e($status) ?></span></td>
                    <td><?= e($row['lokasi'] ?: '-') ?></td>
                    <td><?= e($row['catatan'] ?: '-') ?></td>
                    <td class="text-date"><?= $row['created_at'] ? date('d M Y', strtotime($row['created_at'])) : '-' ?></td>
                    <td class="text-date"><?= $row['updated_at'] ? date('d M Y', strtotime($row['updated_at'])) : '-' ?></td>
                    <td>
                        <div class="action-cell">
                            <button type="button" class="btn-action btn-edit"
                                    data-id="<?= (int)$row['id'] ?>"
                                    data-nama="<?= $namaEsc ?>"
                                    data-jumlah="<?= (int)$row['jumlah'] ?>"
                                    data-lokasi="<?= e($row['lokasi'] ?? '') ?>">
                                <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                Edit
                            </button>
                            <button type="button" class="btn-action btn-stok"
                                    data-id="<?= (int)$row['id'] ?>"
                                    data-nama="<?= $namaEsc ?>">
                                <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                                Stok
                            </button>
                            <button type="button" class="btn-action btn-hold"
                                    data-id="<?= (int)$row['id'] ?>"
                                    data-nama="<?= $namaEsc ?>">
                                <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><circle cx="12" cy="12" r="10"/><line x1="10" y1="15" x2="10" y2="9"/><line x1="14" y1="15" x2="14" y2="9"/></svg>
                                Tahan
                            </button>
                            <button type="button" class="btn-action btn-reject"
                                    data-id="<?= (int)$row['id'] ?>"
                                    data-nama="<?= $namaEsc ?>"
                                    data-stok="<?= (int)$row['jumlah'] ?>">
                                <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
                                Reject
                            </button>
                            <form method="POST" style="display:inline;" onsubmit="return confirm('Hapus barang ini?')">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                <button type="submit" name="hapus_barang" class="btn-action btn-hapus">
                                    <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4h6v2"/></svg>
                                    Hapus
                                </button>
                            </form>
                        </div>
                    </td>
                </tr>
                <?php endwhile; ?>
                </tbody>
            </table>
        </div>

    </div><!-- /content -->
</div><!-- /wrapper -->


<!-- MODAL — ON HOLD -->
<div id="modalHold" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <button type="button" class="modal-close" id="closeHold">&times;</button>
        <div class="modal-header">
            <div class="modal-icon" style="background:#fffbeb;">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#f59e0b" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="10" y1="15" x2="10" y2="9"/><line x1="14" y1="15" x2="14" y2="9"/></svg>
            </div>
            <div>
                <h3 class="modal-title">Tahan Barang</h3>
                <p class="modal-sub" id="holdNama"></p>
            </div>
        </div>
        <div class="modal-info" style="background:#fffbeb;border-left:4px solid #f59e0b;color:#92400e;">
            ⏸️ Barang akan dipindahkan ke status <strong>On Hold</strong>.<br>
            Gunakan ini untuk barang yang perlu dicek ulang atau di-quarantine.
        </div>
        <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="id" id="holdId">
            <div class="modal-footer">
                <button type="button" id="cancelHold" class="btn-modal-cancel">Batal</button>
                <button type="submit" name="onhold_barang" class="btn-modal-confirm" style="background:linear-gradient(135deg,#f59e0b,#d97706);box-shadow:0 3px 10px rgba(245,158,11,0.35);">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="10" y1="15" x2="10" y2="9"/><line x1="14" y1="15" x2="14" y2="9"/></svg>
                    Konfirmasi Tahan
                </button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL — EDIT STOK -->
<div id="modalEdit" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <button type="button" class="modal-close" id="closeEdit">&times;</button>
        <div class="modal-header">
            <div class="modal-icon" style="background:#f0fdf4;">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="2.5"><path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
            </div>
            <div>
                <h3 class="modal-title">Edit Stok</h3>
                <p class="modal-sub" id="editNama"></p>
            </div>
        </div>
        <div class="modal-info" style="background:#f0fdf4;border-left:4px solid #10b981;color:#065f46;">
            ✏️ Masukkan jumlah stok baru. Nilai ini akan menggantikan stok saat ini.
        </div>
        <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="id" id="editId">
            <label class="form-label">Jumlah Stok Baru</label>
            <input type="number" name="jumlah_baru" id="editInput" min="0"
                   placeholder="Masukkan jumlah..." required class="form-input">
            <label class="form-label" style="margin-top:14px;">Lokasi Barang</label>
            <input type="text" name="lokasi_baru" id="editLokasi" class="form-input"
                   placeholder="Contoh: Gudang A - Rak 1">
            <div class="modal-footer">
                <button type="button" id="cancelEdit" class="btn-modal-cancel">Batal</button>
                <button type="submit" name="edit_stok" class="btn-modal-confirm" style="background:linear-gradient(135deg,#10b981,#059669);box-shadow:0 3px 10px rgba(16,185,129,0.35);">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                    Simpan
                </button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL — TAMBAH STOK -->
<div id="modalStok" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <button type="button" class="modal-close" id="closeStok">&times;</button>
        <div class="modal-header">
            <div class="modal-icon icon-blue">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#3b82f6" stroke-width="2.5">
                    <line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>
                </svg>
            </div>
            <div>
                <h3 class="modal-title">Tambah Stok</h3>
                <p class="modal-sub" id="stokNama"></p>
            </div>
        </div>
        <div class="modal-info info-blue">
            📦 Silakan masukkan jumlah stok yang ingin ditambahkan.<br>
            Pastikan jumlah sesuai dengan barang masuk.
        </div>
        <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="id" id="stokId">
            <label class="form-label">Jumlah Stok</label>
            <input type="number" name="tambah" id="stokInput" min="1"
                   placeholder="Masukkan jumlah..." required class="form-input">
            <div class="modal-footer">
                <button type="button" id="cancelStok" class="btn-modal-cancel">Batal</button>
                <button type="submit" name="tambah_stok" class="btn-modal-confirm confirm-blue">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                    Simpan
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ============================================================
     MODAL — REJECT
     ============================================================ -->
<div id="modalReject" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <button type="button" class="modal-close" id="closeReject">&times;</button>
        <div class="modal-header">
            <div class="modal-icon icon-red">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#ef4444" stroke-width="2.5">
                    <circle cx="12" cy="12" r="10"/>
                    <line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/>
                </svg>
            </div>
            <div>
                <h3 class="modal-title">Input Reject</h3>
                <p class="modal-sub" id="rejectNama"></p>
            </div>
        </div>
        <div class="modal-info info-red">
            ⚠️ Masukkan jumlah barang yang rusak atau tidak layak pakai (reject).<br>
            Jumlah tidak boleh melebihi stok tersedia.
        </div>
        <p class="stok-info">Stok tersedia: <strong id="stokTersedia"></strong></p>
        <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="id" id="rejectId">
            <label class="form-label">Jumlah Reject</label>
            <input type="number" name="jumlah_reject" id="rejectInput" min="1"
                   placeholder="Masukkan jumlah reject..." required class="form-input">
            <label class="form-label" style="margin-top:14px;">Alasan Reject</label>
            <input type="text" name="alasan_reject" class="form-input" placeholder="Contoh: Rusak, Pecah, Expired..." value="Rusak di gudang">
            <div class="modal-footer">
                <button type="button" id="cancelReject" class="btn-modal-cancel">Batal</button>
                <button type="submit" name="reject_barang" class="btn-modal-confirm confirm-red">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
                    Konfirmasi Reject
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ============================================================
     TOAST
     ============================================================ -->
<?php if($toast): ?>
<div id="toastBox" class="toast toast-<?= $toastType ?>">
    <strong class="toast-title">
        <?php if($toastType === 'error'):      ?>❌ Gagal
        <?php elseif($toastType === 'reject'): ?>⚠️ Reject Berhasil
        <?php else:                            ?>✅ Berhasil
        <?php endif; ?>
    </strong>
    <?= nl2br(htmlspecialchars($toast)) ?>
    <?php if($toastType === 'reject'): ?>
    <div class="toast-ai">
        💡 <strong>Saran AI:</strong> Periksa barang secara berkala untuk mengurangi jumlah reject dan meningkatkan kualitas stok.
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<!-- ============================================================
     JAVASCRIPT — pakai addEventListener, bukan onclick
     ============================================================ -->
<script>
(function () {

    /* ---- Helper ---- */
    function openModal(id) {
        var el = document.getElementById(id);
        el.style.display = 'flex';
    }

    function closeModal(id) {
        var el = document.getElementById(id);
        el.style.display = 'none';
    }

    /* ---- Hold buttons ---- */
    document.querySelectorAll('.btn-hold').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('holdId').value          = this.dataset.id;
            document.getElementById('holdNama').textContent  = this.dataset.nama;
            openModal('modalHold');
        });
    });

    document.getElementById('closeHold').addEventListener('click',  function () { closeModal('modalHold'); });
    document.getElementById('cancelHold').addEventListener('click', function () { closeModal('modalHold'); });

    /* ---- Edit buttons ---- */
    document.querySelectorAll('.btn-edit').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('editId').value          = this.dataset.id;
            document.getElementById('editNama').textContent  = this.dataset.nama;
            document.getElementById('editInput').value       = this.dataset.jumlah;
            document.getElementById('editLokasi').value      = this.dataset.lokasi || '';
            openModal('modalEdit');
            document.getElementById('editInput').focus();
        });
    });

    document.getElementById('closeEdit').addEventListener('click',  function () { closeModal('modalEdit'); });
    document.getElementById('cancelEdit').addEventListener('click', function () { closeModal('modalEdit'); });

    /* ---- Stok buttons ---- */
    document.querySelectorAll('.btn-stok').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('stokId').value         = this.dataset.id;
            document.getElementById('stokNama').textContent = this.dataset.nama;
            document.getElementById('stokInput').value      = '';
            openModal('modalStok');
            document.getElementById('stokInput').focus();
        });
    });

    document.getElementById('closeStok').addEventListener('click',  function () { closeModal('modalStok'); });
    document.getElementById('cancelStok').addEventListener('click', function () { closeModal('modalStok'); });

    /* ---- Reject buttons ---- */
    document.querySelectorAll('.btn-reject').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('rejectId').value           = this.dataset.id;
            document.getElementById('rejectNama').textContent   = this.dataset.nama;
            document.getElementById('stokTersedia').textContent = this.dataset.stok + ' unit';
            document.getElementById('rejectInput').value        = '';
            document.getElementById('rejectInput').max          = this.dataset.stok;
            openModal('modalReject');
            document.getElementById('rejectInput').focus();
        });
    });

    document.getElementById('closeReject').addEventListener('click',  function () { closeModal('modalReject'); });
    document.getElementById('cancelReject').addEventListener('click', function () { closeModal('modalReject'); });

    /* ---- Klik luar modal ---- */
    ['modalHold', 'modalEdit', 'modalStok', 'modalReject'].forEach(function (id) {
        document.getElementById(id).addEventListener('click', function (e) {
            if (e.target === this) closeModal(id);
        });
    });

    /* ---- ESC tutup modal ---- */
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            closeModal('modalHold');
            closeModal('modalEdit');
            closeModal('modalStok');
            closeModal('modalReject');
        }
    });

    /* ---- Auto-hide toast ---- */
    var toast = document.getElementById('toastBox');
    if (toast) {
        setTimeout(function () {
            toast.style.opacity   = '0';
            toast.style.transform = 'translateY(16px)';
            setTimeout(function () { if(toast.parentNode) toast.parentNode.removeChild(toast); }, 500);
        }, 4500);
    }

    /* ---- Live search ---- */
    document.getElementById('searchInput').addEventListener('input', function () {
        var q = this.value.toLowerCase();
        document.querySelectorAll('#tableBody tr').forEach(function (row) {
            var match = (row.dataset.nama || '').includes(q) || (row.dataset.sku || '').includes(q);
            row.style.display = match ? '' : 'none';
        });
    });

})();
</script>

</body>
</html>