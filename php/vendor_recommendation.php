<?php
header('Content-Type: application/json; charset=utf-8');
require_once 'db.php';

$pdo = getDbConnection();
$action = $_GET['action'] ?? '';

function normalizeProjectName($name) {
    $clean = trim(preg_replace('/\s+/', ' ', (string)$name));
    if ($clean === '' || strtolower($clean) === 'null' || strtolower($clean) === 'tidak disebutkan') {
        return '';
    }
    $clean = preg_replace('/^proyek\s+/i', '', $clean);
    return ucwords(strtolower($clean));
}

/**
 * Get vendor threshold configuration from ai_settings
 */
function getVendorConfig($pdo) {
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM ai_settings WHERE setting_key IN ('multi_vendor_threshold_pct', 'multi_vendor_threshold_nominal', 'max_price_tolerance_pct')");
    $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    return [
        'pct' => floatval($rows['multi_vendor_threshold_pct'] ?? '5'),
        'nominal' => floatval($rows['multi_vendor_threshold_nominal'] ?? '100000'),
        'max_price_tolerance_pct' => floatval($rows['max_price_tolerance_pct'] ?? '10')
    ];
}

/**
 * Get all vendor price history for a material
 */
function getVendorPriceHistory($pdo, $kodeBarang) {
    $stmt = $pdo->prepare("
        SELECT po.nama_vendor, '' AS kontak, poi.harga_satuan AS harga, poi.qty AS qty_pesan, po.created_at, po.total_nilai FROM purchase_order_items poi
        JOIN purchase_orders po ON poi.po_id = po.id
        WHERE poi.kode_barang = :kode
          AND po.status IN ('OPEN', 'RELEASED', 'COMPLETED')
        ORDER BY poi.harga_satuan ASC, po.created_at DESC
    ");
    $stmt->execute([':kode' => $kodeBarang]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Get cheapest historical vendor for a material
 */
function getCheapestVendor($pdo, $kodeBarang) {
    $stmt = $pdo->prepare("
        SELECT po.nama_vendor, poi.harga_satuan as harga,
               po.created_at
        FROM purchase_order_items poi
        JOIN purchase_orders po ON poi.po_id = po.id
        WHERE poi.kode_barang = :kode
          AND po.status IN ('OPEN', 'RELEASED', 'COMPLETED')
        ORDER BY poi.harga_satuan ASC, po.created_at DESC
        LIMIT 1
    ");
    $stmt->execute([':kode' => $kodeBarang]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

/**
 * Get the latest transaction price from user's vendor input for a material
 */
function getUserVendorLatestPrice($pdo, $kodeBarang, $vendorInput) {
    $stmt = $pdo->prepare("
        SELECT po.nama_vendor, poi.harga_satuan as harga, poi.qty as qty_pesan, po.created_at
        FROM purchase_order_items poi
        JOIN purchase_orders po ON poi.po_id = po.id
        WHERE poi.kode_barang = :kode
          AND LOWER(TRIM(po.nama_vendor)) = LOWER(TRIM(:vendor_name))
          AND po.status IN ('OPEN', 'RELEASED', 'COMPLETED')
        ORDER BY po.created_at DESC, po.id DESC
        LIMIT 1
    ");
    $stmt->execute([':kode' => $kodeBarang, ':vendor_name' => $vendorInput]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'get_recommendations') {
    $input = json_decode(file_get_contents('php://input'), true);

    // Support batch input: items array
    $itemsBatch = $input['items'] ?? null;
    $vendorInput = trim($input['vendor'] ?? $input['vendor_input'] ?? '');
    $namaProyek = trim($input['nama_proyek'] ?? '');

    // Treat 'Vendor Umum' or 'Tidak disebutkan' as empty (no specific vendor)
    if ($vendorInput === 'Vendor Umum' || $vendorInput === 'Tidak disebutkan') {
        $vendorInput = '';
    }

    // Legacy single-item mode for backward compatibility
    $kodeBarang = trim($input['kode_barang'] ?? '');
    $qty = floatval($input['qty'] ?? 0);

    $config = getVendorConfig($pdo);

    // ============================================================
    // BATCH MODE: items array provided
    // ============================================================
    if ($itemsBatch && is_array($itemsBatch) && count($itemsBatch) > 0) {
        $allVendors = [];
        $itemDetails = [];
        $validItemsCount = 0;

        $stmtAllVendors = $pdo->query("
            SELECT DISTINCT TRIM(nama_vendor) AS nama_vendor
            FROM purchase_orders
            WHERE status IN ('OPEN', 'RELEASED', 'COMPLETED')
              AND TRIM(COALESCE(nama_vendor, '')) <> ''
        ");
        $knownVendors = $stmtAllVendors->fetchAll(PDO::FETCH_COLUMN);

        foreach ($itemsBatch as $item) {
            $kodeBarang = trim($item['kode_barang'] ?? '');
            $namaMaterial = $item['nama_material'] ?? '';
            $qtyItem = floatval($item['qty'] ?? 0);

            if ($kodeBarang === '' || $qtyItem <= 0) {
                continue;
            }
            $validItemsCount++;

            $stmtMaterial = $pdo->prepare("
                SELECT kode_barang, nama_barang, harga_satuan as base_price, satuan
                FROM master_material
                WHERE kode_barang = :kode
            ");
            $stmtMaterial->execute([':kode' => $kodeBarang]);
            $material = $stmtMaterial->fetch(PDO::FETCH_ASSOC);

            $basePrice = floatval($material['base_price'] ?? 0);
            $namaBarang = $material['nama_barang'] ?? $namaMaterial;
            $satuan = $material['satuan'] ?? '';

            $priceHistory = getVendorPriceHistory($pdo, $kodeBarang);

            $cheapestVendor = null;
            $cheapestPrice = PHP_FLOAT_MAX;
            $highestPrice = 0.0;

            foreach ($priceHistory as $ph) {
                $v = trim($ph['nama_vendor'] ?? '');
                $h = floatval($ph['harga'] ?? 0);
                if ($v !== '' && $h > 0) {
                    if ($h < $cheapestPrice) { $cheapestPrice = $h; $cheapestVendor = $v; }
                    if ($h > $highestPrice) { $highestPrice = $h; }
                }
            }

            foreach ($knownVendors as $kv) {
                $latestRow = getUserVendorLatestPrice($pdo, $kodeBarang, $kv);
                if ($latestRow && floatval($latestRow['harga']) > 0) {
                    $hLatest = floatval($latestRow['harga']);
                    if (!isset($allVendors[$kv])) {
                        $allVendors[$kv] = ['total' => 0, 'items' => [], 'matched_count' => 0];
                    }
                    $allVendors[$kv]['total'] += $hLatest * $qtyItem;
                    $allVendors[$kv]['matched_count']++;
                    $allVendors[$kv]['items'][] = [
                        'kode_barang' => $kodeBarang,
                        'qty' => $qtyItem,
                        'harga' => $hLatest
                    ];
                }
            }

            $userVendorFound = false;
            $userVendorPrice = null;
            $canonicalUserVendor = $vendorInput;

            if ($vendorInput !== '') {
                $latestUserRow = getUserVendorLatestPrice($pdo, $kodeBarang, $vendorInput);
                if ($latestUserRow && floatval($latestUserRow['harga']) > 0) {
                    $userVendorFound = true;
                    $userVendorPrice = floatval($latestUserRow['harga']);
                    $canonicalUserVendor = trim($latestUserRow['nama_vendor']);
                }
            }

            if ($vendorInput !== '') {
                $recommendedVendor = $canonicalUserVendor;
                $recommendedPrice = ($userVendorFound && $userVendorPrice !== null) ? $userVendorPrice : $basePrice;
            } else {
                $recommendedVendor = $cheapestVendor ?? 'Vendor Umum';
                $recommendedPrice = ($cheapestVendor !== null && is_finite($cheapestPrice)) ? $cheapestPrice : $basePrice;
            }

            $cheaperAlternative = null;
            if ($cheapestVendor !== null && is_finite($cheapestPrice) && $cheapestPrice < $recommendedPrice) {
                $cheaperAlternative = [
                    'vendor' => $cheapestVendor,
                    'harga' => $cheapestPrice,
                    'selisih_total' => ($recommendedPrice - $cheapestPrice) * $qtyItem
                ];
            }

            $finalCheapestPrice = ($cheapestVendor !== null && is_finite($cheapestPrice)) ? $cheapestPrice : $basePrice;

            $ifHighest = $highestPrice > 0 ? $highestPrice : $basePrice;
            $tolPct = floatval($config['pct'] ?? 5);
            $maxAllowedPrice = $ifHighest > 0 ? round($ifHighest * (1 + ($tolPct / 100)), 2) : 0;
            $itemDetails[$kodeBarang] = [
                'highest_price' => $ifHighest,
                'max_allowed_price' => $maxAllowedPrice,
                'kode_barang' => $kodeBarang,
                'nama_material' => $namaBarang,
                'satuan' => $satuan,
                'qty' => $qtyItem,
                'base_price' => $basePrice,
                'cheapest_vendor' => $cheapestVendor ?? 'Vendor Umum',
                'cheapest_price' => $finalCheapestPrice,
                'cheapest_total' => $finalCheapestPrice * $qtyItem,
                'recommended_price' => $recommendedPrice,
                'recommended_vendor' => $recommendedVendor,
                'vendor_input' => $vendorInput,
                'user_vendor_found' => $userVendorFound,
                'user_vendor_price' => $userVendorPrice,
                'cheaper_alternative' => $cheaperAlternative
            ];
        }

        $singleVendorBest = null;
        if ($vendorInput !== '') {
            $userTotal = 0;
            $userItemsList = [];
            foreach ($itemDetails as $kode => $det) {
                $userTotal += $det['recommended_price'] * $det['qty'];
                $userItemsList[] = [
                    'kode_barang' => $kode,
                    'qty' => $det['qty'],
                    'harga' => $det['recommended_price']
                ];
            }
            $singleVendorBest = [
                'vendor' => $vendorInput,
                'total_cost' => $userTotal,
                'items' => $userItemsList
            ];
        } else {
            $bestTotal = PHP_FLOAT_MAX;
            foreach ($allVendors as $vName => $vData) {
                if ($vData['matched_count'] === $validItemsCount && $vData['total'] < $bestTotal) {
                    $bestTotal = $vData['total'];
                    $singleVendorBest = [
                        'vendor' => $vName,
                        'total_cost' => $vData['total'],
                        'items' => $vData['items']
                    ];
                }
            }
        }

        $multiVendorRaw = [];
        $multiVendorTotal = 0;

        foreach ($itemDetails as $kode => $details) {
            $vendor = $details['cheapest_vendor'];
            $cost = $details['cheapest_total'];
            $multiVendorRaw[] = [
                'kode_barang' => $kode,
                'nama_material' => $details['nama_material'],
                'qty' => $details['qty'],
                'satuan' => $details['satuan'],
                'vendor' => $vendor,
                'harga' => $details['cheapest_price'],
                'highest_price' => $details['highest_price'],
                'max_allowed_price' => $details['max_allowed_price'],
                'subtotal' => $cost
            ];
            $multiVendorTotal += $cost;
        }

        $multiVendorGroupsByVendor = [];
        foreach ($multiVendorRaw as $group) {
            $v = $group['vendor'];
            if (!isset($multiVendorGroupsByVendor[$v])) {
                $multiVendorGroupsByVendor[$v] = [
                    'vendor' => $v,
                    'items' => [],
                    'total_cost' => 0
                ];
            }
            $multiVendorGroupsByVendor[$v]['items'][] = $group;
            $multiVendorGroupsByVendor[$v]['total_cost'] += $group['subtotal'];
        }
        $multiVendorGroups = array_values($multiVendorGroupsByVendor);

        $thresholdPct = $config['pct'];
        $thresholdNominal = $config['nominal'];
        $totalSavings = 0;
        $suggestMultiVendor = false;

        if ($singleVendorBest && $multiVendorTotal > 0) {
            $totalSavings = $singleVendorBest['total_cost'] - $multiVendorTotal;

            if ($totalSavings > 0) {
                $singleVendorName = strtolower(trim($singleVendorBest['vendor']));
                $multiVendorNames = array_values(array_unique(array_map(fn($g) => strtolower(trim($g['vendor'])), $multiVendorGroups)));

                $vendorsDiffer = count($multiVendorNames) > 1 || ($singleVendorName !== ($multiVendorNames[0] ?? ''));
                $exceedsPct = ($singleVendorBest['total_cost'] > 0 && (($totalSavings / $singleVendorBest['total_cost']) * 100) > $thresholdPct);
                $exceedsNominal = $totalSavings > $thresholdNominal;

                $suggestMultiVendor = $vendorsDiffer && ($exceedsPct || $exceedsNominal);
            }
        }

        echo json_encode([
            'status' => 'success',
            'action' => 'batch_recommendations',
            'items' => $itemDetails,
            'config' => $config,
            'single_vendor_best' => $singleVendorBest,
            'multi_vendor_groups' => $multiVendorGroups,
            'multi_vendor_total' => $multiVendorTotal,
            'total_savings' => $totalSavings,
            'suggest_multi_vendor' => $suggestMultiVendor,
            'thresholds' => [
                'pct' => $thresholdPct,
                'nominal' => $thresholdNominal
            ]
        ]);
        exit;
    }

    // ============================================================
    // SINGLE ITEM MODE (backward compatible)
    // ============================================================
    if ($kodeBarang === '' || $qty <= 0) {
        echo json_encode(['status' => 'error', 'message' => 'Kode barang dan qty wajib diisi']);
        exit;
    }

    try {
        // Get base price from master_material
        $stmtMaterial = $pdo->prepare("
            SELECT kode_barang, nama_barang, harga_satuan as base_price, satuan
            FROM master_material
            WHERE kode_barang = :kode
        ");
        $stmtMaterial->execute([':kode' => $kodeBarang]);
        $material = $stmtMaterial->fetch(PDO::FETCH_ASSOC);

        if (!$material) {
            echo json_encode(['status' => 'error', 'message' => 'Material tidak ditemukan']);
            exit;
        }

        $basePrice = floatval($material['base_price']);
        $config = getVendorConfig($pdo);

        // Get vendor price history
        $priceHistory = getVendorPriceHistory($pdo, $kodeBarang);

        // Build recommendation
        $recommendations = [];
        $userVendorFound = false;
        $userVendorPrice = null;

        if ($vendorInput !== '' && $vendorInput !== 'Vendor Umum') {
            // Find user's vendor price
            foreach ($priceHistory as $ph) {
                if (stripos($ph['nama_vendor'], $vendorInput) !== false) {
                    $userVendorFound = true;
                    $userVendorPrice = $ph['harga'];
                    break;
                }
            }

            // Get cheapest other vendor
            $cheapestOther = null;
            foreach ($priceHistory as $ph) {
                if (stripos($ph['nama_vendor'], $vendorInput) === false && $ph['harga'] < $basePrice) {
                    $cheapestOther = $ph;
                    break;
                }
            }

            if ($userVendorFound && $userVendorPrice > $basePrice) {
                $recommendations['cheaper_alternative'] = [
                    'vendor' => $cheapestOther['nama_vendor'] ?? 'Tidak ada',
                    'harga' => $cheapestOther['harga'] ?? 0,
                    'selisih_total' => ($userVendorPrice - ($cheapestOther['harga'] ?? 0)) * $qty
                ];
            }
        } else {
            // Find cheapest vendor
            $cheapest = getCheapestVendor($pdo, $kodeBarang);
            if ($cheapest) {
                $recommendations['default_vendor'] = [
                    'vendor' => $cheapest['nama_vendor'],
                    'harga' => $cheapest['harga']
                ];
            } else {
                $recommendations['default_vendor'] = [
                    'vendor' => 'Vendor Umum',
                    'harga' => $basePrice
                ];
            }
        }

        // Multi-vendor check for multiple items (handled in frontend)
        echo json_encode([
            'status' => 'success',
            'kode_barang' => $kodeBarang,
            'nama_barang' => $material['nama_barang'],
            'base_price' => $basePrice,
            'vendor_input' => $vendorInput,
            'recommendations' => $recommendations,
            'config' => $config
        ]);

    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    }
    exit;
}

// Load vendors for management UI
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'load_vendors') {
    try {
        $stmt = $pdo->query("SELECT id, nama_vendor, kontak, rating, estimasi_pengiriman_hari, is_active FROM master_vendors ORDER BY rating DESC NULLS LAST, nama_vendor");
        $vendors = $stmt->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['status' => 'success', 'vendors' => $vendors]);
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'get_config') {
    echo json_encode(['status' => 'success', 'config' => getVendorConfig($pdo)]);
    exit;
}
// Save vendor recommendation config
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'save_config') {
    $input = json_decode(file_get_contents('php://input'), true);
    try {
        $pct = floatval($input['multi_vendor_threshold_pct'] ?? 5);
        $nominal = floatval($input['multi_vendor_threshold_nominal'] ?? 100000);
        $maxTolPct = floatval($input['max_price_tolerance_pct'] ?? 10);
        $pdo->prepare("INSERT INTO ai_settings (setting_key, setting_value, description) VALUES ('max_price_tolerance_pct', :t, 'Toleransi maksimal harga PO (%)') ON CONFLICT (setting_key) DO UPDATE SET setting_value = EXCLUDED.setting_value")->execute([':t' => $maxTolPct]);

        $stmt = $pdo->prepare("INSERT INTO ai_settings (setting_key, setting_value, description) VALUES
            ('multi_vendor_threshold_pct', :pct, 'Ambang batas selisih harga multi-vendor (%)')
            ON CONFLICT (setting_key) DO UPDATE SET setting_value = EXCLUDED.setting_value");
        $stmt->execute([':pct' => $pct]);

        $stmt = $pdo->prepare("INSERT INTO ai_settings (setting_key, setting_value, description) VALUES
            ('multi_vendor_threshold_nominal', :nominal, 'Ambang batas selisih harga multi-vendor (Rp)')
            ON CONFLICT (setting_key) DO UPDATE SET setting_value = EXCLUDED.setting_value");
        $stmt->execute([':nominal' => $nominal]);

        echo json_encode(['status' => 'success', 'message' => 'Kebijakan vendor berhasil disimpan']);
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    }
    exit;
}

// Create multiple PO for each vendor group (called from frontend multi-vendor mode)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'create_multi_vendor_pos') {
    $input = json_decode(file_get_contents('php://input'), true);

    $poGroups = $input['po_groups'] ?? [];  // Array of [{vendor, items: [{kode_barang, qty_po, harga_satuan, satuan, qty_kebutuhan_proyek}]}]
    $namaProyek = normalizeProjectName($input['nama_proyek'] ?? '');
    $tanggalKirim = !empty($input['tanggal_kirim']) ? $input['tanggal_kirim'] : date('Y-m-d');

    if (empty($poGroups) || empty($namaProyek)) {
        echo json_encode(['status' => 'error', 'message' => 'PO groups dan nama_proyek wajib diisi']);
        exit;
    }

    $pdo->beginTransaction();
    try {
        $noPoSequences = [];
        $totalCreated = 0;

        foreach ($poGroups as $group) {
            $vendor = trim($group['vendor'] ?? 'Vendor Umum');
            $items = $group['items'] ?? [];

            if ($vendor === '' || strtolower($vendor) === 'null') $vendor = 'Vendor Umum';
            if (empty($items)) continue;

            $total = 0;
            $poItems = [];
            foreach ($items as $item) {
                $kode = $item['kode_barang'] ?? '';
                $qty = floatval($item['qty_po'] ?? 0);
                $harga = floatval($item['harga_satuan'] ?? 0);
                if ($kode === '' || $qty <= 0) continue;
                $sub = $qty * $harga;
                $total += $sub;
                $poItems[] = [
                    'kode' => $kode,
                    'qty' => $qty,
                    'qty_kebutuhan' => $item['qty_kebutuhan_proyek'] ?? $qty,
                    'harga' => $harga,
                    'sat' => $item['satuan'] ?? '',
                    'sub' => $sub
                ];
            }

            if (empty($poItems)) continue;

            $noPo = 'PO-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -4));
            $ins = $pdo->prepare("INSERT INTO purchase_orders (no_po, nama_proyek, nama_vendor, tanggal_kirim, total_nilai, status) VALUES (:no,:proj,:ven,:tgl,:tot,'OPEN') RETURNING id");
            $ins->execute([':no' => $noPo, ':proj' => $namaProyek, ':ven' => $vendor, ':tgl' => $tanggalKirim, ':tot' => $total]);
            $poId = intval($ins->fetchColumn());

            $insItem = $pdo->prepare("INSERT INTO purchase_order_items (po_id, kode_barang, qty, qty_kebutuhan_proyek, qty_diterima, harga_satuan, subtotal) VALUES (:id,:k,:q,:qk,0,:h,:s)");
            foreach ($poItems as $p) {
                $insItem->execute([':id' => $poId, ':k' => $p['kode'], ':q' => $p['qty'], ':qk' => $p['qty_kebutuhan'], ':h' => $p['harga'], ':s' => $p['sub']]);
            }

            $noPoSequences[] = $noPo;
            $totalCreated++;
        }

        $pdo->commit();
        echo json_encode([
            'status' => 'success',
            'po_numbers' => $noPoSequences,
            'message' => "Berhasil buat $totalCreated PO untuk masing-masing vendor."
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollback();
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    }
    exit;
}

echo json_encode(['status' => 'error', 'message' => 'Action tidak dikenali']);
?>