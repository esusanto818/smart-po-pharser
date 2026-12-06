<?php
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/db.php';

$pdo = getDbConnection();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method Not Allowed']);
    exit;
}

function normalizeProjectName($name) {
    $clean = trim(preg_replace('/\s+/', ' ', (string)$name));
    if ($clean === '' || strtolower($clean) === 'null' || strtolower($clean) === 'tidak disebutkan') {
        return '';
    }
    $clean = preg_replace('/^proyek\s+/i', '', $clean);
    return ucwords(strtolower($clean));
}

$rawInput = file_get_contents('php://input');
$input = json_decode($rawInput, true) ?? [];

$actionType = $input['action_type'] ?? '';
$audit      = $input['audit'] ?? null;

try {
    if (!$audit || empty($audit['items'])) {
        throw new Exception('Data hasil audit tidak lengkap atau item kosong.');
    }

    $namaProyek   = normalizeProjectName($audit['nama_proyek'] ?? '');
    $namaVendor   = trim($audit['nama_vendor'] ?? '');
    if ($namaVendor === '' || strtolower($namaVendor) === 'null') {
        $namaVendor = 'Vendor Umum';
    }
    $tanggalKirim = !empty($audit['tanggal_kirim']) ? $audit['tanggal_kirim'] : date('Y-m-d');
    $items        = $audit['items'];

    if ($namaProyek === '') {
        throw new Exception('Nama Proyek wajib diisi sebelum memproses alokasi atau PO.');
    }

    $pdo->beginTransaction();

    try {
        if ($actionType === 'ALLOCATE_STOCK') {
            $pdo->exec("ALTER TABLE master_material ADD COLUMN IF NOT EXISTS stok_allocated NUMERIC DEFAULT 0");
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS stock_allocations (
                    id SERIAL PRIMARY KEY,
                    no_alokasi VARCHAR(40) NOT NULL,
                    nama_proyek VARCHAR(150) NOT NULL,
                    kode_barang VARCHAR(50) NOT NULL,
                    nama_barang VARCHAR(150) NOT NULL,
                    qty NUMERIC NOT NULL,
                    satuan VARCHAR(30) DEFAULT '',
                    created_at TIMESTAMP DEFAULT NOW()
                )
            ");

            $noAlokasi = 'ALC-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -4));

            $stmtCekStok = $pdo->prepare("
                SELECT stok_gudang, COALESCE(stok_allocated, 0) AS stok_allocated, nama_barang, satuan
                FROM master_material
                WHERE kode_barang = :kode
                FOR UPDATE
            ");
            $stmtUpdateAlloc = $pdo->prepare("
                UPDATE master_material
                SET stok_allocated = COALESCE(stok_allocated, 0) + :qty
                WHERE kode_barang = :kode
            ");
            $stmtInsertAlloc = $pdo->prepare("
                INSERT INTO stock_allocations (no_alokasi, nama_proyek, kode_barang, nama_barang, qty, satuan)
                VALUES (:no_alokasi, :nama_proyek, :kode_barang, :nama_barang, :qty, :satuan)
            ");

            $allocatedCount = 0;

            foreach ($items as $item) {
                $kodeBarang = $item['kode_barang'] ?? '';
                $qtyTarget  = isset($item['qty_alokasi']) && floatval($item['qty_alokasi']) > 0
                    ? floatval($item['qty_alokasi'])
                    : floatval($item['qty_diminta'] ?? 0);

                if ($kodeBarang === '' || $qtyTarget <= 0) {
                    continue;
                }

                $stmtCekStok->execute([':kode' => $kodeBarang]);
                $mat = $stmtCekStok->fetch(PDO::FETCH_ASSOC);

                if (!$mat) {
                    continue;
                }

                $stokFree = floatval($mat['stok_gudang']) - floatval($mat['stok_allocated']);
                if ($stokFree <= 0) {
                    continue;
                }

                $qtyToAllocate = min($qtyTarget, $stokFree);

                $stmtUpdateAlloc->execute([
                    ':qty'  => $qtyToAllocate,
                    ':kode' => $kodeBarang
                ]);

                $stmtInsertAlloc->execute([
                    ':no_alokasi'  => $noAlokasi,
                    ':nama_proyek' => $namaProyek,
                    ':kode_barang' => $kodeBarang,
                    ':nama_barang' => $mat['nama_barang'],
                    ':qty'         => $qtyToAllocate,
                    ':satuan'      => $mat['satuan'] ?? ''
                ]);

                $allocatedCount++;
            }

            if ($allocatedCount === 0) {
                throw new Exception('Tidak ada stok free di gudang yang dapat dialokasikan untuk item ini.');
            }

            $pdo->commit();

            echo json_encode([
                'status'     => 'success',
                'no_alokasi' => $noAlokasi,
                'message'    => "Alokasi stok ($noAlokasi) berhasil dikunci untuk Proyek $namaProyek."
            ]);
            exit;
        }

        if ($actionType === 'RELEASE_PO') {
            $poItemsToSave = [];
            $totalNilaiPo  = 0;

            foreach ($items as $item) {
                $kodeBarang  = $item['kode_barang'] ?? '';
                $namaBarang  = $item['nama_barang'] ?? $kodeBarang;
                $qtyDiminta  = floatval($item['qty_diminta'] ?? 0);
                $qtyAlokasi  = isset($item['qty_alokasi']) && floatval($item['qty_alokasi']) > 0
                    ? floatval($item['qty_alokasi'])
                    : $qtyDiminta;
                $stokAudit   = max(0, floatval($item['stok_gudang'] ?? 0));
                $hargaSatuan = floatval($item['harga_satuan'] ?? 0);
                $satuan      = $item['satuan'] ?? '';

                if ($qtyDiminta != $qtyAlokasi) {
                    $qtyUntukPo = $qtyDiminta;
                } else {
                    $stokTerpakai = min($stokAudit, $qtyAlokasi);
                    $qtyUntukPo   = max(0, $qtyDiminta - $stokTerpakai);
                }

                if ($kodeBarang === '' || $qtyUntukPo <= 0) {
                    continue;
                }

                $subtotal = $qtyUntukPo * $hargaSatuan;
                $totalNilaiPo += $subtotal;

                $poItemsToSave[] = [
                    'kode_barang'  => $kodeBarang,
                    'nama_barang'  => $namaBarang,
                    'qty'          => $qtyUntukPo,
                    'satuan'       => $satuan,
                    'harga_satuan' => $hargaSatuan,
                    'subtotal'     => $subtotal
                ];
            }

            if (empty($poItemsToSave)) {
                throw new Exception('Semua kebutuhan material sudah terpenuhi dari stok gudang (0 item kurang untuk PO).');
            }

            $noPo = 'PO-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -4));

            $stmtInsertPo = $pdo->prepare("
                INSERT INTO purchase_orders (no_po, nama_proyek, nama_vendor, tanggal_kirim, total_nilai, status)
                VALUES (:no_po, :nama_proyek, :nama_vendor, :tanggal_kirim, :total_nilai, 'RELEASED')
                RETURNING id
            ");
            $stmtInsertPo->execute([
                ':no_po'         => $noPo,
                ':nama_proyek'   => $namaProyek,
                ':nama_vendor'   => $namaVendor,
                ':tanggal_kirim' => $tanggalKirim,
                ':total_nilai'   => $totalNilaiPo
            ]);
            $poRow = $stmtInsertPo->fetch(PDO::FETCH_ASSOC);
            $poId  = intval($poRow['id']);

            $stmtInsertItem = $pdo->prepare("
                INSERT INTO purchase_order_items (po_id, kode_barang, qty, harga_satuan, subtotal)
                VALUES (:po_id, :kode_barang, :qty, :harga_satuan, :subtotal)
            ");

            foreach ($poItemsToSave as $pItem) {
                $stmtInsertItem->execute([
                    ':po_id'        => $poId,
                    ':kode_barang'  => $pItem['kode_barang'],
                    ':qty'          => $pItem['qty'],
                    ':harga_satuan' => $pItem['harga_satuan'],
                    ':subtotal'     => $pItem['subtotal']
                ]);
            }

            $pdo->commit();

            echo json_encode([
                'status'  => 'success',
                'no_po'   => $noPo,
                'message' => "Purchase Order $noPo berhasil dirilis (RELEASED)."
            ]);
            exit;
        }

        throw new Exception('Jenis aksi tidak dikenali.');

    } catch (Exception $txEx) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $txEx;
    }

} catch (Exception $e) {
    http_response_code(400);
    echo json_encode([
        'status'  => 'error',
        'message' => $e->getMessage()
    ]);
}
