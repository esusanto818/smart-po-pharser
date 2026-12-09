-- Schema definitions for finance-module
-- REKONSTRUKSI dari php/finance.api.php:17
CREATE TABLE IF NOT EXISTS finance_payments (
    id SERIAL PRIMARY KEY,
    no_bayar VARCHAR(50) UNIQUE NOT NULL,
    po_id INTEGER REFERENCES purchase_orders(id),
    no_po VARCHAR(30),
    nama_vendor VARCHAR(100),
    nama_proyek VARCHAR(100),
    jumlah NUMERIC(15,2) NOT NULL DEFAULT 0,
    metode VARCHAR(30) DEFAULT 'TRANSFER',
    tanggal_bayar DATE NOT NULL DEFAULT CURRENT_DATE,
    bukti_foto VARCHAR(255),
    catatan TEXT,
    draft_code VARCHAR(25),
    status VARCHAR(20) NOT NULL DEFAULT 'PAID',
    created_at TIMESTAMP DEFAULT NOW()
);