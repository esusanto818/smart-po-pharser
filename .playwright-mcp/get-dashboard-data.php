<?php
require_once 'db.php';
header('Content-Type: application/json; charset=utf-8');

$pdo = getDbConnection();

try {
    // Pastikan kolom stok_allocated ada
    $pdo->exec("ALTER TABLE master_material ADD COLUMN IF NOT EXISTS stok_allocated NUMERIC DEFAULT 0");

    // 1. Ambil Data Inventory (urutkan yang ada alokasi di paling atas agar mudah dicek)
    $stmtInv = $pdo->query("
        SELECT 
            kode_barang,
            nama_barang,
            satuan,
            stok_gudang,
            COALESCE(stok_allocated, 0) AS stok_allocated,
            (stok_gudang - COALESCE(stok_allocated, 0)) AS stok_free,
            harga_satuan
        FROM master_material
        ORDER BY COALESCE(stok_allocated, 0) DESC, kode_barang ASC
        LIMIT 50
    ");
    $inventory = $stmtInv->fetchAll(PDO::FETCH_ASSOC);

    // 2. Ambil 15 Purchase Order Terbaru beserta ringkasan itemnya
    $stmtPo = $pdo->query("
        SELECT 
            po.id,
            po.no_po,
            po.nama_proyek,
            po.nama_vendor,
            po.tanggal_kirim,
            po.total_nilai,
            po.status,
            TO_CHAR(po.created_at, 'DD-MM-YYYY HH24:MI') AS waktu_buat,
            COALESCE(
                STRING_AGG(poi.kode_barang || ' (' || poi.qty || ')', ', '),
                '-'
            ) AS daftar_item
        FROM purchase_orders po
        LEFT JOIN purchase_order_items poi ON poi.po_id = po.id
        GROUP BY po.id
        ORDER BY po.created_at DESC
        LIMIT 15
    ");
    $purchaseOrders = $stmtPo->fetchAll(PDO::FETCH_ASSOC);

    // 3. Ambil 15 Riwayat Alokasi Stok Terbaru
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
    $stmtAllocHist = $pdo->query("
        SELECT
            no_alokasi,
            nama_proyek,
            TO_CHAR(MAX(created_at), 'DD-MM-YYYY HH24:MI') AS waktu_alokasi,
            STRING_AGG(kode_barang || ' - ' || nama_barang || ' (' || qty || ' ' || satuan || ')', ', ') AS daftar_item
        FROM stock_allocations
        GROUP BY no_alokasi, nama_proyek
        ORDER BY MAX(created_at) DESC
        LIMIT 15
    ");
    $allocations = $stmtAllocHist->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'status'          => 'success',
        'inventory'       => $inventory,
        'purchase_orders' => $purchaseOrders,
        'allocations'     => $allocations
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'status'  => 'error',
        'message' => 'Gagal memuat data monitoring: ' . $e->getMessage()
    ]);
}
