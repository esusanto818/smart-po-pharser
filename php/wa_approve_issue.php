<?php
// Penggunaan: php wa_approve_issue.php <nomor_pengirim> <aksi: SETUJU|TOLAK|LIST> [kode_draf_opsional]
//
// Output tokens Hermes yang DAPAT BERPADA (JANGAN ubah):
// OK_SUBMITTED, DITOLAK, DUPLIKAT, DUPLIKAT_DRAF, TIDAK_COCOK, WARNING, DRAF-XXXX
//
// Database: ai_integrator_test (material_issues, material_issue_items, master_material, wa_users, wa_pending_approvals)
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
    $rows = $pdo->query("SELECT draft_code, requester_phone, payload_json, created_at FROM wa_pending_approvals WHERE request_type = 'ISSUE' AND status IN ('PENDING', 'PENDING_L1') ORDER BY created_at ASC")->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) {
        echo "KOSONG: Tidak ada draf Issue menunggu persetujuan saat ini.\n";
        exit(0);
    }
    echo "DAFTAR ANTREAN PERSETUJUAN ISSUE (" . count($rows) . "):\n";
    foreach ($rows as $i => $r) {
        $p = json_decode($r['payload_json'], true);
        $no = $i + 1;
        echo "{$no}. [{$r['draft_code']}] No. Issue: {$p['no_issue']} | Proyek: {$p['nama_proyek']} | Item: {$p['kode_barang']} (+{$p['qty_keluar']})\n";
    }
    echo "\nBalas:\n1 - Setuju draf teratas (#1)\n2 - Tolak draf teratas (#1)\n(Atau: 1 DRAF-XXXX / 2 DRAF-XXXX)\n";
    exit(0);
}

if (!in_array($action, ['SETUJU', 'TOLAK'])) {
    echo "FORMAT_SALAH: Gunakan 1 (Setuju), 2 (Tolak), atau LIST.\n";
    exit(1);
}

$hermesBin = '/home/myadmin/.npm-global/bin/hermes';

// 3. Eksekusi dalam transaksi & row lock FOR UPDATE
$pdo->beginTransaction();
try {
    if ($code !== '') {
        $dStmt = $pdo->prepare("SELECT * FROM wa_pending_approvals WHERE draft_code = :c FOR UPDATE");
        $dStmt->execute([':c' => $code]);
    } else {
        $dStmt = $pdo->query("SELECT * FROM wa_pending_approvals WHERE request_type = 'ISSUE' AND status IN ('PENDING', 'PENDING_L1') ORDER BY created_at ASC LIMIT 1 FOR UPDATE");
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

    // Validasi stok sebelum setuju
    $kodeBarang = strtoupper(trim($p['kode_barang'] ?? ''));
    $qtyKeluar = floatval($p['qty_keluar'] ?? 0);

    if ($kodeBarang !== '' && $kodeBarang !== 'NONE' && $qtyKeluar > 0) {
        $stockStmt = $pdo->prepare("SELECT stok_gudang, COALESCE(stok_allocated, 0) AS stok_allocated FROM master_material WHERE UPPER(TRIM(kode_barang)) = :k FOR UPDATE");
        $stockStmt->execute([':k' => $kodeBarang]);
        $stokRow = $stockStmt->fetch(PDO::FETCH_ASSOC);

        if (!$stokRow) {
            $pdo->rollBack();
            echo "TIDAK_COCOK: Material {$kodeBarang} tidak ditemukan di master_material.\n";
            exit(1);
        }

        $stokFisik = floatval($stokRow['stok_gudang'] ?? 0);
        $sisaAlokasi = floatval($stokRow['stok_allocated'] ?? 0) - $qtyKeluar;

        if ($sisaAlokasi > $stokFisik + 0.0001) {
            $pdo->rollBack();
            echo "TIDAK_COCOK: Stok fisik {$kodeBarang} hanya {$stokFisik}, tidak cukup untuk -{$qtyKeluar}.\n";
            exit(1);
        }
    }

    if ($action === 'TOLAK') {
        $pdo->prepare("UPDATE wa_pending_approvals SET status = 'REJECTED', level1_approved_by = :spv, level1_approved_at = NOW() WHERE draft_code = :c")
            ->execute([':spv' => $sender, ':c' => $draftCode]);
        $pdo->commit();

        $msgReq = "❌ Permintaan Issue ({$p['no_issue']}) DITOLAK oleh SPV ({$draftCode}).";
        exec(sprintf('%s send --to %s %s > /dev/null 2>&1 &', $hermesBin, escapeshellarg("whatsapp:$reqPhone"), escapeshellarg($msgReq)));

        echo "OK_REJECTED: $draftCode berhasil ditolak. Notifikasi terkirim ke $reqPhone.\n";
        exit(0);
    }

    // Mode SETUJU: Simpan ke material_issues & material_issue_items
    $noIssue = $p['no_issue'] ?? ('ISS-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4)));
    $namaProyek = $p['nama_proyek'] ?? '';
    $penerima = $p['penerima_lapangan'] ?? 'Tim Lapangan';
    $tglKeluar = $p['tanggal_keluar'] ?? date('Y-m-d');

    // Cek duplikat SJ akhir
    $dupCheck = $pdo->prepare("SELECT id FROM material_issues WHERE LOWER(TRIM(no_issue)) = LOWER(TRIM(:no_issue)) LIMIT 1");
    $dupCheck->execute([':no_issue' => $noIssue]);
    if ($ex = $dupCheck->fetch(PDO::FETCH_ASSOC)) {
        $pdo->rollBack();
        echo "DUPLIKAT: No. Issue $noIssue sudah tercatat sebelumnya.\n";
        exit(1);
    }

    $pdo->prepare("
        INSERT INTO material_issues (no_issue, nama_proyek, penerima_lapangan, tanggal_keluar, catatan_ai, created_at)
        VALUES (:no_issue, :nama_proyek, :penerima, :tgl, :catatan, NOW())
    ")->execute([
        ':no_issue'   => $noIssue,
        ':nama_proyek' => $namaProyek,
        ':penerima'   => $penerima,
        ':tgl'        => $tglKeluar,
        ':catatan'    => "Approved via WA oleh {$user['full_name']} - " . ($p['catatan_audit'] ?? '')
    ]);

    // Potong stok jika ada item
    if ($kodeBarang !== '' && $kodeBarang !== 'NONE' && $qtyKeluar > 0) {
        $stmtUpdateStok = $pdo->prepare("
            UPDATE master_material
            SET stok_allocated = GREATEST(0, COALESCE(stok_allocated, 0) - :qty),
                stok_gudang = GREATEST(0, COALESCE(stok_gudang, 0) - :qty),
                updated_at = NOW()
            WHERE UPPER(TRIM(kode_barang)) = :k
        ");
        $stmtUpdateStok->execute([':qty' => $qtyKeluar, ':k' => $kodeBarang]);

        $stmtInsertItem = $pdo->prepare("
            INSERT INTO material_issue_items (issue_id, kode_barang, qty_keluar)
            VALUES ((SELECT id FROM material_issues WHERE no_issue = :no_issue), :kode_barang, :qty)
        ");
        $stmtInsertItem->execute([':no_issue' => $noIssue, ':kode_barang' => $kodeBarang, ':qty' => $qtyKeluar]);
    }

    // Update status draft
    $pdo->prepare("
        UPDATE wa_pending_approvals
        SET status = 'APPROVED', level1_approved_by = :spv, level1_approved_at = NOW()
        WHERE draft_code = :c
    ")->execute([':spv' => $sender, ':c' => $draftCode]);

    $pdo->commit();

    $msgReq = "✅ Disetujui SPV ($draftCode)!\nNo. Issue: $noIssue\nProyek: {$namaProyek}\nItem: {$kodeBarang} ({$qtyKeluar} unit)\nStok gudang telah dikurangi.";
    exec(sprintf('%s send --to %s %s > /dev/null 2>&1 &', $hermesBin, escapeshellarg("whatsapp:$reqPhone"), escapeshellarg($msgReq)));

    echo "OK_SUBMITTED: $draftCode -> $noIssue ({$kodeBarang} {$qtyKeluar} unit, Proyek: {$namaProyek}). Konfirmasi terkirim ke lapangan.\n";
    exit(0);
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    echo "ERROR_DB: " . $e->getMessage() . "\n";
    exit(1);
}