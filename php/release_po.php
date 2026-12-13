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

/**
 * Ambil stok free terkini untuk satu kode barang (dalam transaksi, FOR UPDATE).
 */
function getStokFreeForUpdate($pdo, $kode) {
    $stmt = $pdo->prepare("
        SELECT stok_gudang, COALESCE(stok_allocated, 0) AS stok_allocated, nama_barang, satuan
        FROM master_material WHERE kode_barang = :kode FOR UPDATE
    ");
    $stmt->execute([':kode' => $kode]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $stokFree = floatval($row['stok_gudang']) - floatval($row['stok_allocated']);
    return ['stok_free' => max(0, $stokFree), 'row' => $row];
}

$rawInput = file_get_contents('php://input');
$input = json_decode($rawInput, true) ?? [];

$actionType = $input['action_type'] ?? '';
$audit      = $input['audit'] ?? null;

try {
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

    // ============================================================
    // AKSI: ALLOCATE_STOCK — simpan alokasi penuh sesuai qty_dimanda
    // Aturan B: Hard Reservation + Backorder (Hutang PO)
    // - Simpan penuh qty_dimanda ke stock_allocations meskipun melebihi stok_free
    // - Selisih otomatis tercatat sebagai Hutang PO di Live Monitor
    // ============================================================
    if ($actionType === 'MERGE_OPEN_POS') {
        $poId = intval($input['po_id'] ?? 0);
        if ($poId <= 0) throw new Exception('ID PO tidak valid.');

        $pdo->beginTransaction();
        try {
            $stTarget = $pdo->prepare("SELECT * FROM purchase_orders WHERE id = :id FOR UPDATE");
            $stTarget->execute([':id' => $poId]);
            $targetPo = $stTarget->fetch(PDO::FETCH_ASSOC);
            if (!$targetPo || strtoupper($targetPo['status']) !== 'OPEN') {
                throw new Exception('PO utama harus berstatus OPEN.');
            }

            $stPeers = $pdo->prepare("
                SELECT * FROM purchase_orders
                WHERE UPPER(status) = 'OPEN'
                  AND LOWER(TRIM(nama_vendor)) = LOWER(TRIM(:vendor))
                  AND LOWER(TRIM(COALESCE(nama_proyek, ''))) = LOWER(TRIM(:proyek))
                ORDER BY id ASC FOR UPDATE
            ");
            $stPeers->execute([
                ':vendor' => $targetPo['nama_vendor'],
                ':proyek' => $targetPo['nama_proyek'] ?? ''
            ]);
            $peers = $stPeers->fetchAll(PDO::FETCH_ASSOC);
            if (count($peers) < 2) {
                throw new Exception('Minimal harus ada 2 PO berstatus OPEN dengan vendor & proyek yang sama untuk digabung.');
            }

            $masterPo = $peers[0];
            $masterId = intval($masterPo['id']);
            $otherIds = array_map(fn($p) => intval($p['id']), array_slice($peers, 1));
            $allIds = array_merge([$masterId], $otherIds);
            $inPlaceholders = implode(',', array_fill(0, count($allIds), '?'));

            // Ambil semua item lalu agregasi berdasarkan kode_barang
            $stItems = $pdo->prepare("SELECT * FROM purchase_order_items WHERE po_id IN ($inPlaceholders) ORDER BY id ASC");
            $stItems->execute($allIds);
            $allItems = $stItems->fetchAll(PDO::FETCH_ASSOC);

            $mergedMap = [];
            foreach ($allItems as $it) {
                $key = strtoupper(trim($it['kode_barang']));
                if (!isset($mergedMap[$key])) {
                    $mergedMap[$key] = [
                        'kode_barang' => $it['kode_barang'],
                        'qty' => 0,
                        'qty_kebutuhan_proyek' => 0,
                        'harga_satuan' => floatval($it['harga_satuan']),
                        'satuan' => $it['satuan'] ?? ''
                    ];
                }
                $mergedMap[$key]['qty'] += floatval($it['qty']);
                $mergedMap[$key]['qty_kebutuhan_proyek'] += floatval($it['qty_kebutuhan_proyek'] ?? 0);
                if (floatval($it['harga_satuan']) > 0) {
                    $mergedMap[$key]['harga_satuan'] = floatval($it['harga_satuan']);
                }
            }

            // Reset item PO utama & masukkan hasil gabungan
            $pdo->prepare("DELETE FROM purchase_order_items WHERE po_id = ?")->execute([$masterId]);
            $insItem = $pdo->prepare("
                INSERT INTO purchase_order_items (po_id, kode_barang, qty, qty_kebutuhan_proyek, harga_satuan, subtotal)
                VALUES (:po_id, :kode, :qty, :keb, :harga, :sub)
            ");
            $newTotal = 0;
            foreach ($mergedMap as $m) {
                $sub = $m['qty'] * $m['harga_satuan'];
                $newTotal += $sub;
                $insItem->execute([
                    ':po_id' => $masterId,
                    ':kode' => $m['kode_barang'],
                    ':qty' => $m['qty'],
                    ':keb' => $m['qty_kebutuhan_proyek'],
                    ':harga' => $m['harga_satuan'],
                    ':sub' => $sub
                ]);
            }

            $pdo->prepare("UPDATE purchase_orders SET total_nilai = :tot WHERE id = :id")
                ->execute([':tot' => $newTotal, ':id' => $masterId]);

            $delPlaceholders = implode(',', array_fill(0, count($otherIds), '?'));
            $pdo->prepare("DELETE FROM purchase_order_items WHERE po_id IN ($delPlaceholders)")->execute($otherIds);
            $pdo->prepare("DELETE FROM purchase_orders WHERE id IN ($delPlaceholders)")->execute($otherIds);

            $pdo->commit();
            echo json_encode([
                'status' => 'success',
                'message' => count($peers) . ' PO untuk ' . $masterPo['nama_vendor'] . ' berhasil digabung menjadi ' . $masterPo['no_po'] . '.'
            ]);
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        exit;
    }

    if ($actionType === 'RELEASE_PO_STATUS') {
        $poId = intval($input['po_id'] ?? 0);
        if ($poId <= 0) throw new Exception('ID PO tidak valid.');
        $stmt = $pdo->prepare("UPDATE purchase_orders SET status = 'RELEASED' WHERE id = :id AND UPPER(status) = 'OPEN' RETURNING no_po");
        $stmt->execute([':id' => $poId]);
        $noPo = $stmt->fetchColumn();
        if (!$noPo) throw new Exception('PO tidak ditemukan atau statusnya bukan OPEN.');
        echo json_encode(['status' => 'success', 'message' => "PO $noPo berhasil di-RELEASE dan siap diterima di GRN."]);
        exit;
    }

    if ($actionType === 'ALLOCATE_STOCK') {
        if (!$audit || empty($audit['items'])) {
            throw new Exception('Data hasil audit tidak lengkap atau item kosong.');
        }
        $namaProyek = normalizeProjectName($audit['nama_proyek'] ?? '');
        if ($namaProyek === '') throw new Exception('Nama Proyek wajib diisi.');

        $items = $audit['items'];
        $pdo->beginTransaction();
        try {
            $noAlokasi = 'DRAF-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -4));
            $stmtUpdate = $pdo->prepare("UPDATE master_material SET stok_allocated = COALESCE(stok_allocated,0) + :qty WHERE kode_barang = :kode");
            $stmtInsert = $pdo->prepare("INSERT INTO stock_allocations (no_alokasi, nama_proyek, kode_barang, nama_barang, qty, satuan) VALUES (:no,:proj,:kode,:nama,:qty,:sat)");
            $count = 0;

            foreach ($items as $item) {
                $kode = $item['kode_barang'] ?? '';
                if ($kode === '') continue;

                // Fallback untuk membaca kuantitas dari berbagai properti payload
                // Urutan prioritas: qty_bisa_alokasi > qty > qty_dialokasikan > qty_diminda > qty_diminta
                $qty = floatval($item['qty_bisa_alokasi'] ?? $item['qty'] ?? $item['qty_dialokasikan'] ?? $item['qty_diminda'] ?? $item['qty_diminta'] ?? 0);
                if ($qty <= 0) {
                    // Kirim error yang jelas, jangan kirim null ke PostgreSQL
                    http_response_code(400);
                    throw new Exception("DITOLAK: Item {$item['kode_barang']} tidak memiliki qty valid (null atau 0).");
                }

                $sf = getStokFreeForUpdate($pdo, $kode);
                if (!$sf) continue;

                // Aturan B: Simpan penuh qty ke alokasi (termasuk backorder)
                // qty alokasi = qty_dimanda penuh
                // update stok_allocated hanya sebaga stok_free yang tersedia
                $qtyAlokasi = $qty;
                $qtyUpdateStok = min($sf['stok_free'], $qty);

                // Hanya update stok_allocated jika ada stok free yang bisa dipakai
                if ($qtyUpdateStok > 0) {
                    $stmtUpdate->execute([':qty' => $qtyUpdateStok, ':kode' => $kode]);
                }

                $stmtInsert->execute([
                    ':no' => $noAlokasi, ':proj' => $namaProyek, ':kode' => $kode,
                    ':nama' => $sf['row']['nama_barang'], ':qty' => $qtyAlokasi, ':sat' => $sf['row']['satuan'] ?? ''
                ]);
                $count++;
            }
            if ($count === 0) throw new Exception('Tidak ada item yang bisa dialokasikan.');
            $pdo->commit();
            echo json_encode(['status' => 'success', 'no_alokasi' => $noAlokasi,
                'message' => "Alokasi $noAlokasi tersimpan untuk Proyek $namaProyek ($count item) — termasuk backorder (Hutang PO)."]);
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    // ============================================================
    // AKSI: RELEASE_PO — PO HANYA untuk item kekurangan, qty = qty_po (kekurangan saja)
    // ============================================================
    if ($actionType === 'RELEASE_PO') {
        if (!$audit || empty($audit['items'])) throw new Exception('Data audit tidak lengkap.');
        $namaProyek = normalizeProjectName($audit['nama_proyek'] ?? '');
        if ($namaProyek === '') throw new Exception('Nama Proyek wajib diisi.');
        $namaVendor = trim($audit['nama_vendor'] ?? '');
        if ($namaVendor === '' || strtolower($namaVendor) === 'null') $namaVendor = 'Vendor Umum';
        $tanggalKirim = !empty($audit['tanggal_kirim']) ? $audit['tanggal_kirim'] : date('Y-m-d');

        // Pastikan kolom hak PO ada
        $pdo->exec("ALTER TABLE purchase_order_items ADD COLUMN IF NOT EXISTS qty_kebutuhan_proyek NUMERIC DEFAULT 0");
        $pdo->exec("ALTER TABLE purchase_order_items ADD COLUMN IF NOT EXISTS qty_diterima NUMERIC DEFAULT 0");

        $poItems = []; $total = 0;
        foreach ($audit['items'] as $item) {
            $kode = $item['kode_barang'] ?? '';
            $qtyPo = floatval($item['qty_po'] ?? $item['qty_kurang'] ?? 0);
            $qtyKebutuhan = floatval($item['qty_kebutuhan_proyek'] ?? $qtyPo);
            $harga = floatval($item['harga_satuan'] ?? 0);
            if ($kode === '' || $qtyPo <= 0) continue;
            $sub = $qtyPo * $harga; $total += $sub;
            $poItems[] = ['kode' => $kode, 'nama' => $item['nama_barang'] ?? $kode,
                'qty' => $qtyPo, 'qty_kebutuhan' => min($qtyKebutuhan, $qtyPo), 'sat' => $item['satuan'] ?? '', 'harga' => $harga, 'sub' => $sub];
        }
        if (empty($poItems)) throw new Exception('Tidak ada item kekurangan untuk PO (semua stok aman).');

        $pdo->beginTransaction();
        try {
            $noPo = 'PO-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -4));
            // status OPEN (bukan langsung RELEASED)
            $ins = $pdo->prepare("INSERT INTO purchase_orders (no_po, nama_proyek, nama_vendor, tanggal_kirim, total_nilai, status) VALUES (:no,:proj,:ven,:tgl,:tot,'OPEN') RETURNING id");
            $ins->execute([':no' => $noPo, ':proj' => $namaProyek, ':ven' => $namaVendor, ':tgl' => $tanggalKirim, ':tot' => $total]);
            $poId = intval($ins->fetchColumn());
            $insItem = $pdo->prepare("INSERT INTO purchase_order_items (po_id, kode_barang, qty, qty_kebutuhan_proyek, qty_diterima, harga_satuan, subtotal) VALUES (:id,:k,:q,:qk,0,:h,:s)");
            foreach ($poItems as $p) {
                $insItem->execute([':id' => $poId, ':k' => $p['kode'], ':q' => $p['qty'], ':qk' => $p['qty_kebutuhan'], ':h' => $p['harga'], ':s' => $p['sub']]);
            }
            $pdo->commit();
            echo json_encode(['status' => 'success', 'no_po' => $noPo,
                'message' => "PO $noPo tersimpan (status OPEN) untuk Proyek $namaProyek — " . count($poItems) . " item, total Rp " . number_format($total, 0, ',', '.') . "."]);
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    // ============================================================
    // AKSI: EDIT_ALLOCATION — ubah qty alokasi dengan guardrail stok free
    // ============================================================
    if ($actionType === 'EDIT_ALLOCATION') {
        $allocId = intval($input['alloc_id'] ?? 0);
        $qtyBaru = floatval($input['qty_baru'] ?? 0);
        if ($allocId <= 0 || $qtyBaru <= 0) { http_response_code(400); throw new Exception('alloc_id dan qty_baru wajib > 0.'); }

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT * FROM stock_allocations WHERE id = :id FOR UPDATE");
            $stmt->execute([':id' => $allocId]);
            $alc = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$alc) { http_response_code(400); throw new Exception('Alokasi tidak ditemukan.'); }

            // Hitung sudah di-issue untuk kombinasi proyek+kode ini
            $sudahStmt = $pdo->prepare("
                SELECT COALESCE(SUM(mii.qty_keluar),0) AS sudah
                FROM material_issue_items mii JOIN material_issues mi ON mii.issue_id = mi.id
                WHERE LOWER(TRIM(mi.nama_proyek)) = LOWER(TRIM(:proj)) AND UPPER(TRIM(mii.kode_barang)) = UPPER(TRIM(:kode))
            ");
            $sudahStmt->execute([':proj' => $alc['nama_proyek'], ':kode' => $alc['kode_barang']]);
            $sudahIssue = floatval($sudahStmt->fetchColumn());

            if ($qtyBaru < $sudahIssue - 0.0001) {
                http_response_code(400);
                throw new Exception("DITOLAK: Qty baru ($qtyBaru) tidak boleh kurang dari yang sudah di-issue ($sudahIssue).");
            }

            $delta = $qtyBaru - floatval($alc['qty']);
            if ($delta > 0) {
                // Tambah alokasi: cek stok free
                $sf = getStokFreeForUpdate($pdo, $alc['kode_barang']);
                if (!$sf || $delta > $sf['stok_free'] + 0.0001) {
                    http_response_code(400);
                    throw new Exception("DITOLAK: Tambahan alokasi $delta melebihi Stok Free (" . ($sf['stok_free'] ?? 0) . ").");
                }
                $pdo->prepare("UPDATE master_material SET stok_allocated = COALESCE(stok_allocated,0) + :d WHERE kode_barang = :k")
                    ->execute([':d' => $delta, ':k' => $alc['kode_barang']]);
            } elseif ($delta < 0) {
                // Kurangi alokasi: kembalikan ke stok free
                $pdo->prepare("UPDATE master_material SET stok_allocated = GREATEST(0, COALESCE(stok_allocated,0) + :d) WHERE kode_barang = :k")
                    ->execute([':d' => $delta, ':k' => $alc['kode_barang']]);
            }
            $pdo->prepare("UPDATE stock_allocations SET qty = :q WHERE id = :id")
                ->execute([':q' => $qtyBaru, ':id' => $allocId]);
            $pdo->commit();
            echo json_encode(['status' => 'success', 'message' => "Alokasi {$alc['no_alokasi']} diubah ke qty $qtyBaru."]);
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    // ============================================================
    // AKSI: CANCEL_ALLOCATION — batalkan alokasi, kembalikan kuota ke stok free
    // ============================================================
    if ($actionType === 'CANCEL_ALLOCATION') {
        $allocId = intval($input['alloc_id'] ?? 0);
        if ($allocId <= 0) { http_response_code(400); throw new Exception('alloc_id wajib diisi.'); }

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT * FROM stock_allocations WHERE id = :id FOR UPDATE");
            $stmt->execute([':id' => $allocId]);
            $alc = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$alc) { http_response_code(400); throw new Exception('Alokasi tidak ditemukan.'); }

            $sudahStmt = $pdo->prepare("
                SELECT COALESCE(SUM(mii.qty_keluar),0) AS sudah
                FROM material_issue_items mii JOIN material_issues mi ON mii.issue_id = mi.id
                WHERE LOWER(TRIM(mi.nama_proyek)) = LOWER(TRIM(:proj)) AND UPPER(TRIM(mii.kode_barang)) = UPPER(TRIM(:kode))
            ");
            $sudahStmt->execute([':proj' => $alc['nama_proyek'], ':kode' => $alc['kode_barang']]);
            $sudahIssue = floatval($sudahStmt->fetchColumn());

            if ($sudahIssue > 0.0001) {
                // Sudah ter-issue sebagian: batalkan hanya sisa yang belum keluar
                $sisa = floatval($alc['qty']) - $sudahIssue;
                if ($sisa <= 0) { http_response_code(400); throw new Exception('Semua alokasi sudah di-issue, tidak bisa dibatalkan.'); }
                $pdo->prepare("UPDATE master_material SET stok_allocated = GREATEST(0, COALESCE(stok_allocated,0) - :s) WHERE kode_barang = :k")
                    ->execute([':s' => $sisa, ':k' => $alc['kode_barang']]);
                $pdo->prepare("UPDATE stock_allocations SET qty = :q WHERE id = :id")
                    ->execute([':q' => $sudahIssue, ':id' => $allocId]);
                $pdo->commit();
                echo json_encode(['status' => 'success', 'message' => "Sisa alokasi {$alc['no_alokasi']} ($sisa) dibatalkan; kuota kembali ke Stok Free."]);
                exit;
            }

            // Belum pernah di-issue: hapus penuh & kembalikan semua kuota
            $pdo->prepare("UPDATE master_material SET stok_allocated = GREATEST(0, COALESCE(stok_allocated,0) - :q) WHERE kode_barang = :k")
                ->execute([':q' => floatval($alc['qty']), ':k' => $alc['kode_barang']]);
            $pdo->prepare("DELETE FROM stock_allocations WHERE id = :id")->execute([':id' => $allocId]);
            $pdo->commit();
            echo json_encode(['status' => 'success', 'message' => "Alokasi {$alc['no_alokasi']} dibatalkan penuh; kuota kembali ke Stok Free."]);
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    throw new Exception('Jenis aksi tidak dikenali.');

} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if (!http_response_code()) http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}