<?php
// Penggunaan: php wa_approve.php <nomor_pengirim> <aksi: SETUJU|TOLAK|LIST> [kode_draf_opsional]
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

$sender = preg_replace('/\D+/', '', $argv[1] ?? '');
$action = strtoupper(trim($argv[2] ?? ''));
$code   = strtoupper(trim($argv[3] ?? ''));

// Normalisasi shortcut angka & variasi ketik
if (in_array($action, ['1', 'YA', 'YES', 'ACC', 'OK', 'SETUJU'])) $action = 'SETUJU';
if (in_array($action, ['2', 'TIDAK', 'NO', 'REJECT', 'BATAL', 'TOLAK'])) $action = 'TOLAK';
if ($code !== '' && strpos($code, 'DRAF-') !== 0) $code = 'DRAF-' . $code;

$pdo = getDbConnection();

// 1. Validasi role APPROVER di wa_users
$uStmt = $pdo->prepare("SELECT phone_number, full_name, role, approval_level FROM wa_users WHERE phone_number = :p");
$uStmt->execute([':p' => $sender]);
$user = $uStmt->fetch(PDO::FETCH_ASSOC);

if (!$user || $user['role'] !== 'APPROVER' || (int)$user['approval_level'] < 1) {
    echo "DITOLAK_AKSES: Nomor $sender bukan APPROVER terdaftar.\n";
    exit(1);
}

// 2. Mode LIST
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
    echo "\nBalas:\n1 - Setuju draf terbaru\n2 - Tolak draf terbaru\n(Atau: 1 DRAF-XXXX / 2 DRAF-XXXX)\n";
    exit(0);
}

// 3. Ambil draf target (jika kode kosong, ambil draf PENDING_L1 terbaru)
if ($code !== '') {
    $dStmt = $pdo->prepare("SELECT * FROM wa_pending_approvals WHERE draft_code = :c");
    $dStmt->execute([':c' => $code]);
} else {
    $dStmt = $pdo->query("SELECT * FROM wa_pending_approvals WHERE status IN ('PENDING', 'PENDING_L1') ORDER BY created_at DESC LIMIT 1");
}
$draft = $dStmt->fetch(PDO::FETCH_ASSOC);

if (!$draft) {
    echo "TIDAK_DITEMUKAN: Tidak ada draf pending" . ($code ? " dengan kode $code" : "") . ".\n";
    exit(1);
}
if (!in_array($draft['status'], ['PENDING', 'PENDING_L1'])) {
    echo "SUDAH_DIPROSES: {$draft['draft_code']} sudah berstatus {$draft['status']}.\n";
    exit(0);
}

$draftCode = $draft['draft_code'];
$p = json_decode($draft['payload_json'], true);
$reqPhone = $draft['requester_phone'];
$hermesBin = '/home/myadmin/.npm-global/bin/hermes';

// 4. Eksekusi TOLAK
if ($action === 'TOLAK') {
    $pdo->prepare("UPDATE wa_pending_approvals SET status = 'REJECTED', approved_by = :spv, approved_at = NOW() WHERE draft_code = :c")
        ->execute([':spv' => $sender, ':c' => $draftCode]);

    $msgReq = "❌ Permintaan GRN ({$p['no_po']}, SJ: {$p['no_surat_jalan']}) DITOLAK oleh SPV ({$draftCode}).";
    exec(sprintf('%s send --to %s %s', $hermesBin, escapeshellarg("whatsapp:$reqPhone"), escapeshellarg($msgReq)));

    echo "OK_REJECTED: $draftCode berhasil ditolak. Notifikasi terkirim ke $reqPhone.\n";
    exit(0);
}

// 5. Eksekusi SETUJU (Transaksi Atomik)
if ($action === 'SETUJU') {
    $pdo->beginTransaction();
    try {
        $noGrn = 'GRN-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
        $buktiFoto = $p['bukti_foto'] ?? null;

        $insGrn = $pdo->prepare("
            INSERT INTO goods_receipts (no_grn, po_id, no_surat_jalan, tanggal_terima, status_match, catatan_ai, bukti_foto, created_at)
            VALUES (:no_grn, :po_id, :no_sj, :tgl, :status_match, :catatan, :foto, NOW())
            RETURNING id
        ");
        $insGrn->execute([
            ':no_grn' => $noGrn,
            ':po_id' => $p['po_id'],
            ':no_sj' => $p['no_surat_jalan'],
            ':tgl' => $p['tanggal_terima'] ?? date('Y-m-d'),
            ':status_match' => $p['status_match'] ?? 'PARTIAL_MATCH',
            ':catatan' => ($p['catatan_audit'] ?? '') . " [Approved SPV via WA $draftCode]",
            ':foto' => $buktiFoto
        ]);
        $grnId = $insGrn->fetchColumn();

        $itemsList = (!empty($p['items']) && is_array($p['items'])) ? $p['items'] : [[
            'kode_barang' => $p['kode_barang'],
            'satuan' => $p['satuan'] ?? '',
            'qty_po' => $p['qty_po'] ?? 0,
            'qty_diterima' => $p['qty_diterima'] ?? 0
        ]];
        $insIt = $pdo->prepare("INSERT INTO goods_receipt_items (grn_id, kode_barang, qty_po, qty_diterima, selisih) VALUES (:gid, :kd, :qpo, :qterima, :selisih)");
        $updMt = $pdo->prepare("UPDATE master_material SET stok_gudang = COALESCE(stok_gudang, 0) + :qty, updated_at = NOW() WHERE kode_barang = :kd");
        foreach ($itemsList as $it) {
            $qPo = (float)($it['qty_po'] ?? 0);
            $qTer = (float)($it['qty_diterima'] ?? 0);
            $insIt->execute([':gid' => $grnId, ':kd' => $it['kode_barang'], ':qpo' => $qPo, ':qterima' => $qTer, ':selisih' => $qTer - $qPo]);
            $updMt->execute([':qty' => $qTer, ':kd' => $it['kode_barang']]);
        }
        $qtyDiterima = (float)($p['qty_diterima'] ?? 0);

        $newPoStatus = ((float)($p['sisa_setelah'] ?? 1) <= 0) ? 'COMPLETED' : 'PARTIAL';
        $pdo->prepare("UPDATE purchase_orders SET status = :st WHERE id = :po_id")
            ->execute([':st' => $newPoStatus, ':po_id' => $p['po_id']]);

        $pdo->prepare("
            UPDATE wa_pending_approvals
            SET status = 'APPROVED', approved_l1_by = :spv, approved_by = :spv, approved_l1_at = NOW(), approved_at = NOW()
            WHERE draft_code = :c
        ")->execute([':spv' => $sender, ':c' => $draftCode]);

        $pdo->commit();

        $msgReq = "✅ Disetujui SPV ($draftCode)!\nNo. GRN: $noGrn\nPO: {$p['no_po']} | SJ: {$p['no_surat_jalan']}\nItem: {$p['kode_barang']} ({$p['nama_barang']}) +{$qtyDiterima} {$p['satuan']} masuk ke stok inventaris.";
        exec(sprintf('%s send --to %s %s', $hermesBin, escapeshellarg("whatsapp:$reqPhone"), escapeshellarg($msgReq)));

        echo "OK_APPROVED: $draftCode -> $noGrn ({$p['kode_barang']} +{$qtyDiterima} {$p['satuan']}, Status PO: $newPoStatus). Konfirmasi terkirim ke lapangan.\n";
        exit(0);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo "ERROR_DB: " . $e->getMessage() . "\n";
        exit(1);
    }
}

echo "FORMAT_SALAH: Gunakan 1 (Setuju), 2 (Tolak), atau LIST.\n";
