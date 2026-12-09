-- Schema definitions for issue-process module
-- REKONSTRUKSI dari php/process_issue.php:8
CREATE TABLE IF NOT EXISTS material_issues (
    id SERIAL PRIMARY KEY,
    no_issue VARCHAR(50) UNIQUE NOT NULL,
    nama_proyek VARCHAR(150) NOT NULL,
    penerima_lapangan VARCHAR(150),
    tanggal_keluar DATE NOT NULL,
    catatan_ai TEXT,
    created_at TIMESTAMP DEFAULT NOW()
);

-- REKONSTRUKSI dari php/process_issue.php:17
CREATE TABLE IF NOT EXISTS material_issue_items (
    id SERIAL PRIMARY KEY,
    issue_id INTEGER REFERENCES material_issues(id) ON DELETE CASCADE,
    kode_barang VARCHAR(50) NOT NULL,
    qty_keluar NUMERIC NOT NULL
);