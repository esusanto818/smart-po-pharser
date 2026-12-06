<?php
header('Content-Type: application/json; charset=utf-8');
require_once 'db.php';

$pdo = getDbConnection();
$action = $_GET['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'load') {
    $settings = $pdo->query("SELECT setting_key, setting_value, description FROM ai_settings ORDER BY id")->fetchAll();
    $masks = $pdo->query("SELECT id, real_text, masked_token, is_active FROM ai_masking_rules ORDER BY id")->fetchAll();
    $logs = $pdo->query("SELECT modul, model_used, prompt_tokens, completion_tokens, total_tokens, is_masked, to_char(created_at, 'YYYY-MM-DD HH24:MI:SS') AS waktu FROM ai_usage_logs ORDER BY id DESC LIMIT 15")->fetchAll();
    $summary = $pdo->query("SELECT COUNT(*) AS total_calls, COALESCE(SUM(total_tokens), 0) AS total_tokens FROM ai_usage_logs")->fetch();

    echo json_encode([
        'status' => 'success',
        'settings' => $settings,
        'masks' => $masks,
        'logs' => $logs,
        'summary' => $summary
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'save_settings') {
    $input = json_decode(file_get_contents('php://input'), true);
    $stmt = $pdo->prepare("UPDATE ai_settings SET setting_value = :val, updated_at = CURRENT_TIMESTAMP WHERE setting_key = :key");
    foreach ($input['settings'] as $key => $val) {
        $stmt->execute([':val' => trim($val), ':key' => $key]);
    }
    echo json_encode(['status' => 'success', 'message' => 'Konfigurasi AI berhasil disimpan ke PostgreSQL!']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'add_mask') {
    $input = json_decode(file_get_contents('php://input'), true);
    $real = trim($input['real_text'] ?? '');
    $token = trim($input['masked_token'] ?? '');
    if ($real && $token) {
        $stmt = $pdo->prepare("INSERT INTO ai_masking_rules (real_text, masked_token) VALUES (:r, :t) ON CONFLICT (real_text) DO UPDATE SET masked_token = EXCLUDED.masked_token");
        $stmt->execute([':r' => $real, ':t' => $token]);
    }
    echo json_encode(['status' => 'success', 'message' => 'Aturan sensor privasi ditambahkan!']);
    exit;
}
