<?php
/**
 * reset_data.php — Reset data transaksi aman & reusable (khusus ai_integrator_test)
 *
 * - Backup otomatis: pg_dump ke tmp_bak/backup_before_reset_YYYYMMDD_HHMMSS.sql
 * - TRUNCATE tabel transaksi (RESTART IDENTITY CASCADE):
 *     stock_allocations, purchase_order_items, purchase_orders,
 *     goods_receipt_items, goods_receipts,
 *     material_issue_items, material_issues,
 *     warehouse_receipt_items, warehouse_receipts,
 *     warehouse_transfer_items, warehouse_transfers,
 *     finance_payments, wa_pending_approvals
 * - JANGAN disentuh: master_material, master_warehouses, ai_settings,
 *   ai_masking_rules, wa_users, wa_approval_rules, rab_proyek
 * - Reset saldo master_material: stok_allocated = 0
 * - Opsi --keep-stock: stok_gudang tidak diubah (default: kembalikan ke stok seed
 *   via kolom stok_awal jika ada; jika tidak ada, stok_gudang dibiarkan apa adanya
 *   agar tidak merusak data fisik — reset stok fisik hanya jika --reset-stock eksplisit)
 *
 * Pakai:  php php/reset_data.php [--keep-stock] [--reset-stock] [--yes]
 */
require_once __DIR__ . '/db.php';

$opts = getopt('', ['keep-stock', 'reset-stock', 'yes', 'help']);
if (isset($opts['help'])) {
    echo "Usage: php php/reset_data.php [--keep-stock] [--reset-stock] [--yes]\n";
    exit(0);
}
$keepStock = isset($opts['keep-stock']);
$resetStock = isset($opts['reset-stock']);
$autoYes = isset($opts['yes']);

if (DB_NAME !== 'ai_integrator_test') {
    fwrite(STDERR, "DITOLAK: DB_NAME bukan ai_integrator_test (isolasi proyek).\n");
    exit(2);
}

$pdo = getDbConnection();

// ===== 1. Backup otomatis via pg_dump =====
$bakDir = __DIR__ . '/../tmp_bak';
if (!is_dir($bakDir)) mkdir($bakDir, 0775, true);
$bakFile = $bakDir . '/backup_before_reset_' . date('Ymd_His') . '.sql';

$pgDump = trim((string) shell_exec('command -v pg_dump'));
if ($pgDump === '') $pgDump = 'pg_dump';
$cmd = sprintf(
    '%s -h %s -p %s -U %s -d %s --no-owner --no-privileges -f %s 2>&1',
    escapeshellarg($pgDump), escapeshellarg(DB_HOST), escapeshellarg(DB_PORT),
    escapeshellarg(DB_USER), escapeshellarg(DB_NAME), escapeshellarg($bakFile)
);
$env = 'PGPASSWORD=' . escapeshellarg(DB_PASS) . ' ';
exec($env . $cmd, $out, $rc);
if ($rc !== 0 || !file_exists($bakFile)) {
    fwrite(STDERR, "Backup gagal (rc=$rc): " . implode("\n", $out) . "\n");
    exit(3);
}
echo "Backup tersimpan: $bakFile (" . number_format(filesize($bakFile)) . " bytes)\n";

// ===== 2. Reset tabel transaksi =====
$tables = [
    'stock_allocations',
    'purchase_order_items',
    'purchase_orders',
    'goods_receipt_items',
    'goods_receipts',
    'material_issue_items',
    'material_issues',
    'warehouse_receipt_items',
    'warehouse_receipts',
    'warehouse_transfer_items',
    'warehouse_transfers',
    'finance_payments',
    'wa_pending_approvals',
];

if (!$autoYes) {
    echo "Akan TRUNCATE tabel transaksi di DB '" . DB_NAME . "':\n - " . implode("\n - ", $tables) . "\n";
    echo "Ketik 'YES' untuk lanjut: ";
    $h = fopen('php://stdin', 'r');
    $line = trim(fgets($h));
    if ($line !== 'YES') { echo "Dibatalkan.\n"; exit(0); }
}

$pdo->beginTransaction();
try {
    foreach ($tables as $t) {
        $pdo->exec("TRUNCATE TABLE \"$t\" RESTART IDENTITY CASCADE");
    }
    // Reset saldo alokasi di master material
    $pdo->exec("UPDATE master_material SET stok_allocated = 0");
    // Reset stok fisik hanya jika diminta eksplisit (--reset-stock) atau pakai kolom stok_awal
    if ($resetStock) {
        // jika ada kolom stok_awal/seed gunakan itu; kalau tidak, nolkan
        $hasSeed = $pdo->query("SELECT 1 FROM information_schema.columns WHERE table_name='master_material' AND column_name IN ('stok_awal','stok_seed','stok_awal_seed')")->fetchColumn();
        if ($hasSeed) {
            $col = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_name='master_material' AND column_name IN ('stok_awal','stok_seed','stok_awal_seed') LIMIT 1")->fetchColumn();
            $pdo->exec("UPDATE master_material SET stok_gudang = COALESCE($col, stok_gudang)");
        } else {
            // tanpa kolom seed: jangan ¤nolkan stok fisik sembarangan; beri tahu saja
            echo "Info: tidak ada kolom stok seed; stok_gudang dipertahankan (pakai --keep-stock implisit).\n";
        }
    }
    // (opsional) reset juga tabel mutasi/putaway sudah masuk daftar di atas
    $pdo->commit();
    echo "TRUNCATE selesai untuk " . count($tables) . " tabel transaksi.\n";
} catch (Exception $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Reset gagal: " . $e->getMessage() . "\n");
    exit(4);
}

// ===== 3. Ringkasan status setelah reset =====
echo "\n== Ringkasan setelah reset ==\n";
$check = [
    'master_material (dipertahankan)', 'stock_allocations', 'purchase_orders', 'purchase_order_items',
    'goods_receipts', 'goods_receipt_items', 'material_issues', 'material_issue_items',
    'warehouse_receipts', 'warehouse_receipt_items', 'warehouse_transfers', 'warehouse_transfer_items',
    'finance_payments', 'wa_pending_approvals', 'ai_settings (dipertahankan)', 'master_warehouses (dipertahankan)',
];
foreach ($check as $t) {
    $tbl = preg_replace('/ \(.*\)$/', '', $t);
    try {
        $n = $pdo->query("SELECT COUNT(*) FROM \"$tbl\"")->fetchColumn();
        echo str_pad($t, 42) . " rows = $n\n";
    } catch (Exception $e) {
        echo str_pad($t, 42) . " (tidak ada)\n";
    }
}
// ringkas stok master
$rows = $pdo->query("SELECT COUNT(*) AS n, COALESCE(SUM(stok_gudang),0) AS total_stok, COALESCE(SUM(stok_allocated),0) AS total_alloc FROM master_material")->fetch(PDO::FETCH_ASSOC);
echo "master_material: {$rows['n']} material, total stok_fisik={$rows['total_stok']}, total_allocated={$rows['total_alloc']}\n";
echo "Selesai. Backup: $bakFile\n";