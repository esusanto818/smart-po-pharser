<?php
header('Content-Type: application/json');
require_once __DIR__ . '/db.php';

try {
    $pdo = getDbConnection();
    $stmt = $pdo->query("SELECT kode_barang, nama_barang FROM master_material WHERE kode_barang IS NOT NULL AND nama_barang IS NOT NULL");
    $map = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $map[trim($row['kode_barang'])] = trim($row['nama_barang']);
    }
    echo json_encode(['status' => 'success', 'materials' => $map]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage(), 'materials' => []]);
}
