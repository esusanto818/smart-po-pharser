<?php
header("Content-Type: application/json; charset=utf-8");
require_once "ai.client.php";
require_once __DIR__ . "/json_parser.php";

$pdo = getDbConnection();

$pdo->exec("
    CREATE TABLE IF NOT EXISTS material_issues (
        id SERIAL PRIMARY KEY,
        no_issue VARCHAR(50) UNIQUE NOT NULL,
        nama_proyek VARCHAR(150) NOT NULL,
        penerima_lapangan VARCHAR(150),
        tanggal_keluar DATE NOT NULL,
        catatan_ai TEXT,
        created_at TIMESTAMP DEFAULT NOW()
    );
    CREATE TABLE IF NOT EXISTS material_issue_items (
        id SERIAL PRIMARY KEY,
        issue_id INTEGER REFERENCES material_issues(id) ON DELETE CASCADE,
        kode_barang VARCHAR(50) NOT NULL,
        qty_keluar NUMERIC NOT NULL CHECK (qty_keluar > 0),
        created_at TIMESTAMP DEFAULT NOW()
    );

    -- Indeks untuk performa query history
    CREATE INDEX IF NOT EXISTS idx_material_issues_proyek_tgl ON material_issues (nama_proyek, tanggal_keluar DESC);
    CREATE INDEX IF NOT EXISTS idx_material_issues_no_issue ON material_issues (no_issue);
    CREATE INDEX IF NOT EXISTS idx_material_issue_items_issue_id ON material_issue_items (issue_id);
    CREATE INDEX IF NOT EXISTS idx_material_issue_items_kode ON material_issue_items (kode_barang);
");

if ($_SERVER["REQUEST_METHOD"] === "GET") {
    try {
        // 1. Data alokasi per proyek untuk tiap material
        $projAllocStmt = $pdo->query("
            SELECT sa.kode_barang, sa.nama_proyek, sa.qty as alokasi_qty, sa.satuan,
                   COALESCE(mm.nama_barang, '') AS nama_barang
            FROM stock_allocations sa
            LEFT JOIN master_material mm ON mm.kode_barang = sa.kode_barang
            WHERE sa.qty > 0
            ORDER BY sa.kode_barang, sa.nama_proyek
        ");
        $projAllocData = $projAllocStmt->fetchAll(PDO::FETCH_ASSOC);

        // Group by kode_barang for easier client-side processing
        $projAlloc = [];
        foreach ($projAllocData as $row) {
            $kode = $row['kode_barang'];
            if (!isset($projAlloc[$kode])) {
                $projAlloc[$kode] = [
                    'kode_barang' => $kode,
                    'nama_barang' => $row['nama_barang'],
                    'total_alokasi' => 0,
                    'satuan' => $row['satuan'],
                    'projects' => []
                ];
            }
            $projAlloc[$kode]['total_alokasi'] += $row['alokasi_qty'];
            $projAlloc[$kode]['projects'][] = [
                'nama_proyek' => $row['nama_proyek'],
                'qty' => $row['alokasi_qty']
            ];
        }

        // 2. History issue per project per material (sudah keluar)
        // PENTING: key dinormalisasi LOWER(TRIM(nama_proyek)) agar "Gedung A" vs "gedung A"
        // tidak membuat entri terpisah, dan tidak tercampur dengan "Gudang A-sidoarjo".
        $issueHistoryStmt = $pdo->query("
            SELECT LOWER(TRIM(mi.nama_proyek)) AS nama_proyek_norm, UPPER(TRIM(mii.kode_barang)) AS kode_norm, SUM(mii.qty_keluar) as total_keluar
            FROM material_issue_items mii
            JOIN material_issues mi ON mii.issue_id = mi.id
            GROUP BY LOWER(TRIM(mi.nama_proyek)), UPPER(TRIM(mii.kode_barang))
        ");
        $issueHistoryData = $issueHistoryStmt->fetchAll(PDO::FETCH_ASSOC);
        $issueHistoryPerProj = [];
        foreach ($issueHistoryData as $row) {
            $key = $row['nama_proyek_norm'] . '|' . $row['kode_norm'];
            $issueHistoryPerProj[$key] = floatval($row['total_keluar']);
        }

        // 3. Inventory (stock gudang)
        $allocatedItems = $pdo->query("
            SELECT kode_barang, nama_barang, satuan, stok_gudang,
                   COALESCE(stok_allocated, 0) AS stok_allocated,
                   (stok_gudang - COALESCE(stok_allocated, 0)) AS stok_free
            FROM master_material
            WHERE COALESCE(stok_allocated, 0) > 0
            ORDER BY COALESCE(stok_allocated, 0) DESC, kode_barang ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        // 4. Raw issue history for dashboard
        $issueHistory = $pdo->query("
            SELECT mi.id, mi.no_issue, mi.nama_proyek, mi.penerima_lapangan,
                   TO_CHAR(mi.tanggal_keluar, 'DD-MM-YYYY') AS tanggal_keluar,
                   COALESCE(STRING_AGG(mii.kode_barang || ' (-' || mii.qty_keluar || ')', ', '), '-') AS daftar_item
            FROM material_issues mi
            LEFT JOIN material_issue_items mii ON mii.issue_id = mi.id
            GROUP BY mi.id
            ORDER BY mi.created_at DESC
            LIMIT 15
        ")->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            "status"       => "success",
            "inventory"    => $allocatedItems,
            "proj_alloc"   => array_values($projAlloc),
            "issue_history"=> $issueHistory,
            "issue_history_per_proj" => $issueHistoryPerProj
        ]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

$input  = json_decode(file_get_contents("php://input"), true);
$action = $input["action"] ?? "";

try {
    if ($action === "audit") {
        $rawText = trim($input["raw_text"] ?? "");
        if ($rawText === "") throw new Exception("Masukkan teks perintah pengeluaran barang proyek.");

        // ============================================================
        // DETEKSI NIAT BAHASA MANUSIA (4 mode) — deterministik, sebelum AI
        // ============================================================
        $t = strtolower($rawText);
        $hasIssueVerb = (bool) preg_match('/\b(kirim|ambil|keluarkan|keluar|issue)\b/u', $t);
        $isCekSisa = (bool) preg_match('/\b(cek|lihat|info|berapa|tampilkan)\b/u', $t)
            && (bool) preg_match('/\bsisa\b/u', $t) && !$hasIssueVerb;
        $isSemuaSisa = $hasIssueVerb && (bool) preg_match('/\bsemua\s+sisa\b|sisa\s+(material\s+)?(yang\s+)?tersisa|habiskan/u', $t);
        $persen = null;
        if ($hasIssueVerb && preg_match('/(\d+(?:[.,]\d+)?)\s*%/u', $t, $pm)) {
            $persen = floatval(str_replace(',', '.', $pm[1]));
        }
        if ($isCekSisa)            $mode = 'CEK_SISA';
        elseif ($isSemuaSisa)      $mode = 'ISSUE_SEMUA_SISA';
        elseif ($persen !== null)  $mode = 'ISSUE_PERSENTASE';
        else                       $mode = 'ISSUE_SPESIFIK';
        $isKirimSisa = ($mode === 'ISSUE_SEMUA_SISA' || $mode === 'ISSUE_PERSENTASE');

        // OPTIMIZED PAYLOAD: Hanya field penting untuk proyek yang relevan
        $inv = $pdo->query("
            SELECT kode_barang, nama_barang, satuan, stok_gudang,
                   COALESCE(stok_allocated, 0) AS stok_allocated
            FROM master_material
            WHERE COALESCE(stok_allocated, 0) > 0
        ")->fetchAll(PDO::FETCH_ASSOC);

        // Ambil daftar nama proyek resmi dari database (distinct, normalized)
        // Gunakan subquery dengan NORMALISASI agar tidak ada duplikat "Gedung A" vs "gedung A"
        $projStmt = $pdo->query("SELECT DISTINCT nama_proyek FROM (
            SELECT DISTINCT nama_proyek FROM stock_allocations WHERE nama_proyek IS NOT NULL
            UNION
            SELECT DISTINCT nama_proyek FROM material_issues WHERE nama_proyek IS NOT NULL
        ) AS all_projs ORDER BY nama_proyek");
        $allProjects = $projStmt->fetchAll(PDO::FETCH_COLUMN);

        // Build normalized-to-canonical map untuk matching yang tepat
        // Key: normalized name (lower+trim) -> canonical name (as it appears in DB)
        $projNameMap = [];
        foreach ($allProjects as $proj) {
            $projNorm = strtolower(trim($proj));
            // Jika sudah ada (duplikat), pilih yang lebih panjang atau yang pertama kali
            if (!isset($projNameMap[$projNorm])) {
                $projNameMap[$projNorm] = $proj;
            } elseif (strlen($proj) > strlen($projNameMap[$projNorm])) {
                $projNameMap[$projNorm] = $proj; // pilih yang lebih panjang (e.g., "Gudang A-sidoarjo" over "Gudang A")
            }
        }

        // DAFTAR PROYEK AKTIF untuk system prompt AI (nama proyek yang valid)
        $projListPrompt = implode(", ", $allProjects);

        // Calculate sisa_alokasi per item (alokasi - sudah_keluar per proyek)
        // Get history of already issued items — key dinormalisasi agar pencocokan
        // nama proyek eksak (case-insensitive) dan tidak tercampur antar proyek mirip.
        $histStmt = $pdo->query("
            SELECT LOWER(TRIM(mi.nama_proyek)) AS nama_proyek_norm, UPPER(TRIM(mii.kode_barang)) AS kode_norm, SUM(mii.qty_keluar) as total_keluar
            FROM material_issue_items mii
            JOIN material_issues mi ON mii.issue_id = mi.id
            GROUP BY LOWER(TRIM(mi.nama_proyek)), UPPER(TRIM(mii.kode_barang))
        ");
        $issueHistoryData = $histStmt->fetchAll(PDO::FETCH_ASSOC);
        $alreadyIssued = [];
        foreach ($issueHistoryData as $row) {
            $key = $row['nama_proyek_norm'] . '|' . $row['kode_norm'];
            $alreadyIssued[$key] = floatval($row['total_keluar']);
        }

        // Build compact payload for AI: hanya field penting (kode, nama, satuan, sisa alokasi per proyek)
        // Sisa alokasi dihitung di server agar payload yang dikirim ke AI sekecil mungkin (< 2 detik)
        $allocStmt = $pdo->query("
            SELECT kode_barang, nama_proyek, qty AS alokasi_qty, satuan
            FROM stock_allocations
            WHERE qty > 0
        ");
        $allocPerKode = [];
        foreach ($allocStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            // Normalisasi kode & nama proyek agar lookup konsisten
            $kodeNorm = strtoupper(trim($row['kode_barang']));
            $proyekNorm = strtolower(trim($row['nama_proyek']));
            $allocPerKode[$kodeNorm][] = [
                'proyek'      => $row['nama_proyek'],       // tampilkan apa adanya
                'proyek_norm' => $proyekNorm,               // untuk matching eksak
                'qty'         => floatval($row['alokasi_qty']),
                'satuan'      => $row['satuan'],
            ];
        }

        $invCompact = [];
        foreach ($inv as $item) {
            $kode = $item['kode_barang'];
            $kodeNorm = strtoupper(trim($kode));
            $sudahKeluarTotal = 0;
            foreach ($alreadyIssued as $key => $val) {
                // key sudah "proyek_norm|KODE_NORM"
                $parts = explode('|', $key);
                if (count($parts) === 2 && $parts[1] === $kodeNorm) {
                    $sudahKeluarTotal += floatval($val);
                }
            }
            $alokasiPerProyek = [];
            foreach ($allocPerKode[$kodeNorm] ?? [] as $a) {
                // exact match pada nama proyek yang dinormalisasi (bukan LIKE)
                $already = floatval($alreadyIssued[$a['proyek_norm'] . '|' . $kodeNorm] ?? 0);
                $alokasiPerProyek[] = [
                    'proyek'      => $a['proyek'],
                    'proyek_norm' => $a['proyek_norm'],
                    'sisa'        => max(0, floatval($a['qty']) - $already)
                ];
            }
            $invCompact[] = [
                'kode'                => $kode,
                'nama'                => $item['nama_barang'],
                'satuan'              => $item['satuan'],
                'stok_gudang'         => floatval($item['stok_gudang']),
                'alokasi_total'       => floatval($item['stok_allocated']),
                'sudah_keluar'        => $sudahKeluarTotal,
                'sisa_alokasi'        => max(0, floatval($item['stok_allocated']) - $sudahKeluarTotal),
                'alokasi_per_proyek'  => $alokasiPerProyek,
            ];
        }

        // JSON ringkas tanpa spasi berlebih (JSON_COMPACT) untuk meminimalkan token input
        $invJson = json_encode($invCompact, JSON_UNESCAPED_UNICODE | JSON_COMPACT);
        $today   = date("Y-m-d");

        // PROMPT SANGAT RINGKAS: payload JSON stok & alokasi proyek saja
        // Ditambahkan support untuk "ambil_semana_sisa" (kirim sisa, kirimsisa, semua sisa, habiskan alokasi)
        // Ditambahkan daftar nama proyek aktif untuk validasi eksak
        // Response JSON akan mencakup properti "issue_all_remaining" untuk trigger otomatis
        $prompt = "Hari ini {$today}. Data: {$invJson}\nDAFTAR PROYEK AKTIF: [{$projListPrompt}]\nEkstrak teks berikut ke JSON: {\"nama_proyek\":\"\",\"penerima_lapangan\":\"\",\"tanggal_keluar\":\"YYYY-MM-DD\",\"issue_all_remaining\":false,\"items\":[{\"kode_barang\":\"\",\"qty_diminta\":0,\"persentase\":null,\"ambil_semana_sisa\":false}]} (persentase hanya jika ada tanda %).\n\nATURAN KHAUSUS:\n1. Jika input menyebut kata kunci seperti \"kirim sisa\", \"kirimsisa\", \"semua sisa\", \"habiskan alokasi\", \"ambil sisa yang tersisa\" TANPA menyebutkan angka kuantitas per item secara eksplisit, set \"issue_all_remaining\": true di level root response (bukan di tiap item).\n2. Jika \"ambil_semana_sisa\" true, AI HARUS mencari sisa alokasi per material dari DATA yang diberikan dan mengisi qty_diminta sesuai sisa tersebut (jumlah yang sudah keluar di kurangi dari total alokasi).\n3. Jika ada penyebutan angka spesifik (misal \"5 sak\", \"ambil 10 rit\"), gunakan angka tersebut dan set \"ambil_semana_sisa\": false.\n4. Nama proyek HARUS disesuaikan dengan DAFTAR PROYEK AKTIF yang diberikan - gunakan nama yang paling mirip dengan yang ada di database.\n5. Output HANYA JSON tanpa markdown.";

        // Model cepat latensi rendah (temperature 0, thinking dimatikan via ai.client.php, max_tokens kecil)
        // Urutan fallback: bolt (cepat) -> super (akurat) -> primary/fallback dari ai_settings
        $resAi = callAiWithFallback($pdo, "AGEN_1_AUDITOR", [
            ["role" => "system", "content" => $prompt],
            ["role" => "user", "content" => $rawText]
        ], 0.0, true, false, "nvidia/nemotron-3.5-bolt-e4b,nvidia/nemotron-3.5-super-vl-120b-a12b");

        $audit = parseAiJsonRobust($resAi["content"]);
        if ($audit === null) throw new Exception("Gagal memparsing JSON audit pengeluaran.");

        // Normalisasi nama proyek - coba match dulu dari teks input mentah user
        $rawTextLower = strtolower(trim($rawText));

        // Match nama proyek: urutan prioritas:
        // 1. Deteksi khusus dari teks (sidoarjo/gedung a)
        // 2. Match case-insensitive dengan daftar resmi (partial/fuzzy match)
        // 3. Fallback ke AI-extracted project name
        $matchedProject = null;
        $textProjectHint = null; // project yang diduga dari teks pengguna

        // Deteksi khusus: kalau teks mengandung "sidoarjo", langsung pilih "gudang a-sidoarjo"
        if (stripos($rawText, 'sidoarjo') !== false) {
            if (isset($projNameMap['gudang a-sidoarjo'])) {
                $matchedProject = $projNameMap['gudang a-sidoarjo'];
            } else {
                $textProjectHint = 'gudang a-sidoarjo';
            }
        }
        // Deteksi khusus: kalau teks mengandung "gedung a" (tanpa sidoarjo)
        elseif (stripos($rawText, 'gedung a') !== false && stripos($rawText, 'sidoarjo') === false) {
            if (isset($projNameMap['gedung a'])) {
                $matchedProject = $projNameMap['gedung a'];
            } else {
                $textProjectHint = 'gedung a';
            }
        }

        // Jika belum ditemukan, coba match dengan AI-extracted project name (case-insensitive & partial)
        if ($matchedProject === null) {
            $namaProyekFromAI = trim($audit["nama_proyek"] ?? "");
            $namaProyekLower = strtolower(trim($namaProyekFromAI));

            // Exact match normalized
            if (isset($projNameMap[$namaProyekLower])) {
                $matchedProject = $projNameMap[$namaProyekLower];
            }
            // Partial match: cari proyek yang mengandung kata yang dikatakan AI
            elseif ($namaProyekLower !== '' && $namaProyekLower !== 'tidak disebutkan') {
                foreach ($projNameMap as $norm => $canonical) {
                    if (strpos($norm, $namaProyekLower) !== false || strpos($namaProyekLower, $norm) !== false) {
                        $matchedProject = $canonical;
                        break;
                    }
                }
            }
        }

        // Jika masih tidak cocok, coba cari proyek yang paling mirip dengan teks
        if ($matchedProject === null && !empty($textProjectHint) && isset($projNameMap[$textProjectHint])) {
            $matchedProject = $projNameMap[$textProjectHint];
        }

        // Final check: jika tidak ada proyek yang cocok, beri error "Proyek tidak ditemukan"
        if (empty(trim($matchedProject ?? ""))) {
            $audit["status_keseluruhan"] = "BLOCKED";
            $audit["catatan_audit"] = "DITOLAK: Proyek tidak ditemukan.";
            echo json_encode([
                "status"      => "success",
                "issue_audit" => $audit,
                "meta"        => ["model_used" => $resAi["model_used"] ?? "unknown"]
            ]);
            exit;
        }

        // Update audit dengan nama proyek yang cocok
        $audit["nama_proyek"] = $matchedProject;
        $namaProyekLower = strtolower(trim($matchedProject));

        // Deteksi penerima lapangan dari teks (backend fallback)
        // Pola: "oleh [nama]", "perintah [nama]", "dikirim oleh [nama]", "kepada [nama]"
        if (empty(trim($audit["penerima_lapangan"] ?? ""))) {
            if (preg_match('/(?:oleh|perintah|dikirim\s+oleh|kepada|diambil\s+oleh)\s+([A-Z][a-zA-Z\s\.\-]+?)(?:\s+(?:hari\s+ini|tadi|malam|minggu\s+lalu|bulan\s+lalu|\d{1,2}\/\d{1,2}|\d{4}-\d{2}-\d{2}))?$/i', $rawText, $penerimaMatch)) {
                $audit["penerima_lapangan"] = trim($penerimaMatch[1]);
            } elseif (preg_match('/(?:oleh|perintah)\s+(\w+)/i', $rawText, $penerimaMatch2)) {
                $audit["penerima_lapangan"] = $penerimaMatch2[1];
            }
        }

        // (isKirimSisa sudah diset dari deteksi mode di atas — jangan timpa)

        // Set flag issue_all_remaining jika mode ISSUE_SEMUA_SISA
        if ($mode === 'ISSUE_SEMUA_SISA') {
            $audit["issue_all_remaining"] = true;
        }
        if ($mode === 'ISSUE_PERSENTASE' && $persen !== null) {
            $audit["persen"] = $persen;
        }

        // Tanggal keluar - gunakan hari ini jika ada kata "hari ini" dalam teks
        $tanggalKeluar = date("Y-m-d");
        if (preg_match('/hari\s+ini/i', $rawText)) {
            $tanggalKeluar = date("Y-m-d");
        } else {
            // Parse tanggal dari AI response atau gunakan hari ini sebagai default
            $parsedDate = trim($audit["tanggal_keluar"] ?? "");
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $parsedDate)) {
                $tanggalKeluar = $parsedDate;
            } else {
                $tanggalKeluar = date("Y-m-d");
            }
        }

        // Tambahkan total_alokasi, sudah_keluar, sisa_alokasi untuk setiap item
        // yang diekstrak AI, untuk keperluan validasi deterministik di frontend/backend
        $invLookup = [];
        foreach ($inv as $item) {
            $kodeNorm = strtoupper(trim($item['kode_barang']));
            $invLookup[$kodeNorm] = $item;
        }
        foreach ($audit["items"] ?? [] as $idx => $item) {
            $kode = strtoupper(trim($item["kode_barang"] ?? ""));
            $invItem = null;
            foreach ($invCompact as $ic) {
                if (strtoupper(trim($ic["kode"] ?? "")) === $kode) {
                    $invItem = $ic;
                    break;
                }
            }

            if ($invItem) {
                // Hitung total_alokasi & sudah_keluar KHUSUS untuk nama_proyek ini
                // (exact match pada proyek_norm — tidak tercampur antar proyek mirip)
                $totalAlokasiProyek = 0.0;
                $sudahKeluarIni = 0.0;
                foreach ($invItem["alokasi_per_proyek"] ?? [] as $ap) {
                    if (($ap["proyek_norm"] ?? "") === $namaProyekLower) {
                        $totalAlokasiProyek = floatval($ap["qty"] ?? 0);
                        $sudahKeluarIni = floatval($alreadyIssued[$namaProyekLower . '|' . $kode] ?? 0);
                        break;
                    }
                }
                // CATATAN: Jika proyek tidak ada di alokasi_per_proyek item ini,
                // maka item TIDAK relevan untuk proyek ini. Kami JANGAN fallback ke
                // total_alokasi keseluruhan material - itu akan menyebabkan material
                // yang hanya ada di proyek lain "diskopas" ke proyek yang diminta.
                $sisaAlokasi = max(0, $totalAlokasiProyek - $sudahKeluarIni);

                $audit["items"][$idx]["total_alokasi"] = $totalAlokasiProyek;
                $audit["items"][$idx]["sudah_keluar"] = $sudahKeluarIni;
                $audit["items"][$idx]["sisa_alokasi"] = $sisaAlokasi;
                $audit["items"][$idx]["stok_gudang"] = floatval($invItem["stok_gudang"] ?? 0);

                // AUTO-FILL qty sesuai mode:
                // - ISSUE_SEMUA_SISA: qty_diminta = sisa_alokasi (lalu dibatasi stok fisik di frontend)
                // - ISSUE_PERSENTASE: qty_diminta = ceil(sisa * persen/100)
                $adaQtySpesifik = floatval($item["qty_diminta"] ?? 0) > 0;
                if ($mode === 'ISSUE_SEMUA_SISA' && !$adaQtySpesifik && $sisaAlokasi > 0) {
                    $audit["items"][$idx]["qty_diminta"] = $sisaAlokasi;
                    $audit["items"][$idx]["ambil_semana_sisa"] = true;
                } elseif ($mode === 'ISSUE_PERSENTASE' && $persen !== null && $sisaAlokasi > 0) {
                    $audit["items"][$idx]["qty_diminta"] = min(
                        ceil($sisaAlokasi * ($persen / 100)),
                        $sisaAlokasi
                    );
                    $audit["items"][$idx]["persentase"] = $persen;
                    $audit["items"][$idx]["ambil_semana_sisa"] = false;
                } elseif ($isKirimSisa && !$adaQtySpesifik && $sisaAlokasi > 0) {
                    $audit["items"][$idx]["qty_diminta"] = $sisaAlokasi;
                    $audit["items"][$idx]["ambil_semana_sisa"] = true;
                }
                // Pastikan stok_gudang diset untuk semua item (untuk validasi frontend)
                if (!isset($audit["items"][$idx]["stok_gudang"])) {
                    $audit["items"][$idx]["stok_gudang"] = floatval($invItem["stok_gudang"] ?? 0);
                }
            } else {
                // Item tidak ditemukan di katalog - beri nilai default
                $audit["items"][$idx]["total_alokasi"] = 0;
                $audit["items"][$idx]["sudah_keluar"] = 0;
                $audit["items"][$idx]["sisa_alokasi"] = 0;
                $audit["items"][$idx]["stok_gudang"] = 0;
                $audit["items"][$idx]["ambil_semana_sisa"] = false;
            }
        }

        // CLEANUP: Hapus item yang tidak relevan untuk proyek ini
        // (tidak ada di alokasi_per_proyek atau sudah habis)
        // Ini penting untuk mencegah AI menyertakan material dari proyek lain
        $audit["items"] = array_values(array_filter($audit["items"], function($it) use ($namaProyekLower) {
            $kode = strtoupper(trim($it["kode_barang"] ?? ""));
            $totalAlokasi = floatval($it["total_alokasi"] ?? 0);
            // Hanya sertainkan item yang ada di alokasi proyek ini
            return $totalAlokasi > 0;
        }));

        // AUTO-INCLUDE: jika mode "kirim sisa" aktif dan nama_proyek valid,
        // pastikan SEMUA item alokasi milik proyek tsb ikut masuk (mis. MAT-005,
        // MAT-006 milik "Gedung A" yang tidak disebut eksplisit di teks/AI).
        if ($isKirimSisa && $namaProyekLower !== "") {
            $existingKode = [];
            foreach ($audit["items"] as $it) {
                $existingKode[strtoupper(trim($it["kode_barang"] ?? ""))] = true;
            }
            // Ambil semua alokasi untuk proyek ini dari stock_allocations (exact match)
            $allAllocStmt = $pdo->prepare("
                SELECT UPPER(TRIM(sa.kode_barang)) AS kode_norm, sa.kode_barang, sa.nama_proyek,
                       SUM(sa.qty) AS total_alokasi, MAX(sa.satuan) AS satuan,
                       COALESCE(mm.nama_barang, sa.kode_barang) AS nama_barang
                FROM stock_allocations sa
                LEFT JOIN master_material mm ON UPPER(TRIM(mm.kode_barang)) = UPPER(TRIM(sa.kode_barang))
                WHERE sa.qty > 0 AND LOWER(TRIM(sa.nama_proyek)) = :pn
                GROUP BY UPPER(TRIM(sa.kode_barang)), sa.kode_barang, sa.nama_proyek, COALESCE(mm.nama_barang, sa.kode_barang)
                ORDER BY 1
            ");
            $allAllocStmt->execute([':pn' => $namaProyekLower]);
            foreach ($allAllocStmt->fetchAll(PDO::FETCH_ASSOC) as $ar) {
                $kodeNorm = $ar['kode_norm'];
                if (isset($existingKode[$kodeNorm])) continue; // sudah ada dari AI
                $sudahKeluarIni = floatval($alreadyIssued[$namaProyekLower . '|' . $kodeNorm] ?? 0);
                $totalAlokasi = floatval($ar['total_alokasi']);
                $sisaAlokasi = max(0, $totalAlokasi - $sudahKeluarIni);

                // stok fisik material
                $stokRow = $pdo->prepare("SELECT stok_gudang FROM master_material WHERE UPPER(TRIM(kode_barang)) = :k");
                $stokRow->execute([':k' => $kodeNorm]);
                $stokFisik = floatval(($stokRow->fetch(PDO::FETCH_ASSOC))['stok_gudang'] ?? 0);

                $audit["items"][] = [
                    "kode_barang"         => $ar['kode_barang'],
                    "nama_barang"         => $ar['nama_barang'],
                    "qty_diminta"         => $sisaAlokasi,
                    "persentase"          => null,
                    "ambil_semana_sisa"   => ($sisaAlokasi > 0),
                    "issue_all_remaining" => true, // flag khusus untuk mass-retrieve
                    "total_alokasi"       => $totalAlokasi,
                    "sudah_keluar"        => $sudahKeluarIni,
                    "sisa_alokasi"        => $sisaAlokasi,
                    "stok_gudang"         => $stokFisik,
                    "satuan"              => $ar['satuan'] ?? "",
                ];
                $existingKode[$kodeNorm] = true; // update tracking
            }
            // Set flag issue_all_remaining untuk semua items yang ada (backend auto-include)
            foreach ($audit["items"] as &$it) {
                $it["issue_all_remaining"] = true;
            }
            unset($it);
        }

        // Jika tidak AUTO-INCLUDE, set flag issue_all_remaining jika ada item dengan ambil_semana_sisa
        // yang di-trigger oleh backend (bukan hanya AI-deteksi)
        if (!$isKirimSisa && isset($audit["issue_all_remaining"])) {
            $audit["issue_all_remaining"] = false;
        }

        // Calculate status_keseluruhan based on validation (matching frontend logic)
        // Diterapkan guardrail bisnis: qty_keluar > 0, <= sisa_alokasi, <= stok_fisik
        $hasBlocking = false;
        $hasValid = false;
        $hasAnySisa = false;
        $hasAnyWithSisa = false; // ada item dengan sisa_alokasi > 0

        foreach ($audit["items"] ?? [] as $idx => $item) {
            $sisaAlokasi = floatval($item["sisa_alokasi"] ?? 0);
            $stokFisik = floatval($item["stok_gudang"] ?? 0);
            $qtyKeluar = floatval($item["qty_keluar"] ?? 0);
            $totalAlokasi = floatval($item["total_alokasi"] ?? 0);

            // Auto-fill qty_keluar jika ambil_semana_sisa true dan sisa > 0
            if (($item["ambil_semana_sisa"] ?? false) && $sisaAlokasi > 0 && $qtyKeluar <= 0) {
                $audit["items"][$idx]["qty_keluar"] = $sisaAlokasi;
                $qtyKeluar = $sisaAlokasi;
            }

            // Set flag untuk tracking
            if ($sisaAlokasi > 0) $hasAnyWithSisa = true;

            // Penentuan status per item (konsisten dengan frontend):
            // - VALID: 0 < qty_keluar <= sisa_alokasi AND qty_keluar <= stok_fisik
            // - MELEBIHI_SISA: qty_keluar > sisa_alokasi
            // - MELEBIHI_STOK_FISIK: qty_keluar > stok_fisik
            // - HABIS: sisa_alokasi <= 0 AND qty_keluar <= 0 (tidak memblokir)
            if ($qtyKeluar > $stokFisik + 0.0001) {
                $item["status_validasi"] = "MELEBIHI_STOK_FISIK";
                $hasBlocking = true;
            } elseif ($qtyKeluar > $sisaAlokasi + 0.0001) {
                $item["status_validasi"] = "MELEBIHI_SISA";
                $hasBlocking = true;
            } elseif ($sisaAlokasi <= 0 && $qtyKeluar <= 0) {
                $item["status_validasi"] = "HABIS";
            } elseif ($qtyKeluar <= 0) {
                $item["status_validasi"] = "HABIS";
            } else {
                $item["status_validasi"] = "VALID";
                $hasValid = true;
                $hasAnySisa = true; // ada minimal satu item yang bisa dikeluarkan
            }

            // Simpan qty_keluar yang sudah diauto-fill
            $audit["items"][$idx]["qty_keluar"] = $qtyKeluar;
        }

        // Status keseluruhan:
        // - READY_TO_ISSUE: ada >=1 item VALID (qty > 0, <= sisa, <= stok)
        // - BLOCKED: tidak ada item VALID atau ada yang melebihi batas
        if (empty(trim($matchedProject ?? ""))) {
            $audit["status_keseluruhan"] = "BLOCKED";
            $audit["catatan_audit"] = "DITOLAK: Proyek tidak ditemukan.";
        } elseif ($hasBlocking) {
            $audit["status_keseluruhan"] = "BLOCKED";
        } elseif (!$hasValid && !$hasAnyWithSisa) {
            $audit["status_keseluruhan"] = "BLOCKED";
            // Pesan error spesifik: semua alokasi habis
            $audit["catatan_audit"] = "DITOLAK: Semua alokasi material proyek sudah habis (0).";
        } elseif (!$hasValid && $hasAnyWithSisa) {
            // Ada sisa tapi tidak ada qty yang valid - mungkin semua item sudah keluar
            $audit["status_keseluruhan"] = "BLOCKED";
            $audit["catatan_audit"] = "DITOLAK: Semua item sudah habis atau tidak ada yang dapat dikeluarkan.";
        } else {
            $audit["status_keseluruhan"] = "READY_TO_ISSUE";
        }

        // Pastikan tanggal_keluar dan penerima_lapangan diset
        $audit["tanggal_keluar"] = $tanggalKeluar;
        $audit["penerima_lapangan"] = trim($audit["penerima_lapangan"] ?? "Tim Lapangan");

        // Add metadata for client-side processing
        $audit["model_used"] = $resAi["model_used"];
        $audit["issue_history_per_proj"] = $alreadyIssued;
        $audit["mode"] = $mode;          // CEK_SISA | ISSUE_SEMUA_SISA | ISSUE_PERSENTASE | ISSUE_SPESIFIK
        $audit["persen"] = $persen;      // untuk mode ISSUE_PERSENTASE

        echo json_encode([
            "status"      => "success",
            "issue_audit" => $audit,
            "meta"        => ["model_used" => $resAi["model_used"], "mode" => $mode]
        ]);
        exit;
    }

    if ($action === "confirm") {
        $audit  = $input["issue_audit"] ?? [];
        $proyek = trim($audit["nama_proyek"] ?? "");
        $items  = $audit["items"] ?? [];

        // Normalisasi nama proyek untuk matching eksak (case-insensitive, trimmed)
        // TIDAK mengubah data lama; hanya dipakai sebagai key pencocokan.
        $proyekNorm = strtolower(trim($proyek));

        // ===== Alokasi per (proyek_norm, kode) — exact match, bukan LIKE =====
        $allocStmt = $pdo->query("
            SELECT LOWER(TRIM(sa.nama_proyek)) AS proyek_norm, UPPER(TRIM(sa.kode_barang)) AS kode_norm,
                   SUM(sa.qty) AS total_alokasi
            FROM stock_allocations sa
            WHERE sa.qty > 0
            GROUP BY LOWER(TRIM(sa.nama_proyek)), UPPER(TRIM(sa.kode_barang))
        ");
        $allocMap = []; // key: "proyek_norm|KODE" -> total_alokasi
        while ($row = $allocStmt->fetch(PDO::FETCH_ASSOC)) {
            $allocMap[$row['proyek_norm'] . '|' . $row['kode_norm']] = floatval($row['total_alokasi']);
        }

        // ===== Sudah keluar per (proyek_norm, kode) — exact match =====
        $issueHistoryStmt = $pdo->query("
            SELECT LOWER(TRIM(mi.nama_proyek)) AS proyek_norm, UPPER(TRIM(mii.kode_barang)) AS kode_norm,
                   SUM(mii.qty_keluar) AS total_keluar
            FROM material_issue_items mii
            JOIN material_issues mi ON mi.id = mii.issue_id
            GROUP BY LOWER(TRIM(mi.nama_proyek)), UPPER(TRIM(mii.kode_barang))
        ");
        $alreadyIssued = [];
        while ($row = $issueHistoryStmt->fetch(PDO::FETCH_ASSOC)) {
            $alreadyIssued[$row['proyek_norm'] . '|' . $row['kode_norm']] = floatval($row['total_keluar']);
        }

        // ===== AUTO-FILL "kirim sisa" + GUARDRAIL per item =====
        $isKirimSisa = !empty($audit["is_kirim_sisa"]);
        $issueAllRemaining = !empty($audit["issue_all_remaining"]);
        foreach ($items as &$item) {
            $kode = strtoupper(trim($item["kode_barang"] ?? ""));
            $key = $proyekNorm . '|' . $kode;

            $totalAlokasi = $allocMap[$key] ?? 0;
            $sudahKeluar  = $alreadyIssued[$key] ?? 0;
            $sisaAlokasi  = max(0, $totalAlokasi - $sudahKeluar);

            $item["total_alokasi"] = $totalAlokasi;
            $item["sudah_keluar"]  = $sudahKeluar;
            $item["sisa_alokasi"]  = $sisaAlokasi;

            // Auto-fill: jika mode kirim sisa aktif, qty_keluar = sisa_alokasi
            if (($isKirimSisa || !empty($item["ambil_semana_sisa"])) && $sisaAlokasi > 0) {
                $item["qty_keluar"] = $sisaAlokasi;
                $item["ambil_semana_sisa"] = true;
            }

            $qty = floatval($item["qty_keluar"] ?? 0);

            // GUARDRAIL 1: sudah_keluar + qty_keluar <= total_alokasi (per proyek ini)
            // GUARDRAIL 2: qty_keluar <= stok_gudang (fisik)
            $stokStmt = $pdo->prepare("SELECT stok_gudang, COALESCE(stok_allocated,0) AS stok_allocated FROM master_material WHERE UPPER(TRIM(kode_barang)) = :k");
            $stokStmt->execute([':k' => $kode]);
            $stokRow = $stokStmt->fetch(PDO::FETCH_ASSOC);
            $stokFisik = floatval($stokRow['stok_gudang'] ?? 0);
            $item["stok_gudang"] = $stokFisik;

            // Penentuan status per item:
            // - HABIS: sisa_alokasi == 0 && qty == 0 (tidak memblokir transaksi)
            // - MELEBIHI_SISA: qty > sisa_alokasi (blokir)
            // - MELEBIHI_STOK_FISIK: qty > stok_gudang (blokir)
            // - VALID: 0 < qty <= sisa_alokasi && qty <= stok_fisik
            if ($sisaAlokasi <= 0 && $qty <= 0) {
                $item["status_validasi"] = "HABIS";
            } elseif ($totalAlokasi <= 0 && $qty <= 0) {
                $item["status_validasi"] = "HABIS";
            } elseif ($qty > $sisaAlokasi + 0.0001) {
                $item["status_validasi"] = "MELEBIHI_SISA";
            } elseif ($qty > $stokFisik + 0.0001) {
                $item["status_validasi"] = "MELEBIHI_STOK_FISIK";
            } elseif ($qty <= 0) {
                $item["status_validasi"] = "HABIS";
            } else {
                $item["status_validasi"] = "VALID";
            }
        }
        unset($item);

        // Filter items yang valid untuk dikeluarkan
        $validItems = array_filter($items, function($it) {
            return ($it["status_validasi"] ?? "") === "VALID"
                && ($it["qty_keluar"] ?? 0) > 0;
        });

        // Check if proyek ada di database (ada di allocMap)
        $hasAnyAllocation = false;
        foreach ($items as $it) {
            $kode = strtoupper(trim($it["kode_barang"] ?? ""));
            $key = $proyekNorm . '|' . $kode;
            if (isset($allocMap[$key]) && $allocMap[$key] > 0) {
                $hasAnyAllocation = true;
                break;
            }
        }

        // GUARDRAIL backend: blokir HANYA jika ada item MELEBIHI_SISA / MELEBIHI_STOK_FISIK.
        // Item berstatus HABIS (sisa 0, qty 0) TIDAK memblokir selama masih ada >=1 item VALID.
        foreach ($items as $it) {
            $st = $it["status_validasi"] ?? "";
            if (in_array($st, ["MELEBIHI_SISA", "MELEBIHI_STOK_FISIK"], true)) {
                throw new Exception("Pengeluaran diblokir: item {$it['kode_barang']} berstatus {$st} (qty_keluar melebihi sisa alokasi atau stok fisik).");
            }
        }
        if (empty($validItems)) {
            // Periksa jenis error spesifik
            if (!$hasAnyAllocation) {
                throw new Exception("Proyek tidak ditemukan atau tidak memiliki alokasi material.");
            }
            $allHabis = true;
            foreach ($items as $it) {
                if (($it["sisa_alokasi"] ?? 0) > 0 || ($it["qty_keluar"] ?? 0) > 0) {
                    $allHabis = false;
                    break;
                }
            }
            if ($allHabis) {
                throw new Exception("Semua alokasi material proyek sudah habis (0).");
            }
            throw new Exception("Pengeluaran diblokir: tidak ada item VALID (semua HABIS / qty 0).");
        }

        if ($proyek === "" || ($audit["status_keseluruhan"] ?? "") !== "READY_TO_ISSUE") {
            throw new Exception("Pengeluaran ditolak: Data belum valid atau melebihi kuota alokasi.");
        }

        $pdo->beginTransaction();

        $noIssue = "ISS-" . date("Ymd") . "-" . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
        $stmtHdr = $pdo->prepare("
            INSERT INTO material_issues (no_issue, nama_proyek, penerima_lapangan, tanggal_keluar, catatan_ai, created_at)
            VALUES (:no, :proyek, :penerima, :tgl, :catatan, NOW()) RETURNING id
        ");
        $stmtHdr->execute([
            ":no"       => $noIssue,
            ":proyek"   => $proyek,
            ":penerima" => $audit["penerima_lapangan"] ?? "Tim Lapangan",
            ":tgl"      => !empty($audit["tanggal_keluar"]) ? $audit["tanggal_keluar"] : date("Y-m-d"),
            ":catatan"  => $audit["catatan_audit"] ?? ""
        ]);
        $issueId = $stmtHdr->fetchColumn();

        $stmtDtl = $pdo->prepare("INSERT INTO material_issue_items (issue_id, kode_barang, qty_keluar) VALUES (:id, :kode, :qty)");
        $stmtCut = $pdo->prepare("
            UPDATE master_material
            SET stok_allocated = stok_allocated - :qty,
                stok_gudang    = stok_gudang - :qty
            WHERE kode_barang = :kode AND stok_allocated >= :qty AND stok_gudang >= :qty
        ");

        $count = 0;
        foreach ($validItems as $it) {
            $kode = $it["kode_barang"];
            $qty  = (float)$it["qty_keluar"] ?? 0;
            if ($qty <= 0) continue;

            // Validasi stok fisik: qty_keluar tidak boleh melebihi stok_gudang
            $stokStmt = $pdo->prepare("SELECT stok_gudang FROM master_material WHERE kode_barang = :kode FOR UPDATE");
            $stokStmt->execute([':kode' => $kode]);
            $stokRow = $stokStmt->fetch(PDO::FETCH_ASSOC);
            $stokFisik = floatval($stokRow['stok_gudang'] ?? 0);

            if ($qty > $stokFisik) {
                throw new Exception("Gagal memotong stok: {$kode} hanya memiliki stok fisik {$stokFisik} (diminta: {$qty}).");
            }

            $stmtCut->execute([":qty" => $qty, ":kode" => $kode]);
            if ($stmtCut->rowCount() === 0) {
                throw new Exception("Gagal memotong stok/alokasi untuk {$kode}.");
            }
            $stmtDtl->execute([":id" => $issueId, ":kode" => $kode, ":qty" => $qty]);
            $count++;
        }

        if ($count === 0) throw new Exception("Tidak ada item valid untuk dikeluarkan.");

        $pdo->commit();
        echo json_encode([
            "status"  => "success",
            "message" => "Surat Jalan Keluar {$noIssue} berhasil dicatat! Stok fisik & alokasi terpotong ({$count} item)."
        ]);
        exit;
    }

    throw new Exception("Aksi tidak valid.");
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    echo json_encode(["status" => "error", "message" => $e->getMessage()]);
}