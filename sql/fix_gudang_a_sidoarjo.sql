-- =====================================================================
-- fix_gudang_a_sidoarjo.sql
-- Pembersihan HANYA data uji coba proyek "Gudang A-Sidoarjo".
-- Database: ai_integrator_test
--
-- ATURAN KERAS:
--  - JANGAN sentuh "Gedung A" (nama_proyek apa pun yang dinormalisasi
--    LOWER(TRIM(...)) = 'gedung a').
--  - Semua klausa WHERE memakai pencocokan eksak
--    LOWER(TRIM(nama_proyek)) = 'gudang a-sidoarjo'. TIDAK boleh LIKE '%A%'.
--  - Jalankan dalam satu transaksi; cek SELECT dulu sebelum COMMIT.
-- =====================================================================

BEGIN;

-- 0) Inspeksi dulu (SELECT, aman):
SELECT id, no_issue, nama_proyek, penerima_lapangan, tanggal_keluar
FROM material_issues
WHERE LOWER(TRIM(nama_proyek)) = 'gudang a-sidoarjo';

SELECT mii.id, mii.issue_id, mi.nama_proyek, mii.kode_barang, mii.qty_keluar
FROM material_issue_items mii
JOIN material_issues mi ON mi.id = mii.issue_id
WHERE LOWER(TRIM(mi.nama_proyek)) = 'gudang a-sidoarjo';

-- 1) Kumpulkan qty_keluar yang akan dihapus agar stok bisa dikembalikan.
--    (simpan hasilnya, lalu pakai di langkah 3)
-- SELECT mii.kode_barang, SUM(mii.qty_keluar) AS qty_dikembalikan
-- FROM material_issue_items mii
-- JOIN material_issues mi ON mi.id = mii.issue_id
-- WHERE LOWER(TRIM(mi.nama_proyek)) = 'gudang a-sidoarjo'
-- GROUP BY mii.kode_barang;

-- 2) Hapus item issue HANYA untuk proyek tsb (exact match).
DELETE FROM material_issue_items mii
USING material_issues mi
WHERE mii.issue_id = mi.id
  AND LOWER(TRIM(mi.nama_proyek)) = 'gudang a-sidoarjo';

-- 3) Hapus header issue HANYA untuk proyek tsb (exact match).
DELETE FROM material_issues mi
WHERE LOWER(TRIM(mi.nama_proyek)) = 'gudang a-sidoarjo';

-- 4) Kembalikan stok fisik & stok_allocated sesuai qty yang dihapus.
--    GANTI nilai :qty per kode dengan hasil SELECT langkah 1.
--    Contoh (sesuaikan dengan hasil inspeksi aktual):
-- UPDATE master_material
-- SET stok_gudang    = stok_gudang    + :qty_kembali,
--     stok_allocated = stok_allocated + :qty_kembali
-- WHERE UPPER(TRIM(kode_barang)) = 'MAT-001';
-- (ulangi untuk tiap kode; JANGAN pakai WHERE tanpa filter kode)

-- 5) Verifikasi: pastikan tidak ada sisa issue untuk proyek tsb,
--    dan "Gedung A" tidak berubah.
SELECT 'gudang a-sidoarjo sisa issue' AS cek, COUNT(*) FROM material_issues
WHERE LOWER(TRIM(nama_proyek)) = 'gudang a-sidoarjo';

SELECT 'gedung a issue (HARUS tetap ada)' AS cek, COUNT(*) FROM material_issues
WHERE LOWER(TRIM(nama_proyek)) = 'gedung a';

-- Jika semua hasil SELECT di atas sudah benar -> COMMIT;
-- Jika ada yang salah -> ROLLBACK;
ROLLBACK; -- default aman: batalkan. Ganti ke COMMIT setelah verifikasi manual.
