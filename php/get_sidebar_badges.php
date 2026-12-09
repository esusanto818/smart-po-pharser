<?php
/**
 * get_sidebar_badges.php — Badge indikator real-time untuk Left Sidebar.
 *
 * GET (tanpa parameter) -> JSON:
 *   {
 *     "status": "success",
 *     "badges":   { "low_stock": n, "po_waiting_grn": n, "unpaid_invoices": n, "pending_approvals": n },
 *     "messages": { "low_stock": "...", "po_waiting_grn": "...", ... },  // teks tooltip (mengandung angka)
 *     "server_time": "..."
 *   }
 *
 * Makna tiap badge (dihitung dari database ai_integrator_test):
 *   - low_stock          : material dengan stok_free <= 0 (butuh pengadaan baru)
 *                          stok_free = stok_gudang - stok_allocated
 *                          (kolom min_stock tidak ada di skema, jadi cukup stok_free <= 0)
 *   - po_waiting_grn     : PO aktif yang BELUM selesai/dibatalkan, mis. RELEASED/PARTIAL
 *                          (UPPER(TRIM(status)) NOT IN ('COMPLETED','CANCELLED'));
 *                          jika semua PO COMPLETED hasilnya 0.
 *   - unpaid_invoices    : PO dengan sisa tagihan > 0 (belum lunas) — termasuk PO COMPLETED
 *   - pending_approvals  : antrean wa_pending_approvals berstatus PENDING_L1 / PENDING_L2
 *   - pending_putaway    : GRN berstatus PENDING_WH yang menunggu putaway ke gudang
 *                          (goods_receipts.putaway_status, modul Warehouse/WHR)
 */
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/db.php';

$badges = [
    'low_stock'         => 0,
    'po_waiting_grn'    => 0,
    'pending_putaway'   => 0,
    'unpaid_invoices'   => 0,
    'pending_approvals' => 0,
];

try {
    $pdo = getDbConnection();

    // Pastikan kolom stok_allocated tersedia (sama seperti get_dashboard_data.php)
    $pdo->exec("ALTER TABLE master_material ADD COLUMN IF NOT EXISTS stok_allocated NUMERIC DEFAULT 0");

    // low_stock: material dengan stok_free <= 0
    $badges['low_stock'] = (int)$pdo->query("
        SELECT COUNT(*)
        FROM master_material
        WHERE (stok_gudang - COALESCE(stok_allocated, 0)) <= 0
    ")->fetchColumn();

    // po_waiting_grn: PO aktif (bukan COMPLETED / CANCELLED) — menunggu penerimaan barang
    $badges['po_waiting_grn'] = (int)$pdo->query("
        SELECT COUNT(*)
        FROM purchase_orders
        WHERE UPPER(TRIM(status)) NOT IN ('COMPLETED', 'CANCELLED')
    ")->fetchColumn();

    // pending_putaway: GRN yang sudah diterima tapi belum ditempatkan ke gudang (WHR)
    $badges['pending_putaway'] = (int)$pdo->query("
        SELECT COUNT(*)
        FROM goods_receipts
        WHERE putaway_status = 'PENDING_WH'
    ")->fetchColumn();

    // unpaid_invoices: PO dengan sisa tagihan > 0 (belum lunas) — semua PO,
    // termasuk yang status barangnya sudah COMPLETED namun pembayarannya belum lunas
    $badges['unpaid_invoices'] = (int)$pdo->query("
        SELECT COUNT(*)
        FROM purchase_orders po
        WHERE (
            po.total_nilai
            - COALESCE((SELECT SUM(fp.jumlah) FROM finance_payments fp WHERE fp.po_id = po.id), 0)
        ) > 0
    ")->fetchColumn();

    // pending_approvals: draf approval WA yang masih menunggu (level 1 atau 2)
    $badges['pending_approvals'] = (int)$pdo->query("
        SELECT COUNT(*)
        FROM wa_pending_approvals
        WHERE UPPER(TRIM(status)) IN ('PENDING_L1', 'PENDING_L2')
    ")->fetchColumn();

    // Teks tooltip (mengandung angka aktual) untuk hover pada menu sidebar
    $messages = [
        'low_stock'         => $badges['low_stock'] . ' material stok free ≤ 0 (perlu pengadaan baru)',
        'po_waiting_grn'    => $badges['po_waiting_grn'] . ' PO aktif menunggu penerimaan barang (GRN)',
        'pending_putaway'   => $badges['pending_putaway'] . ' GRN menunggu putaway ke gudang (WHR)',
        'unpaid_invoices'   => $badges['unpaid_invoices'] . ' PO memiliki sisa tagihan belum lunas',
        'pending_approvals' => $badges['pending_approvals'] . ' draf approval WhatsApp menunggu persetujuan',
    ];

    echo json_encode([
        'status'      => 'success',
        'badges'      => $badges,
        'messages'    => $messages,
        'server_time' => date('c'),
    ], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'status'  => 'error',
        'message' => 'Gagal memuat badge sidebar: ' . $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
