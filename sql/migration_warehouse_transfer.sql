-- ============================================================================
-- migration_warehouse_transfer.sql
-- Modul Transfer Gudang (Antar Gudang): tabel riwayat warehouse_transfers
-- dan warehouse_transfer_items.
-- Database target: ai_integrator_test SAJA (isolasi proyek, lihat CLAUDE.md)
--
-- Idempoten: aman dijalankan berulang (CREATE TABLE IF NOT EXISTS, dsb).
-- ============================================================================

BEGIN;

-- 1. Header dokumen transfer antar gudang
CREATE TABLE IF NOT EXISTS warehouse_transfers (
    id              SERIAL PRIMARY KEY,
    no_transfer     VARCHAR(30)  NOT NULL UNIQUE,
    from_warehouse_id INTEGER    NOT NULL REFERENCES master_warehouses(id),
    to_warehouse_id   INTEGER    NOT NULL REFERENCES master_warehouses(id),
    tanggal         DATE         NOT NULL DEFAULT CURRENT_DATE,
    pic_penerima    VARCHAR(100),
    catatan         TEXT,
    status          VARCHAR(30)  NOT NULL DEFAULT 'DONE',
    created_at      TIMESTAMP    NOT NULL DEFAULT now(),
    CONSTRAINT chk_transfer_wh_berbeda CHECK (from_warehouse_id <> to_warehouse_id)
);

-- 2. Item yang ditransfer
CREATE TABLE IF NOT EXISTS warehouse_transfer_items (
    id              SERIAL PRIMARY KEY,
    transfer_id     INTEGER      NOT NULL REFERENCES warehouse_transfers(id) ON DELETE CASCADE,
    kode_barang     VARCHAR(20)  NOT NULL REFERENCES master_material(kode_barang),
    qty_transfer    NUMERIC(12,2) NOT NULL CHECK (qty_transfer > 0)
);

-- 3. Indeks bantu
CREATE INDEX IF NOT EXISTS idx_wht_from   ON warehouse_transfers (from_warehouse_id);
CREATE INDEX IF NOT EXISTS idx_wht_to     ON warehouse_transfers (to_warehouse_id);
CREATE INDEX IF NOT EXISTS idx_wht_tgl    ON warehouse_transfers (tanggal);
CREATE INDEX IF NOT EXISTS idx_whti_tr    ON warehouse_transfer_items (transfer_id);

COMMIT;

-- Verifikasi
SELECT table_name FROM information_schema.tables
WHERE table_schema = 'public'
  AND table_name IN ('warehouse_transfers', 'warehouse_transfer_items')
ORDER BY table_name;
