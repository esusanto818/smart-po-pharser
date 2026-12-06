<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

$pdo = getDbConnection();
$kodeFilter = strtoupper(trim($_GET['kode_barang'] ?? ''));

$filename = $kodeFilter !== '' ? "laporan_alokasi_{$kodeFilter}_" . date('Ymd_His') . ".csv"
                               : "laporan_stok_alokasi_" . date('Ymd_His') . ".csv";

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM agar rapi dibuka di Excel
fputcsv($out, ['Kode Barang', 'Nama Material', 'Spesifikasi', 'Satuan', 'Stok Fisik', 'Total Ter-Alokasi', 'Stok Free', 'Rincian Alokasi Proyek']);

$sql = "
    SELECT mm.kode_barang, mm.nama_barang, COALESCE(mm.spesifikasi, '-') AS spesifikasi, mm.satuan,
           COALESCE(mm.stok_gudang, 0) AS stok_gudang,
           COALESCE(mm.stok_allocated, 0) AS stok_allocated,
           (COALESCE(mm.stok_gudang, 0) - COALESCE(mm.stok_allocated, 0)) AS stok_free,
           COALESCE((
               SELECT STRING_AGG(sa.no_alokasi || ' (' || sa.nama_proyek || ': ' || sa.qty || ' ' || COALESCE(sa.satuan, mm.satuan) || ')', ' | ' ORDER BY sa.created_at DESC)
               FROM stock_allocations sa
               WHERE sa.kode_barang = mm.kode_barang
           ), '-') AS rincian_alokasi
    FROM master_material mm
";
$params = [];
if ($kodeFilter !== '') {
    $sql .= " WHERE UPPER(TRIM(mm.kode_barang)) = :kd";
    $params[':kd'] = $kodeFilter;
}
$sql .= " ORDER BY mm.kode_barang ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    fputcsv($out, [
        $row['kode_barang'],
        $row['nama_barang'],
        $row['spesifikasi'],
        $row['satuan'],
        $row['stok_gudang'],
        $row['stok_allocated'],
        $row['stok_free'],
        $row['rincian_alokasi']
    ]);
}
fclose($out);
