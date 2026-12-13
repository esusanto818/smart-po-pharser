<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/db.php';
$pdo = getDbConnection();

$pdo->exec("
    ALTER TABLE warehouse_receipts ADD COLUMN IF NOT EXISTS qc_status VARCHAR(30) DEFAULT 'PENDING_QC';
    CREATE TABLE IF NOT EXISTS qc_inspections (
        id SERIAL PRIMARY KEY,
        no_qc VARCHAR(50) UNIQUE NOT NULL,
        wh_receipt_id INTEGER NOT NULL,
        no_wh_receive VARCHAR(60) NOT NULL,
        no_surat_jalan VARCHAR(80) DEFAULT '',
        no_po VARCHAR(60) DEFAULT '',
        nama_vendor VARCHAR(150) DEFAULT '',
        warehouse_id INTEGER NOT NULL,
        inspector VARCHAR(120) DEFAULT 'Tim QC',
        catatan TEXT DEFAULT '',
        created_at TIMESTAMP DEFAULT NOW()
    );
    CREATE TABLE IF NOT EXISTS qc_inspection_items (
        id SERIAL PRIMARY KEY,
        qc_id INTEGER REFERENCES qc_inspections(id) ON DELETE CASCADE,
        kode_barang VARCHAR(50) NOT NULL,
        nama_barang VARCHAR(150) NOT NULL,
        qty_checked NUMERIC NOT NULL,
        qty_good NUMERIC NOT NULL DEFAULT 0,
        qty_reject NUMERIC NOT NULL DEFAULT 0,
        satuan VARCHAR(30) DEFAULT '',
        alasan_reject TEXT DEFAULT '',
        retur_done BOOLEAN DEFAULT FALSE
    );
");

$method = $_SERVER['REQUEST_METHOD'];
$input = ($method === 'POST') ? (json_decode(file_get_contents('php://input'), true) ?? []) : [];
$action = $_GET['action'] ?? ($input['action'] ?? 'list');

try {
    if ($action === 'list') {
        $pending = $pdo->query("
            SELECT w.id, w.no_wh_receive, w.no_grn, w.no_po, w.warehouse_id,
                   COALESCE(g.no_surat_jalan, '') AS no_surat_jalan,
                   COALESCE(po.nama_vendor, '') AS nama_vendor,
                   COALESCE(po.nama_proyek, '') AS nama_proyek,
                   wh.kode_gudang, wh.nama_gudang,
                   TO_CHAR(w.tanggal_terima_aktual, 'DD-MM-YYYY') AS tgl_whr,
                   COALESCE(json_agg(json_build_object(
                       'kode_barang', i.kode_barang,
                       'nama_barang', COALESCE(mm.nama_barang, i.kode_barang),
                       'qty_whr', i.qty_diterima_wh,
                       'satuan', COALESCE(mm.satuan, '')
                   )) FILTER (WHERE i.id IS NOT NULL), '[]') AS items
            FROM warehouse_receipts w
            JOIN master_warehouses wh ON wh.id = w.warehouse_id
            LEFT JOIN goods_receipts g ON UPPER(TRIM(g.no_grn)) = UPPER(TRIM(w.no_grn))
            LEFT JOIN purchase_orders po ON UPPER(TRIM(po.no_po)) = UPPER(TRIM(w.no_po))
            LEFT JOIN warehouse_receipt_items i ON i.wh_receipt_id = w.id
            LEFT JOIN master_material mm ON UPPER(TRIM(mm.kode_barang)) = UPPER(TRIM(i.kode_barang))
            WHERE COALESCE(w.qc_status, 'PENDING_QC') = 'PENDING_QC'
            GROUP BY w.id, g.no_surat_jalan, po.nama_vendor, po.nama_proyek, wh.kode_gudang, wh.nama_gudang
            ORDER BY w.id DESC
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($pending as &$p) { $p['items'] = json_decode($p['items'], true) ?: []; }

        $history = $pdo->query("
            SELECT q.*, wh.kode_gudang, wh.nama_gudang,
                   TO_CHAR(q.created_at, 'DD-MM-YYYY HH24:MI') AS waktu_qc,
                   COALESCE(STRING_AGG(qi.kode_barang || ': Bagus ' || qi.qty_good || ', Jelek ' || qi.qty_reject || ' ' || qi.satuan, ' | '), '-') AS ringkasan
            FROM qc_inspections q
            LEFT JOIN master_warehouses wh ON wh.id = q.warehouse_id
            LEFT JOIN qc_inspection_items qi ON qi.qc_id = q.id
            GROUP BY q.id, wh.kode_gudang, wh.nama_gudang
            ORDER BY q.id DESC LIMIT 50
        ")->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode(['status' => 'success', 'pending_whr' => $pending, 'history' => $history]);
        exit;
    }

    if ($action === 'submit_qc' && $method === 'POST') {
        $whrId = intval($input['wh_receipt_id'] ?? 0);
        $inspector = trim((string)($input['inspector'] ?? 'Tim QC'));
        $catatan = trim((string)($input['catatan'] ?? ''));
        $items = $input['items'] ?? [];
        if ($whrId <= 0 || empty($items)) throw new Exception('Pilih dokumen WHR dan isi pemeriksaan item.');

        $pdo->beginTransaction();
        $stW = $pdo->prepare("
            SELECT w.*, COALESCE(g.no_surat_jalan, '') AS no_surat_jalan, COALESCE(po.nama_vendor, '') AS nama_vendor
            FROM warehouse_receipts w
            LEFT JOIN goods_receipts g ON UPPER(TRIM(g.no_grn)) = UPPER(TRIM(w.no_grn))
            LEFT JOIN purchase_orders po ON UPPER(TRIM(po.no_po)) = UPPER(TRIM(w.no_po))
            WHERE w.id = :id FOR UPDATE OF w
        ");
        $stW->execute([':id' => $whrId]);
        $whr = $stW->fetch(PDO::FETCH_ASSOC);
        if (!$whr) throw new Exception('Dokumen Warehouse Receipt (WHR) tidak ditemukan.');

        $noQc = 'QC-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -4));
        $insQ = $pdo->prepare("
            INSERT INTO qc_inspections (no_qc, wh_receipt_id, no_wh_receive, no_surat_jalan, no_po, nama_vendor, warehouse_id, inspector, catatan)
            VALUES (:nqc, :wid, :nwh, :nsj, :npo, :vnd, :whid, :insp, :cat) RETURNING id
        ");
        $insQ->execute([
            ':nqc' => $noQc, ':wid' => $whrId, ':nwh' => $whr['no_wh_receive'],
            ':nsj' => $whr['no_surat_jalan'], ':npo' => $whr['no_po'], ':vnd' => $whr['nama_vendor'],
            ':whid' => $whr['warehouse_id'], ':insp' => $inspector, ':cat' => $catatan
        ]);
        $qcId = intval($insQ->fetchColumn());

        $insIt = $pdo->prepare("
            INSERT INTO qc_inspection_items (qc_id, kode_barang, nama_barang, qty_checked, qty_good, qty_reject, satuan, alasan_reject)
            VALUES (:qid, :kd, :nm, :chk, :gd, :rj, :sat, :als)
        ");

        $totalReject = 0;
        foreach ($items as $it) {
            $gd = max(0, floatval($it['qty_good'] ?? 0));
            $rj = max(0, floatval($it['qty_reject'] ?? 0));
            $chk = $gd + $rj;
            if ($chk <= 0) continue;
            $totalReject += $rj;
            $insIt->execute([
                ':qid' => $qcId, ':kd' => $it['kode_barang'], ':nm' => $it['nama_barang'],
                ':chk' => $chk, ':gd' => $gd, ':rj' => $rj,
                ':sat' => $it['satuan'] ?? '', ':als' => trim((string)($it['alasan_reject'] ?? ''))
            ]);
        }

        $finalQcStatus = ($totalReject > 0) ? 'QC_PARTIAL_REJECT' : 'QC_PASSED';
        $pdo->prepare("UPDATE warehouse_receipts SET qc_status = :st WHERE id = :id")
            ->execute([':st' => $finalQcStatus, ':id' => $whrId]);

        $pdo->commit();
        echo json_encode([
            'status' => 'success',
            'message' => "Inspeksi $noQc tersimpan." . ($totalReject > 0 ? " Terdapat item Jelek/Reject ($totalReject) yang siap diproses di menu Retur." : " Semua material BAGUS & siap di-Issue ke proyek."),
            'has_reject' => ($totalReject > 0)
        ]);
        exit;
    }
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
