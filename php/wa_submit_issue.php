<?php
// Penggunaan: php wa_submit_issue.php "<requester_phone>" "<no_issue>" "<nama_proyek>" "<penerima_lapangan>" "<kode_barang>" "<qty_keluar>" "<tanggal_opsional>"
// Atau: php wa_submit_issue.php "<requester_phone>" "<no_issue>" "<payload_json>" "auto"
//
// Output tokens Hermes yang DAPAT BERPADA (JANGAN ubah):
// OK_SUBMITTED, DITOLAK, DUPLIKAT, DUPLIKAT_DRAF, TIDAK_COCOK, WARNING, DRAF-XXXX
//
// Database: ai_integrator_test (material_issues, material_issue_items, master_material, wa_users, wa_pending_approvals)
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

$reqPhone  = preg_replace('/\D+/', '', $argv[1] ?? '');
$noIssue   = trim(strtoupper($argv[2] ?? ''));
$namaProyek = trim($argv[3] ?? '');
$penerima  = trim($argv[4] ?? '');
$kodeBarang = trim($argv[5] ?? '');
$qtyKeluar = (float)($argv[6] ?? 0);
$tglKeluar = trim($argv[7] ?? date('Y-m-d'));

// Mode auto: payload JSON lengkap
if ($argv[4] === 'auto' && $argv[2] !== '') {
    $payloadJson = $argv[2] ?? '';
    $parsedPayload = json_decode($payloadJson, true);
    if ($parsedPayload) {
        $noIssue = strtoupper(trim($parsedPayload['no_issue'] ?? $argv[2]));
        $namaProyek = $parsedPayload['nama_proyek'] ?? '';
        $penerima = $parsedPayload['penerima_lapangan'] ?? 'Tim Lapangan';
        $tglKeluar = $parsedPayload['tanggal_keluar'] ?? date('Y-m-d');
    }
}

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tglKeluar)) {
    $tglKeluar = date('Y-m-d');
}

if ($reqPhone === '' || $noIssue === '') {
    echo "DITOLAK: Nomor pengirim dan No. Issue wajib disediakan.\n";
    exit(1);
}

if (empty($namaProyek)) {
    echo "DITOLAK: Nama Proyek wajib disebutkan.\n";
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

// 2. Cek duplikat No. Issue
$dupIssue = $pdo->prepare("SELECT no_issue FROM material_issues WHERE LOWER(TRIM(no_issue)) = LOWER(TRIM(:no_issue)) LIMIT 1");
$dupIssue->execute([':no_issue' => $noIssue]);
if ($g = $dupIssue->fetch(PDO::FETCH_ASSOC)) {
    echo "DUPLIKAT: No. Issue $noIssue sudah tercatat sebelumnya.\n";
    exit(1);
}

// 3. Cek duplikat di wa_pending_approvals (DRAFT)
$dupDraft = $pdo->prepare("
    SELECT draft_code FROM wa_pending_approvals
    WHERE status IN ('PENDING','PENDING_L1')
      AND LOWER(TRIM(payload_json::jsonb->>'no_issue')) = LOWER(TRIM(:no_issue))
    LIMIT 1
");
$dupDraft->execute([':no_issue' => $noIssue]);
if ($d = $dupDraft->fetch(PDO::FETCH_ASSOC)) {
    echo "DUPLIKAT_DRAF: No. Issue $noIssue sudah diajukan pada kode {$d['draft_code']} dan sedang menunggu SPV.\n";
    exit(0);
}

// 4. Validasi kode_barang dan stok
if ($kodeBarang !== '' && $kodeBarang !== 'NONE') {
    $kodeNorm = strtoupper(trim($kodeBarang));
    $stockStmt = $pdo->prepare("SELECT kode_barang, nama_barang, satuan, COALESCE(stok_gudang, 0) AS stok_gudang, COALESCE(stok_allocated, 0) AS stok_allocated FROM master_material WHERE UPPER(TRIM(kode_barang)) = :k");
    $stockStmt->execute([':k' => $kodeNorm]);
    $material = $stockStmt->fetch(PDO::FETCH_ASSOC);

    if (!$material) {
        echo "TIDAK_COCOK: Material '$kodeBarang' tidak ditemukan di master_material.\n";
        exit(1);
    }

    if ($qtyKeluar <= 0) {
        echo "TIDAK_COCOK: Qty keluar harus lebih dari 0.\n";
        exit(1);
    }
}

// 5. Buat draft di wa_pending_approvals
$draftCode = 'DRAF-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));

$payload = [
    'no_issue'          => $noIssue,
    'nama_proyek'       => $namaProyek,
    'penerima_lapangan' => $penerima ?: 'Tim Lapangan',
    'tanggal_keluar'    => $tglKeluar,
    'kode_barang'       => $kodeBarang,
    'qty_keluar'        => $qtyKeluar,
    'catatan_audit'     => "Pengajuan Issue oleh {$reqUser['full_name']}"
];

$pdo->prepare("
    INSERT INTO wa_pending_approvals (
        draft_code, request_type, requester_phone, status, current_level, required_levels, payload_json, created_at
    ) VALUES (
        :code, 'ISSUE', :req, 'PENDING_L1', 1, 1, :payload, NOW()
    )
")->execute([
    ':code'    => $draftCode,
    ':req'     => $reqPhone,
    ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE)
]);

// 6. Kirim notifikasi WhatsApp ke SPV
$spvStmt = $pdo->query("SELECT phone_number, full_name FROM wa_users WHERE UPPER(role) IN ('SUPERVISOR', 'APPROVER', 'DIREKTUR') AND COALESCE(is_active, TRUE) = TRUE ORDER BY CASE UPPER(role) WHEN 'SUPERVISOR' THEN 1 WHEN 'APPROVER' THEN 2 ELSE 3 END, phone_number LIMIT 1");
$spv = $spvStmt->fetch(PDO::FETCH_ASSOC);

if ($spv) {
    $spvPhone = $spv['phone_number'];
    $msgSpv = "[PERSETUJUAN ISSUE MATERIAL] Kode: {$draftCode}\n"
            . "Pengaju: {$reqUser['full_name']} ({$reqPhone})\n"
            . "No. Issue: {$noIssue}\n"
            . "Proyek: {$namaProyek}\n"
            . "Penerima: {$penerima}\n"
            . "Tanggal: {$tglKeluar}\n\n"
            . "Item:\n"
            . "1. {$kodeBarang} (Qty: {$qtyKeluar})\n\n"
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