-- Schema definitions for smart-po-stock module
-- REKONSTRUKSI dari php/release_po.php:50
ALTER TABLE master_material ADD COLUMN IF NOT EXISTS stok_allocated NUMERIC DEFAULT 0;

-- REKONSTRUKSI dari php/release_po.php:52
CREATE TABLE IF NOT EXISTS stock_allocations (
    id SERIAL PRIMARY KEY,
    no_alokasi VARCHAR(40) NOT NULL,
    nama_proyek VARCHAR(150) NOT NULL,
    kode_barang VARCHAR(50) NOT NULL,
    nama_barang VARCHAR(150) NOT NULL,
    qty NUMERIC NOT NULL,
    satuan VARCHAR(30) DEFAULT '',
    created_at TIMESTAMP DEFAULT NOW()
);