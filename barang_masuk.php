<?php
require_once __DIR__ . '/includes/auth.php';
require_login();
require_once __DIR__ . '/config/koneksi.php';

$flashMsg  = $_SESSION['flash_msg'] ?? '';
$flashType = $_SESSION['flash_type'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);

// ================= PROSES APPROVE / REJECT (POST + CSRF + TRANSACTION) =================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['aksi_status'])) {
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['flash_msg']  = 'Token keamanan tidak valid. Silakan muat ulang halaman.';
        $_SESSION['flash_type'] = 'error';
        header("Location: barang_masuk.php");
        exit;
    }

    $id     = trim($_POST['no_penerimaan'] ?? '');
    $status = $_POST['status'] ?? '';

    if ($id === '' || !in_array($status, ['disetujui', 'ditolak'], true)) {
        $_SESSION['flash_msg']  = 'Permintaan status tidak valid.';
        $_SESSION['flash_type'] = 'error';
        header("Location: barang_masuk.php");
        exit;
    }

    $conn->begin_transaction();
    try {
        $stmt_get = $conn->prepare("SELECT * FROM barang_masuk WHERE no_penerimaan = ? FOR UPDATE");
        $stmt_get->bind_param("s", $id);
        $stmt_get->execute();
        $data = $stmt_get->get_result()->fetch_assoc();
        $stmt_get->close();

        if (!$data) {
            throw new RuntimeException('Data penerimaan tidak ditemukan.');
        }

        if ($data['status'] !== 'menunggu') {
            $conn->rollback();
            $_SESSION['flash_msg']  = 'Transaksi ini sudah diproses sebelumnya dan tidak dapat diproses ulang.';
            $_SESSION['flash_type'] = 'error';
            header("Location: barang_masuk.php");
            exit;
        }

        $stmt_upd = $conn->prepare("UPDATE barang_masuk SET status = ? WHERE no_penerimaan = ? AND status = 'menunggu'");
        $stmt_upd->bind_param("ss", $status, $id);
        $stmt_upd->execute();
        $affected = $stmt_upd->affected_rows;
        $stmt_upd->close();

        if ($affected !== 1) {
            throw new RuntimeException('Status penerimaan gagal diperbarui atau sudah diproses.');
        }

        $nama     = (string)$data['nama_barang'];
        $sku      = trim((string)($data['sku'] ?? ''));
        $skuParam = ($sku !== '') ? $sku : null;
        $jumlah   = (int)$data['jumlah'];
        $reject   = max(0, (int)$data['jumlah_reject']);

        if ($status === 'disetujui') {
            if ($reject > $jumlah) {
                throw new RuntimeException('Jumlah barang reject melebihi jumlah penerimaan.');
            }
            $jumlah_bagus = $jumlah - $reject;
            $lokasi       = trim((string)($data['lokasi'] ?? ''));

            if ($sku !== '') {
                $stmt_cek = $conn->prepare("SELECT id, jumlah, jumlah_baik, status FROM barang WHERE sku = ? LIMIT 1 FOR UPDATE");
                $stmt_cek->bind_param("s", $sku);
            } else {
                $stmt_cek = $conn->prepare("SELECT id, jumlah, jumlah_baik, status FROM barang WHERE nama = ? LIMIT 1 FOR UPDATE");
                $stmt_cek->bind_param("s", $nama);
            }
            $stmt_cek->execute();
            $row_barang = $stmt_cek->get_result()->fetch_assoc();
            $stmt_cek->close();

            if ($row_barang) {
                $id_barang  = (int)$row_barang['id'];
                $new_jumlah = (int)$row_barang['jumlah'] + $jumlah_bagus;
                $new_baik   = (int)$row_barang['jumlah_baik'] + $jumlah_bagus;
                $new_status = resolve_db_stock_status($new_jumlah, $row_barang['status'] === 'On Hold' ? 'On Hold' : 'Available');

                $stmt_b = $conn->prepare("UPDATE barang SET jumlah = ?, jumlah_baik = ?, status = ? WHERE id = ?");
                $stmt_b->bind_param("iisi", $new_jumlah, $new_baik, $new_status, $id_barang);
                $stmt_b->execute();
                $stmt_b->close();
            } else {
                $status_awal = resolve_db_stock_status($jumlah_bagus, 'Available');
                $zero = 0;
                $stmt_b = $conn->prepare("INSERT INTO barang (nama, sku, jumlah, jumlah_baik, jumlah_reject, status, lokasi) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmt_b->bind_param("ssiiiss", $nama, $skuParam, $jumlah_bagus, $jumlah_bagus, $zero, $status_awal, $lokasi);
                $stmt_b->execute();
                $stmt_b->close();
            }

            if ($reject > 0) {
                $sumber = 'barang_masuk';
                $alasan = 'Reject saat penerimaan (' . $id . ')';
                $stmt_r = $conn->prepare("INSERT INTO barang_reject (nama_barang, sku, jumlah, sumber, alasan) VALUES (?, ?, ?, ?, ?)");
                $stmt_r->bind_param("ssiss", $nama, $skuParam, $reject, $sumber, $alasan);
                $stmt_r->execute();
                $stmt_r->close();
            }

            $_SESSION['flash_msg']  = "Penerimaan $id disetujui. $jumlah_bagus unit masuk inventaris" . ($reject > 0 ? " dan $reject unit dicatat sebagai reject." : ".");
            $_SESSION['flash_type'] = 'success';
        } else {
            $sumber = 'barang_masuk';
            $alasan = 'Pengiriman ditolak (' . $id . ')';
            $stmt_r = $conn->prepare("INSERT INTO barang_reject (nama_barang, sku, jumlah, sumber, alasan) VALUES (?, ?, ?, ?, ?)");
            $stmt_r->bind_param("ssiss", $nama, $skuParam, $jumlah, $sumber, $alasan);
            $stmt_r->execute();
            $stmt_r->close();

            $_SESSION['flash_msg']  = "Penerimaan $id ditolak dan dicatat ke laporan reject.";
            $_SESSION['flash_type'] = 'success';
        }

        $conn->commit();
    } catch (Throwable $ex) {
        $conn->rollback();
        error_log('[barang_masuk approval] ' . $ex->getMessage());
        $_SESSION['flash_msg']  = 'Gagal memproses transaksi penerimaan: ' . $ex->getMessage();
        $_SESSION['flash_type'] = 'error';
    }

    header("Location: barang_masuk.php");
    exit;
}

// ================= PROSES INPUT BARANG MASUK (AJAX POST + CSRF) =================
if ($_SERVER["REQUEST_METHOD"] === "POST" && !isset($_POST['aksi_status'])) {
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        echo "Token keamanan tidak valid. Silakan muat ulang halaman.";
        exit;
    }

    $no        = trim($_POST['no_penerimaan'] ?? '');
    $nama      = trim($_POST['nama_barang'] ?? '');
    $sku       = trim($_POST['sku'] ?? '');
    $supplier  = trim($_POST['supplier'] ?? '');
    $jumlah    = $_POST['jumlah'] ?? '';
    $reject    = $_POST['jumlah_reject'] ?? 0;
    $tanggal   = trim($_POST['tanggal_terima'] ?? '');
    $inspector = trim($_POST['inspector'] ?? '');
    $lokasi    = trim($_POST['lokasi'] ?? '');
    $catatan   = trim($_POST['catatan'] ?? '');
    $status    = "menunggu";

    if ($no === '' || $nama === '' || $tanggal === '') {
        echo "Nomor penerimaan, nama barang, dan tanggal terima wajib diisi.";
        exit;
    }
    if (!is_numeric($jumlah) || (int)$jumlah <= 0) {
        echo "Jumlah barang harus lebih dari 0.";
        exit;
    }
    if (!is_numeric($reject) || (int)$reject < 0) {
        echo "Jumlah reject tidak boleh negatif.";
        exit;
    }

    $jumlahInt = (int)$jumlah;
    $rejectInt = (int)$reject;

    if ($rejectInt > $jumlahInt) {
        echo "Jumlah reject tidak boleh melebihi jumlah penerimaan.";
        exit;
    }

    $cekNo = $conn->prepare("SELECT no_penerimaan FROM barang_masuk WHERE no_penerimaan = ? LIMIT 1");
    $cekNo->bind_param("s", $no);
    $cekNo->execute();
    if ($cekNo->get_result()->num_rows > 0) {
        $cekNo->close();
        echo "Nomor penerimaan sudah digunakan.";
        exit;
    }
    $cekNo->close();

    $stmt = $conn->prepare("INSERT INTO barang_masuk (no_penerimaan, nama_barang, sku, supplier, jumlah, jumlah_reject, tanggal_terima, inspector, status, catatan, lokasi) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    if (!$stmt) {
        error_log('[barang_masuk insert prepare] ' . $conn->error);
        echo "Terjadi kesalahan sistem saat menyimpan data.";
        exit;
    }

    $stmt->bind_param("ssssiisssss", $no, $nama, $sku, $supplier, $jumlahInt, $rejectInt, $tanggal, $inspector, $status, $catatan, $lokasi);
    if ($stmt->execute()) {
        echo "success";
    } else {
        error_log('[barang_masuk insert exec] ' . $stmt->error);
        echo "Gagal menyimpan data penerimaan.";
    }
    $stmt->close();
    exit;
}

$total        = (int)(mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as total FROM barang_masuk"))['total'] ?? 0);
$menunggu     = (int)(mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as total FROM barang_masuk WHERE status='menunggu'"))['total'] ?? 0);
$disetujui    = (int)(mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as total FROM barang_masuk WHERE status='disetujui'"))['total'] ?? 0);
$ditolak      = (int)(mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as total FROM barang_masuk WHERE status='ditolak'"))['total'] ?? 0);
$reject_total = (int)(mysqli_fetch_assoc(mysqli_query($conn, "SELECT COALESCE(SUM(jumlah_reject), 0) as total FROM barang_masuk"))['total'] ?? 0);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="dicoding:email" content="refifjrn14@gmail.com">
    <title>SmartInventory — Barang Masuk</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/barang_masuk.css">
</head>
<body>

<div class="wrapper">

    <!-- SIDEBAR -->
<?php include 'includes/sidebar.php'; ?>

    <!-- TOPBAR -->
    <header class="topbar" style="display:none;"></header>

    <!-- MAIN CONTENT -->
    <main class="main" style="padding-top:0;">
        <div class="main-inner">

            <!-- Page Header -->
            <div class="page-header">
                <div>
                    <h1 class="page-title">Barang Masuk</h1>
                    <p class="page-subtitle">Kelola penerimaan dan inspeksi barang masuk</p>
                </div>
                <div class="page-actions">
                    <button class="btn btn-primary" onclick="openModal()">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                        Input Barang Masuk
                    </button>
                </div>
            </div>

            <?php if ($flashMsg): ?>
            <div style="margin-bottom:16px;padding:12px 16px;border-radius:10px;font-size:13.5px;font-weight:500;<?= $flashType === 'error' ? 'background:#fef2f2;border:1px solid #fecaca;color:#991b1b;' : 'background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46;' ?>">
                <?= e($flashMsg) ?>
            </div>
            <?php endif; ?>

            <!-- Stat Cards -->
            <div class="stat-grid">
                <div class="stat-card blue">
                    <div class="stat-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 16V8a2 2 0 00-1-1.73l-7-4a2 2 0 00-2 0l-7 4A2 2 0 003 8v8a2 2 0 001 1.73l7 4a2 2 0 002 0l7-4A2 2 0 0021 16z"/></svg></div>
                    <div class="stat-info">
                        <div class="stat-value"><?= $total ?></div>
                        <div class="stat-label">Total Penerimaan</div>
                    </div>
                </div>
                <div class="stat-card amber">
                    <div class="stat-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></div>
                    <div class="stat-info">
                        <div class="stat-value"><?= $menunggu ?></div>
                        <div class="stat-label">Menunggu Inspeksi</div>
                    </div>
                </div>
                <div class="stat-card green">
                    <div class="stat-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 11-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg></div>
                    <div class="stat-info">
                        <div class="stat-value"><?= $disetujui ?></div>
                        <div class="stat-label">Disetujui</div>
                    </div>
                </div>
                <div class="stat-card red">
                    <div class="stat-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg></div>
                    <div class="stat-info">
                        <div class="stat-value"><?= $ditolak ?></div>
                        <div class="stat-label">Ditolak</div>
                    </div>
                </div>
            </div>

            <!-- Filter Bar -->
            <div class="filter-bar">
                <div class="filter-tabs">
                    <button class="filter-tab active" onclick="filterTab(this, 'semua')">Semua</button>
                    <button class="filter-tab" onclick="filterTab(this, 'menunggu')">Menunggu Inspeksi</button>
                    <button class="filter-tab" onclick="filterTab(this, 'disetujui')">Disetujui</button>
                    <button class="filter-tab" onclick="filterTab(this, 'ditolak')">Ditolak</button>
                </div>
            </div>

            <!-- Table -->
            <div class="table-card">
                <div class="table-wrap">
                    <table id="mainTable">
                        <thead>
                            <tr>
                                <th>No. Penerimaan</th>
                                <th>Nama Barang</th>
                                <th>SKU</th>
                                <th>Supplier</th>
                                <th>Jumlah</th>
                                <th>Reject</th>
                                <th>Jumlah Bagus</th>
                                <th>Tanggal Terima</th>
                                <th>Inspector</th>
                                <th>Status</th>
                                <th>Catatan</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
<?php
$result = mysqli_query($conn, "SELECT * FROM barang_masuk ORDER BY tanggal_terima DESC");
while($row = mysqli_fetch_assoc($result)) {
    if($row['status'] == 'menunggu') {
        $badge = '<span class="badge badge-amber">Menunggu</span>';
    } elseif($row['status'] == 'disetujui') {
        $badge = '<span class="badge badge-green">Disetujui</span>';
    } else {
        $badge = '<span class="badge badge-red">Ditolak</span>';
    }

    if($row['status'] == 'menunggu') {
        $id_row = e($row['no_penerimaan']);
        $csrf = csrf_field();
        $aksi = '<div class="action-btns">
                    <form method="POST" style="display:inline;" onsubmit="return confirm(\'Setujui penerimaan ini dan masukkan ke inventaris?\')">
                        ' . $csrf . '
                        <input type="hidden" name="no_penerimaan" value="' . $id_row . '">
                        <input type="hidden" name="status" value="disetujui">
                        <button type="submit" name="aksi_status" class="btn-approve" style="border:none;cursor:pointer;">✓ Approve</button>
                    </form>
                    <form method="POST" style="display:inline;" onsubmit="return confirm(\'Tolak penerimaan ini? Semua barang akan dicatat sebagai reject.\')">
                        ' . $csrf . '
                        <input type="hidden" name="no_penerimaan" value="' . $id_row . '">
                        <input type="hidden" name="status" value="ditolak">
                        <button type="submit" name="aksi_status" class="btn-reject" style="border:none;cursor:pointer;">✗ Reject</button>
                    </form>
                 </div>';
    } else {
        $aksi = '<span style="color:#94a3b8;font-size:13px;">—</span>';
    }
?>
<tr data-status="<?= $row['status'] ?>">
    <td><?= htmlspecialchars($row['no_penerimaan']) ?></td>
    <td><?= htmlspecialchars($row['nama_barang']) ?></td>
    <td><?= htmlspecialchars($row['sku']) ?></td>
    <td><?= htmlspecialchars($row['supplier']) ?></td>
    <td><?= $row['jumlah'] ?></td>
    <td><?= $row['jumlah_reject'] ?></td>
    <td><?= max(0, $row['jumlah'] - $row['jumlah_reject']) ?></td>
    <td><?= $row['tanggal_terima'] ?></td>
    <td><?= htmlspecialchars($row['inspector']) ?></td>
    <td><?= $badge ?></td>
    <td><?= htmlspecialchars($row['catatan']) ?></td>
    <td><?= $aksi ?></td>
</tr>
<?php } ?>
                        </tbody>
                    </table>
                </div>
            </div>

        </div>
    </main>

</div>

<script>
    function filterTab(el, status) {
        document.querySelectorAll('.filter-tab').forEach(t => t.classList.remove('active'));
        el.classList.add('active');
        document.querySelectorAll('#mainTable tbody tr').forEach(row => {
            row.style.display = (status === 'semua' || row.dataset.status === status) ? '' : 'none';
        });
    }

    function openModal() {
        document.getElementById('modalOverlay').classList.add('active');
        document.body.style.overflow = 'hidden';
        const today = new Date();
        const pad = n => String(n).padStart(2,'0');
        const dateStr = today.getFullYear() + pad(today.getMonth()+1) + pad(today.getDate());
        document.getElementById('noPenerimaan').value = 'IN-' + dateStr + '-' + String(Math.floor(Math.random()*900)+100);
        document.getElementById('tanggalTerima').value = today.toISOString().split('T')[0];
    }

    function closeModal() {
        document.getElementById('modalOverlay').classList.remove('active');
        document.body.style.overflow = '';
    }

    function closeModalOutside(e) {
        if (e.target === document.getElementById('modalOverlay')) closeModal();
    }

    function simpanData() {
        const nama   = document.getElementById('namaBarang').value.trim();
        const jumlah = document.getElementById('jumlah').value;
        if (!nama || !jumlah) { alert('Nama Barang dan Jumlah wajib diisi!'); return; }

        const data = new FormData();
        data.append("csrf_token",    <?= json_encode(csrf_token()) ?>);
        data.append("no_penerimaan", document.getElementById('noPenerimaan').value);
        data.append("nama_barang",   nama);
        data.append("sku",           document.getElementById('sku').value);
        data.append("supplier",      document.getElementById('supplier').value);
        data.append("jumlah",        jumlah);
        data.append("jumlah_reject", document.getElementById('jumlah_reject').value);
        data.append("tanggal_terima",document.getElementById('tanggalTerima').value);
        data.append("inspector",     document.getElementById('inspector').value);
        data.append("lokasi",         document.getElementById('lokasi').value);
        data.append("catatan",        document.getElementById('catatan').value);

        fetch("barang_masuk.php", { method: "POST", body: data })
        .then(res => res.text())
        .then(res => {
            if(res === "success") { alert("Data berhasil disimpan!"); location.reload(); }
            else { alert("Gagal simpan: " + res); }
        });
    }

    document.addEventListener('keydown', e => { if (e.key === 'Escape') closeModal(); });
</script>

<!-- MODAL INPUT BARANG MASUK -->
<div class="modal-overlay" id="modalOverlay" onclick="closeModalOutside(event)">
    <div class="modal">
        <div class="modal-header">
            <div>
                <h2 class="modal-title">Form Input Barang Masuk</h2>
                <p class="modal-subtitle">Isi data penerimaan barang baru</p>
            </div>
            <button class="modal-close" onclick="closeModal()">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
        </div>
        <div class="modal-body">
            <div class="form-grid">
                <div class="form-group">
                    <label class="form-label">Nomor Penerimaan</label>
                    <input type="text" class="form-input" id="noPenerimaan">
                </div>
                <div class="form-group">
                    <label class="form-label">Nama Barang</label>
                    <input type="text" class="form-input" placeholder="Masukkan nama barang" id="namaBarang">
                </div>
                <div class="form-group">
                    <label class="form-label">SKU</label>
                    <input type="text" class="form-input" placeholder="XX-XXX" id="sku">
                </div>
                <div class="form-group">
                    <label class="form-label">Jumlah</label>
                    <input type="number" class="form-input" placeholder="0" id="jumlah" min="0">
                </div>
                <div class="form-group">
                    <label class="form-label">Jumlah Reject (Rusak)</label>
                    <input type="number" class="form-input" value="0" id="jumlah_reject" min="0">
                </div>
                <div class="form-group">
                    <label class="form-label">Supplier</label>
                    <input type="text" class="form-input" placeholder="Nama supplier" id="supplier">
                </div>
                <div class="form-group">
                    <label class="form-label">Inspector</label>
                    <input type="text" class="form-input" placeholder="Nama inspector" id="inspector">
                </div>
                <div class="form-group">
                    <label class="form-label">Lokasi Penyimpanan</label>
                    <input type="text" class="form-input" placeholder="Contoh: Gudang A - Rak 1" id="lokasi">
                </div>
                <div class="form-group form-group-full">
                    <label class="form-label">Tanggal Terima</label>
                    <input type="date" class="form-input" id="tanggalTerima">
                </div>
                <div class="form-group form-group-full">
                    <label class="form-label">Catatan</label>
                    <textarea class="form-input form-textarea" placeholder="Catatan tambahan..." id="catatan"></textarea>
                </div>
            </div>
        </div>
        <div class="modal-footer">
            <button class="btn btn-outline" onclick="closeModal()">Batal</button>
            <button class="btn btn-primary" onclick="simpanData()">Simpan Data</button>
        </div>
    </div>
</div>

</body>
</html>
