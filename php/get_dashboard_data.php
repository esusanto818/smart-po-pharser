<?php
require_once 'db.php';
header('Content-Type: application/json; charset=utf-8');

$pdo = getDbConnection();

try {
    $pdo->exec("ALTER TABLE master_material ADD COLUMN IF NOT EXISTS stok_allocated NUMERIC DEFAULT 0");

    // 1. Inventory + Hutang PO + Future PO (Aturan B)
    // Pastikan kolom PO untuk future_po
    $pdo->exec("ALTER TABLE purchase_order_items ADD COLUMN IF NOT EXISTS qty_kebutuhan_proyek NUMERIC DEFAULT 0");
    $pdo->exec("ALTER TABLE purchase_order_items ADD COLUMN IF NOT EXISTS qty_diterima NUMERIC DEFAULT 0");
    $pdo->exec("ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS print_count INTEGER DEFAULT 0");

    $inventory = $pdo->query("
        SELECT mm.kode_barang, mm.nama_barang, mm.satuan,
               COALESCE(mm.stok_gudang, 0) AS stok_gudang,
               COALESCE(mm.stok_allocated, 0) AS stok_allocated,
               -- total_alokasi aktif = stok_allocated (sudah dikunci penuh saat alokasi, Aturan B)
               COALESCE(mm.stok_allocated, 0) AS total_alokasi,
               -- hutang_po = alokasi yang belum ada stok fisiknya
               GREATEST(0, COALESCE(mm.stok_allocated, 0) - COALESCE(mm.stok_gudang, 0)) AS hutang_po,
               -- future_po = PO aktif yang belum diterima GRN
               COALESCE((
                   SELECT SUM(GREATEST(0, poi.qty - COALESCE(poi.qty_diterima, 0)))
                   FROM purchase_order_items poi
                   JOIN purchase_orders po ON po.id = poi.po_id
                   WHERE UPPER(TRIM(poi.kode_barang)) = UPPER(TRIM(mm.kode_barang))
                     AND po.status NOT IN ('COMPLETED','CANCELLED','REJECTED','CLOSED')
               ), 0) AS future_po,
               -- stok_free = stok fisik - total alokasi
               GREATEST(0, COALESCE(mm.stok_gudang, 0) - COALESCE(mm.stok_allocated, 0)) AS stok_free,
               mm.harga_satuan
        FROM master_material mm
        ORDER BY COALESCE(mm.stok_allocated, 0) DESC, mm.kode_barang ASC
        LIMIT 50
    ")->fetchAll(PDO::FETCH_ASSOC);

    // 2. PO terbaru
    $purchaseOrders = $pdo->query("
        SELECT po.id, po.no_po, po.nama_proyek, po.nama_vendor, po.tanggal_kirim,
               po.total_nilai, po.status, COALESCE(po.print_count, 0) AS print_count,
               TO_CHAR(po.created_at, 'DD-MM-YYYY HH24:MI') AS waktu_buat,
               COALESCE(STRING_AGG(poi.kode_barang || ' (' || poi.qty || ')', ', '), '-') AS daftar_item
        FROM purchase_orders po
        LEFT JOIN purchase_order_items poi ON poi.po_id = po.id
        GROUP BY po.id
        ORDER BY po.created_at DESC
        LIMIT 15
    ")->fetchAll(PDO::FETCH_ASSOC);

    // 3. Alokasi: per baris (bukan per grup) agar bisa Edit/Batal tiap baris
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS stock_allocations (
            id SERIAL PRIMARY KEY,
            no_alokasi VARCHAR(40) NOT NULL,
            nama_proyek VARCHAR(150) NOT NULL,
            kode_barang VARCHAR(50) NOT NULL,
            nama_barang VARCHAR(150) NOT NULL,
            qty NUMERIC NOT NULL,
            satuan VARCHAR(30) DEFAULT '',
            created_at TIMESTAMP DEFAULT NOW()
        )
    ");
    $allocRows = $pdo->query("
        SELECT sa.id, sa.no_alokasi, sa.nama_proyek, sa.kode_barang, sa.nama_barang,
               sa.qty, sa.satuan,
               TO_CHAR(sa.created_at, 'DD-MM-YYYY HH24:MI') AS waktu_alokasi,
               COALESCE((
                   SELECT SUM(mii.qty_keluar)
                   FROM material_issue_items mii
                   JOIN material_issues mi ON mii.issue_id = mi.id
                   WHERE LOWER(TRIM(mi.nama_proyek)) = LOWER(TRIM(sa.nama_proyek))
                     AND UPPER(TRIM(mii.kode_barang)) = UPPER(TRIM(sa.kode_barang))
               ), 0) AS sudah_issue,
               (sa.qty - COALESCE((
                   SELECT SUM(mii.qty_keluar)
                   FROM material_issue_items mii
                   JOIN material_issues mi ON mii.issue_id = mi.id
                   WHERE LOWER(TRIM(mi.nama_proyek)) = LOWER(TRIM(sa.nama_proyek))
                     AND UPPER(TRIM(mii.kode_barang)) = UPPER(TRIM(sa.kode_barang))
               ), 0)) AS sisa_alokasi
        FROM stock_allocations sa
        ORDER BY sa.created_at DESC
        LIMIT 100
    ")->fetchAll(PDO::FETCH_ASSOC);

    // 4. Daftar nama proyek unik untuk filter dropdown
    $projList = $pdo->query("
        SELECT DISTINCT nama_proyek FROM stock_allocations WHERE nama_proyek IS NOT NULL ORDER BY nama_proyek
    ")->fetchAll(PDO::FETCH_COLUMN);

    echo json_encode([
        'status'          => 'success',
        'inventory'       => $inventory,
        'purchase_orders' => $purchaseOrders,
        'allocations'     => $allocRows,
        'project_list'    => $projList ?: []
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Gagal memuat data monitoring: ' . $e->getMessage()]);
}