<?php
header("Content-Type: application/json; charset=utf-8");
require_once "ai.client.php";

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
        qty_keluar NUMERIC NOT NULL
    );
");

if ($_SERVER["REQUEST_METHOD"] === "GET") {
    try {
        $allocatedItems = $pdo->query("
            SELECT kode_barang, nama_barang, satuan, stok_gudang,
                   COALESCE(stok_allocated, 0) AS stok_allocated,
                   (stok_gudang - COALESCE(stok_allocated, 0)) AS stok_free
            FROM master_material
            ORDER BY COALESCE(stok_allocated, 0) DESC, kode_barang ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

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
            "status"        => "success",
            "inventory"     => $allocatedItems,
            "issue_history" => $issueHistory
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

        $inv = $pdo->query("
            SELECT kode_barang, nama_barang, satuan, stok_gudang, COALESCE(stok_allocated, 0) AS stok_allocated
            FROM master_material WHERE COALESCE(stok_allocated, 0) > 0
        ")->fetchAll(PDO::FETCH_ASSOC);

        $invJson = json_encode($inv, JSON_UNESCAPED_UNICODE);
        $today   = date("Y-m-d");

        $prompt = "Auditor Pengeluaran Gudang Proyek (Material Issue). Hari ini: {$today}.\nSTOK_TERALOKASI: {$invJson}\n\nAturan:\n1. Output HANYA JSON valid tanpa markdown.\n2. Ekstrak nama_proyek, penerima_lapangan (nama mandor/supir jika ada), tanggal_keluar, dan daftar item.\n3. Cocokkan item dengan STOK_TERALOKASI. status_validasi: \"VALID\" (qty_keluar > 0 dan <= stok_allocated), \"MELEBIHI_ALOKASI\" (qty_keluar > stok_allocated), atau \"TIDAK_TERALOKASI\".\n4. status_keseluruhan: \"READY_TO_ISSUE\" (semua item VALID dan nama_proyek tidak kosong) atau \"BLOCKED\".\n\nFormat JSON:\n{\"nama_proyek\":null,\"penerima_lapangan\":null,\"tanggal_keluar\":\"YYYY-MM-DD\",\"status_keseluruhan\":\"READY_TO_ISSUE|BLOCKED\",\"catatan_audit\":\"ringkasan singkat\",\"items\":[{\"kode_barang\":\"\",\"nama_barang\":\"\",\"stok_allocated\":0,\"qty_keluar\":0,\"status_validasi\":\"\"}]}";

        $resAi = callAiWithFallback($pdo, "AGEN_1_AUDITOR", [
            ["role" => "system", "content" => $prompt],
            ["role" => "user", "content" => $rawText]
        ], 0.0, true, false);

        $audit = json_decode($resAi["content"], true);
        if (!$audit) throw new Exception("Gagal memparsing JSON audit pengeluaran.");

        if (empty(trim($audit["nama_proyek"] ?? ""))) {
            $audit["status_keseluruhan"] = "BLOCKED";
            $audit["catatan_audit"] = "DITOLAK: Nama Proyek tujuan wajib disebutkan.";
        }

        echo json_encode([
            "status"      => "success",
            "issue_audit" => $audit,
            "meta"        => ["model_used" => $resAi["model_used"]]
        ]);
        exit;
    }

    if ($action === "confirm") {
        $audit  = $input["issue_audit"] ?? [];
        $proyek = trim($audit["nama_proyek"] ?? "");
        $items  = $audit["items"] ?? [];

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
        foreach ($items as $it) {
            if (($it["status_validasi"] ?? "") !== "VALID") continue;
            $kode = $it["kode_barang"];
            $qty  = (float)$it["qty_keluar"];
            if ($qty <= 0) continue;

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