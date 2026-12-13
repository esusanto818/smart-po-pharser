<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/db.php';
$pdo = getDbConnection();

$pdo->exec("
    CREATE TABLE IF NOT EXISTS vendor_returns (
        id SERIAL PRIMARY KEY,
        no_retur VARCHAR(50) UNIQUE NOT NULL,
        wh_receipt_id INTEGER NULL,
        no_wh_receive VARCHAR(60) DEFAULT '',
        warehouse_id INTEGER NULL,
        po_id INTEGER NULL,
        no_po VARCHAR(50) DEFAULT '',
        no_surat_jalan VARCHAR(80) DEFAULT '',
        nama_proyek VARCHAR(150) DEFAULT '',
        nama_vendor VARCHAR(150) NOT NULL,
        jenis_retur VARCHAR(30) NOT NULL,
        potong_stok BOOLEAN DEFAULT TRUE,
        catatan TEXT DEFAULT '',
        print_count INTEGER DEFAULT 0,
        created_at TIMESTAMP DEFAULT NOW()
    );
    ALTER TABLE vendor_returns ADD COLUMN IF NOT EXISTS wh_receipt_id INTEGER NULL;
    ALTER TABLE vendor_returns ADD COLUMN IF NOT EXISTS no_wh_receive VARCHAR(60) DEFAULT '';
    ALTER TABLE vendor_returns ADD COLUMN IF NOT EXISTS warehouse_id INTEGER NULL;
    ALTER TABLE vendor_returns ADD COLUMN IF NOT EXISTS status_retur VARCHAR(30) DEFAULT 'SIAP_KIRIM';
    ALTER TABLE vendor_returns ADD COLUMN IF NOT EXISTS nilai_retur NUMERIC(15,2) DEFAULT 0;
    CREATE TABLE IF NOT EXISTS vendor_return_logs (
        id SERIAL PRIMARY KEY,
        retur_id INTEGER REFERENCES vendor_returns(id) ON DELETE CASCADE,
        no_retur VARCHAR(50) NOT NULL,
        aksi VARCHAR(60) NOT NULL,
        keterangan TEXT DEFAULT '',
        created_at TIMESTAMP DEFAULT NOW()
    );
    INSERT INTO vendor_return_logs (retur_id, no_retur, aksi, keterangan, created_at)
    SELECT vr.id, vr.no_retur, COALESCE(vr.status_retur, 'DIBUAT'),
           'Dokumen retur (' || vr.jenis_retur || ') untuk vendor ' || vr.nama_vendor || ' — Status: ' || COALESCE(vr.status_retur, 'SIAP_KIRIM'),
           vr.created_at
    FROM vendor_returns vr
    WHERE NOT EXISTS (SELECT 1 FROM vendor_return_logs l WHERE l.retur_id = vr.id);
    CREATE TABLE IF NOT EXISTS vendor_return_items (
        id SERIAL PRIMARY KEY,
        retur_id INTEGER REFERENCES vendor_returns(id) ON DELETE CASCADE,
        kode_barang VARCHAR(50) NOT NULL,
        nama_barang VARCHAR(150) NOT NULL,
        qty_retur NUMERIC NOT NULL CHECK (qty_retur > 0),
        satuan VARCHAR(30) DEFAULT '',
        alasan_detail TEXT DEFAULT ''
    );
");

$method = $_SERVER['REQUEST_METHOD'];
$input = ($method === 'POST') ? (json_decode(file_get_contents('php://input'), true) ?? []) : [];
$action = $_GET['action'] ?? ($input['action'] ?? 'list');

try {
    if ($action === 'list') {
        // Sumber Retur: Dokumen WHR + Surat Jalan Vendor + Item Reject QC / Stok Gudang
        $whrs = $pdo->query("
            SELECT w.id, w.no_wh_receive, w.no_grn, w.no_po, w.warehouse_id,
                   COALESCE(g.no_surat_jalan, '') AS no_surat_jalan,
                   COALESCE(po.nama_vendor, '') AS nama_vendor,
                   COALESCE(po.nama_proyek, '') AS nama_proyek,
                   wh.kode_gudang, wh.nama_gudang,
                   COALESCE(json_agg(json_build_object(
                       'kode_barang', i.kode_barang,
                       'nama_barang', COALESCE(mm.nama_barang, i.kode_barang),
                       'qty_whr', i.qty_diterima_wh,
                       'qty_reject', COALESCE(qci.qty_reject, 0),
                       'alasan_reject', COALESCE(qci.alasan_reject, ''),
                       'satuan', COALESCE(mm.satuan, '')
                   )) FILTER (WHERE i.id IS NOT NULL), '[]') AS items
            FROM warehouse_receipts w
            JOIN master_warehouses wh ON wh.id = w.warehouse_id
            LEFT JOIN goods_receipts g ON UPPER(TRIM(g.no_grn)) = UPPER(TRIM(w.no_grn))
            LEFT JOIN purchase_orders po ON UPPER(TRIM(po.no_po)) = UPPER(TRIM(w.no_po))
            LEFT JOIN warehouse_receipt_items i ON i.wh_receipt_id = w.id
            LEFT JOIN master_material mm ON UPPER(TRIM(mm.kode_barang)) = UPPER(TRIM(i.kode_barang))
            LEFT JOIN (
                SELECT qi.kode_barang, q.wh_receipt_id, SUM(qi.qty_reject) AS qty_reject, MAX(qi.alasan_reject) AS alasan_reject
                FROM qc_inspection_items qi
                JOIN qc_inspections q ON q.id = qi.qc_id
                WHERE qi.qty_reject > 0
                GROUP BY qi.kode_barang, q.wh_receipt_id
            ) qci ON qci.wh_receipt_id = w.id AND UPPER(TRIM(qci.kode_barang)) = UPPER(TRIM(i.kode_barang))
            GROUP BY w.id, g.no_surat_jalan, po.nama_vendor, po.nama_proyek, wh.kode_gudang, wh.nama_gudang
            ORDER BY w.id DESC LIMIT 60
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($whrs as &$w) { $w['items'] = json_decode($w['items'], true) ?: []; }

        $materials = $pdo->query("
            SELECT s.warehouse_id, wh.kode_gudang, wh.nama_gudang, s.kode_barang,
                   COALESCE(mm.nama_barang, s.kode_barang) AS nama_barang,
                   COALESCE(mm.satuan, '') AS satuan, s.stok_fisik
            FROM warehouse_stocks s
            JOIN master_warehouses wh ON wh.id = s.warehouse_id
            LEFT JOIN master_material mm ON UPPER(TRIM(mm.kode_barang)) = UPPER(TRIM(s.kode_barang))
            WHERE s.stok_fisik > 0
            ORDER BY wh.id ASC, s.kode_barang ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $returs = $pdo->query("
            SELECT vr.*, TO_CHAR(vr.created_at, 'DD-MM-YYYY HH24:MI') AS waktu_buat,
                   COALESCE(STRING_AGG(vri.kode_barang || ' - ' || vri.nama_barang || ' (' || vri.qty_retur || ' ' || vri.satuan || ')', ', '), '-') AS daftar_item
            FROM vendor_returns vr
            LEFT JOIN vendor_return_items vri ON vri.retur_id = vr.id
            GROUP BY vr.id
            ORDER BY vr.id DESC LIMIT 50
        ")->fetchAll(PDO::FETCH_ASSOC);

        $logs = $pdo->query("
            SELECT l.*, TO_CHAR(l.created_at, 'DD-MM-YYYY HH24:MI:SS') AS waktu_log
            FROM vendor_return_logs l
            ORDER BY l.id DESC LIMIT 100
        ")->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['status' => 'success', 'whr_list' => $whrs, 'wh_stocks' => $materials, 'returns' => $returs, 'logs' => $logs]);
        exit;
    }

    if ($action === 'update_status' && $method === 'POST') {
        $id = intval($input['id'] ?? 0);
        $newStatus = strtoupper(trim((string)($input['status_retur'] ?? '')));
        if ($id <= 0 || !in_array($newStatus, ['TUNGGU_PENGGANTI', 'SELESAI_DIGANTI', 'SELESAI_POTONG_NOTA'])) {
            throw new Exception('Parameter status retur tidak valid.');
        }

        $pdo->beginTransaction();
        $st = $pdo->prepare("SELECT * FROM vendor_returns WHERE id = :id FOR UPDATE");
        $st->execute([':id' => $id]);
        $ret = $st->fetch(PDO::FETCH_ASSOC);
        if (!$ret) throw new Exception('Dokumen retur tidak ditemukan.');

        if ($newStatus === 'SELESAI_DIGANTI' && ($ret['potong_stok'] === true || $ret['potong_stok'] === 't' || $ret['potong_stok'] == 1)) {
            $stIt = $pdo->prepare("SELECT kode_barang, qty_retur FROM vendor_return_items WHERE retur_id = :id");
            $stIt->execute([':id' => $id]);
            $whId = intval($ret['warehouse_id'] ?? 1) ?: 1;
            $addWh = $pdo->prepare("UPDATE warehouse_stocks SET stok_fisik = COALESCE(stok_fisik, 0) + :qty WHERE warehouse_id = :whid AND UPPER(TRIM(kode_barang)) = UPPER(TRIM(:kd))");
            $addMm = $pdo->prepare("UPDATE master_material SET stok_gudang = COALESCE(stok_gudang, 0) + :qty WHERE UPPER(TRIM(kode_barang)) = UPPER(TRIM(:kd))");
            foreach ($stIt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $addWh->execute([':qty' => $row['qty_retur'], ':whid' => $whId, ':kd' => $row['kode_barang']]);
                $addMm->execute([':qty' => $row['qty_retur'], ':kd' => $row['kode_barang']]);
            }
        }

        $nilaiRetur = 0;
        if ($newStatus === 'SELESAI_POTONG_NOTA') {
            $stVal = $pdo->prepare("
                SELECT COALESCE(SUM(vri.qty_retur * COALESCE(poi.harga_satuan, mm.harga_satuan, 0)), 0)
                FROM vendor_return_items vri
                LEFT JOIN purchase_orders po ON UPPER(TRIM(po.no_po)) = UPPER(TRIM(:npo))
                LEFT JOIN purchase_order_items poi ON poi.po_id = po.id AND UPPER(TRIM(poi.kode_barang)) = UPPER(TRIM(vri.kode_barang))
                LEFT JOIN master_material mm ON UPPER(TRIM(mm.kode_barang)) = UPPER(TRIM(vri.kode_barang))
                WHERE vri.retur_id = :rid
            ");
            $stVal->execute([':npo' => $ret['no_po'] ?? '', ':rid' => $id]);
            $nilaiRetur = floatval($stVal->fetchColumn());

            if ($nilaiRetur > 0 && trim((string)($ret['no_po'] ?? '')) !== '') {
                $pdo->prepare("
                    UPDATE purchase_orders
                    SET total_nilai = GREATEST(0, COALESCE(total_nilai, 0) - :nr)
                    WHERE UPPER(TRIM(no_po)) = UPPER(TRIM(:npo))
                ")->execute([':nr' => $nilaiRetur, ':npo' => $ret['no_po']]);
            }
        }

        $pdo->prepare("UPDATE vendor_returns SET status_retur = :st, nilai_retur = CASE WHEN :nr > 0 THEN :nr ELSE nilai_retur END WHERE id = :id")
            ->execute([':st' => $newStatus, ':nr' => $nilaiRetur, ':id' => $id]);
        $logDesc = ($newStatus === 'TUNGGU_PENGGANTI') ? 'Barang retur dikirim ke vendor (Menunggu Pengganti)'
            : (($newStatus === 'SELESAI_DIGANTI') ? 'Barang pengganti diterima di gudang WHR (Stok bertambah kembali)'
            : 'Retur selesai via Potong Tagihan Finance (Rp ' . number_format($nilaiRetur, 0, ',', '.') . ')');
        $pdo->prepare("INSERT INTO vendor_return_logs (retur_id, no_retur, aksi, keterangan) VALUES (:rid, :nr, :ak, :kt)")
            ->execute([':rid' => $id, ':nr' => $ret['no_retur'], ':ak' => $newStatus, ':kt' => $logDesc]);
        $pdo->commit();

        $msgMap = [
            'TUNGGU_PENGGANTI' => 'Status diperbarui: Barang dikirim ke vendor (Menunggu Barang Pengganti).',
            'SELESAI_DIGANTI' => 'Retur SELESAI: Barang pengganti diterima & stok gudang WHR otomatis bertambah.',
            'SELESAI_POTONG_NOTA' => 'Retur SELESAI: Tagihan PO di Finance otomatis dipotong sebesar Rp ' . number_format($nilaiRetur, 0, ',', '.') . '.'
        ];
        echo json_encode(['status' => 'success', 'message' => $msgMap[$newStatus]]);
        exit;
    }

    if ($action === 'create' && $method === 'POST') {
        $vendor = trim((string)($input['nama_vendor'] ?? ''));
        $jenis  = strtoupper(trim((string)($input['jenis_retur'] ?? 'REJECT_QC')));
        $items  = $input['items'] ?? [];
        if ($vendor === '' || empty($items)) throw new Exception('Nama Vendor dan minimal 1 item retur wajib diisi.');

        $whrId  = intval($input['wh_receipt_id'] ?? 0) ?: null;
        $noWhr  = trim((string)($input['no_wh_receive'] ?? ''));
        $whId   = intval($input['warehouse_id'] ?? 0) ?: 1;
        $noPo   = trim((string)($input['no_po'] ?? ''));
        $noSj   = trim((string)($input['no_surat_jalan'] ?? ''));
        $proyek = trim((string)($input['nama_proyek'] ?? ''));
        $potongStok = !empty($input['potong_stok']);

        $pdo->beginTransaction();
        $noRetur = 'RTR-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -4));
        $insHead = $pdo->prepare("
            INSERT INTO vendor_returns (no_retur, wh_receipt_id, no_wh_receive, warehouse_id, no_po, no_surat_jalan, nama_proyek, nama_vendor, jenis_retur, potong_stok)
            VALUES (:nr, :wid, :nwh, :whid, :npo, :nsj, :pry, :vnd, :jns, :ps) RETURNING id
        ");
        $insHead->execute([
            ':nr' => $noRetur, ':wid' => $whrId, ':nwh' => $noWhr, ':whid' => $whId,
            ':npo' => $noPo, ':nsj' => $noSj, ':pry' => $proyek, ':vnd' => $vendor,
            ':jns' => $jenis, ':ps' => $potongStok ? 't' : 'f'
        ]);
        $returId = intval($insHead->fetchColumn());

        $insItem = $pdo->prepare("INSERT INTO vendor_return_items (retur_id, kode_barang, nama_barang, qty_retur, satuan, alasan_detail) VALUES (:rid, :kd, :nm, :qty, :sat, :als)");
        $updWhStock = $pdo->prepare("UPDATE warehouse_stocks SET stok_fisik = GREATEST(0, COALESCE(stok_fisik, 0) - :qty) WHERE warehouse_id = :whid AND UPPER(TRIM(kode_barang)) = UPPER(TRIM(:kd))");
        $updMaster = $pdo->prepare("UPDATE master_material SET stok_gudang = GREATEST(0, COALESCE(stok_gudang, 0) - :qty) WHERE UPPER(TRIM(kode_barang)) = UPPER(TRIM(:kd))");

        foreach ($items as $it) {
            $qty = floatval($it['qty_retur'] ?? 0);
            if ($qty <= 0) continue;
            $insItem->execute([
                ':rid' => $returId, ':kd' => $it['kode_barang'], ':nm' => $it['nama_barang'],
                ':qty' => $qty, ':sat' => $it['satuan'] ?? '', ':als' => $it['alasan_detail'] ?? ''
            ]);
            if ($potongStok) {
                $updWhStock->execute([':qty' => $qty, ':whid' => $whId, ':kd' => $it['kode_barang']]);
                $updMaster->execute([':qty' => $qty, ':kd' => $it['kode_barang']]);
            }
        }
        $pdo->prepare("INSERT INTO vendor_return_logs (retur_id, no_retur, aksi, keterangan) VALUES (:rid, :nr, 'DIBUAT', :kt)")
            ->execute([':rid' => $returId, ':nr' => $noRetur, ':kt' => "Dokumen retur dibuat ($jenis) untuk vendor $vendor"]);
        $pdo->commit();
        echo json_encode(['status' => 'success', 'message' => "Dokumen Retur $noRetur tersimpan & stok gudang WHR telah diperbarui."]);
        exit;
    }
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
