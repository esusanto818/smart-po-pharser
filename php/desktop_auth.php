<?php
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/db.php';

function normPhone($raw) {
    $d = preg_replace('/\D+/', '', (string)$raw);
    if ($d === '') return '';
    if (strpos($d, '0') === 0) return '62' . substr($d, 1);
    if (strpos($d, '8') === 0) return '62' . $d;
    return $d;
}

try {
    $pdo = getDbConnection();
    $pdo->exec("ALTER TABLE wa_users ADD COLUMN IF NOT EXISTS username VARCHAR(60) UNIQUE");
    $pdo->exec("ALTER TABLE wa_users ADD COLUMN IF NOT EXISTS password_hash VARCHAR(255)");

    $defaultHash = password_hash('123456', PASSWORD_BCRYPT);
    $users = $pdo->query("SELECT phone_number, full_name, role, username, password_hash FROM wa_users ORDER BY created_at ASC")->fetchAll(PDO::FETCH_ASSOC);
    $used = [];
    foreach ($users as $u) if (!empty($u['username'])) $used[strtolower($u['username'])] = true;
    foreach ($users as $u) {
        if (empty($u['username']) || empty($u['password_hash'])) {
            $base = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '', $u['full_name'] ?: $u['role'])) ?: ('user' . substr($u['phone_number'], -4));
            $un = $base; $i = 1;
            while (isset($used[$un])) $un = $base . (++$i);
            $used[$un] = true;
            $pdo->prepare("UPDATE wa_users SET username = COALESCE(NULLIF(username,''), :u), password_hash = COALESCE(NULLIF(password_hash,''), :p) WHERE phone_number = :ph")
                ->execute([':u' => $un, ':p' => $defaultHash, ':ph' => $u['phone_number']]);
        }
    }

    $action = $_GET['action'] ?? '';
    $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;

    if ($action === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $uname = strtolower(trim($input['username'] ?? ''));
        $pass  = (string)($input['password'] ?? '');
        if (!$uname || !$pass) throw new Exception('Username dan password wajib diisi.');
        $st = $pdo->prepare("SELECT phone_number, full_name, UPPER(role) AS role, username, password_hash, COALESCE(is_active, TRUE) AS is_active FROM wa_users WHERE LOWER(username) = :u LIMIT 1");
        $st->execute([':u' => $uname]);
        $user = $st->fetch(PDO::FETCH_ASSOC);
        if (!$user || !password_verify($pass, $user['password_hash'])) throw new Exception('Username atau password salah.');
        if (empty($user['is_active'])) throw new Exception('Akun dinonaktifkan oleh Admin.');
        $_SESSION['rab_user'] = ['phone_number' => $user['phone_number'], 'full_name' => $user['full_name'], 'role' => $user['role'], 'username' => $user['username']];
        echo json_encode(['status' => 'success', 'user' => $_SESSION['rab_user']]);
        exit;
    }

    if ($action === 'logout') { unset($_SESSION['rab_user']); echo json_encode(['status' => 'success']); exit; }

    if ($action === 'save_account' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $origPhone = normPhone($input['orig_phone'] ?? '');
        $phone = normPhone($input['phone_number'] ?? '');
        $name  = trim($input['full_name'] ?? '');
        $role  = strtoupper(trim($input['role'] ?? 'REQUESTER'));
        $uname = strtolower(trim($input['username'] ?? ''));
        $pass  = trim((string)($input['password'] ?? ''));
        $active = isset($input['is_active']) ? (bool)$input['is_active'] : true;

        if (!$phone || !$name || !$uname) throw new Exception('Nama lengkap, Nomor HP/WA, dan Username wajib diisi.');
        if (!in_array($role, ['REQUESTER', 'SUPERVISOR', 'DIREKTUR'], true)) throw new Exception('Role tidak valid.');

        if ($origPhone !== '') {
            // Update user eksisting
            $sql = "UPDATE wa_users SET phone_number = :ph, full_name = :nm, role = :rl, username = :un, is_active = :ac" . ($pass !== '' ? ", password_hash = :pw" : "") . " WHERE phone_number = :orig";
            $params = [':ph' => $phone, ':nm' => $name, ':rl' => $role, ':un' => $uname, ':ac' => $active ? 'true' : 'false', ':orig' => $origPhone];
            if ($pass !== '') $params[':pw'] = password_hash($pass, PASSWORD_BCRYPT);
            $pdo->prepare($sql)->execute($params);
            echo json_encode(['status' => 'success', 'message' => "User {$name} berhasil diperbarui."]);
        } else {
            // Tambah user baru
            $hash = password_hash($pass !== '' ? $pass : '123456', PASSWORD_BCRYPT);
            $pdo->prepare("INSERT INTO wa_users (phone_number, full_name, role, username, password_hash, is_active, created_at) VALUES (:ph, :nm, :rl, :un, :pw, :ac, NOW())")
                ->execute([':ph' => $phone, ':nm' => $name, ':rl' => $role, ':un' => $uname, ':pw' => $hash, ':ac' => $active ? 'true' : 'false']);
            echo json_encode(['status' => 'success', 'message' => "User baru {$name} berhasil ditambahkan."]);
        }
        exit;
    }

    if ($action === 'delete_account' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $phone = normPhone($input['phone_number'] ?? '');
        if (!$phone) throw new Exception('Nomor HP tidak valid.');
        $pdo->prepare("DELETE FROM wa_users WHERE phone_number = :ph")->execute([':ph' => $phone]);
        echo json_encode(['status' => 'success', 'message' => 'User berhasil dihapus.']);
        exit;
    }

    if ($action === 'list_accounts') {
        $list = $pdo->query("SELECT phone_number, full_name, UPPER(role) AS role, username, COALESCE(is_active, TRUE) AS is_active FROM wa_users ORDER BY CASE UPPER(role) WHEN 'DIREKTUR' THEN 1 WHEN 'SUPERVISOR' THEN 2 ELSE 3 END, full_name")->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['status' => 'success', 'accounts' => $list]);
        exit;
    }

    echo json_encode(['status' => 'success', 'logged_in' => !empty($_SESSION['rab_user']), 'user' => $_SESSION['rab_user'] ?? null]);
} catch (Exception $e) { http_response_code(400); echo json_encode(['status' => 'error', 'message' => $e->getMessage()]); }
