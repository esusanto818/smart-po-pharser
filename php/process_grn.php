<?php
ini_set('display_errors', 0);
set_time_limit(60);
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(500);
        }
        echo json_encode([
            'status' => 'error',
            'message' => 'PHP Fatal Error: ' . $err['message'] . ' di baris ' . $err['line']
        ]);
    }
});
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/db.php';

$pdo = getDbConnection();

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

$input = [];
if ($method === 'POST') {
    $rawInput = file_get_contents('php://input');
    $input = json_decode($rawInput, true) ?? [];
    if (!empty($input['action'])) {
        $action = $input['action'];
    }
}

function isItemMatched(array $extItem, array $poItem): bool
{
    $extKode = strtoupper(trim((string)($extItem['kode_barang'] ?? '')));
    $extNama = strtolower(trim((string)($extItem['nama_barang'] ?? '')));
    $poKode  = strtoupper(trim((string)($poItem['kode_barang'] ?? '')));
    $poNama  = strtolower(trim((string)($poItem['nama_barang'] ?? '')));

    if ($extKode !== '' && $extKode === $poKode) {
        return true;
    }

    if ($extNama === '' || $poNama === '') {
        return false;
    }

    if (strpos($extNama, $poNama) !== false || strpos($poNama, $extNama) !== false) {
        return true;
    }

    $cleanExt = preg_replace('/[^a-z0-9\s]/', ' ', $extNama);
    $cleanPo  = preg_replace('/[^a-z0-9\s]/', ' ', $poNama);
    $wordsExt = array_filter(explode(' ', $cleanExt), fn($w) => strlen($w) >= 3);
    $wordsPo  = array_filter(explode(' ', $cleanPo), fn($w) => strlen($w) >= 3);

    if (!empty($wordsExt) && !empty($wordsPo)) {
        $common = array_intersect($wordsExt, $wordsPo);
        $ratio  = count($common) / min(count($wordsExt), count($wordsPo));
        if ($ratio >= 0.6) {
            return true;
        }
    }

    similar_text($cleanExt, $cleanPo, $percent);
    return $percent >= 65.0;
}

try {
    // 1. ACTION: LIST
    if ($action === 'list') {
        $stmtPo = $pdo->query("
            SELECT id, no_po, nama_proyek, nama_vendor, status, tanggal_kirim, created_at
            FROM purchase_orders
            WHERE status IN ('RELEASED', 'PARTIAL', 'PARTIAL_RECEIVED')
            ORDER BY id DESC
        ");
        $openPos = $stmtPo->fetchAll();

        $stmtGrn = $pdo->query("
            SELECT 
                g.id,
                g.no_grn,
                TO_CHAR(g.tanggal_terima, 'DD-MM-YYYY') AS tanggal_terima,
                po.no_po,
                po.status AS po_status,
                g.no_surat_jalan,
                g.status_match,
                g.bukti_foto,
                COALESCE(
                    (SELECT STRING_AGG(gi.kode_barang || ' (+' || gi.qty_diterima || ')', ', ')
                     FROM goods_receipt_items gi WHERE gi.grn_id = g.id),
                    '-'
                ) AS daftar_item
            FROM goods_receipts g
            LEFT JOIN purchase_orders po ON g.po_id = po.id
            ORDER BY g.id DESC
            LIMIT 50
        ");
        $grnHistory = $stmtGrn->fetchAll();

        $stmtStock = $pdo->query("
            SELECT 
                kode_barang,
                nama_barang,
                satuan,
                stok_gudang,
                stok_allocated,
                (stok_gudang - stok_allocated) AS stok_free
            FROM master_material
            ORDER BY kode_barang ASC
        ");
        $inventory = $stmtStock->fetchAll();

        $stmtOut = $pdo->query("
            SELECT 
                po.no_po,
                po.nama_proyek,
                po.nama_vendor,
                po.status,
                poi.kode_barang,
                COALESCE(mm.nama_barang, poi.kode_barang) AS nama_barang,
                poi.qty AS qty_po,
                COALESCE(rec.total_received, 0) AS qty_received,
                (poi.qty - COALESCE(rec.total_received, 0)) AS sisa_kurang
            FROM purchase_orders po
            JOIN purchase_order_items poi ON poi.po_id = po.id
            LEFT JOIN master_material mm ON mm.kode_barang = poi.kode_barang
            LEFT JOIN (
                SELECT gr.po_id, gri.kode_barang, SUM(gri.qty_diterima) AS total_received
                FROM goods_receipts gr
                JOIN goods_receipt_items gri ON gri.grn_id = gr.id
                GROUP BY gr.po_id, gri.kode_barang
            ) rec ON rec.po_id = po.id AND rec.kode_barang = poi.kode_barang
            WHERE (poi.qty - COALESCE(rec.total_received, 0)) > 0
              AND po.status IN ('RELEASED', 'PARTIAL', 'PARTIAL_RECEIVED')
            ORDER BY po.id DESC, poi.kode_barang ASC
        ");
        $outstandingPos = $stmtOut->fetchAll();

        echo json_encode([
            'status'          => 'success',
            'open_pos'        => $openPos ?: [],
            'outstanding_pos' => $outstandingPos ?: [],
            'grn_history'     => $grnHistory ?: [],
            'inventory'       => $inventory ?: []
        ]);
        exit;
    }

    // 2. ACTION: AUDIT
    if ($action === 'audit' && $method === 'POST') {
        $poId    = intval($input['po_id'] ?? 0);
        $rawText = trim($input['raw_text'] ?? '');
        $imgB64  = $input['image_base64'] ?? null;

        if ($poId <= 0) {
            throw new Exception('ID Purchase Order tidak valid.');
        }

        if ($rawText === '' && empty($imgB64)) {
            throw new Exception('Harap unggah foto Surat Jalan atau isi teks laporan gudang.');
        }

        $stmtPo = $pdo->prepare("SELECT * FROM purchase_orders WHERE id = :id");
        $stmtPo->execute([':id' => $poId]);
        $poHeader = $stmtPo->fetch();

        if (!$poHeader) {
            throw new Exception('Purchase Order tidak ditemukan di database.');
        }

        if (strtoupper($poHeader['status'] ?? '') === 'COMPLETED') {
            throw new Exception("PO {$poHeader['no_po']} sudah berstatus COMPLETED (lunas). Periksa kembali nomor PO pada Surat Jalan.");
        }

        $stmtItems = $pdo->prepare("
            SELECT 
                poi.kode_barang, 
                COALESCE(mm.nama_barang, poi.kode_barang) AS nama_barang, 
                poi.qty AS qty_po, 
                COALESCE(rec.total_received, 0) AS qty_received 
            FROM purchase_order_items poi
            LEFT JOIN master_material mm ON mm.kode_barang = poi.kode_barang
            LEFT JOIN (
                SELECT gr.po_id, gri.kode_barang, SUM(gri.qty_diterima) AS total_received
                FROM goods_receipts gr
                JOIN goods_receipt_items gri ON gri.grn_id = gr.id
                WHERE gr.po_id = :po_id
                GROUP BY gr.po_id, gri.kode_barang
            ) rec ON rec.po_id = poi.po_id AND rec.kode_barang = poi.kode_barang
            WHERE poi.po_id = :po_id
        ");
        $stmtItems->execute([':po_id' => $poId]);
        $poItems = $stmtItems->fetchAll();

        $prompt = "Anda adalah sistem OCR dokumen logistik gudang. Ekstrak data dari Surat Jalan ini.\n"
                . "ATURAN KETAT:\n"
                . "1. Baca angka kuantitas fisik (qty) dan nomor surat jalan yang tertulis di dokumen. JANGAN mengarang angka.\n"
                . "2. Nama perusahaan di kop surat kiri atas / kolom Pengirim adalah Vendor, BUKAN Supir.\n"
                . "3. Supplier umumnya tidak mencantumkan kode internal material; isi kode_barang dengan null jika tidak ada di dokumen.\n"
                . "4. Kembalikan HANYA format JSON valid tanpa markdown:\n"
                . '{"no_surat_jalan": "string atau null", "no_po": "string atau null", "items": [{"nama_barang": "string", "kode_barang": "string atau null", "qty": number}]}';

        $messages = [
            ['role' => 'system', 'content' => $prompt]
        ];

        $userContent = [];
        if ($rawText !== '') {
            $userContent[] = ['type' => 'text', 'text' => "Teks Laporan Gudang:\n" . $rawText];
        }

        if (!empty($imgB64)) {
            if (extension_loaded('gd') && function_exists('imagecreatefromstring') && preg_match('/^data:image\/\w+;base64,/', $imgB64)) {
                $rawBin = @base64_decode(substr($imgB64, strpos($imgB64, ',') + 1));
                $srcImg = $rawBin ? @imagecreatefromstring($rawBin) : false;
                if ($srcImg !== false) {
                    $origW = imagesx($srcImg);
                    $origH = imagesy($srcImg);
                    $maxW  = 1000;
                    if ($origW > $maxW) {
                        $newW = $maxW;
                        $newH = intval(($origH / $origW) * $newW);
                        $dstImg = imagecreatetruecolor($newW, $newH);
                        imagecopyresampled($dstImg, $srcImg, 0, 0, 0, 0, $newW, $newH, $origW, $origH);
                        imagedestroy($srcImg);
                        $srcImg = $dstImg;
                    }
                    ob_start();
                    imagejpeg($srcImg, null, 80);
                    $compressedBin = ob_get_clean();
                    imagedestroy($srcImg);
                    if ($compressedBin) {
                        $imgB64 = 'data:image/jpeg;base64,' . base64_encode($compressedBin);
                    }
                }
            }
            $userContent[] = [
                'type'      => 'image_url',
                'image_url' => ['url' => $imgB64]
            ];
        }
        $messages[] = ['role' => 'user', 'content' => $userContent];

        $apiUrl = defined('AI_API_URL') ? AI_API_URL : 'https://groq.com';
        $apiKey = defined('AI_API_KEY') ? AI_API_KEY : '';
        $model  = 'qwen/qwen3.8-27b';

        foreach (['ai_settings', 'settings', 'system_settings', 'config'] as $tbl) {
            try {
                $stmtCfg = $pdo->query("SELECT * FROM $tbl LIMIT 1");
                if ($stmtCfg && ($cfg = $stmtCfg->fetch(PDO::FETCH_ASSOC))) {
                    if (!empty($cfg['ai_api_url'])) $apiUrl = $cfg['ai_api_url'];
                    if (!empty($cfg['ai_api_key'])) $apiKey = $cfg['ai_api_key'];
                    break;
                }
            } catch (Exception $e) {}
        }

        $ch = curl_init($apiUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $apiKey
            ],
            CURLOPT_POSTFIELDS     => json_encode([
                'model'           => $model,
                'messages'        => $messages,
                'temperature'     => 0.0,
                'response_format' => ['type' => 'json_object']
            ]),
            CURLOPT_TIMEOUT        => 45
        ]);

        $aiResponse = curl_exec($ch);
        $httpCode   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr    = curl_error($ch);
        curl_close($ch);

        if ($curlErr || $httpCode >= 400) {
            throw new Exception("Gagal menghubungi AI Vision API (HTTP $httpCode): $curlErr $aiResponse");
        }

        $aiJson     = json_decode($aiResponse, true);
        $contentStr = $aiJson['choices'][0]['message']['content'] ?? '{}';

        /**
         * Parse JSON yang robust: handle markdown block (```json) dan variasi key
         */
        function parseAiJsonRobust($content) {
            if ($content === null || $content === '') {
                return null;
            }

            // Hapus markdown code block jika ada (```json atau ``` )
            $content = preg_replace('/^```(?:json)?\s*/i', '', $content);
            $content = preg_replace('/\s*```$/', '', $content);
            $content = trim($content);

            // Coba parse langsung
            $decoded = json_decode($content, true);
            if ($decoded !== null && json_last_error() === JSON_ERROR_NONE) {
                return $decoded;
            }

            // Jika gagal, coba ekstrak JSON dari teks
            if (preg_match('/\{[\s\S]*?\}/', $content, $matches)) {
                $decoded = json_decode($matches[0], true);
                if ($decoded !== null && json_last_error() === JSON_ERROR_NONE) {
                    return $decoded;
                }
            }

            return null;
        }

        $extracted = parseAiJsonRobust($contentStr) ?? [];

        $noSj = !empty($extracted['no_surat_jalan']) 
            ? strtoupper(trim($extracted['no_surat_jalan'])) 
            : 'SJ-' . date('Ymd-His');

        $extractedItems = $extracted['items'] ?? [];

        $stmtDup = $pdo->prepare("SELECT id FROM goods_receipts WHERE LOWER(BTRIM(no_surat_jalan)) = LOWER(BTRIM(:no_sj))");
        $stmtDup->execute([':no_sj' => $noSj]);
        $isDuplicateSj = (bool) $stmtDup->fetch();

        $auditItems    = [];
        $hasPartial    = false;
        $hasOver       = false;
        $totalMatched  = 0.0;
        $openPoItems   = array_values(array_filter($poItems, fn($i) => (floatval($i['qty_po']) - floatval($i['qty_received'])) > 0));

        foreach ($openPoItems as $item) {
            $sisaPo      = floatval($item['qty_po']) - floatval($item['qty_received']);
            $qtyDiterima = 0.0;

            foreach ($extractedItems as $extItem) {
                $matched = isItemMatched($extItem, $item);

                if (!$matched && count($openPoItems) === 1 && count($extractedItems) === 1 && trim((string)($extItem['nama_barang'] ?? '')) !== '') {
                    $matched = true;
                }

                if ($matched) {
                    $qtyDiterima += floatval($extItem['qty'] ?? 0);
                }
            }

            $totalMatched += $qtyDiterima;
            $selisih       = $qtyDiterima - $sisaPo;
            $statusItem    = 'FULL_MATCH';

            if ($selisih > 0) {
                $statusItem = 'OVER_DELIVERY';
                $hasOver = true;
            } elseif ($qtyDiterima < $sisaPo) {
                $statusItem = 'PARTIAL';
                $hasPartial = true;
            }

            $auditItems[] = [
                'kode_barang'  => $item['kode_barang'],
                'nama_barang'  => $item['nama_barang'],
                'qty_po'       => $sisaPo,
                'qty_diterima' => $qtyDiterima,
                'selisih'      => $selisih,
                'status_item'  => $statusItem
            ];
        }

        $statusMatch  = 'FULL_MATCH';
        $catatanAudit = 'Seluruh kuantitas material pada Surat Jalan cocok 100% dengan sisa PO.';

        if ($isDuplicateSj) {
            $statusMatch  = 'DUPLICATE_SJ';
            $catatanAudit = "Nomor Surat Jalan ($noSj) sudah pernah dicatat sebelumnya untuk PO ini.";
        } elseif (empty($auditItems) || $totalMatched <= 0) {
            $statusMatch  = 'REJECTED';
            $catatanAudit = 'Tidak ada item pada Surat Jalan yang cocok dengan sisa item terbuka di PO ini (atau PO sudah lunas).';
        } elseif ($hasOver) {
            $statusMatch  = 'OVER_DELIVERY';
            $catatanAudit = 'Terdapat item melebihi sisa kuantitas PO.';
        } elseif ($hasPartial) {
            $statusMatch  = 'PARTIAL_MATCH';
            $catatanAudit = 'Penerimaan sebagian (Partial Delivery). Sisa item tetap terbuka di PO.';
        }

        echo json_encode([
            'status' => 'success',
            'meta'   => [
                'model_used'    => $model,
                'raw_extracted' => $extracted
            ],
            'grn_audit' => [
                'po_id'          => $poId,
                'no_po'          => $poHeader['no_po'],
                'no_surat_jalan' => $noSj,
                'nama_proyek'    => $poHeader['nama_proyek'],
                'nama_vendor'    => $poHeader['nama_vendor'],
                'tanggal_terima' => date('Y-m-d'),
                'status_match'   => $statusMatch,
                'catatan_audit'  => $catatanAudit,
                'items'          => $auditItems
            ]
        ]);
        exit;
    }

    // 3. ACTION: CONFIRM
    if ($action === 'confirm' && $method === 'POST') {
        $grnAudit = $input['grn_audit'] ?? null;
        $imgB64   = $input['image_base64'] ?? null;

        if (!$grnAudit || empty($grnAudit['po_id'])) {
            throw new Exception('Payload audit GRN tidak lengkap.');
        }

        $poId         = intval($grnAudit['po_id']);
        $noSj         = trim($grnAudit['no_surat_jalan'] ?? '');
        $tglTerima    = $grnAudit['tanggal_terima'] ?? date('Y-m-d');
        $statusMatch  = $grnAudit['status_match'] ?? 'FULL_MATCH';
        $items        = $grnAudit['items'] ?? [];

        if (in_array($statusMatch, ['OVER_DELIVERY', 'REJECTED', 'DUPLICATE_SJ'], true)) {
            throw new Exception("Transaksi ditolak karena status audit: $statusMatch");
        }

        $validItems = array_values(array_filter($items, function ($it) {
            return !empty($it['kode_barang']) && floatval($it['qty_diterima'] ?? 0) > 0;
        }));

        if (empty($validItems)) {
            throw new Exception('Transaksi ditolak: Tidak ada item valid dengan kuantitas diterima > 0. Mencegah pembuatan GRN kosong.');
        }

        $buktiFotoPath = null;
        if (!empty($imgB64) && is_string($imgB64) && strpos($imgB64, 'base64,') !== false) {
            $parts = explode('base64,', $imgB64, 2);
            $header = strtolower($parts[0]);
            $rawBase64 = str_replace(' ', '+', $parts[1]);

            $ext = 'jpg';
            if (strpos($header, 'png') !== false) {
                $ext = 'png';
            } elseif (strpos($header, 'webp') !== false) {
                $ext = 'webp';
            }

            $decodedImg = base64_decode($rawBase64);
            if ($decodedImg === false || strlen($decodedImg) < 50) {
                throw new Exception('Gagal mendekode data gambar Surat Jalan.');
            }

            $baseDir   = realpath(__DIR__ . '/..') ?: (__DIR__ . '/..');
            $uploadDir = $baseDir . '/uploads/sj/';
            if (!is_dir($uploadDir)) {
                if (!@mkdir($uploadDir, 0775, true)) {
                    throw new Exception("Gagal membuat folder upload: $uploadDir");
                }
            }

            $safeSj   = preg_replace('/[^A-Za-z0-9\-]/', '_', $noSj ?: 'NOSJ');
            $fileName = 'SJ_' . date('Ymd_His') . '_' . $safeSj . '_' . substr(uniqid(), -4) . '.' . $ext;
            $fullPath = $uploadDir . $fileName;

            if (@file_put_contents($fullPath, $decodedImg) === false) {
                throw new Exception("Gagal menulis file gambar ke $fullPath (periksa permission folder uploads/sj).");
            }

            $buktiFotoPath = 'uploads/sj/' . $fileName;
        }

        $pdo->beginTransaction();

        try {
            $pdo->exec("ALTER TABLE goods_receipts ADD COLUMN IF NOT EXISTS bukti_foto TEXT");

            if ($noSj !== '') {
                $stmtDup = $pdo->prepare("SELECT id FROM goods_receipts WHERE LOWER(BTRIM(no_surat_jalan)) = LOWER(BTRIM(:no_sj))");
                $stmtDup->execute([':no_sj' => $noSj]);
                if ($stmtDup->fetch()) {
                    throw new Exception("Surat Jalan $noSj sudah terdaftar untuk PO ini.");
                }
            }

            $noGrn = 'GRN-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -4));

            $stmtInsertGrn = $pdo->prepare("
                INSERT INTO goods_receipts 
                    (no_grn, po_id, no_surat_jalan, tanggal_terima, status_match, bukti_foto)
                VALUES 
                    (:no_grn, :po_id, :no_sj, :tgl_terima, :status_match, :bukti_foto)
                RETURNING id
            ");
            $stmtInsertGrn->execute([
                ':no_grn'       => $noGrn,
                ':po_id'        => $poId,
                ':no_sj'        => $noSj,
                ':tgl_terima'   => $tglTerima,
                ':status_match' => $statusMatch,
                ':bukti_foto'   => $buktiFotoPath
            ]);
            $grnRow = $stmtInsertGrn->fetch();
            $grnId  = intval($grnRow['id']);

            $stmtItem = $pdo->prepare("
                INSERT INTO goods_receipt_items (grn_id, kode_barang, qty_po, qty_diterima, selisih)
                VALUES (:grn_id, :kode_barang, :qty_po, :qty_diterima, :selisih)
            ");
            $stmtStok = $pdo->prepare("


                UPDATE master_material 
                SET stok_gudang = COALESCE(stok_gudang, 0) + :qty 
                WHERE kode_barang = :kode_barang
            ");

            foreach ($validItems as $item) {
                $kodeBarang  = $item['kode_barang'];
                $qtyPo       = floatval($item['qty_po'] ?? 0);
                $qtyDiterima = floatval($item['qty_diterima'] ?? 0);
                $selisih     = isset($item['selisih']) ? floatval($item['selisih']) : ($qtyDiterima - $qtyPo);

                $stmtItem->execute([
                    ':grn_id'       => $grnId,
                    ':kode_barang'  => $kodeBarang,
                    ':qty_po'       => $qtyPo,
                    ':qty_diterima' => $qtyDiterima,
                    ':selisih'      => $selisih
                ]);

                $stmtStok->execute([
                    ':qty'         => $qtyDiterima,
                    ':kode_barang' => $kodeBarang
                ]);
            }

            $stmtCheckPo = $pdo->prepare("
                SELECT COUNT(*) AS sisa_item 
                FROM purchase_order_items poi
                LEFT JOIN (
                    SELECT gr.po_id, gri.kode_barang, SUM(gri.qty_diterima) AS total_received
                    FROM goods_receipts gr
                    JOIN goods_receipt_items gri ON gri.grn_id = gr.id
                    WHERE gr.po_id = :po_id
                    GROUP BY gr.po_id, gri.kode_barang
                ) rec ON rec.po_id = poi.po_id AND rec.kode_barang = poi.kode_barang
                WHERE poi.po_id = :po_id AND COALESCE(rec.total_received, 0) < poi.qty
            ");
            $stmtCheckPo->execute([':po_id' => $poId]);
            $sisaRow     = $stmtCheckPo->fetch();
            $newPoStatus = (intval($sisaRow['sisa_item']) === 0) ? 'COMPLETED' : 'PARTIAL';

            $stmtUpdatePo = $pdo->prepare("UPDATE purchase_orders SET status = :status WHERE id = :id");
            $stmtUpdatePo->execute([
                ':status' => $newPoStatus,
                ':id'     => $poId
            ]);

            $pdo->commit();

            echo json_encode([
                'status'      => 'success',
                'message'     => "GRN $noGrn berhasil disimpan & stok gudang diperbarui.",
                'no_grn'      => $noGrn,
                'po_status'   => $newPoStatus,
                'bukti_foto'  => $buktiFotoPath
            ]);
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($buktiFotoPath) {
                $baseDir = realpath(__DIR__ . '/..') ?: (__DIR__ . '/..');
                @unlink($baseDir . '/' . $buktiFotoPath);
            }
            throw $e;
        }
    }

    throw new Exception('Action atau metode HTTP tidak dikenali.');
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode([
        'status'  => 'error',
        'message' => $e->getMessage()
    ]);
}
