<?php
/**
 * warehouse.api.php — Modul Warehouse (WHR): Putaway, Master Gudang, Transfer.
 *
 * Database: ai_integrator_test SAJA (isolasi proyek, lihat CLAUDE.md).
 *
 * GET  ?action=list        -> JSON: daftar gudang (warehouses aktif untuk dropdown,
 *                             warehouses_all semua gudang aktif & nonaktif),
 *                             antrean GRN PENDING_WH, riwayat warehouse_receipts,
 *                             stok warehouse_stocks, 50 riwayat warehouse_transfers.
 * POST action=putaway      -> JSON body {grn_id, warehouse_id, penerima?, catatan?}
 *                             Membuat warehouse_receipts + warehouse_receipt_items,
 *                             menambah warehouse_stocks.stok_fisik, dan menandai
 *                             goods_receipts.putaway_status = 'PUTAWAY_DONE'.
 *                             Seluruh langkah dalam satu transaksi (all-or-nothing).
 * POST action=save_warehouse -> JSON body {id?, kode_gudang, nama_gudang, lokasi?, pic_gudang?, is_active?}
 *                             Tambah/edit master gudang (anti-duplikat kode_gudang).
 * POST action=toggle_warehouse -> JSON body {id}
 *                             Aktifkan/nonaktifkan gudang.
 * POST action=transfer     -> JSON body {from_warehouse_id, to_warehouse_id, pic_penerima?,
 *                             catatan?, items: [{kode_barang, qty}]}
 *                             Transaksi atomik: validasi gudang asal != tujuan,
 *                             qty <= stok_free gudang asal, kurangi stok_fisik asal,
 *                             tambah/upsert stok_fisik tujuan, simpan riwayat
 *                             warehouse_transfers + warehouse_transfer_items.
 */
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/db.php';

$pdo = getDbConnection();

/* ------------------------------ GET ------------------------------ */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $action = $_GET['action'] ?? 'list';

    try {
        // Daftar gudang aktif (pilihan gudang tujuan putaway / transfer)
        $warehouses = $pdo->query("
            SELECT id, kode_gudang, nama_gudang
            FROM master_warehouses
            WHERE is_active = TRUE
            ORDER BY id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        // Daftar SEMUA gudang (aktif & nonaktif) untuk master gudang
        $warehousesAll = $pdo->query("
            SELECT id, kode_gudang, nama_gudang, lokasi, pic_gudang, is_active,
                   TO_CHAR(created_at, 'DD-MM-YYYY HH24:MI') AS created_at
            FROM master_warehouses
            ORDER BY is_active DESC, id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        // Antrean putaway: GRN berstatus PENDING_WH
        $pendingGrn = $pdo->query("
            SELECT g.id, g.no_grn, g.no_surat_jalan,
                   TO_CHAR(g.tanggal_terima, 'DD-MM-YYYY') AS tanggal_terima,
                   po.no_po,
                   COALESCE((
                       SELECT string_agg(gri.kode_barang || ' x ' || gri.qty_diterima::text, ', ' ORDER BY gri.kode_barang)
                       FROM goods_receipt_items gri
                       WHERE gri.grn_id = g.id
                   ), '-') AS daftar_item
            FROM goods_receipts g
            JOIN purchase_orders po ON po.id = g.po_id
            WHERE g.putaway_status = 'PENDING_WH'
            ORDER BY g.tanggal_terima ASC, g.id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        // Riwayat putaway (warehouse_receipts terbaru)
        $whrHistory = $pdo->query("
            SELECT w.no_wh_receive,
                   TO_CHAR(w.tanggal_terima_aktual, 'DD-MM-YYYY') AS tanggal_terima_aktual,
                   w.no_grn, w.no_po,
                   wh.kode_gudang, wh.nama_gudang,
                   w.penerima, w.catatan,
                   COALESCE((
                       SELECT string_agg(i.kode_barang || ' x ' || i.qty_diterima_wh::text, ', ' ORDER BY i.kode_barang)
                       FROM warehouse_receipt_items i
                       WHERE i.wh_receipt_id = w.id
                   ), '-') AS daftar_item
            FROM warehouse_receipts w
            JOIN master_warehouses wh ON wh.id = w.warehouse_id
            ORDER BY w.tanggal_terima_aktual DESC, w.id DESC
            LIMIT 50
        ")->fetchAll(PDO::FETCH_ASSOC);

        // Stok per gudang (warehouse_stocks) + stok_free
        $stocks = $pdo->query("
            SELECT wh.kode_gudang, s.kode_barang,
                   COALESCE(mm.nama_barang, '-') AS nama_barang,
                   s.stok_fisik, s.stok_allocated,
                   (s.stok_fisik - s.stok_allocated) AS stok_free
            FROM warehouse_stocks s
            JOIN master_warehouses wh ON wh.id = s.warehouse_id
            LEFT JOIN master_material mm ON mm.kode_barang = s.kode_barang
            ORDER BY wh.kode_gudang ASC, s.kode_barang ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        // 50 riwayat transfer gudang terbaru
        $transferHistory = $pdo->query("
            SELECT t.id, t.no_transfer,
                   TO_CHAR(t.tanggal, 'DD-MM-YYYY') AS tanggal,
                   wf.kode_gudang AS from_kode, wf.nama_gudang AS from_nama,
                   wt.kode_gudang AS to_kode,   wt.nama_gudang AS to_nama,
                   t.pic_penerima, t.catatan, t.status,
                   COALESCE((
                       SELECT string_agg(i.kode_barang || ' x ' || i.qty_transfer::text, ', ' ORDER BY i.kode_barang)
                       FROM warehouse_transfer_items i
                       WHERE i.transfer_id = t.id
                   ), '-') AS daftar_item
            FROM warehouse_transfers t
            JOIN master_warehouses wf ON wf.id = t.from_warehouse_id
            JOIN master_warehouses wt ON wt.id = t.to_warehouse_id
            ORDER BY t.tanggal DESC, t.id DESC
            LIMIT 50
        ")->fetchAll(PDO::FETCH_ASSOC);

        
        // Riwayat mutasi gabungan (Putaway Masuk + Transfer Keluar/Masuk)
        $mutasiHistory = $pdo->query("
            SELECT * FROM (
                SELECT
                    w.tanggal_terima_aktual AS tgl_sort,
                    w.id AS id_sort,
                    TO_CHAR(w.tanggal_terima_aktual, 'DD-MM-YYYY') AS tanggal,
                    'PUTAWAY_IN' AS jenis,
                    w.no_wh_receive AS no_ref,
                    wh.kode_gudang,
                    i.kode_barang,
                    COALESCE(mm.nama_barang, '-') AS nama_barang,
                    i.qty_diterima_wh AS qty_masuk,
                    0::numeric AS qty_keluar,
                    COALESCE('GRN: ' || w.no_grn || COALESCE(' (' || NULLIF(w.catatan,'') || ')', ''), '-') AS keterangan
                FROM warehouse_receipt_items i
                JOIN warehouse_receipts w ON w.id = i.wh_receipt_id
                JOIN master_warehouses wh ON wh.id = w.warehouse_id
                LEFT JOIN master_material mm ON mm.kode_barang = i.kode_barang

                UNION ALL

                SELECT
                    t.tanggal AS tgl_sort,
                    t.id AS id_sort,
                    TO_CHAR(t.tanggal, 'DD-MM-YYYY') AS tanggal,
                    'TRANSFER_OUT' AS jenis,
                    t.no_transfer AS no_ref,
                    wf.kode_gudang,
                    i.kode_barang,
                    COALESCE(mm.nama_barang, '-') AS nama_barang,
                    0::numeric AS qty_masuk,
                    i.qty_transfer AS qty_keluar,
                    'Transfer ke ' || wt.kode_gudang || COALESCE(' (' || NULLIF(t.catatan,'') || ')', '') AS keterangan
                FROM warehouse_transfer_items i
                JOIN warehouse_transfers t ON t.id = i.transfer_id
                JOIN master_warehouses wf ON wf.id = t.from_warehouse_id
                JOIN master_warehouses wt ON wt.id = t.to_warehouse_id
                LEFT JOIN master_material mm ON mm.kode_barang = i.kode_barang

                UNION ALL

                SELECT
                    t.tanggal AS tgl_sort,
                    t.id AS id_sort,
                    TO_CHAR(t.tanggal, 'DD-MM-YYYY') AS tanggal,
                    'TRANSFER_IN' AS jenis,
                    t.no_transfer AS no_ref,
                    wt.kode_gudang,
                    i.kode_barang,
                    COALESCE(mm.nama_barang, '-') AS nama_barang,
                    i.qty_transfer AS qty_masuk,
                    0::numeric AS qty_keluar,
                    'Transfer dari ' || wf.kode_gudang || COALESCE(' (' || NULLIF(t.catatan,'') || ')', '') AS keterangan
                FROM warehouse_transfer_items i
                JOIN warehouse_transfers t ON t.id = i.transfer_id
                JOIN master_warehouses wf ON wf.id = t.from_warehouse_id
                JOIN master_warehouses wt ON wt.id = t.to_warehouse_id
                LEFT JOIN master_material mm ON mm.kode_barang = i.kode_barang

                UNION ALL

                SELECT
                    mi.tanggal_keluar AS tgl_sort,
                    mi.id AS id_sort,
                    TO_CHAR(mi.tanggal_keluar, 'DD-MM-YYYY') AS tanggal,
                    'ISSUE_OUT' AS jenis,
                    mi.no_issue AS no_ref,
                    'GLOBAL' AS kode_gudang,
                    mii.kode_barang,
                    COALESCE(mm.nama_barang, '-') AS nama_barang,
                    0::numeric AS qty_masuk,
                    mii.qty_keluar AS qty_keluar,
                    'Issue Proyek: ' || mi.nama_proyek || COALESCE(' (PIC: ' || NULLIF(mi.penerima_lapangan,'') || ')', '') AS keterangan
                FROM material_issue_items mii
                JOIN material_issues mi ON mi.id = mii.issue_id
                LEFT JOIN master_material mm ON mm.kode_barang = mii.kode_barang
            ) m
            ORDER BY m.tgl_sort DESC, m.id_sort DESC
            LIMIT 100
        ")->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'status'           => 'success',
            'warehouses'       => $warehouses,
            'warehouses_all'   => $warehousesAll,
            'pending_grn'      => $pendingGrn,
            'whr_history'      => $whrHistory,
            'stocks'           => $stocks,
            'transfer_history' => $transferHistory,
            'mutasi_history'   => $mutasiHistory,
        ], JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Gagal memuat data warehouse: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

/* ------------------------------ POST ------------------------------ */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Metode tidak diizinkan.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$input  = json_decode(file_get_contents('php://input'), true) ?: [];
$action = $input['action'] ?? '';

try {
    $allowed = ['putaway', 'save_warehouse', 'toggle_warehouse', 'transfer'];
    if (!in_array($action, $allowed, true)) throw new Exception('Aksi tidak valid.');

    /* ------------------ Aksi: save_warehouse (tambah/edit) ------------------ */
    if ($action === 'save_warehouse') {
        $id        = (int)($input['id'] ?? 0);
        $kode      = strtoupper(trim((string)($input['kode_gudang'] ?? '')));
        $nama      = trim((string)($input['nama_gudang'] ?? ''));
        $lokasi    = trim((string)($input['lokasi'] ?? ''));
        $pic       = trim((string)($input['pic_gudang'] ?? ''));
        $isActive  = !isset($input['is_active']) ? true : (bool)$input['is_active'];
        $isActiveP = $isActive ? 't' : 'f'; // pgsql boolean via prepared statement

        if ($kode === '' || $nama === '') throw new Exception('kode_gudang dan nama_gudang wajib diisi.');
        if (!preg_match('/^[A-Z0-9\-]{2,20}$/', $kode)) {
            throw new Exception('kode_gudang hanya boleh huruf besar, angka, dan strip (2-20 karakter).');
        }

        // Anti-duplikat: kode sama dipakai gudang lain (kecuali dirinya sendiri saat edit)
        $dup = $pdo->prepare("SELECT id, nama_gudang FROM master_warehouses WHERE kode_gudang = :k AND id <> :id");
        $dup->execute([':k' => $kode, ':id' => $id]);
        if ($row = $dup->fetch(PDO::FETCH_ASSOC)) {
            throw new Exception("Kode gudang {$kode} sudah dipakai gudang lain (id {$row['id']} - {$row['nama_gudang']}).");
        }

        if ($id > 0) {
            // Edit: pastikan gudang ada
            $cek = $pdo->prepare("SELECT id FROM master_warehouses WHERE id = :id");
            $cek->execute([':id' => $id]);
            if (!$cek->fetchColumn()) throw new Exception('Gudang tidak ditemukan.');
            $pdo->prepare("
                UPDATE master_warehouses
                SET kode_gudang = :k, nama_gudang = :n, lokasi = :l, pic_gudang = :p, is_active = :a
                WHERE id = :id
            ")->execute([':k' => $kode, ':n' => $nama, ':l' => $lokasi !== '' ? $lokasi : null,
                         ':p' => $pic !== '' ? $pic : null, ':a' => $isActiveP, ':id' => $id]);
            echo json_encode(['status' => 'success', 'message' => "Gudang {$kode} berhasil diperbarui.", 'id' => $id, 'mode' => 'edit'], JSON_UNESCAPED_UNICODE);
        } else {
            $pdo->prepare("
                INSERT INTO master_warehouses (kode_gudang, nama_gudang, lokasi, pic_gudang, is_active)
                VALUES (:k, :n, :l, :p, :a)
                RETURNING id
            ")->execute([':k' => $kode, ':n' => $nama, ':l' => $lokasi !== '' ? $lokasi : null,
                         ':p' => $pic !== '' ? $pic : null, ':a' => $isActiveP]);
            $newId = (int)$pdo->query("SELECT lastval()")->fetchColumn();
            echo json_encode(['status' => 'success', 'message' => "Gudang {$kode} ({$nama}) berhasil ditambahkan.", 'id' => $newId, 'mode' => 'add'], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    /* ------------------ Aksi: toggle_warehouse (aktif/nonaktif) ------------------ */
    if ($action === 'toggle_warehouse') {
        $id = (int)($input['id'] ?? 0);
        if ($id <= 0) throw new Exception('Parameter id wajib diisi.');

        $stmt = $pdo->prepare("SELECT id, kode_gudang, nama_gudang, is_active FROM master_warehouses WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $wh = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$wh) throw new Exception('Gudang tidak ditemukan.');

        // Lindungi gudang aktif terakhir agar selalu ada gudang aktif
        $newActive = ($wh['is_active'] === 't' || $wh['is_active'] === true || $wh['is_active'] === '1' || $wh['is_active'] === 1) ? false : true;
        if (!$newActive) {
            $activeCount = (int)$pdo->query("SELECT COUNT(*) FROM master_warehouses WHERE is_active = TRUE")->fetchColumn();
            if ($activeCount <= 1) throw new Exception('Tidak bisa menonaktifkan gudang aktif terakhir.');
        }

        $pdo->prepare("UPDATE master_warehouses SET is_active = :a WHERE id = :id")
            ->execute([':a' => $newActive ? 't' : 'f', ':id' => $id]);

        echo json_encode([
            'status' => 'success',
            'message' => "Gudang {$wh['kode_gudang']} kini " . ($newActive ? 'AKTIF' : 'NONAKTIF') . '.',
            'id' => $id, 'is_active' => $newActive,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    /* ------------------ Aksi: transfer antar gudang (atomik) ------------------ */
    if ($action === 'transfer') {
        $fromId = (int)($input['from_warehouse_id'] ?? 0);
        $toId   = (int)($input['to_warehouse_id'] ?? 0);
        $pic    = trim((string)($input['pic_penerima'] ?? ''));
        $catatan = trim((string)($input['catatan'] ?? ''));
        $items  = $input['items'] ?? [];

        if ($fromId <= 0 || $toId <= 0) throw new Exception('Parameter from_warehouse_id dan to_warehouse_id wajib diisi.');
        if ($fromId === $toId) throw new Exception('Gudang asal dan gudang tujuan tidak boleh sama.');
        if (!is_array($items) || count($items) === 0) throw new Exception('Daftar item transfer wajib diisi (minimal 1 barang).');

        // Validasi gudang asal & tujuan: ada dan aktif
        $whStmt = $pdo->prepare("SELECT id, kode_gudang, nama_gudang FROM master_warehouses WHERE id = :id AND is_active = TRUE");
        $whStmt->execute([':id' => $fromId]);
        $fromWh = $whStmt->fetch(PDO::FETCH_ASSOC);
        if (!$fromWh) throw new Exception('Gudang asal tidak ditemukan atau tidak aktif.');
        $whStmt->execute([':id' => $toId]);
        $toWh = $whStmt->fetch(PDO::FETCH_ASSOC);
        if (!$toWh) throw new Exception('Gudang tujuan tidak ditemukan atau tidak aktif.');

        // Normalisasi & validasi item: kode barang valid, qty > 0, agregasi duplikat
        $agg = [];
        foreach ($items as $it) {
            $kode = strtoupper(trim((string)($it['kode_barang'] ?? '')));
            $qty  = (float)($it['qty'] ?? 0);
            if ($kode === '') throw new Exception('kode_barang pada item tidak boleh kosong.');
            if ($qty <= 0) throw new Exception("Qty transfer untuk {$kode} harus lebih dari 0.");
            $agg[$kode] = ($agg[$kode] ?? 0) + $qty;
        }
        // Pastikan kode barang ada di master_material
        foreach (array_keys($agg) as $kode) {
            $cek = $pdo->prepare("SELECT 1 FROM master_material WHERE kode_barang = :k");
            $cek->execute([':k' => $kode]);
            if (!$cek->fetchColumn()) throw new Exception("Kode barang {$kode} tidak terdaftar di master_material.");
        }

        $pdo->beginTransaction();
        try {
            // Kunci baris stok asal (FOR UPDATE) agar stok_free konsisten saat transaksi berjalan bersamaan
            $stokStmt = $pdo->prepare("
                SELECT stok_fisik, stok_allocated
                FROM warehouse_stocks
                WHERE warehouse_id = :w AND kode_barang = :k
                FOR UPDATE
            ");
            foreach ($agg as $kode => $qty) {
                $stokStmt->execute([':w' => $fromId, ':k' => $kode]);
                $row = $stokStmt->fetch(PDO::FETCH_ASSOC);
                $stokFree = $row ? ((float)$row['stok_fisik'] - (float)$row['stok_allocated']) : 0;
                if ($qty > $stokFree) {
                    throw new Exception("Stok tidak cukup di {$fromWh['kode_gudang']} untuk {$kode}: diminta {$qty}, stok_free {$stokFree}.");
                }
            }

            // Nomor transfer unik: TRF-YYYYMMDD-####
            $prefix = 'TRF-' . date('Ymd') . '-';
            $last = $pdo->prepare("SELECT no_transfer FROM warehouse_transfers WHERE no_transfer LIKE :p ORDER BY no_transfer DESC LIMIT 1");
            $last->execute([':p' => $prefix . '%']);
            $lastNo = $last->fetchColumn();
            $seq = $lastNo ? (int)substr($lastNo, strlen($prefix)) + 1 : 1;
            $noTransfer = $prefix . str_pad((string)$seq, 4, '0', STR_PAD_LEFT);

            // 1. Header riwayat transfer
            $insT = $pdo->prepare("
                INSERT INTO warehouse_transfers
                    (no_transfer, from_warehouse_id, to_warehouse_id, tanggal, pic_penerima, catatan, status)
                VALUES (:n, :f, :t, CURRENT_DATE, :pic, :cat, 'DONE')
                RETURNING id
            ");
            $insT->execute([
                ':n' => $noTransfer, ':f' => $fromId, ':t' => $toId,
                ':pic' => $pic !== '' ? $pic : null, ':cat' => $catatan !== '' ? $catatan : null,
            ]);
            $transferId = (int)$insT->fetchColumn();

            // 2. Item transfer + kurangi stok asal + tambah stok tujuan (upsert)
            $insItem = $pdo->prepare("
                INSERT INTO warehouse_transfer_items (transfer_id, kode_barang, qty_transfer)
                VALUES (:tid, :k, :q)
            ");
            $decFrom = $pdo->prepare("
                UPDATE warehouse_stocks
                SET stok_fisik = stok_fisik - :q, updated_at = now()
                WHERE warehouse_id = :w AND kode_barang = :k
            ");
            $incTo = $pdo->prepare("
                INSERT INTO warehouse_stocks (warehouse_id, kode_barang, stok_fisik, stok_allocated, updated_at)
                VALUES (:w, :k, :q, 0, now())
                ON CONFLICT (warehouse_id, kode_barang)
                DO UPDATE SET stok_fisik = warehouse_stocks.stok_fisik + EXCLUDED.stok_fisik,
                              updated_at = now()
            ");
            foreach ($agg as $kode => $qty) {
                $insItem->execute([':tid' => $transferId, ':k' => $kode, ':q' => $qty]);
                $decFrom->execute([':q' => $qty, ':w' => $fromId, ':k' => $kode]);
                $incTo->execute([':w' => $toId, ':k' => $kode, ':q' => $qty]);
            }

            $pdo->commit();

            echo json_encode([
                'status' => 'success',
                'message' => "Transfer {$noTransfer} selesai: " . count($agg) . " barang dari {$fromWh['kode_gudang']} ke {$toWh['kode_gudang']}.",
                'no_transfer' => $noTransfer,
                'transfer_id' => $transferId,
                'from_warehouse_id' => $fromId,
                'to_warehouse_id' => $toId,
            ], JSON_UNESCAPED_UNICODE);
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        exit;
    }

    /* ------------------ Aksi: putaway ------------------ */
    $grnId       = (int)($input['grn_id'] ?? 0);
    $warehouseId = (int)($input['warehouse_id'] ?? 0);
    $penerima    = trim((string)($input['penerima'] ?? 'Staff Gudang'));
    $catatan     = trim((string)($input['catatan'] ?? ''));

    if ($grnId <= 0 || $warehouseId <= 0) throw new Exception('Parameter grn_id dan warehouse_id wajib diisi.');

    // Validasi GRN: harus ada dan masih PENDING_WH
    $grnStmt = $pdo->prepare("
        SELECT g.id, g.no_grn, g.po_id, g.putaway_status, po.no_po
        FROM goods_receipts g
        JOIN purchase_orders po ON po.id = g.po_id
        WHERE g.id = :id
    ");
    $grnStmt->execute([':id' => $grnId]);
    $grn = $grnStmt->fetch(PDO::FETCH_ASSOC);
    if (!$grn) throw new Exception('GRN tidak ditemukan.');
    if ($grn['putaway_status'] !== 'PENDING_WH') {
        throw new Exception('GRN ' . $grn['no_grn'] . ' sudah di-putaway (status: ' . $grn['putaway_status'] . ').');
    }

    // Validasi gudang: harus ada dan aktif
    $whStmt = $pdo->prepare("SELECT id, kode_gudang, nama_gudang FROM master_warehouses WHERE id = :id AND is_active = TRUE");
    $whStmt->execute([':id' => $warehouseId]);
    $wh = $whStmt->fetch(PDO::FETCH_ASSOC);
    if (!$wh) throw new Exception('Gudang tujuan tidak ditemukan atau tidak aktif.');

    $pdo->beginTransaction();

    // Cegah duplikat: GRN yang sudah punya dokumen WHR
    $dupStmt = $pdo->prepare("SELECT no_wh_receive FROM warehouse_receipts WHERE grn_id = :id");
    $dupStmt->execute([':id' => $grnId]);
    if ($dupStmt->fetchColumn()) throw new Exception('GRN ' . $grn['no_grn'] . ' sudah memiliki dokumen WHR (duplikat).');

    // Nomor WHR unik: WHR-<no_grn>, tambahkan suffix bila tabrakan
    $noWhr = 'WHR-' . $grn['no_grn'];
    $suffix = 2;
    $chk = $pdo->prepare("SELECT 1 FROM warehouse_receipts WHERE no_wh_receive = :n");
    while (true) {
        $chk->execute([':n' => $noWhr]);
        if (!$chk->fetchColumn()) break;
        $noWhr = 'WHR-' . $grn['no_grn'] . '-' . $suffix++;
    }

    // 1. Dokumen header warehouse_receipts
    $insWhr = $pdo->prepare("
        INSERT INTO warehouse_receipts
            (no_wh_receive, grn_id, no_grn, po_id, no_po, warehouse_id, tanggal_terima_aktual, penerima, catatan)
        VALUES
            (:nwr, :grn, :nogrn, :po, :nopo, :wh, CURRENT_DATE, :pen, :cat)
        RETURNING id
    ");
    $insWhr->execute([
        ':nwr'   => $noWhr,
        ':grn'   => $grnId,
        ':nogrn' => $grn['no_grn'],
        ':po'    => (int)$grn['po_id'],
        ':nopo'  => $grn['no_po'],
        ':wh'    => $warehouseId,
        ':pen'   => $penerima !== '' ? $penerima : 'Staff Gudang',
        ':cat'   => $catatan,
    ]);
    $whrId = (int)$insWhr->fetchColumn();

    // 2. Item WHR menyalin item GRN (qty_diterima > 0)
    $pdo->prepare("
        INSERT INTO warehouse_receipt_items (wh_receipt_id, warehouse_id, kode_barang, qty_diterima_wh)
        SELECT :whr, :wh, gri.kode_barang, gri.qty_diterima
        FROM goods_receipt_items gri
        WHERE gri.grn_id = :grn AND gri.qty_diterima > 0
    ")->execute([':whr' => $whrId, ':wh' => $warehouseId, ':grn' => $grnId]);

    // 3. Naikkan stok fisik per gudang (upsert)
    $pdo->prepare("
        INSERT INTO warehouse_stocks (warehouse_id, kode_barang, stok_fisik, stok_allocated, updated_at)
        SELECT :wh, gri.kode_barang, SUM(gri.qty_diterima), 0, now()
        FROM goods_receipt_items gri
        WHERE gri.grn_id = :grn AND gri.qty_diterima > 0
        GROUP BY gri.kode_barang
        ON CONFLICT (warehouse_id, kode_barang)
        DO UPDATE SET stok_fisik = warehouse_stocks.stok_fisik + EXCLUDED.stok_fisik,
                      updated_at = now()
    ")->execute([':wh' => $warehouseId, ':grn' => $grnId]);

    // 4. Tandai GRN selesai di-putaway
    $pdo->prepare("UPDATE goods_receipts SET putaway_status = 'PUTAWAY_DONE' WHERE id = :id")
        ->execute([':id' => $grnId]);

    $pdo->commit();

    echo json_encode([
        'status'        => 'success',
        'message'       => "Putaway {$grn['no_grn']} selesai: dokumen {$noWhr} dibuat di gudang {$wh['kode_gudang']} ({$wh['nama_gudang']}), stok fisik bertambah, GRN ditandai PUTAWAY_DONE.",
        'no_wh_receive' => $noWhr,
        'grn_id'        => $grnId,
        'warehouse_id'  => $warehouseId,
    ], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
