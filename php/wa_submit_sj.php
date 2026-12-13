<?php
// Penggunaan: php wa_submit_sj.php "<requester_phone>" "<path_foto_cache>" "<no_sj>" "<no_po_opsional>" "<nama_barang>" "<qty>" "<tanggal_opsional>"
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

$reqPhone  = preg_replace('/\D+/', '', $argv[1] ?? '');
$cacheImg  = trim($argv[2] ?? '');
$noSj      = trim($argv[3] ?? '');
$noPoInput = strtoupper(trim($argv[4] ?? ''));
$itemQuery = trim($argv[5] ?? '');
$qtyTerima = (float)($argv[6] ?? 0);
$tglTerima = trim($argv[7] ?? date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tglTerima)) {
    $tglTerima = date('Y-m-d');
}

if ($reqPhone === '' || $noSj === '' || $qtyTerima <= 0) {
    echo "ERROR_INPUT: Nomor pengirim, No. SJ, dan Qty wajib valid.\n";
    exit(1);
}

$pdo = getDbConnection();

// 1. Cek requester di wa_users
$uStmt = $pdo->prepare("SELECT phone_number, full_name, role, COALESCE(is_active, TRUE) AS is_active FROM wa_users WHERE phone_number = :p");
$uStmt->execute([':p' => $reqPhone]);
$reqUser = $uStmt->fetch(PDO::FETCH_ASSOC);
if (!$reqUser || empty($reqUser['is_active'])) {
    echo "DITOLAK: Nomor $reqPhone belum terdaftar di wa_users.\n";
    exit(1);
}

// 2. Cek duplikasi SJ presisi di goods_receipts & wa_pending_approvals (AUD-WA-03)
$dupGrn = $pdo->prepare("SELECT no_grn FROM goods_receipts WHERE LOWER(TRIM(no_surat_jalan)) = LOWER(TRIM(:sj)) LIMIT 1");
$dupGrn->execute([':sj' => $noSj]);
if ($g = $dupGrn->fetch(PDO::FETCH_ASSOC)) {
    echo "DUPLIKAT: Surat Jalan $noSj sudah tercatat di {$g['no_grn']}.\n";
    exit(1);
}

$dupDraft = $pdo->prepare("
    SELECT draft_code FROM wa_pending_approvals
    WHERE status IN ('PENDING','PENDING_L1')
      AND LOWER(TRIM(payload_json::jsonb->>'no_surat_jalan')) = LOWER(TRIM(:sj))
    LIMIT 1
");
$dupDraft->execute([':sj' => $noSj]);
if ($d = $dupDraft->fetch(PDO::FETCH_ASSOC)) {
    echo "DUPLIKAT_DRAF: Surat Jalan $noSj sudah diajukan pada kode {$d['draft_code']} dan sedang menunggu SPV.\n";
    exit(0);
}

// 3. Auto-match PO aktif (RELEASED / PARTIAL) secara FIFO dengan filter gabungan (AUD-WA-01)
$sql = "
    SELECT po.id AS po_id, po.no_po, po.nama_proyek, po.nama_vendor,
           poi.kode_barang, mm.nama_barang, mm.satuan, poi.qty AS qty_po,
           COALESCE((
               SELECT SUM(gri.qty_diterima)
               FROM goods_receipt_items gri
               JOIN goods_receipts gr ON gr.id = gri.grn_id
               WHERE gr.po_id = po.id AND gri.kode_barang = poi.kode_barang
           ), 0) AS sudah_masuk
    FROM purchase_orders po
    JOIN purchase_order_items poi ON poi.po_id = po.id
    JOIN master_material mm ON mm.kode_barang = poi.kode_barang
    WHERE po.status IN ('RELEASED', 'PARTIAL')
";
$params = [];
if ($noPoInput !== '' && $noPoInput !== '-' && $noPoInput !== 'NONE') {
    $sql .= " AND UPPER(TRIM(po.no_po)) = :nopo";
    $params[':nopo'] = $noPoInput;
}
if ($itemQuery !== '' && strtoupper($itemQuery) !== 'NONE') {
    $sql .= " AND (mm.nama_barang ILIKE :item OR poi.kode_barang ILIKE :item)";
    $params[':item'] = '%' . $itemQuery . '%';
}
$sql .= " ORDER BY po.id ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

$matched = null;
$excessQty = 0.0;
$forceAcceptSisa = (($argv[8] ?? '') === 'ACCEPT_SISA');

foreach ($candidates as $row) {
    $sisa = (float)$row['qty_po'] - (float)$row['sudah_masuk'];
    if ($sisa > 0) {
        $matched = $row;
        if ($qtyTerima > $sisa + 0.0001) {
            $excessQty = $qtyTerima - $sisa;
            if (!$forceAcceptSisa) {
                $cacheChoice = [
                    'req_phone'  => $reqPhone,
                    'cache_img'  => $cacheImg,
                    'no_sj'      => $noSj,
                    'no_po'      => $row['no_po'],
                    'nama_barang'=> $row['nama_barang'],
                    'kode_barang'=> $row['kode_barang'],
                    'satuan'     => $row['satuan'],
                    'qty_po'     => (float)$row['qty_po'],
                    'sudah_masuk'=> (float)$row['sudah_masuk'],
                    'sisa_po'    => $sisa,
                    'qty_kirim'  => $qtyTerima,
                    'excess_qty' => $excessQty,
                    'tgl_terima' => $tglTerima
                ];
                file_put_contents("/tmp/hermes_over_delivery_{$reqPhone}.json", json_encode($cacheChoice));
                echo "⚠️ *TERDETEKSI LEBIH KIRIM (OVER-DELIVERY)*\n"
                   . "No. PO: *{$row['no_po']}* | No. SJ: *{$noSj}*\n"
                   . "Item: *{$row['kode_barang']} - {$row['nama_barang']}*\n"
                   . "Sisa Kuota PO: *{$sisa} {$row['satuan']}* | Dikirim: *{$qtyTerima} {$row['satuan']}* (+{$excessQty} {$row['satuan']})\n\n"
                   . "Pilih tindakan (sama seperti desktop):\n"
                   . "*1* - Terima Sesuai Sisa PO ({$sisa} {$row['satuan']}) & Auto-Retur Kelebihan (+{$excessQty} {$row['satuan']})\n"
                   . "*2* - Tolak Seluruh Surat Jalan";
                exit(0);
            }
            $qtyTerima = $sisa;
        }
        break;
    }
}

if (!$matched) {
    echo "TIDAK_COCOK: Tidak ditemukan PO aktif dengan sisa kuota untuk barang '$itemQuery' (qty: $qtyTerima).\n";
    exit(1);
}

$autoReturNote = '';
if ($excessQty > 0 && $forceAcceptSisa) {
    $noRetur = 'RTR-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -4));
    $insR = $pdo->prepare("INSERT INTO vendor_returns (no_retur, po_id, no_po, no_surat_jalan, nama_proyek, nama_vendor, jenis_retur, potong_stok, status_retur) VALUES (:nr, :pid, :npo, :nsj, :pry, :vnd, 'OVER_DELIVERY', FALSE, 'SIAP_KIRIM') RETURNING id");
    $insR->execute([':nr' => $noRetur, ':pid' => $matched['po_id'], ':npo' => $matched['no_po'], ':nsj' => $noSj, ':pry' => $matched['nama_proyek'] ?? '', ':vnd' => $matched['nama_vendor'] ?? 'Vendor']);
    $rId = intval($insR->fetchColumn());
    $pdo->prepare("INSERT INTO vendor_return_items (retur_id, kode_barang, nama_barang, qty_retur, satuan, alasan_detail) VALUES (:rid, :kd, :nm, :qty, :sat, 'Over-Delivery via WA GRN')")->execute([':rid' => $rId, ':kd' => $matched['kode_barang'], ':nm' => $matched['nama_barang'], ':qty' => $excessQty, ':sat' => $matched['satuan']]);
    $autoReturNote = " | OVER-DELIVERY +{$excessQty} {$matched['satuan']} otomatis dicatat ke Retur {$noRetur}";
}

$qtyPo       = (float)$matched['qty_po'];
$sudahMasuk  = (float)$matched['sudah_masuk'];
$sisaSetelah = $qtyPo - ($sudahMasuk + $qtyTerima);
$statusMatch = ($sisaSetelah <= 0.0001) ? 'FULL_MATCH' : 'PARTIAL_MATCH';

// 4. Salin foto bukti ke uploads/sj/
$buktiFotoRel = null;
if ($cacheImg !== '' && file_exists($cacheImg)) {
    $safeSj = preg_replace('/[^A-Za-z0-9_-]/', '_', $noSj);
    $fileName = "SJ_{$safeSj}_" . date('Ymd_His') . ".jpg";
    $destDir = dirname(__DIR__) . '/uploads/sj';
    if (!is_dir($destDir)) mkdir($destDir, 0777, true);
    $destPath = $destDir . '/' . $fileName;
    if (copy($cacheImg, $destPath)) {
        chmod($destPath, 0644);
        $buktiFotoRel = "uploads/sj/" . $fileName;
    }
}

// 5. Simpan draf ke wa_pending_approvals
$draftCode = 'DRAF-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
$payload = [
    'po_id'                  => (int)$matched['po_id'],
    'no_po'                  => $matched['no_po'],
    'no_surat_jalan'         => $noSj,
    'tanggal_terima'         => $tglTerima,
    'kode_barang'            => $matched['kode_barang'],
    'nama_barang'            => $matched['nama_barang'],
    'satuan'                 => $matched['satuan'],
    'qty_po'                 => $qtyPo,
    'sudah_diterima_sebelum' => $sudahMasuk,
    'qty_diterima'           => $qtyTerima,
    'sisa_setelah'           => max(0, $sisaSetelah),
    'status_match'           => $statusMatch,
    'bukti_foto'             => $buktiFotoRel,
    'catatan_audit'          => "Auto-match FIFO via WA oleh {$reqUser['full_name']}"
];

$ins = $pdo->prepare("
    INSERT INTO wa_pending_approvals (
        draft_code, request_type, requester_phone, status, current_level, max_level, payload_json, created_at
    ) VALUES (
        :code, 'GRN', :req, 'PENDING_L1', 1, 1, :payload, NOW()
    )
");
$ins->execute([
    ':code'    => $draftCode,
    ':req'     => $reqPhone,
    ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE)
]);

// 6. Kirim notifikasi WhatsApp non-blocking ke SPV (AUD-WA-05)
$spvStmt = $pdo->query("SELECT phone_number, full_name FROM wa_users WHERE UPPER(role) IN ('SUPERVISOR', 'APPROVER', 'DIREKTUR') AND COALESCE(is_active, TRUE) = TRUE ORDER BY CASE UPPER(role) WHEN 'SUPERVISOR' THEN 1 WHEN 'APPROVER' THEN 2 ELSE 3 END, phone_number LIMIT 1");
$spv = $spvStmt->fetch(PDO::FETCH_ASSOC);

if ($spv) {
    $spvPhone = $spv['phone_number'];
    $msgSpv = "[PERSETUJUAN GRN/RN] Kode: {$draftCode}\n"
            . "Pengaju: {$reqUser['full_name']} ({$reqPhone})\n"
            . "No. PO: {$matched['no_po']} | No. SJ: {$noSj}\n"
            . "Tanggal: {$tglTerima}\n\n"
            . "Daftar Item yang Harus Disetujui:\n"
            . "1. {$matched['kode_barang']} - {$matched['nama_barang']}\n"
            . "   Order PO: {$qtyPo} {$matched['satuan']} | Sudah Masuk: {$sudahMasuk} {$matched['satuan']}\n"
            . "   Diterima Sekarang: +{$qtyTerima} {$matched['satuan']} | Sisa PO: " . max(0, $sisaSetelah) . " {$matched['satuan']} ({$statusMatch})\n\n"
            . "Balas:\n"
            . "1 - Setuju\n"
            . "2 - Tolak\n"
            . "(Atau: 1 {$draftCode} / 2 {$draftCode})";

    $hermesBin = '/home/myadmin/.npm-global/bin/hermes';
    exec(sprintf('%s send --to %s %s > /dev/null 2>&1 &', $hermesBin, escapeshellarg("whatsapp:$spvPhone"), escapeshellarg($msgSpv)));
    echo "OK_SUBMITTED: Draf {$draftCode} tersimpan dan notifikasi persetujuan telah dikirim ke SPV ({$spvPhone}).\n";
} else {
    echo "WARNING: Draf {$draftCode} tersimpan, namun tidak ada APPROVER level 1 di wa_users.\n";
}
