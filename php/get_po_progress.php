<?php
header('Content-Type: application/json');
require_once __DIR__ . '/db.php';

try {
    $pdo = getDbConnection();
    // Hitung total qty order vs total qty diterima (GRN) per no_po
    $stmt = $pdo->query("
        SELECT 
            po.no_po,
            po.status,
            COALESCE(SUM(poi.qty), 0) AS total_order,
            COALESCE((
                SELECT SUM(gri.qty_diterima)
                FROM goods_receipt_items gri
                JOIN goods_receipts gr ON gr.id = gri.grn_id
                WHERE gr.po_id = po.id
            ), 0) AS total_terima
        FROM purchase_orders po
        LEFT JOIN purchase_order_items poi ON poi.po_id = po.id
        GROUP BY po.id, po.no_po, po.status
    ");
    $map = [];
    while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $ord = (float)$r['total_order'];
        $rcv = (float)$r['total_terima'];
        $sisa = max(0, $ord - $rcv);
        $map[trim($r['no_po'])] = [
            'status' => strtoupper(trim($r['status'])),
            'order'  => $ord,
            'terima' => $rcv,
            'sisa'   => $sisa
        ];
    }
    echo json_encode(['status' => 'success', 'progress' => $map]);
} catch (Exception $e) {
    echo json_encode(['status' => 'error', 'message' => $e->getMessage(), 'progress' => []]);
}
