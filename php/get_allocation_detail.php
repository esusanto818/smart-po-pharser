<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

$kode = strtoupper(trim($_GET['kode_barang'] ?? ''));
if ($kode === '') {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'kode_barang wajib diisi']);
    exit;
}

try {
    $pdo = getDbConnection();

    // 1. Info Master Material
    $mStmt = $pdo->prepare("SELECT kode_barang, nama_barang, spesifikasi, satuan, COALESCE(stok_gudang, 0) AS stok_gudang, COALESCE(stok_allocated, 0) AS stok_allocated FROM master_material WHERE UPPER(TRIM(kode_barang)) = :kd LIMIT 1");
    $mStmt->execute([':kd' => $kode]);
    $material = $mStmt->fetch(PDO::FETCH_ASSOC);

    if (!$material) {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => 'Material tidak ditemukan']);
        exit;
    }

    // 2. Rincian Alokasi Proyek dari stock_allocations
    $aStmt = $pdo->prepare("SELECT id, no_alokasi, nama_proyek, qty, satuan, created_at FROM stock_allocations WHERE UPPER(TRIM(kode_barang)) = :kd ORDER BY created_at DESC");
    $aStmt->execute([':kd' => $kode]);
    $allocations = $aStmt->fetchAll(PDO::FETCH_ASSOC);

    // 3. Info RAB Proyek terkait material ini (opsional sebagai referensi kuota proyek)
    $rStmt = $pdo->prepare("SELECT nama_proyek, COALESCE(qty_anggaran, 0) AS qty_anggaran, COALESCE(qty_terpakai, 0) AS qty_terpakai FROM rab_proyek WHERE UPPER(TRIM(kode_barang)) = :kd ORDER BY nama_proyek ASC");
    $rStmt->execute([':kd' => $kode]);
    $rab = $rStmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'status'      => 'success',
        'material'    => $material,
        'allocations' => $allocations,
        'rab'         => $rab
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
