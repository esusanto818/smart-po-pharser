<?php
// Penggunaan: php wa_approve.php <nomor_pengirim> <aksi: SETUJU|TOLAK|LIST> [kode_draf_opsional]
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

$sender = preg_replace('/\D+/', '', $argv[1] ?? '');
$action = strtoupper(trim($argv[2] ?? ''));
$code   = strtoupper(trim($argv[3] ?? ''));

if (in_array($action, ['1', 'YA', 'YES', 'ACC', 'OK', 'SETUJU'])) $action = 'SETUJU';
if (in_array($action, ['2', 'TIDAK', 'NO', 'REJECT', 'BATAL', 'TOLAK'])) $action = 'TOLAK';
if ($code !== '' && strpos($code, 'DRAF-') !== 0) $code = 'DRAF-' . $code;

$pdo = getDbConnection();

// 1. Validasi role APPROVER di wa_users
$uStmt = $pdo->prepare("SELECT phone_number, full_name, role, COALESCE(is_active, TRUE) AS is_active FROM wa_users WHERE phone_number = :p");
$uStmt->execute([':p' => $sender]);
$user = $uStmt->fetch(PDO::FETCH_ASSOC);

if (!$user || empty($user['is_active']) || !in_array(strtoupper($user['role']), ['APPROVER', 'SUPERVISOR', 'DIREKTUR'], true)) {
    echo "DITOLAK_AKSES: Nomor $sender bukan APPROVER terdaftar.\n";
    exit(1);
}

// 2. Mode LIST (Urut FIFO ASC)
if ($action === 'LIST') {
    $rows = $pdo->query("SELECT draft_code, requester_phone, payload_json, created_at FROM wa_pending_approvals WHERE status IN ('PENDING', 'PENDING_L1') ORDER BY created_at ASC")->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) {
        echo "KOSONG: Tidak ada draf menunggu persetujuan saat ini.\n";
        exit(0);
    }
    echo "DAFTAR ANTREAN PERSETUJUAN (" . count($rows) . "):\n";
    foreach ($rows as $i => $r) {
        $p = json_decode($r['payload_json'], true);
        $no = $i + 1;
        echo "{$no}. [{$r['draft_code']}] PO: {$p['no_po']} | SJ: {$p['no_surat_jalan']}\n";
        echo "   Item: {$p['kode_barang']} - {$p['nama_barang']} (+{$p['qty_diterima']} {$p['satuan']}, Sisa PO: {$p['sisa_setelah']})\n";
    }
    echo "\nBalas:\n1 - Setuju draf teratas (#1)\n2 - Tolak draf teratas (#1)\n(Atau: 1 DRAF-XXXX / 2 DRAF-XXXX)\n";
    exit(0);
}

if (!in_array($action, ['SETUJU', 'TOLAK'])) {
    echo "FORMAT_SALAH: Gunakan 1 (Setuju), 2 (Tolak), atau LIST.\n";
    exit(1);
}

$hermesBin = '/home/myadmin/.npm-global/bin/hermes';

// 3. Eksekusi dalam transaksi & row lock FOR UPDATE (AUD-WA-02 & AUD-WA-04)
$pdo->beginTransaction();
try {
    if ($code !== '') {
        $dStmt = $pdo->prepare("SELECT * FROM wa_pending_approvals WHERE draft_code = :c FOR UPDATE");
        $dStmt->execute([':c' => $code]);
    } else {
        $dStmt = $pdo->query("SELECT * FROM wa_pending_approvals WHERE status IN ('PENDING', 'PENDING_L1') ORDER BY created_at ASC LIMIT 1 FOR UPDATE");
    }
    $draft = $dStmt->fetch(PDO::FETCH_ASSOC);

    if (!$draft) {
        $pdo->rollBack();
        echo "TIDAK_DITEMUKAN: Tidak ada draf pending" . ($code ? " dengan kode $code" : "") . ".\n";
        exit(1);
    }
    if (!in_array($draft['status'], ['PENDING', 'PENDING_L1'])) {
        $pdo->rollBack();
        echo "SUDAH_DIPROSES: {$draft['draft_code']} sudah berstatus {$draft['status']}.\n";
        exit(0);
    }

    $draftCode = $draft['draft_code'];
    $p = json_decode($draft['payload_json'], true);
    $reqPhone = $draft['requester_phone'];

    if ($action === 'TOLAK') {
        $pdo->prepare("UPDATE wa_pending_approvals SET status = 'REJECTED', level1_approved_by = :spv, level1_approved_at = NOW() WHERE draft_code = :c")
            ->execute([':spv' => $sender, ':c' => $draftCode]);
        $pdo->commit();

        $msgReq = "❌ Permintaan GRN ({$p['no_po']}, SJ: {$p['no_surat_jalan']}) DITOLAK oleh SPV ({$draftCode}).";
        exec(sprintf('%s send --to %s %s > /dev/null 2>&1 &', $hermesBin, escapeshellarg("whatsapp:$reqPhone"), escapeshellarg($msgReq)));

        echo "OK_REJECTED: $draftCode berhasil ditolak. Notifikasi terkirim ke $reqPhone.\n";
        exit(0);
    }

    // Mode SETUJU: Cek duplikasi SJ akhir & re-validasi sisa kuota aktual (AUD-WA-02)
    $dupCheck = $pdo->prepare("SELECT no_grn FROM goods_receipts WHERE LOWER(TRIM(no_surat_jalan)) = LOWER(TRIM(:sj)) LIMIT 1");
    $dupCheck->execute([':sj' => $p['no_surat_jalan']]);
    if ($ex = $dupCheck->fetch(PDO::FETCH_ASSOC)) {
        $pdo->rollBack();
        echo "DUPLIKAT: Surat Jalan {$p['no_surat_jalan']} sudah tercatat di {$ex['no_grn']}.\n";
        exit(1);
    }

    $itemsList = (!empty($p['items']) && is_array($p['items'])) ? $p['items'] : [[
        'kode_barang'  => $p['kode_barang'],
        'satuan'       => $p['satuan'] ?? '',
        'qty_po'       => $p['qty_po'] ?? 0,
        'qty_diterima' => $p['qty_diterima'] ?? 0
    ]];

    $remStmt = $pdo->prepare("
        SELECT poi.qty - COALESCE((
            SELECT SUM(gri.qty_diterima)
            FROM goods_receipt_items gri
            JOIN goods_receipts gr ON gr.id = gri.grn_id
            WHERE gr.po_id = poi.po_id AND gri.kode_barang = poi.kode_barang
        ), 0) AS sisa_aktual
        FROM purchase_order_items poi
        WHERE poi.po_id = :po_id AND poi.kode_barang = :kd
    ");

    foreach ($itemsList as $it) {
        $remStmt->execute([':po_id' => $p['po_id'], ':kd' => $it['kode_barang']]);
        $sisaAktual = (float)$remStmt->fetchColumn();
        if ((float)$it['qty_diterima'] > $sisaAktual + 0.0001) {
            $pdo->rollBack();
            echo "OVER_RECEIPT: Sisa kuota aktual {$it['kode_barang']} tinggal {$sisaAktual}, tidak cukup untuk +{$it['qty_diterima']}.\n";
            exit(1);
        }
    }

    $noGrn = 'GRN-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
    $buktiFoto = $p['bukti_foto'] ?? null;

    $insGrn = $pdo->prepare("
        INSERT INTO goods_receipts (no_grn, po_id, no_surat_jalan, tanggal_terima, status_match, catatan_ai, bukti_foto, created_at)
        VALUES (:no_grn, :po_id, :no_sj, :tgl, :status_match, :catatan, :foto, NOW())
        RETURNING id
    ");
    $insGrn->execute([
        ':no_grn'       => $noGrn,
        ':po_id'        => $p['po_id'],
        ':no_sj'        => $p['no_surat_jalan'],
        ':tgl'          => $p['tanggal_terima'] ?? date('Y-m-d'),
        ':status_match' => $p['status_match'] ?? 'PARTIAL_MATCH',
        ':catatan'      => ($p['catatan_audit'] ?? '') . " [Approved SPV via WA $draftCode]",
        ':foto'         => $buktiFoto
    ]);
    $grnId = $insGrn->fetchColumn();

    $insIt = $pdo->prepare("INSERT INTO goods_receipt_items (grn_id, kode_barang, qty_po, qty_diterima, selisih) VALUES (:gid, :kd, :qpo, :qterima, :selisih)");
    $updMt = $pdo->prepare("UPDATE master_material SET stok_gudang = COALESCE(stok_gudang, 0) + :qty, updated_at = NOW() WHERE kode_barang = :kd");
    foreach ($itemsList as $it) {
        $qPo  = (float)($it['qty_po'] ?? 0);
        $qTer = (float)($it['qty_diterima'] ?? 0);
        $insIt->execute([':gid' => $grnId, ':kd' => $it['kode_barang'], ':qpo' => $qPo, ':qterima' => $qTer, ':selisih' => $qTer - $qPo]);
        $updMt->execute([':qty' => $qTer, ':kd' => $it['kode_barang']]);
    }
    $qtyDiterima = (float)($p['qty_diterima'] ?? 0);

    // Hitung status PO berdasarkan TOTAL sisa seluruh item pada po_id (AUD-WA-02)
    $totRemStmt = $pdo->prepare("
        SELECT COALESCE(SUM(GREATEST(0, poi.qty - COALESCE((
            SELECT SUM(gri.qty_diterima)
            FROM goods_receipt_items gri
            JOIN goods_receipts gr ON gr.id = gri.grn_id
            WHERE gr.po_id = poi.po_id AND gri.kode_barang = poi.kode_barang
        ), 0))), 0)
        FROM purchase_order_items poi
        WHERE poi.po_id = :po_id
    ");
    $totRemStmt->execute([':po_id' => $p['po_id']]);
    $totalSisaPo = (float)$totRemStmt->fetchColumn();

    $newPoStatus = ($totalSisaPo <= 0.0001) ? 'COMPLETED' : 'PARTIAL';
    $pdo->prepare("UPDATE purchase_orders SET status = :st WHERE id = :po_id")
        ->execute([':st' => $newPoStatus, ':po_id' => $p['po_id']]);

    $pdo->prepare("
        UPDATE wa_pending_approvals
        SET status = 'APPROVED', approved_l1_by = :spv, level1_approved_by = :spv, approved_l1_at = NOW(), level1_approved_at = NOW()
        WHERE draft_code = :c
    ")->execute([':spv' => $sender, ':c' => $draftCode]);

    $pdo->commit();

    $msgReq = "✅ Disetujui SPV ($draftCode)!\nNo. GRN: $noGrn\nPO: {$p['no_po']} | SJ: {$p['no_surat_jalan']}\nItem: {$p['kode_barang']} ({$p['nama_barang']}) +{$qtyDiterima} {$p['satuan']} masuk ke stok inventaris.";
    exec(sprintf('%s send --to %s %s > /dev/null 2>&1 &', $hermesBin, escapeshellarg("whatsapp:$reqPhone"), escapeshellarg($msgReq)));

    echo "OK_APPROVED: $draftCode -> $noGrn ({$p['kode_barang']} +{$qtyDiterima} {$p['satuan']}, Status PO: $newPoStatus). Konfirmasi terkirim ke lapangan.\n";
    exit(0);
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    echo "ERROR_DB: " . $e->getMessage() . "\n";
    exit(1);
}
