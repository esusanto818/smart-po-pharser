-- ============================================================================
-- migration_warehouse_whr.sql
-- Tahap 1: Modul Warehouse (WHR) — skema + backfill GRN lama -> PUTAWAY_DONE
-- Database target: ai_integrator_test SAJA (isolasi proyek, lihat CLAUDE.md)
--
-- Tabel sudah tersedia di skema (warehouse_receipts, warehouse_receipt_items,
-- warehouse_stocks, master_warehouses, goods_receipts.putaway_status).
-- Migrasi ini idempoten (aman dijalankan berulang) dan hanya:
--   1. memastikan kolom & indeks pendukung,
--   2. backfill seluruh GRN lama (yang belum punya WHR) menjadi PUTAWAY_DONE
--      dengan membuat dokumen warehouse_receipts + warehouse_receipt_items
--      otomatis (warehouse default = WH-UTAMA / id 1) dan menambah
--      warehouse_stocks.stok_fisik.
-- ============================================================================

BEGIN;

-- 1. Pastikan kolom putaway_status pada goods_receipts (default PENDING_WH)
ALTER TABLE goods_receipts
    ADD COLUMN IF NOT EXISTS putaway_status VARCHAR(30) NOT NULL DEFAULT 'PENDING_WH';

-- 2. Indeks bantu pencarian GRN yang belum di-putaway
CREATE INDEX IF NOT EXISTS idx_grn_putaway_status
    ON goods_receipts (putaway_status);

-- 3. Backfill: untuk setiap GRN berstatus PENDING_WH (atau status lama lain
--    selain PUTAWAY_DONE) yang BELUM tercatat di warehouse_receipts,
--    buat dokumen WHR otomatis (no_wh_receive = WHR-<no_grn>) beserta item-nya,
--    lalu naikkan stok fisik warehouse_stocks dan tandai PUTAWAY_DONE.
DO $$
DECLARE
    r RECORD;
    whr_id INT;
    default_wh INT;
BEGIN
    SELECT id INTO default_wh FROM master_warehouses
    WHERE is_active = TRUE ORDER BY id ASC LIMIT 1;

    IF default_wh IS NULL THEN
        RAISE EXCEPTION 'Tidak ada gudang aktif di master_warehouses; backfill dibatalkan.';
    END IF;

    FOR r IN
        SELECT g.id AS grn_id, g.no_grn, g.po_id, g.tanggal_terima
        FROM goods_receipts g
        WHERE g.putaway_status <> 'PUTAWAY_DONE'
          AND NOT EXISTS (SELECT 1 FROM warehouse_receipts w WHERE w.grn_id = g.id)
        ORDER BY g.id ASC
    LOOP
        INSERT INTO warehouse_receipts
            (no_wh_receive, grn_id, no_grn, po_id, no_po, warehouse_id, tanggal_terima_aktual, penerima, catatan)
        SELECT 'WHR-' || r.no_grn, r.grn_id, r.no_grn, r.po_id,
               COALESCE(po.no_po, 'PO-' || r.po_id), default_wh, r.tanggal_terima,
               'BACKFILL MIGRASI', 'Backfill otomatis dari GRN (migration_warehouse_whr.sql)'
        FROM purchase_orders po WHERE po.id = r.po_id
        RETURNING id INTO whr_id;

        INSERT INTO warehouse_receipt_items (wh_receipt_id, warehouse_id, kode_barang, qty_diterima_wh)
        SELECT whr_id, default_wh, gri.kode_barang, gri.qty_diterima
        FROM goods_receipt_items gri
        WHERE gri.grn_id = r.grn_id;

        INSERT INTO warehouse_stocks (warehouse_id, kode_barang, stok_fisik, stok_allocated)
        SELECT default_wh, gri.kode_barang, SUM(gri.qty_diterima), 0
        FROM goods_receipt_items gri
        WHERE gri.grn_id = r.grn_id
        GROUP BY gri.kode_barang
        ON CONFLICT (warehouse_id, kode_barang)
        DO UPDATE SET stok_fisik = warehouse_stocks.stok_fisik + EXCLUDED.stok_fisik,
                      updated_at = now();

        UPDATE goods_receipts SET putaway_status = 'PUTAWAY_DONE' WHERE id = r.grn_id;
    END LOOP;
END $$;

COMMIT;

-- Verifikasi hasil backfill
SELECT putaway_status, COUNT(*) AS jumlah
FROM goods_receipts
GROUP BY putaway_status
ORDER BY putaway_status;
