<?php
/**
 * wa_approval_setting.php — CRUD dinamis untuk wa_users & wa_approval_rules.
 * Semua query memakai PDO prepared statements.
 * Normalisasi nomor HP otomatis ke format 628... (dari 08... / +628... / 628...).
 *
 * Action (GET)  : load_users | load_rules | load_pending
 * Action (POST) : save_user | delete_user | save_rule
 */
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/db.php';

$ROLES = ['REQUESTER', 'SUPERVISOR', 'DIREKTUR'];

function normalizePhone(string $raw): string {
    $digits = preg_replace('/\D+/', '', $raw);
    if ($digits === '') return '';
    if (strpos($digits, '62') === 0) return $digits;          // sudah 628...
    if (strpos($digits, '0') === 0)  return '62' . substr($digits, 1); // 08... -> 628...
    if (strpos($digits, '8') === 0)  return '62' . $digits;     // 8... -> 628...
    return $digits;
}

function jsonOut(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo = getDbConnection();
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';
$input  = ($method === 'POST') ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];

/* ============================ GET ============================ */
if ($method === 'GET') {
    if ($action === 'load_users') {
        $rows = $pdo->query("SELECT phone_number, full_name, role, is_active, created_at FROM wa_users ORDER BY role, full_name")->fetchAll();
        jsonOut(['status' => 'success', 'users' => $rows]);
    }
    if ($action === 'load_rules') {
        $rows = $pdo->query("SELECT id, request_type, description, approval_levels, min_amount_for_l2, level1_role, level2_role, is_active FROM wa_approval_rules ORDER BY request_type")->fetchAll();
        jsonOut(['status' => 'success', 'rules' => $rows]);
    }
    if ($action === 'load_pending') {
        $rows = $pdo->query("SELECT draft_code, requester_phone, request_type, total_amount, required_levels, current_level, status, level1_approved_by, level2_approved_by, reject_reason, created_at FROM wa_pending_approvals ORDER BY created_at DESC LIMIT 50")->fetchAll();
        jsonOut(['status' => 'success', 'pending' => $rows]);
    }
    jsonOut(['status' => 'error', 'message' => 'Action GET tidak dikenal.'], 400);
}

/* ============================ POST ============================ */
if ($method !== 'POST') {
    jsonOut(['status' => 'error', 'message' => 'Method tidak diizinkan.'], 405);
}

if ($action === 'save_user') {
    $phone = normalizePhone((string)($input['phone_number'] ?? ''));
    $name  = trim((string)($input['full_name'] ?? ''));
    $role  = strtoupper(trim((string)($input['role'] ?? '')));
    $active = !empty($input['is_active']);

    if ($phone === '' || strlen($phone) < 10 || strlen($phone) > 15) {
        jsonOut(['status' => 'error', 'message' => 'Nomor HP tidak valid setelah normalisasi (harus format 628...).'], 422);
    }
    if ($name === '') {
        jsonOut(['status' => 'error', 'message' => 'Nama lengkap wajib diisi.'], 422);
    }
    if (!in_array($role, $ROLES, true)) {
        jsonOut(['status' => 'error', 'message' => 'Role harus salah satu: ' . implode(', ', $ROLES)], 422);
    }

    $stmt = $pdo->prepare("
        INSERT INTO wa_users (phone_number, full_name, role, is_active)
        VALUES (:p, :n, :r, :a)
        ON CONFLICT (phone_number) DO UPDATE SET
            full_name = EXCLUDED.full_name,
            role      = EXCLUDED.role,
            is_active = EXCLUDED.is_active
    ");
    $stmt->execute([':p' => $phone, ':n' => $name, ':r' => $role, ':a' => $active]);
    jsonOut(['status' => 'success', 'message' => "User $phone ($name) tersimpan sebagai $role.", 'phone_number' => $phone]);
}

if ($action === 'delete_user') {
    $phone = normalizePhone((string)($input['phone_number'] ?? ''));
    if ($phone === '') jsonOut(['status' => 'error', 'message' => 'Nomor HP wajib diisi.'], 422);
    $stmt = $pdo->prepare("DELETE FROM wa_users WHERE phone_number = :p");
    $stmt->execute([':p' => $phone]);
    jsonOut(['status' => 'success', 'message' => $stmt->rowCount() > 0 ? "User $phone dihapus." : "User $phone tidak ditemukan."]);
}

if ($action === 'save_rule') {
    $type   = strtoupper(trim((string)($input['request_type'] ?? '')));
    $desc   = trim((string)($input['description'] ?? ''));
    $levels = (int)($input['approval_levels'] ?? 1);
    $minAmt = (float)($input['min_amount_for_l2'] ?? 0);
    $l1role = strtoupper(trim((string)($input['level1_role'] ?? 'SUPERVISOR')));
    $l2role = strtoupper(trim((string)($input['level2_role'] ?? 'DIREKTUR')));
    $active = !empty($input['is_active']);

    if ($type === '') jsonOut(['status' => 'error', 'message' => 'Tipe transaksi wajib diisi.'], 422);
    if (!in_array($levels, [1, 2], true)) jsonOut(['status' => 'error', 'message' => 'approval_levels harus 1 atau 2.'], 422);
    if (!in_array($l1role, $ROLES, true) || !in_array($l2role, $ROLES, true)) {
        jsonOut(['status' => 'error', 'message' => 'Role level harus salah satu: ' . implode(', ', $ROLES)], 422);
    }
    if ($minAmt < 0) jsonOut(['status' => 'error', 'message' => 'min_amount_for_l2 tidak boleh negatif.'], 422);

    $stmt = $pdo->prepare("
        INSERT INTO wa_approval_rules (request_type, description, approval_levels, min_amount_for_l2, level1_role, level2_role, is_active)
        VALUES (:t, :d, :l, :m, :r1, :r2, :a)
        ON CONFLICT (request_type) DO UPDATE SET
            description       = EXCLUDED.description,
            approval_levels   = EXCLUDED.approval_levels,
            min_amount_for_l2 = EXCLUDED.min_amount_for_l2,
            level1_role       = EXCLUDED.level1_role,
            level2_role       = EXCLUDED.level2_role,
            is_active         = EXCLUDED.is_active
    ");
    $stmt->execute([':t' => $type, ':d' => $desc, ':l' => $levels, ':m' => $minAmt, ':r1' => $l1role, ':r2' => $l2role, ':a' => $active]);
    jsonOut(['status' => 'success', 'message' => "Aturan $type tersimpan ($levels level, batas L2: $minAmt)."]);
}

jsonOut(['status' => 'error', 'message' => 'Action POST tidak dikenal.'], 400);
