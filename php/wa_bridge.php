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
    $inv = $pdo->query("SELECT kode_barang, nama_barang, satuan, stok_gudang, COALESCE(stok_allocated,0) AS stok_allocated, (stok_gudang - COALESCE(stok_allocated,0)) AS stok_free FROM master_material ORDER BY kode_barang ASC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
    $pos = $pdo->query("SELECT no_po, nama_proyek, status FROM purchase_orders ORDER BY created_at DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);

    echo "📦 *RINGKASAN STOK GUDANG*\n";
    foreach ($inv as $i) {
        echo "- {$i["kode_barang"]} ({$i["nama_barang"]}): Fisik {$i["stok_gudang"]}, Alokasi {$i["stok_allocated"]}, *Free {$i["stok_free"]} {$i["satuan"]}*\n";
    }
    echo "\n🛒 *PO TERBARU*\n";
    foreach ($pos as $p) {
        echo "- {$p["no_po"]} | {$p["nama_proyek"]} | Status: *{$p["status"]}*\n";
    }
    exit;
}

if ($cmd === "audit") {
    if (trim($arg) === "") exit("Teks permintaan kosong.\n");
    $res = postJson($baseUrl . "/extract_po.php", ["raw_text" => $arg]);
    if (($res["status"] ?? "") !== "success") {
        exit("❌ Gagal audit: " . ($res["message"] ?? "Unknown error") . "\n");
    }

    file_put_contents("/tmp/hermes_last_po_audit.json", json_encode($res));

    $a = $res["audit"];
    $adv = $res["advisor"];
    $proyek = $a["nama_proyek"] ?? "TIDAK DISEBUTKAN";

    echo "📋 *HASIL AUDIT SMART PO*\n";
    echo "Proyek: *{$proyek}*\n";
    echo "Vendor: " . ($a["nama_vendor"] ?? "-") . "\n";
    echo "Risiko AI: *{$adv["level_risiko"]}*\n\n";

    foreach ($a["items"] as $it) {
        echo "• {$it["nama_barang"]} ({$it["qty_diminta"]} {$it["satuan"]}) -> Stok Free: {$it["stok_gudang"]} [{$it["status_stok"]} | {$it["status_rab"]}]\n";
    }

    echo "\n💡 *Catatan Advisor:* {$adv["ringkasan_eksekutif"]}\n";

    if (empty($a["nama_proyek"]) || strtolower($a["nama_proyek"]) === "tidak disebutkan") {
        echo "\n🔒 *TERKUNCI:* Sebutkan Nama Proyek terlebih dahulu untuk alokasi/PO.";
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