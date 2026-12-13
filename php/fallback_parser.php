<?php
/**
 * fallback_parser.php — Deterministic Local Fallback Parser (Anti-Down / Offline Ready)
 *
 * Dipakai saat SEMUA provider cloud AI gagal (timeout/DNS/network).
 * Membaca Master Material & Master Proyek dari PostgreSQL, lalu mengekstrak
 * nama proyek serta pasangan (nama_material + qty + satuan) langsung dari
 * teks input user memakai segmentasi per koma/baris + regex + skor best-match.
 */

if (!function_exists('normalizeProjectName')) {
    function normalizeProjectName($name) {
        if ($name === null) return null;
        $clean = trim(preg_replace('/\s+/', ' ', (string)$name));
        if ($clean === '' || strtolower($clean) === 'null' || strtolower($clean) === 'tidak disebutkan') return null;
        $clean = preg_replace('/^proyek\s+/i', '', $clean);
        return ucwords(strtolower($clean));
    }
}

/**
 * Satuan transaksi yang dihitung sebagai kuantitas (bukan spesifikasi produk).
 */
function fallbackSatuanTransaksi() {
    return ['sak', 'btg', 'batang', 'rit', 'dus', 'pcs', 'unit', 'lonjor', 'lembar', 'm3', 'liter', 'kgm'];
}

/**
 * Ekstrak nama proyek dari teks: pola "proyek <nama>" dengan batas sampai
 * bertemu kata kunci material atau angka kuantitas, agar tidak ikut menangkap
 * "Merr Semen 40 Kg 20 Sak".
 */
function fallbackExtractProjectName($pdo, $text) {
    // pola eksplisit "proyek <nama>" — berhenti di kata material/angka/koma
    if (preg_match('/(?:proyek|untuk)\s+([a-zA-Z][a-zA-Z0-9\-]*(?:\s+[a-zA-Z][a-zA-Z0-9\-]*)*?)(?=\s+(?:\d+|material|untuk|yang|dengan|butuh|beli|semen|besi|pasir|beton|batu|bata|kawat|cat|triplek|gypsum|keramik|granit|kerikil|pasir|hollow|rooster|pipa|kabel|kaca|atap|genteng)|\s*,|\.|$)/iu', $text, $m)) {
        $name = normalizeProjectName($m[1]);
        if ($name) return $name;
    }
    // Fuzzy terhadap daftar proyek di DB
    try {
        $projs = $pdo->query("
            SELECT DISTINCT nama_proyek FROM (
                SELECT nama_proyek FROM stock_allocations WHERE nama_proyek IS NOT NULL
                UNION
                SELECT nama_proyek FROM purchase_orders WHERE nama_proyek IS NOT NULL
            ) t ORDER BY nama_proyek
        ")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {
        $projs = [];
    }
    $textLower = mb_strtolower($text);
    foreach ($projs as $p) {
        if ($p !== '' && strpos($textLower, mb_strtolower($p)) !== false) return normalizeProjectName($p);
    }
    return null;
}

/**
 * Skor kecocokan satu segmen teks terhadap satu material master.
 * Semakin tinggi semakin cocok. 0 = tidak cocok.
 */
function fallbackMatchScore($segmentLower, $mat) {
    $score = 0;
    $nama = mb_strtolower($mat['nama_barang'] ?? '');
    $kode = mb_strtolower($mat['kode_barang'] ?? '');
    $spes = mb_strtolower($mat['spesifikasi'] ?? '');

    // nama material penuh muncul di segmen
    if ($nama !== '' && strpos($segmentLower, $nama) !== false) $score += 100;
    // kode muncul
    if ($kode !== '' && strpos($segmentLower, $kode) !== false) $score += 80;
    // spesifikasi (mis. "40kg", "pcc", "polos", "lumajang") muncul
    if ($spes !== '') {
        foreach (preg_split('/\s+/', $spes) as $tok) {
            $tok = trim($tok, ".,;()");
            if ($tok !== '' && strlen($tok) >= 2 && strpos($segmentLower, $tok) !== false) $score += 25;
        }
    }
    // kata-kata penting dari nama material (mis. "semen", "besi", "pasir", "beton", "polos")
    foreach (preg_split('/\s+/', $nama) as $tok) {
        $tok = trim($tok, ".,;()0123456789");
        if ($tok !== '' && strlen($tok) >= 3 && strpos($segmentLower, $tok) !== false) $score += 15;
    }
    return $score;
}

/**
 * Ekstrak qty dari satu segmen: HANYA angka yang diikuti satuan transaksi
 * di bagian akhir segmen. Abaikan angka spesifikasi di tengah (mis. "40 kg"
 * pada "semen 40 kg 20 sak" -> ambil 20, bukan 40).
 */
function fallbackExtractQty($segment) {
    $satuanList = fallbackSatuanTransaksi();
    $satRegex = implode('|', array_map('preg_quote', $satuanList));
    // Cari semua pasangan angka+satuan transaksi, ambil yang PALING AKHIR (paling dekat akhir segmen)
    if (preg_match_all('/(\d+(?:[.,]\d+)?)\s*(' . $satRegex . ')\b/i', $segment, $matches, PREG_SET_ORDER)) {
        $last = end($matches);
        return floatval(str_replace(',', '.', $last[1]));
    }
    // fallback: angka terakhir di segmen jika setidaknya ada kata material
    if (preg_match_all('/\d+(?:[.,]\d+)?/', $segment, $nums)) {
        return floatval(str_replace(',', '.', end($nums[0])));
    }
    return 0;
}

/**
 * Fallback utama: kembalikan struktur audit yang sama dengan output AGEN 1
 * tapi diisi dari segmentasi lokal + katalog DB + best-match 1 material per segmen.
 */
function fallbackParseAudit($pdo, $rawText) {
    $today = date('Y-m-d');
    $namaProyek = fallbackExtractProjectName($pdo, $rawText);

    // Ambil seluruh katalog material
    $materials = $pdo->query("
        SELECT kode_barang, nama_barang, satuan, stok_gudang,
               COALESCE(stok_allocated, 0) AS stok_allocated,
               harga_satuan, spesifikasi
        FROM master_material
        ORDER BY kode_barang ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Segmentasi input per koma / baris baru / titik-koma
    $segments = preg_split('/[,;\n]+/', $rawText);
    $segments = array_filter(array_map('trim', $segments), fn($s) => $s !== '');

    $items = [];
    $seenKode = [];

    foreach ($segments as $seg) {
        $segLower = mb_strtolower($seg);
        // Lewati segmen yang jelas bukan item material (mis. mengandung "proyek"/"alokasi" tanpa material)
        // tapi tetap izinkan jika mengandung angka+satuan
        $qty = fallbackExtractQty($seg);
        if ($qty <= 0) continue;

        // Pilih SATU material terbaik (best match) — jangan semua yang mirip
        $best = null; $bestScore = 0;
        foreach ($materials as $mat) {
            $sc = fallbackMatchScore($segLower, $mat);
            if ($sc > $bestScore) { $bestScore = $sc; $best = $mat; }
        }
        if (!$best || $bestScore < 10) continue; // skor terlalu rendah -> bukan material

        $key = strtoupper($best['kode_barang']);
        if (isset($seenKode[$key])) {
            // sudah ada, tambahkan qty-nya
            foreach ($items as &$it) {
                if (strtoupper($it['kode_barang']) === $key) { $it['qty_diminta'] += $qty; $it['qty_diminda'] = $it['qty_diminta']; $it['qty_alokasi'] = $it['qty_diminta']; }
            }
            unset($it);
            continue;
        }
        $seenKode[$key] = true;

        $items[] = [
            'kode_barang' => $best['kode_barang'],
            'nama_barang' => $best['nama_barang'],
            'qty_diminta' => $qty,
            'qty_diminda' => $qty,
            'qty_alokasi' => $qty,
            'satuan'      => $best['satuan'],
            'stok_gudang' => floatval($best['stok_gudang']),
            'stok_allocated' => floatval($best['stok_allocated']),
            'harga_satuan' => floatval($best['harga_satuan']),
        ];
    }

    return [
        'nama_proyek' => $namaProyek,
        'tanggal_kirim' => $today,
        'nama_vendor' => null,
        'total_estimasi_harga' => 0,
        'items' => $items,
    ];
}

/**
 * Fallback advisor (tanpa LLM): hitung level risiko dari status stok hasil grounding.
 */
function fallbackAdvisor($auditData) {
    $items = $auditData['items'] ?? [];
    $adaKurang = false; $adaTidakTerdaftar = false; $adaCukup = false;
    foreach ($items as $it) {
        $st = $it['status_stok'] ?? '';
        if ($st === 'BUKA_PO' || $st === 'STOK_KURANG' || $st === 'STOK_KURANG_TIDAK_ADA') $adaKurang = true;
        if ($st === 'TIDAK_TERDAFTAR') $adaTidakTerdaftar = true;
        if ($st === 'STOK_CUKUP') $adaCukup = true;
    }
    if (empty($items)) {
        $level = 'KRITIS';
    } elseif ($adaTidakTerdaftar) {
        $level = 'KRITIS';
    } elseif ($adaKurang) {
        $level = 'PERINGATAN';
    } else {
        $level = 'AMAN';
    }
    $ringkas = $level === 'AMAN'
        ? 'Semua material stoknya cukup (mode fallback lokal).'
        : ($level === 'PERINGATAN'
            ? 'Ada material kekurangan stok — perlu Buka PO (mode fallback lokal).'
            : 'Ada material tidak terdaftar / tidak ada item (mode fallback lokal).');
    return [
        'level_risiko' => $level,
        'ringkasan_eksekutif' => $ringkas,
        'bisa_release' => !$adaTidakTerdaftar && !empty($items),
        'buka_po_dibutuhkan' => $adaKurang,
        'detail' => ['stok_cukup' => $adaCukup ? ['ok'] : [], 'stok_kurang' => $adaKurang ? ['kurang'] : [], 'tidak_terdaftar' => $adaTidakTerdaftar ? ['x'] : []],
    ];
}