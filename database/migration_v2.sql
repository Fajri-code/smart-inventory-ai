-- =====================================================================
-- SmartInventory AI — Database Migration v2 (Safe / Non-Destructive)
-- Backup tersimpan di scratch/backup_inventory_ai.sql
-- =====================================================================

-- 1. Rapikan SKU kosong ('') menjadi NULL agar konsisten
UPDATE `barang` SET `sku` = NULL WHERE `sku` = '';

-- 2. Tambahkan kolom kategori, min_stok, dan catatan pada tabel barang
ALTER TABLE `barang`
    ADD COLUMN IF NOT EXISTS `kategori` VARCHAR(100) NOT NULL DEFAULT 'Umum' AFTER `sku`,
    ADD COLUMN IF NOT EXISTS `min_stok` INT NOT NULL DEFAULT 5 AFTER `jumlah_reject`,
    ADD COLUMN IF NOT EXISTS `catatan` TEXT NULL AFTER `lokasi`;

-- 3. Buat tabel riwayat_stok untuk audit trail perubahan stok & petugas
CREATE TABLE IF NOT EXISTS `riwayat_stok` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `barang_id` INT NULL,
    `nama_barang` VARCHAR(255) NOT NULL,
    `sku` VARCHAR(100) NULL,
    `jenis` ENUM('masuk', 'keluar', 'edit', 'reject', 'on_hold') NOT NULL,
    `jumlah_perubahan` INT NOT NULL,
    `stok_sebelum` INT NOT NULL,
    `stok_sesudah` INT NOT NULL,
    `petugas` VARCHAR(100) NOT NULL DEFAULT 'admin',
    `keterangan` TEXT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_riwayat_barang`
        FOREIGN KEY (`barang_id`) REFERENCES `barang`(`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 4. CATATAN UNIQUE INDEX SKU:
-- Ditemukan 1 SKU duplikat eksisting di tabel barang: 'TIG-20011' (3 baris).
-- Setelah data duplikat digabungkan/dirapikan, jalankan perintah berikut:
-- ALTER TABLE `barang` ADD UNIQUE INDEX `uq_barang_sku` (`sku`);
