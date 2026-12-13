<?php
header('Content-Type: application/json');
require_once __DIR__ . '/db.php';

try {
    $pdo = getDbConnection();

    // Ambil seluruh alokasi urut kronologis
    $allocStmt = $pdo->query("
        SELECT 
            sa.id,
            sa.no_alokasi,
            TRIM(sa.nama_proyek) AS nama_proyek,
            TRIM(sa.kode_barang) AS kode_barang,
            COALESCE(NULLIF(TRIM(sa.nama_barang), ''), mm.nama_barang, sa.kode_barang) AS nama_barang,
            sa.qty,
            COALESCE(NULLIF(TRIM(sa.satuan), ''), mm.satuan, 'unit') AS satuan,
            sa.created_at
        FROM stock_allocations sa
        LEFT JOIN master_material mm ON TRIM(sa.kode_barang) = TRIM(mm.kode_barang)
        ORDER BY LOWER(TRIM(sa.nama_proyek)) ASC, TRIM(sa.kode_barang) ASC, sa.created_at ASC, sa.id ASC
    ");
    $allocs = $allocStmt->fetchAll(PDO::FETCH_ASSOC);

    // Ambil seluruh issue urut kronologis
    $issueStmt = $pdo->query("
        SELECT 
            mi.id,
            mi.no_issue,
            TRIM(mi.nama_proyek) AS nama_proyek,
            COALESCE(mi.penerima_lapangan, '-') AS penerima_lapangan,
            mi.tanggal_keluar,
            mi.created_at,
            TRIM(mii.kode_barang) AS kode_barang,
            mii.qty_keluar
        FROM material_issues mi
        JOIN material_issue_items mii ON mi.id = mii.issue_id
        ORDER BY COALESCE(mi.created_at, mi.tanggal_keluar::timestamp) ASC, mi.id ASC
    ");
    $issues = $issueStmt->fetchAll(PDO::FETCH_ASSOC);

    $projects = [];
    foreach ($allocs as $a) {
        $pKey = strtolower($a['nama_proyek']);
        $mKey = $a['kode_barang'];
        if (!isset($projects[$pKey])) {
            $projects[$pKey] = [
                'nama_proyek' => $a['nama_proyek'],
                'materials' => []
            ];
        }
        if (!isset($projects[$pKey]['materials'][$mKey])) {
            $projects[$pKey]['materials'][$mKey] = [
                'kode_barang' => $mKey,
                'nama_barang' => $a['nama_barang'],
                'satuan' => $a['satuan'],
                'total_alokasi' => 0,
                'total_issue' => 0,
                'sisa' => 0,
                'events' => []
            ];
        }

        $isFirst = ($projects[$pKey]['materials'][$mKey]['total_alokasi'] == 0);
        $qty = (float)$a['qty'];
        $projects[$pKey]['materials'][$mKey]['total_alokasi'] += $qty;
        $projects[$pKey]['materials'][$mKey]['events'][] = [
            'sort_ts' => strtotime($a['created_at']),
            'tanggal' => date('d-m-Y H:i', strtotime($a['created_at'])),
            'jenis' => $isFirst ? 'ALOKASI_AWAL' : 'TAMBAH_ALOKASI',
            'label' => $isFirst ? 'Alokasi Awal' : 'Tambah Alokasi',
            'ref' => $a['no_alokasi'],
            'qty' => $qty,
            'keterangan' => $isFirst ? 'Permintaan penyediaan awal proyek' : 'Penambahan kuota alokasi proyek'
        ];
    }

    foreach ($issues as $iss) {
        $pKey = strtolower($iss['nama_proyek']);
        $mKey = $iss['kode_barang'];
        if (!isset($projects[$pKey]['materials'][$mKey])) {
            continue;
        }
        $qtyOut = (float)$iss['qty_keluar'];
        $ts = strtotime($iss['created_at'] ?: $iss['tanggal_keluar']);
        $tglDisplay = $iss['created_at'] ? date('d-m-Y H:i', strtotime($iss['created_at'])) : date('d-m-Y', strtotime($iss['tanggal_keluar']));
        $projects[$pKey]['materials'][$mKey]['total_issue'] += $qtyOut;
        $projects[$pKey]['materials'][$mKey]['events'][] = [
            'sort_ts' => $ts,
            'tanggal' => $tglDisplay,
            'jenis' => 'ISSUE_KELUAR',
            'label' => 'Issue Keluar',
            'ref' => $iss['no_issue'],
            'qty' => -$qtyOut,
            'keterangan' => 'Dikirim ke: ' . $iss['penerima_lapangan']
        ];
    }

    $result = [];
    foreach ($projects as $p) {
        $matList = [];
        foreach ($p['materials'] as $m) {
            usort($m['events'], function($x, $y) { return $x['sort_ts'] <=> $y['sort_ts']; });
            $running = 0;
            foreach ($m['events'] as &$ev) {
                $running += $ev['qty'];
                $ev['saldo_setelah'] = $running;
            }
            $m['sisa'] = $m['total_alokasi'] - $m['total_issue'];
            $matList[] = $m;
        }
        $result[] = [
            'nama_proyek' => $p['nama_proyek'],
            'materials' => $matList
        ];
    }

    echo json_encode(['status' => 'success', 'projects' => $result]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
