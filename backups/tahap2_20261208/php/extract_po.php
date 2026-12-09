<?php
header('Content-Type: application/json; charset=utf-8');
require_once 'ai.client.php';
require_once 'privacy.guard.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Metode tidak diizinkan']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$rawText = trim($input['raw_text'] ?? '');
$imageBase64 = $input['image_base64'] ?? null;

if (empty($rawText) && empty($imageBase64)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Teks pesanan atau foto nota wajib diisi']);
    exit;
}

/**
 * Standarisasi nama proyek agar konsisten (misal: "proyek gedung a" -> "Gedung A")
 */
function normalizeProjectName($name) {
    if ($name === null) return null;
    $clean = trim(preg_replace('/\s+/', ' ', $name));
    if ($clean === '' || strtolower($clean) === 'null' || strtolower($clean) === 'tidak disebutkan') {
        return null;
    }
    $clean = preg_replace('/^proyek\s+/i', '', $clean);
    return ucwords(strtolower($clean));
}

function getRelevantInventory($pdo, $userText, $limit = 25) {
    $cleanText = preg_replace('/[^a-zA-Z0-9\s]/', ' ', strtolower($userText));
    $words = array_unique(array_filter(explode(' ', $cleanText)));

    $stopwords = [
        'order', 'pesan', 'pesen', 'beli', 'beliin', 'tolong', 'kirim', 'untuk', 'buat',
        'proyek', 'besok', 'lusa', 'hari', 'ini', 'ke', 'di', 'dan', 'sama', 'dengan', 'yang',
        'sak', 'batang', 'btg', 'lonjor', 'dus', 'rit', 'kg', 'kilo', 'lembar', 'unit', 'pcs', 'bks',
        'alokasi', 'alokasikan', 'vendor', 'po'
    ];

    $keywords = [];
    foreach ($words as $w) {
        if (strlen($w) >= 3 && !in_array($w, $stopwords) && !is_numeric($w)) {
            $keywords[] = $w;
        }
    }

    if (empty($keywords)) {
        $stmt = $pdo->prepare("
            SELECT kode_barang, nama_barang, satuan, 
                   (stok_gudang - COALESCE(stok_allocated, 0)) AS stok_gudang, 
                   harga_satuan 
            FROM master_material 
            ORDER BY kode_barang ASC 
            LIMIT :lim
        ");
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    $conditions = [];
    $params = [];
    foreach ($keywords as $idx => $kw) {
        $paramName = ":kw{$idx}";
        $conditions[] = "(nama_barang ILIKE {$paramName} OR spesifikasi ILIKE {$paramName} OR kode_barang ILIKE {$paramName})";
        $params[$paramName] = "%{$kw}%";
    }

    $whereClause = implode(' OR ', $conditions);
    $sql = "SELECT kode_barang, nama_barang, satuan, 
                   (stok_gudang - COALESCE(stok_allocated, 0)) AS stok_gudang, 
                   harga_satuan 
            FROM master_material 
            WHERE {$whereClause} 
            ORDER BY kode_barang ASC 
            LIMIT {$limit}";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function getRelevantRab($pdo, $filteredMaterials) {
    if (empty($filteredMaterials)) {
        return [];
    }

    $kodeList = array_column($filteredMaterials, 'kode_barang');
    $placeholders = implode(',', array_fill(0, count($kodeList), '?'));

    $sql = "SELECT nama_proyek, kode_barang, qty_anggaran, qty_terpakai, (qty_anggaran - qty_terpakai) AS sisa_qty_rab 
            FROM rab_proyek 
            WHERE kode_barang IN ({$placeholders})";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($kodeList);
    return $stmt->fetchAll();
}

$pdo = getDbConnection();

try {
    $pdo->exec("ALTER TABLE master_material ADD COLUMN IF NOT EXISTS stok_allocated NUMERIC DEFAULT 0");

    $aiCfg = getAiSettings($pdo);
    $advisorTone = $aiCfg['advisor_tone_instruction'] ?? 'Analisis tegas maksimal 2 kalimat Bahasa Indonesia.';

    // 1. Data Masking
    $maskResult = applyDataMasking($pdo, $rawText);
    $safeUserText = $maskResult['masked_text'];
    $maskMap = $maskResult['map'];
    $isMasked = $maskResult['is_masked'];

    // 2. Ambil Inventory (Stok Free) & RAB
    $materials = getRelevantInventory($pdo, $rawText, 25);
    $rabList = getRelevantRab($pdo, $materials);

    // Map katalog & RAB untuk validasi deterministik di PHP
    $catalogMap = [];
    foreach ($materials as $m) {
        $catalogMap[$m['kode_barang']] = $m;
    }

    $rabMap = [];
    foreach ($rabList as $r) {
        $normProj = strtolower(normalizeProjectName($r['nama_proyek']) ?? '');
        $rabMap[$normProj . '|' . $r['kode_barang']] = $r;
    }

    $catalogJson = json_encode($materials, JSON_UNESCAPED_UNICODE);
    $today = date('Y-m-d');

    // AGEN 1: Fokus ekstraksi entitas & kuantitas (qty_diminta vs qty_alokasi)
    $promptAgen1 = <<<EOT
Ekstraktor Pengadaan Material. Hari ini: {$today}.
KATALOG:{$catalogJson}

Aturan:
1. Output HANYA JSON valid tanpa markdown.
2. Pertahankan token samaran seperti [PROYEK_ALPHA] atau [VENDOR_MITRA_01] persis aslinya.
3. Cocokkan item ke KATALOG (isi kode_barang, nama_barang, satuan, harga_satuan dari KATALOG; jika tidak ada di KATALOG isi kode_barang=null, harga_satuan=0).
4. Pisahkan kuantitas:
   - "qty_diminta": jumlah total barang yang dipesan/dibutuhkan.
   - "qty_alokasi": jumlah khusus yang diminta untuk dialokasikan ke proyek (jika teks menyebut misal "buat PO 10 rit, alokasikan 5 rit", maka qty_diminta=10 dan qty_alokasi=5; jika tidak disebut terpisah, samakan dengan qty_diminta).
5. Ekstrak "nama_proyek" (tanpa kata "Proyek", contoh: "proyek gedung A" -> "Gedung A") dan "nama_vendor" jika disebut.

Format JSON:
{"nama_proyek":null,"tanggal_kirim":"YYYY-MM-DD|null","nama_vendor":null,"total_estimasi_harga":0,"items":[{"kode_barang":null,"nama_barang":"","qty_diminta":0,"qty_alokasi":0,"satuan":"","stok_gudang":0,"sisa_qty_rab":null,"harga_satuan":0,"subtotal":0,"status_stok":"","status_rab":""}]}
EOT;

    if (!empty($imageBase64)) {
        $userMessageAgen1 = [
            ['type' => 'text', 'text' => !empty($safeUserText) ? $safeUserText : 'Ekstrak item dan kuantitas dari foto nota ini.'],
            ['type' => 'image_url', 'image_url' => ['url' => $imageBase64]]
        ];
    } else {
        $userMessageAgen1 = $safeUserText;
    }

    $resAgen1 = callAiWithFallback($pdo, 'AGEN_1_AUDITOR', [
        ['role' => 'system', 'content' => $promptAgen1],
        ['role' => 'user', 'content' => $userMessageAgen1]
    ], 0.0, true, $isMasked);

    $auditDataMasked = json_decode($resAgen1['content'], true);

    // Unmask dulu sebelum validasi deterministik terhadap DB
    $auditDataReal = restoreDataMasking($auditDataMasked, $maskMap);
    $auditDataReal['nama_proyek'] = normalizeProjectName($auditDataReal['nama_proyek'] ?? null);
    $normProyekKey = strtolower($auditDataReal['nama_proyek'] ?? '');

    // Validasi deterministik PHP untuk mencegah false-positive OVER_BUDGET_RAB & menjaga akurasi stok/alokasi
    $totalEstimasi = 0;
    if (!empty($auditDataReal['items']) && is_array($auditDataReal['items'])) {
        foreach ($auditDataReal['items'] as &$item) {
            $kode = $item['kode_barang'] ?? null;
            $qtyDiminta = floatval($item['qty_diminta'] ?? 0);
            $qtyAlokasi = isset($item['qty_alokasi']) && floatval($item['qty_alokasi']) > 0
                ? floatval($item['qty_alokasi'])
                : $qtyDiminta;

            $item['qty_diminta'] = $qtyDiminta;
            $item['qty_alokasi'] = $qtyAlokasi;

            if ($kode && isset($catalogMap[$kode])) {
                $cat = $catalogMap[$kode];
                $stokFree = floatval($cat['stok_gudang']);
                $harga = floatval($cat['harga_satuan']);

                $item['nama_barang']  = $cat['nama_barang'];
                $item['satuan']       = $cat['satuan'];
                $item['stok_gudang']  = $stokFree;
                $item['harga_satuan'] = $harga;
                $item['subtotal']     = $qtyDiminta * $harga;
                $totalEstimasi       += $item['subtotal'];

                // Cek kecukupan stok terhadap kebutuhan alokasi (atau qty_diminta jika sama)
                $kebutuhanStok = $qtyAlokasi;
                $item['status_stok'] = ($stokFree >= $kebutuhanStok) ? 'STOK_CUKUP' : 'STOK_KURANG';

                // Cek RAB spesifik untuk proyek + kode_barang ini
                $rabKey = $normProyekKey . '|' . $kode;
                if ($normProyekKey !== '' && isset($rabMap[$rabKey]) && floatval($rabMap[$rabKey]['qty_anggaran']) > 0) {
                    $sisaRab = floatval($rabMap[$rabKey]['sisa_qty_rab']);
                    $item['sisa_qty_rab'] = $sisaRab;
                    $item['status_rab'] = ($qtyDiminta <= $sisaRab) ? 'AMAN_RAB' : 'OVER_BUDGET_RAB';
                } else {
                    $item['sisa_qty_rab'] = null;
                    $item['status_rab'] = 'NON_RAB';
                }
            } else {
                $item['kode_barang']  = null;
                $item['stok_gudang']  = 0;
                $item['harga_satuan'] = 0;
                $item['subtotal']     = 0;
                $item['sisa_qty_rab'] = null;
                $item['status_stok']  = 'TIDAK_TERDAFTAR';
                $item['status_rab']   = 'NON_RAB';
            }
        }
        unset($item);
    }
    $auditDataReal['total_estimasi_harga'] = $totalEstimasi;

    // Mask kembali sebelum dikirim ke AGEN 2
    $reMasked = applyDataMasking($pdo, json_encode($auditDataReal, JSON_UNESCAPED_UNICODE));

    // AGEN 2: Evaluasi risiko berdasarkan hasil validasi deterministik
    $promptAgen2 = <<<EOT
Manajer Pengadaan. Evaluasi JSON audit Agen 1.
Gaya bahasa: {$advisorTone}
Aturan:
1. Output HANYA JSON valid tanpa markdown.
2. Pertahankan token kurung siku persis tanpa diubah.
3. level_risiko: "AMAN" (semua STOK_CUKUP & bukan OVER_BUDGET_RAB), "PERINGATAN" (ada STOK_KURANG atau NON_RAB), "KRITIS" (ada OVER_BUDGET_RAB atau TIDAK_TERDAFTAR).
4. bisa_release: true jika minimal 1 item terdaftar di katalog.

Format JSON:
{"level_risiko":"AMAN|PERINGATAN|KRITIS","ringkasan_eksekutif":"","bisa_release":true}
EOT;

    $resAgen2 = callAiWithFallback($pdo, 'AGEN_2_ADVISOR', [
        ['role' => 'system', 'content' => $promptAgen2],
        ['role' => 'user', 'content' => $reMasked['masked_text']]
    ], 0.1, true, $reMasked['is_masked']);

    $advisorDataMasked = json_decode($resAgen2['content'], true);
    $advisorDataReal = restoreDataMasking($advisorDataMasked, $reMasked['map']);

    echo json_encode([
        'status' => 'success',
        'audit' => $auditDataReal,
        'advisor' => $advisorDataReal,
        'meta' => [
            'agen1_model' => $resAgen1['model_used'] ?? '-',
            'agen2_model' => $resAgen2['model_used'] ?? '-',
            'privacy_shield' => $isMasked ? 'ACTIVE' : 'BYPASS'
        ]
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => $e->getMessage()
    ]);
}
