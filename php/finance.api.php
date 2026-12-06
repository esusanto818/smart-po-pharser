<?php
/**
 * finance.api.php — Modul Finance (Step 6): pencatatan pembayaran/kas keluar
 * yang terkait PO, lengkap dengan antrean approval WA dinamis (FINANCE).
 *
 * GET  ?action=load   -> ringkasan kas, daftar PO belum lunas, riwayat pembayaran, stok ringkas
 * POST action=audit   -> audit AI teks/foto nota pembayaran (opsional, bila AI aktif)
 * POST action=confirm -> catat pembayaran + buat draf wa_pending_approvals (request_type=FINANCE)
 *                        sesuai wa_approval_rules (1/2 level + min_amount_for_l2) lalu notifikasi WA.
 */
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/db.php';

$pdo = getDbConnection();

$pdo->exec("
    CREATE TABLE IF NOT EXISTS finance_payments (
        id SERIAL PRIMARY KEY,
        no_bayar VARCHAR(50) UNIQUE NOT NULL,
        po_id INTEGER REFERENCES purchase_orders(id),
        no_po VARCHAR(30),
        nama_vendor VARCHAR(100),
        nama_proyek VARCHAR(100),
        jumlah NUMERIC(15,2) NOT NULL DEFAULT 0,
        metode VARCHAR(30) DEFAULT 'TRANSFER',
        tanggal_bayar DATE NOT NULL DEFAULT CURRENT_DATE,
        bukti_foto VARCHAR(255),
        catatan TEXT,
        draft_code VARCHAR(25),
        status VARCHAR(20) NOT NULL DEFAULT 'PAID',
        created_at TIMESTAMP DEFAULT NOW()
    );
");

function sendWa(string $phone, string $msg): void {
    $hermesBin = '/home/myadmin/.npm-global/bin/hermes';
    if (!is_executable($hermesBin)) return;
    @exec(sprintf('%s send --to %s %s 2>/dev/null', $hermesBin, escapeshellarg('whatsapp:' . $phone), escapeshellarg($msg)));
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $action = $_GET['action'] ?? 'load';

    // Ringkasan kas
    $summary = $pdo->query("
        SELECT
            COALESCE(SUM(jumlah), 0) AS total_bayar,
            COUNT(*) AS jumlah_transaksi,
            COALESCE(SUM(jumlah) FILTER (WHERE DATE(tanggal_bayar) = CURRENT_DATE), 0) AS hari_ini
        FROM finance_payments
    ")->fetch(PDO::FETCH_ASSOC);

    // PO aktif (dengan data aging tagihan: tanggal acuan = GRN terakhir,
    // fallback tanggal kirim PO, lalu created_at; umur dihitung ke hari ini)
    $poOpen = $pdo->query("
        SELECT po.id, po.no_po, po.nama_proyek, po.nama_vendor, po.total_nilai, po.status,
               TO_CHAR(po.tanggal_kirim, 'DD-MM-YYYY') AS tanggal_po,
               COALESCE((SELECT SUM(fp.jumlah) FROM finance_payments fp WHERE fp.po_id = po.id), 0) AS sudah_bayar,
               TO_CHAR(COALESCE(
                   (SELECT MAX(g.tanggal_terima) FROM goods_receipts g WHERE g.po_id = po.id),
                   po.tanggal_kirim,
                   po.created_at::date
               ), 'DD-MM-YYYY') AS tanggal_acuan,
               (CURRENT_DATE - COALESCE(
                   (SELECT MAX(g.tanggal_terima) FROM goods_receipts g WHERE g.po_id = po.id),
                   po.tanggal_kirim,
                   po.created_at::date
               ))::int AS aging_hari
        FROM purchase_orders po
        WHERE po.status IN ('RELEASED', 'PARTIAL', 'COMPLETED')
        ORDER BY po.created_at DESC
        LIMIT 50
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Riwayat pembayaran
    $history = $pdo->query("
        SELECT no_bayar, no_po, nama_vendor, nama_proyek, jumlah, metode,
               TO_CHAR(tanggal_bayar, 'DD-MM-YYYY') AS tanggal_bayar,
               status, draft_code, catatan
        FROM finance_payments
        ORDER BY created_at DESC
        LIMIT 30
    ")->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'status'  => 'success',
        'summary' => $summary,
        'po_open' => $poOpen,
        'history' => $history
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ------------------------------ POST ------------------------------ */
$input  = json_decode(file_get_contents('php://input'), true) ?: [];
$action = $input['action'] ?? '';

try {
    if ($action === 'confirm') {
        $poId    = (int)($input['po_id'] ?? 0);
        $jumlah  = (float)($input['jumlah'] ?? 0);
        $metode  = strtoupper(trim($input['metode'] ?? 'TRANSFER'));
        $catatan = trim($input['catatan'] ?? '');
        $reqPhone = preg_replace('/\D+/', '', $input['requester_phone'] ?? '');

        if ($poId <= 0 || $jumlah <= 0) throw new Exception('Pilih PO dan isi jumlah pembayaran > 0.');

        $poStmt = $pdo->prepare("SELECT id, no_po, nama_proyek, nama_vendor, total_nilai, status FROM purchase_orders WHERE id = :id");
        $poStmt->execute([':id' => $poId]);
        $po = $poStmt->fetch(PDO::FETCH_ASSOC);
        if (!$po) throw new Exception('PO tidak ditemukan.');

        $pdo->beginTransaction();
        $noBayar = 'BYR-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));

        // 1. Catat pembayaran
        $ins = $pdo->prepare("
            INSERT INTO finance_payments (no_bayar, po_id, no_po, nama_vendor, nama_proyek, jumlah, metode, tanggal_bayar, catatan, status, created_at)
            VALUES (:nb, :po, :nopo, :vendor, :proyek, :jml, :met, CURRENT_DATE, :cat, 'PAID', NOW())
        ");
        $ins->execute([
            ':nb' => $noBayar, ':po' => $poId, ':nopo' => $po['no_po'],
            ':vendor' => $po['nama_vendor'], ':proyek' => $po['nama_proyek'],
            ':jml' => $jumlah, ':met' => $metode, ':cat' => $catatan
        ]);

        // 2. Tentukan aturan approval FINANCE secara DINAMIS dari wa_approval_rules
        $ruleStmt = $pdo->prepare("SELECT * FROM wa_approval_rules WHERE UPPER(request_type) = 'FINANCE' AND is_active = TRUE");
        $ruleStmt->execute();
        $rule = $ruleStmt->fetch(PDO::FETCH_ASSOC);

        $requiredLevels = 1;
        $level1Role = 'SUPERVISOR';
        $level2Role = 'DIREKTUR';
        if ($rule) {
            $requiredLevels = (int)$rule['approval_levels'];
            $level1Role = $rule['level1_role'];
            $level2Role = $rule['level2_role'] ?? 'DIREKTUR';
            // Batas nominal: jika > 0 dan jumlah melebihi batas ATAU aturannya memang 2 level → naik ke 2 level
            if ($requiredLevels === 2
                || ((float)$rule['min_amount_for_l2'] > 0 && $jumlah > (float)$rule['min_amount_for_l2'])) {
                $requiredLevels = 2;
            } else {
                $requiredLevels = 1;
            }
        }

        // 3. Buat draf approval
        $draftCode = 'DRAF-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
        $payload = [
            'no_bayar' => $noBayar, 'po_id' => $poId, 'no_po' => $po['no_po'],
            'nama_vendor' => $po['nama_vendor'], 'nama_proyek' => $po['nama_proyek'],
            'jumlah' => $jumlah, 'metode' => $metode, 'catatan' => $catatan
        ];
        $pdo->prepare("
            INSERT INTO wa_pending_approvals (draft_code, requester_phone, request_type, total_amount, payload_json, required_levels, current_level, status, created_at)
            VALUES (:c, :r, 'FINANCE', :amt, :p, :rl, 0, 'PENDING_L1', NOW())
        ")->execute([
            ':c' => $draftCode, ':r' => $reqPhone !== '' ? $reqPhone : 'WEB-UI',
            ':amt' => $jumlah, ':p' => json_encode($payload, JSON_UNESCAPED_UNICODE), ':rl' => $requiredLevels
        ]);
        $pdo->prepare("UPDATE finance_payments SET draft_code = :c WHERE no_bayar = :n")->execute([':c' => $draftCode, ':n' => $noBayar]);
        $pdo->commit();

        // 4. Kirim notifikasi WA ke semua user aktif ber-role level1_role (zero hardcode)
        $l1Stmt = $pdo->prepare("SELECT phone_number, full_name FROM wa_users WHERE role = :r AND is_active = TRUE ORDER BY phone_number");
        $l1Stmt->execute([':r' => $level1Role]);
        $approvers = $l1Stmt->fetchAll(PDO::FETCH_ASSOC);

        $msg = "[PERSETUJUAN FINANCE] Kode: {$draftCode}\n"
             . "No. Bayar: {$noBayar} | PO: {$po['no_po']} ({$po['nama_vendor']})\n"
             . "Proyek: {$po['nama_proyek']}\n"
             . "Jumlah: Rp " . number_format($jumlah, 2, ',', '.') . " via {$metode}\n"
             . "Level dibutuhkan: {$requiredLevels}\n\n"
             . "Balas: SETUJU {$draftCode} atau TOLAK {$draftCode} [alasan]";
        foreach ($approvers as $a) sendWa($a['phone_number'], $msg);

        echo json_encode([
            'status' => 'success',
            'message' => "Pembayaran {$noBayar} tercatat (Rp " . number_format($jumlah, 0, ',', '.') . "). Draf {$draftCode} menunggu {$requiredLevels} level approval ({$level1Role}" . ($requiredLevels === 2 ? " → {$level2Role}" : '') . "). Notifikasi terkirim ke " . count($approvers) . " approver.",
            'no_bayar' => $noBayar, 'draft_code' => $draftCode, 'required_levels' => $requiredLevels
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    throw new Exception('Aksi tidak valid.');
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
