<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/db.php';

try {
    $pdo = getDbConnection();
    $matMap = [];
    foreach ($pdo->query("SELECT kode_barang, nama_barang FROM master_material") as $m) {
        $matMap[trim($m['kode_barang'])] = trim($m['nama_barang']);
    }

    // Ambil aturan level1_role & level2_role dari wa_approval_rules
    $rules = [];
    foreach ($pdo->query("SELECT request_type, approval_levels, level1_role, level2_role FROM wa_approval_rules") as $rl) {
        $rules[strtoupper(trim($rl['request_type']))] = $rl;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
        $draftCode = strtoupper(trim($input['draft_code'] ?? ''));
        $decision  = strtoupper(trim($input['decision'] ?? ''));
        $approverPhone = preg_replace('/\D+/', '', $input['approver_phone'] ?? '');

        if (!$draftCode || !in_array($decision, ['SETUJU', 'TOLAK'], true) || !$approverPhone) {
            throw new Exception('Parameter draft_code, decision, atau akun SPV wajib diisi.');
        }

        $uStmt = $pdo->prepare("SELECT phone_number, full_name, UPPER(role) AS role FROM wa_users WHERE phone_number = :p AND COALESCE(is_active, TRUE) = TRUE");
        $uStmt->execute([':p' => $approverPhone]);
        $approver = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (!$approver) throw new Exception('Akun approver tidak aktif atau tidak ditemukan.');

        $st = $pdo->prepare("SELECT * FROM wa_pending_approvals WHERE draft_code = :c");
        $st->execute([':c' => $draftCode]);
        $draft = $st->fetch(PDO::FETCH_ASSOC);
        if (!$draft) throw new Exception("Draf {$draftCode} tidak ditemukan.");

        $status = strtoupper(trim($draft['status']));
        $reqType = strtoupper(trim($draft['request_type']));
        $rule = $rules[$reqType] ?? ['level1_role' => 'SUPERVISOR', 'level2_role' => 'DIREKTUR'];
        $l1Role = strtoupper(trim($rule['level1_role'] ?: 'SUPERVISOR'));
        $l2Role = strtoupper(trim($rule['level2_role'] ?: 'DIREKTUR'));

        // Validasi hak level ketat
        if (in_array($status, ['PENDING', 'PENDING_L1'], true) && $approver['role'] !== $l1Role) {
            throw new Exception("Draf {$draftCode} masih berada di antrean Level 1 ({$l1Role}). Anda masuk sebagai {$approver['role']}.");
        }
        if ($status === 'PENDING_L2' && $approver['role'] !== $l2Role) {
            throw new Exception("Draf {$draftCode} berada di antrean Level 2 ({$l2Role}). Anda masuk sebagai {$approver['role']}.");
        }
        if (!in_array($status, ['PENDING', 'PENDING_L1', 'PENDING_L2'], true)) {
            throw new Exception("Draf {$draftCode} sudah selesai diproses (Status: {$status}).");
        }

        $approverLabel = "{$approver['full_name']} ({$approver['role']} - Desktop)";
        $output = '';

        if ($reqType === 'FINANCE') {
            $pdo->beginTransaction();
            $reqLevels = max(1, (int)$draft['required_levels']);
            if ($decision === 'TOLAK') {
                $pdo->prepare("UPDATE wa_pending_approvals SET status = 'REJECTED', reject_reason = :r WHERE draft_code = :c")
                    ->execute([':r' => "Ditolak oleh {$approverLabel}", ':c' => $draftCode]);
                $pdo->prepare("UPDATE finance_payments SET status = 'REJECTED' WHERE draft_code = :c")
                    ->execute([':c' => $draftCode]);
                $output = "DITOLAK: Pengajuan Finance {$draftCode} ditolak oleh {$approverLabel}.";
            } elseif (in_array($status, ['PENDING', 'PENDING_L1'], true) && $reqLevels >= 2) {
                $pdo->prepare("UPDATE wa_pending_approvals SET status = 'PENDING_L2', current_level = 1, level1_approved_by = :by, level1_approved_at = NOW() WHERE draft_code = :c")
                    ->execute([':by' => $approverLabel, ':c' => $draftCode]);
                $output = "OK_LEVEL1: {$draftCode} disetujui Level 1 oleh {$approverLabel}. Diteruskan ke antrean Level 2 ({$l2Role}).";
            } else {
                $colBy = ($status === 'PENDING_L2') ? 'level2_approved_by' : 'level1_approved_by';
                $colAt = ($status === 'PENDING_L2') ? 'level2_approved_at' : 'level1_approved_at';
                $pdo->prepare("UPDATE wa_pending_approvals SET status = 'APPROVED', current_level = :rl, {$colBy} = :by, {$colAt} = NOW() WHERE draft_code = :c")
                    ->execute([':rl' => $reqLevels, ':by' => $approverLabel, ':c' => $draftCode]);
                $pdo->prepare("UPDATE finance_payments SET status = 'APPROVED' WHERE draft_code = :c")
                    ->execute([':c' => $draftCode]);
                $output = "OK_APPROVED: Pembayaran Finance {$draftCode} disetujui penuh (APPROVED) oleh {$approverLabel}.";
            }
            $pdo->commit();
        } else {
            $script = ($reqType === 'ISSUE') ? __DIR__ . '/wa_approve_issue.php' : __DIR__ . '/wa_approve.php';
            $cmd = sprintf('php -d pcre.jit=0 -d display_errors=0 %s %s %s %s 2>&1', escapeshellarg($script), escapeshellarg($approverPhone), escapeshellarg($decision), escapeshellarg($draftCode));
            $output = trim(shell_exec($cmd));
        }

        if (!empty($draft['requester_phone']) && $draft['requester_phone'] !== 'WEB-UI') {
            $notif = "[INFO APPROVAL DESKTOP] {$draftCode} ({$reqType}): {$output}";
            exec(sprintf('/home/myadmin/.npm-global/bin/hermes send --to %s %s > /dev/null 2>&1 &', escapeshellarg('whatsapp:' . $draft['requester_phone']), escapeshellarg($notif)));
        }

        echo json_encode(['status' => 'success', 'message' => $output]);
        exit;
    }

    // GET: Ambil semua antrean aktif + sematkan target_role agar UI memfilter ketat per level
    $rows = $pdo->query("SELECT w.*, COALESCE(u.full_name, w.requester_phone) AS requester_name FROM wa_pending_approvals w LEFT JOIN wa_users u ON u.phone_number = w.requester_phone WHERE UPPER(w.status) IN ('PENDING','PENDING_L1','PENDING_L2') ORDER BY w.created_at DESC")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as &$r) {
        $stUpper = strtoupper(trim($r['status']));
        $rtUpper = strtoupper(trim($r['request_type']));
        $rule = $rules[$rtUpper] ?? ['level1_role' => 'SUPERVISOR', 'level2_role' => 'DIREKTUR'];
        $r['target_role'] = ($stUpper === 'PENDING_L2') ? strtoupper($rule['level2_role'] ?: 'DIREKTUR') : strtoupper($rule['level1_role'] ?: 'SUPERVISOR');
        $r['stage_label'] = ($stUpper === 'PENDING_L2') ? 'Level 2 (Lulus L1: ' . ($r['level1_approved_by'] ?: '-') . ')' : 'Level 1 (Verifikasi Awal)';

        $p = json_decode($r['payload_json'], true) ?: [];
        $sum = [];
        if (!empty($p['nama_proyek'])) $sum[] = 'Proyek: ' . $p['nama_proyek'];
        if (!empty($p['nama_vendor'])) $sum[] = 'Vendor: ' . $p['nama_vendor'];
        if (!empty($p['no_po'])) $sum[] = 'PO: ' . $p['no_po'];
        if (!empty($p['no_bayar'])) $sum[] = 'Bayar: ' . $p['no_bayar'];
        if (!empty($p['jumlah'])) $sum[] = 'Nominal: Rp ' . number_format((float)$p['jumlah'], 0, ',', '.');
        if (!empty($p['no_sj'])) $sum[] = 'SJ: ' . $p['no_sj'];
        if (!empty($p['no_issue'])) $sum[] = 'Issue: ' . $p['no_issue'];
        if (!empty($p['kode_barang'])) {
            $kb = trim($p['kode_barang']); $nm = $matMap[$kb] ?? ''; $q = $p['qty_keluar'] ?? ($p['qty'] ?? '');
            $sum[] = $kb . ($nm ? " - {$nm}" : '') . ($q !== '' ? " (Qty: {$q})" : '');
        }
        $r['ringkasan'] = implode(' | ', $sum) ?: $r['payload_json'];
        $r['waktu'] = date('d-m-Y H:i', strtotime($r['created_at']));
    }

    $approvers = $pdo->query("SELECT phone_number, full_name, UPPER(role) AS role FROM wa_users WHERE UPPER(role) IN ('SUPERVISOR','APPROVER','DIREKTUR') AND COALESCE(is_active,TRUE)=TRUE ORDER BY CASE UPPER(role) WHEN 'SUPERVISOR' THEN 1 WHEN 'APPROVER' THEN 2 ELSE 3 END, full_name")->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(['status' => 'success', 'pending' => $rows, 'approvers' => $approvers]);
} catch (Exception $e) { http_response_code(500); echo json_encode(['status' => 'error', 'message' => $e->getMessage()]); }
