-- ============================================================================
-- migration_material_issues.sql
-- Skema tabel Material Issues (Pengeluaran Barang Proyek)
-- Modul: Issue Proyek
-- Database: ai_integrator_test (sesuai php/config.php)
--
-- Idempoten: aman dijalankan berkali-kali (CREATE TABLE IF NOT EXISTS).
-- ============================================================================

BEGIN;

-- 1. Tabel utama material_issues - header surat keluar
-- Digunakan untuk merekam pengeluaran material ke lapangan proyek
CREATE TABLE IF NOT EXISTS material_issues (
    id SERIAL PRIMARY KEY,
    no_issue VARCHAR(50) UNIQUE NOT NULL,
    nama_proyek VARCHAR(150) NOT NULL,
    penerima_lapangan VARCHAR(150),
    tanggal_keluar DATE NOT NULL,
    catatan_ai TEXT,
    created_at TIMESTAMP DEFAULT NOW(),

    -- Index untuk pencarian cepat
    CONSTRAINT chk_no_issue_format CHECK (no_issue LIKE 'ISS-%')
);

-- 2. Tabel detail material_issue_items - item yang dikeluarkan
-- Setiap baris mewakili satu jenis material yang dikeluarkan
CREATE TABLE IF NOT EXISTS material_issue_items (
    id SERIAL PRIMARY KEY,
    issue_id INTEGER NOT NULL REFERENCES material_issues(id) ON DELETE CASCADE,
    kode_barang VARCHAR(50) NOT NULL,
    qty_keluar NUMERIC NOT NULL CHECK (qty_keluar > 0),
    created_at TIMESTAMP DEFAULT NOW()
);

-- 3. Indeks untuk performa query history
-- - Pencarian per proyek dan materi
-- - Pencarian tanggal
-- - Join dengan master_material

CREATE INDEX IF NOT EXISTS idx_material_issues_proyek_tgl
    ON material_issues (nama_proyek, tanggal_keluar DESC);

CREATE INDEX IF NOT EXISTS idx_material_issues_no_issue
    ON material_issues (no_issue);

CREATE INDEX IF NOT EXISTS idx_material_issues_nama_proyek
    ON material_issues (LOWER(TRIM(nama_proyek)));

CREATE INDEX IF NOT EXISTS idx_material_issue_items_issue_id
    ON material_issue_items (issue_id);

CREATE INDEX IF NOT EXISTS idx_material_issue_items_kode
    ON material_issue_items (kode_barang);

-- 4. Foreign key constraint untuk master_material
-- Menggunakan partial index untuk menghindari error bila tabel belum ada
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_name = 'master_material') THEN
        ALTER TABLE material_issue_items
            ADD CONSTRAINT fk_mii_kode_barang
            FOREIGN KEY (kode_barang) REFERENCES master_material(kode_barang) ON DELETE RESTRICT;
    END IF;
END
$$;

COMMIT;

-- Verifikasi akhir
SELECT 'migration_material_issues' AS migration_name,
       COUNT(*) AS tables_created
FROM information_schema.tables
WHERE table_name IN ('material_issues', 'material_issue_items');