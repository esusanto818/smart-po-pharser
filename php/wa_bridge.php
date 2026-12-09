<?php
if (php_sapi_name() !== "cli") {
    exit("Hanya dapat dijalankan via CLI Hermes Agent.\n");
}

require_once __DIR__ . "/db.php";

$cmd = $argv[1] ?? "help";
$arg = $argv[2] ?? "";
$baseUrl = "http://127.0.0.1/po-pharser/php";

function postJson($url, $payload) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ["Content-Type: application/json"],
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_TIMEOUT        => 45
    ]);
    $res = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($err) return ["status" => "error", "message" => "CURL Error: " . $err];
    return json_decode($res, true) ?: ["status" => "error", "message" => "Respons non-JSON: " . substr((string)$res, 0, 200)];
}

if ($cmd === "status") {
    $pdo = getDbConnection();
    $sql = "SELECT kode_barang, nama_barang, satuan, stok_gudang, COALESCE(stok_allocated,0) AS stok_allocated, (stok_gudang - COALESCE(stok_allocated,0)) AS stok_free FROM master_material";
    $params = [];
    if (trim($arg) !== "") {
        $sql .= " WHERE nama_barang ILIKE :q OR kode_barang ILIKE :q";
        $params[":q"] = "%" . trim($arg) . "%";
    }
    $sql .= " ORDER BY kode_barang ASC LIMIT 25";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $inv = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $pos = $pdo->query("SELECT no_po, nama_proyek, status FROM purchase_orders ORDER BY created_at DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);

    echo "📦 *[ENTITY: SMART-PO] STOK GUDANG*\n";
    echo "Update: " . date("d M Y, H:i") . " WIB\n\n";
    if (!$inv) {
        echo "_Material tidak ditemukan._\n";
    } else {
        foreach ($inv as $idx => $i) {
            $no = $idx + 1;
            $free = (float)$i["stok_free"];
            $icon = ($free <= 0) ? "🔴" : (($free <= 5) ? "⚠️" : "✅");
            $note = ($free <= 0) ? " — HABIS" : (($free <= 5) ? " — MENIPIS" : "");
            echo "{$no}. *{$i["nama_barang"]}* (`{$i["kode_barang"]}`)\n";
            echo "   {$icon} Free: *{$free} {$i["satuan"]}*  _(Fisik: {$i["stok_gudang"]} | Alloc: {$i["stok_allocated"]}{$note})_\n\n";
        }
    }
    echo "━━━━━━━━━━━━━━━\n";
    echo "🛒 *PO TERBARU*\n\n";
    foreach ($pos as $p) {
        echo "• *{$p["no_po"]}* — {$p["nama_proyek"]}\n  Status: *{$p["status"]}*\n\n";
    }
    exit;
}

if ($cmd === "audit") {
    if (trim($arg) === "") exit("Teks permintaan kosong.\n");
    $res = postJson($baseUrl . "/extract_po.php", ["raw_text" => $arg]);
    if (($res["status"] ?? "") !== "success") {
        exit("❌ Gagal audit: " . ($res["message"] ?? "Unknown error") . "\n");
    }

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

        // Normalisasi key yang mungkin berbeda
        $content = preg_replace('/"qty_diminta"\s*:/', '"qty_diminda":', $content);
        $content = preg_replace('/"project_name"\s*:/', '"nama_proyek":', $content);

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

    // Parse advisor data yang mungkin berisi markdown
    if (isset($res["advisor"]) && is_string($res["advisor"])) {
        $res["advisor"] = parseAiJsonRobust($res["advisor"]) ?? $res["advisor"];
    }

    file_put_contents("/tmp/hermes_last_po_audit.json", json_encode($res));

    $a = $res["audit"];
    $adv = $res["advisor"];
    $proyek = $a["nama_proyek"] ?? "TIDAK DISEBUTKAN";

    echo "📋 *HASIL AUDIT SMART PO*\n";
    echo "Proyek: *{$proyek}*\n";
    echo "Vendor: " . ($a["nama_vendor"] ?? "-") . "\n";
    echo "Risiko AI: *{$adv["level_risiko"]}*\n\n";

    $items = $a["items"] ?? [];
    if (empty($items) || !is_array($items)) {
        echo "⚠️ *Tidak ada item yang diekstrak.*\n\n";
    } else {
        foreach ($items as $it) {
            // Dukung kedua variasi key: qty_diminta atau qty_diminda
            $qty = $it["qty_diminta"] ?? $it["qty_diminda"] ?? 0;
            $satuan = $it["satuan"] ?? "";
            $namaBarang = $it["nama_barang"] ?? "(belum dikenal)";
            $kodeBarang = $it["kode_barang"] ?? "";
            $stokGudang = $it["stok_gudang"] ?? 0;
            $statusStok = $it["status_stok"] ?? "TIDAK_TERDAFTAR";

            echo "• {$namaBarang}" . ($kodeBarang ? " ({$kodeBarang})" : "") . " ({$qty} {$satuan}) -> Stok: {$stokGudang} [{$statusStok}]\n";
        }
    }

    echo "\n💡 *Catatan Advisor:* {$adv["ringkasan_eksekutif"]}\n";

    // Tampilkan pesan terkunci jika items kosong atau bisa_release false
    $bisaRelease = $adv["bisa_release"] ?? true;
    if (empty($a["nama_proyek"]) || strtolower($a["nama_proyek"]) === "tidak disebutkan" || !$bisaRelease) {
        echo "\n🔒 *TERKUNCI:* " . (empty($a["nama_proyek"]) ? "Sebutkan Nama Proyek" : "Item belum ditemukan di master katalog") . " terlebih dahulu untuk alokasi/PO.";
    } else {
        echo "\nBalas *KONFIRMASI ALOKASI* atau *KONFIRMASI PO* untuk mengeksekusi ke database.";
    }
    exit;
}

if ($cmd === "confirm_allocate" || $cmd === "confirm_po") {
    if (!file_exists("/tmp/hermes_last_po_audit.json")) {
        exit("Tidak ada hasil audit aktif. Kirim permintaan material terlebih dahulu.\n");
    }
    $last = json_decode(file_get_contents("/tmp/hermes_last_po_audit.json"), true);
    $actionType = ($cmd === "confirm_allocate") ? "ALLOCATE_STOCK" : "RELEASE_PO";

    $res = postJson($baseUrl . "/release_po.php", [
        "action_type" => $actionType,
        "audit"       => $last["audit"],
        "advisor"     => $last["advisor"]
    ]);

    if (($res["status"] ?? "") === "success") {
        @unlink("/tmp/hermes_last_po_audit.json");
        echo "✅ " . $res["message"] . "\n";
    } else {
        echo "❌ " . ($res["message"] ?? "Gagal eksekusi transaksi.") . "\n";
    }
    exit;
}

echo "Gunakan: status | audit \"teks\" | confirm_allocate | confirm_po\n";