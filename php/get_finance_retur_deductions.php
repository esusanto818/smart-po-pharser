<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/db.php';

try {
    $pdo = getDbConnection();

    // Ambil seluruh dokumen retur yang terkait PO beserta item & harga PO-nya
    $stmt = $pdo->query("
        SELECT 
            vr.id,
            vr.no_retur,
            vr.po_id,
            COALESCE(NULLIF(TRIM(vr.no_po), ''), po.no_po) AS no_po,
            UPPER(COALESCE(vr.status_retur, 'SIAP_KIRIM')) AS status_retur,
            COALESCE(vr.nilai_retur, 0) AS nilai_retur_header,
            COALESCE((
                SELECT SUM(vri.qty_retur * COALESCE(poi.harga_satuan, 0))
                FROM vendor_return_items vri
                LEFT JOIN purchase_order_items poi 
                    ON poi.po_id = COALESCE(vr.po_id, po.id) 
                    AND TRIM(poi.kode_barang) = TRIM(vri.kode_barang)
                WHERE vri.retur_id = vr.id
            ), 0) AS nilai_retur_calc,
            COALESCE((
                SELECT STRING_AGG(
                    TRIM(vri.kode_barang) || COALESCE(' - ' || NULLIF(TRIM(vri.nama_barang), ''), '') || ' (' || vri.qty_retur || ' ' || COALESCE(vri.satuan, 'unit') || ')',
                    ', '
                )
                FROM vendor_return_items vri
                WHERE vri.retur_id = vr.id
            ), '') AS items_summary
        FROM vendor_returns vr
        LEFT JOIN purchase_orders po ON po.id = vr.po_id OR TRIM(po.no_po) = TRIM(vr.no_po)
        ORDER BY vr.created_at ASC, vr.id ASC
    ");

    $byPo = [];
    while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $noPo = trim($r['no_po'] ?? '');
        if ($noPo === '') continue;

        $nilai = (float)$r['nilai_retur_header'] > 0 ? (float)$r['nilai_retur_header'] : (float)$r['nilai_retur_calc'];
        $status = $r['status_retur'];

        if (!isset($byPo[$noPo])) {
            $byPo[$noPo] = [
                'no_po' => $noPo,
                'po_id' => $r['po_id'],
                'total_potong_nota' => 0,
                'potong_nota_list' => [],
                'pending_retur_list' => []
            ];
        }

        $entry = [
            'no_retur' => $r['no_retur'],
            'status'   => $status,
            'nilai'    => $nilai,
            'items'    => $r['items_summary']
        ];

        if ($status === 'SELESAI_POTONG_NOTA') {
            $byPo[$noPo]['total_potong_nota'] += $nilai;
            $byPo[$noPo]['potong_nota_list'][] = $entry;
        } elseif (!in_array($status, ['SELESAI_DIGANTI', 'DIBATALKAN'], true)) {
            $byPo[$noPo]['pending_retur_list'][] = $entry;
        }
    }

    echo json_encode(['status' => 'success', 'deductions' => $byPo], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage(), 'deductions' => []]);
}
