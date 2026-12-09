<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

$sender = preg_replace('/\D+/', '', $argv[1] ?? '');
$body   = trim($argv[2] ?? '');
$media  = trim($argv[3] ?? '');
if ($sender === '') { echo "BYPASS\n"; exit(0); }

$pdo = getDbConnection();
$uStmt = $pdo->prepare("SELECT phone_number, full_name, role, COALESCE(is_active, TRUE) AS is_active FROM wa_users WHERE phone_number = :p");
$uStmt->execute([':p' => $sender]);
$user = $uStmt->fetch(PDO::FETCH_ASSOC);
if (!$user || empty($user['is_active'])) { echo "BYPASS\n"; exit(0); }

if (in_array(strtoupper($user['role']), ['APPROVER', 'SUPERVISOR', 'DIREKTUR'], true) && $media === '') {
    $cleanCmd = strtoupper(preg_replace('/\s+/', ' ', $body));
    if (preg_match('/^(1|2|YA|YES|ACC|OK|SETUJU|TIDAK|NO|REJECT|BATAL|TOLAK|LIST|LIST APPROVAL|CEK DRAF)(\s+(DRAF-)?[A-Z0-9]+)?$/', $cleanCmd)) {
        $parts = explode(' ', $cleanCmd);
        $act = $parts[0];
        $code = $parts[1] ?? '';
        if ($act === 'LIST' && in_array($code, ['APPROVAL', 'DRAF'], true)) $code = '';
        $out = trim(shell_exec(sprintf('php %s %s %s %s 2>&1', escapeshellarg(__DIR__ . '/wa_approve.php'), escapeshellarg($sender), escapeshellarg($act), escapeshellarg($code))) ?? '');
        $out = preg_replace('/^(OK_APPROVED|OK_REJECTED|SUDAH_DIPROSES|TIDAK_DITEMUKAN|DITOLAK_AKSES|ERROR_DB):\s*/', '', $out);
        echo "HANDLED\n" . ($out !== '' ? $out : "Permintaan diproses.") . "\n";
        exit(0);
    }
}
// Fast-path cek stok Smart-PO (#po atau default tanpa #rab) -> 0 token, verbatim format
if ($media === '' && !preg_match('/#rab\b/i', $body)) {
    $cleanStockCmd = trim(preg_replace('/#po\b/i', '', $body));
    if (preg_match('/^(cek\s+stok|stok|stock|cek\s+gudang|info\s+stok)(\s+(.+))?$/i', $cleanStockCmd, $m)) {
        $filter = trim($m[3] ?? '');
        $out = trim(shell_exec(sprintf('php %s status %s 2>&1', escapeshellarg(__DIR__ . '/wa_bridge.php'), escapeshellarg($filter))) ?? '');
        if ($out !== '') {
            echo "HANDLED\n" . $out . "\n";
            exit(0);
        }
    }
}

if ($media !== '' && file_exists($media)) {
    $cfgRows = $pdo->query("SELECT setting_key, setting_value FROM ai_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
    $apiUrl = rtrim($cfgRows['ai_api_url'] ?? 'https://nvidia.com', '/');
    $apiKey = $cfgRows['ai_api_key'] ?? '';
    $model  = $cfgRows['ai_model_primary'] ?? 'nvidia/nemotron-3.5-super-vl-120b-a12b';
    if ($apiKey === '') { echo "BYPASS\n"; exit(0); }

    $mime = mime_content_type($media) ?: 'image/jpeg';
    $b64  = base64_encode(file_get_contents($media));
    $prompt = 'Ekstrak dokumen Surat Jalan / Nota Indonesia (multi-layout vendor, tulisan tangan, maupun multi-item) ke JSON murni tanpa markdown: {"no_sj":"nomor SJ","no_po":"nomor PO atau NONE","tanggal":"YYYY-MM-DD","items":[{"kode_barang":"kode atau NONE","nama_barang":"nama material","qty":angka_titik}]}';

    $ch = curl_init($apiUrl . '/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 25,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $apiKey],
        CURLOPT_POSTFIELDS => json_encode([
            'model' => $model, 'temperature' => 0.1, 'max_tokens' => 700,
            'messages' => [['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => $prompt],
                ['type' => 'image_url', 'image_url' => ['url' => "data:{$mime};base64,{$b64}"]]
            ]]]
        ])
    ]);
    $resp = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($httpCode !== 200 || !$resp) { echo "BYPASS\n"; exit(0); }

    $rawText = json_decode($resp, true)['choices'][0]['message']['content'] ?? '';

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

    $parsed = parseAiJsonRobust($rawText);
    if (!is_array($parsed) || empty($parsed['items'])) { echo "BYPASS\n"; exit(0); }

    $noSj = trim((string)($parsed['no_sj'] ?? ''));
    if ($noSj === '' || strtoupper($noSj) === 'SJ-UNKNOWN') $noSj = 'SJ-WA-' . date('Ymd-His');
    $noPo = strtoupper(trim((string)($parsed['no_po'] ?? 'NONE'))) ?: 'NONE';
    $tgl  = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)($parsed['tanggal'] ?? ''))) ? trim((string)$parsed['tanggal']) : date('Y-m-d');

    $dupGrn = $pdo->prepare("SELECT no_grn FROM goods_receipts WHERE LOWER(TRIM(no_surat_jalan)) = LOWER(TRIM(:sj)) LIMIT 1");
    $dupGrn->execute([':sj' => $noSj]);
    if ($g = $dupGrn->fetch(PDO::FETCH_ASSOC)) { echo "HANDLED\nSurat Jalan *{$noSj}* sudah tercatat di *{$g['no_grn']}*.\n"; exit(0); }

    $dupDraft = $pdo->prepare("SELECT draft_code FROM wa_pending_approvals WHERE status IN ('PENDING','PENDING_L1') AND payload_json::text ILIKE :sj LIMIT 1");
    $dupDraft->execute([':sj' => '%' . $noSj . '%']);
    if ($d = $dupDraft->fetch(PDO::FETCH_ASSOC)) { echo "HANDLED\nSurat Jalan *{$noSj}* sudah diajukan pada *{$d['draft_code']}* dan menunggu SPV.\n"; exit(0); }

    $matchedItems = []; $errors = []; $lockedPoId = null; $lockedNoPo = null;
    foreach ($parsed['items'] as $it) {
        $kodeIn = strtoupper(trim((string)($it['kode_barang'] ?? 'NONE')));
        $namaIn = trim((string)($it['nama_barang'] ?? ''));
        $qtyIn  = (float)str_replace(',', '.', (string)($it['qty'] ?? '0'));
        if ($qtyIn <= 0 || ($namaIn === '' && ($kodeIn === '' || $kodeIn === 'NONE'))) continue;

        $sql = "SELECT po.id AS po_id, po.no_po, poi.kode_barang, mm.nama_barang, mm.satuan, poi.qty AS qty_po,
                COALESCE((SELECT SUM(gri.qty_diterima) FROM goods_receipt_items gri JOIN goods_receipts gr ON gr.id = gri.grn_id WHERE gr.po_id = po.id AND gri.kode_barang = poi.kode_barang), 0) AS sudah_masuk
                FROM purchase_orders po JOIN purchase_order_items poi ON poi.po_id = po.id JOIN master_material mm ON mm.kode_barang = poi.kode_barang
                WHERE po.status IN ('RELEASED', 'PARTIAL')";
        $params = [];
        if ($lockedPoId !== null) { $sql .= " AND po.id = :poid"; $params[':poid'] = $lockedPoId; }
        elseif ($noPo !== 'NONE' && $noPo !== '-') { $sql .= " AND UPPER(TRIM(po.no_po)) = :nopo"; $params[':nopo'] = $noPo; }

        if ($kodeIn !== '' && $kodeIn !== 'NONE') {
            $sql .= " AND (UPPER(TRIM(poi.kode_barang)) = :kd OR mm.nama_barang ILIKE :nm)";
            $params[':kd'] = $kodeIn; $params[':nm'] = '%' . ($namaIn !== '' ? $namaIn : $kodeIn) . '%';
        } else {
            $sql .= " AND (mm.nama_barang ILIKE :nm OR poi.kode_barang ILIKE :nm)";
            $params[':nm'] = '%' . $namaIn . '%';
        }
        $stmt = $pdo->prepare($sql . " ORDER BY po.id ASC");
        $stmt->execute($params);
        $found = null;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (((float)$r['qty_po'] - (float)$r['sudah_masuk']) + 0.0001 >= $qtyIn) { $found = $r; break; }
        }
        if (!$found) { $errors[] = ($namaIn ?: $kodeIn) . " ({$qtyIn}): Tidak ada PO aktif dengan sisa kuota cukup."; continue; }

        $lockedPoId = (int)$found['po_id']; $lockedNoPo = $found['no_po'];
        $qtyPo = (float)$found['qty_po']; $sudah = (float)$found['sudah_masuk'];
        $matchedItems[] = [
            'kode_barang' => $found['kode_barang'], 'nama_barang' => $found['nama_barang'], 'satuan' => $found['satuan'],
            'qty_po' => $qtyPo, 'sudah_diterima_sebelum' => $sudah, 'qty_diterima' => $qtyIn, 'sisa_setelah' => max(0, $qtyPo - ($sudah + $qtyIn))
        ];
    }

    if (empty($matchedItems)) { echo "HANDLED\nSurat Jalan *{$noSj}* gagal dicocokkan:\n- " . implode("\n- ", $errors) . "\n"; exit(0); }

    $safeSj = preg_replace('/[^A-Za-z0-9_-]/', '_', $noSj);
    $fileName = "SJ_{$safeSj}_" . date('Ymd_His') . ".jpg";
    $destDir = dirname(__DIR__) . '/uploads/sj';
    if (!is_dir($destDir)) mkdir($destDir, 0777, true);
    $buktiFotoRel = copy($media, $destDir . '/' . $fileName) ? ("uploads/sj/" . $fileName) : null;
    if ($buktiFotoRel) chmod($destDir . '/' . $fileName, 0644);

    $first = $matchedItems[0];
    $draftCode = 'DRAF-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
    $payload = [
        'po_id' => $lockedPoId, 'no_po' => $lockedNoPo, 'no_surat_jalan' => $noSj, 'tanggal_terima' => $tgl,
        'kode_barang' => $first['kode_barang'], 'nama_barang' => $first['nama_barang'], 'satuan' => $first['satuan'],
        'qty_po' => $first['qty_po'], 'sudah_diterima_sebelum' => $first['sudah_diterima_sebelum'], 'qty_diterima' => $first['qty_diterima'],
        'sisa_setelah' => $first['sisa_setelah'], 'items' => $matchedItems, 'status_match' => 'PARTIAL_MATCH',
        'bukti_foto' => $buktiFotoRel, 'catatan_audit' => "Auto-match (" . count($matchedItems) . " item) via WA oleh {$user['full_name']}"
    ];
    $pdo->prepare("INSERT INTO wa_pending_approvals (draft_code, request_type, requester_phone, status, current_level, max_level, payload_json, created_at) VALUES (:c, 'GRN', :r, 'PENDING_L1', 1, 1, :p, NOW())")
        ->execute([':c' => $draftCode, ':r' => $sender, ':p' => json_encode($payload, JSON_UNESCAPED_UNICODE)]);

    $spv = $pdo->query("SELECT phone_number FROM wa_users WHERE UPPER(role) IN ('SUPERVISOR', 'APPROVER', 'DIREKTUR') AND COALESCE(is_active, TRUE) = TRUE ORDER BY CASE UPPER(role) WHEN 'SUPERVISOR' THEN 1 WHEN 'APPROVER' THEN 2 ELSE 3 END, phone_number LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $itemLines = []; $summary = [];
    foreach ($matchedItems as $idx => $mi) {
        $n = $idx + 1;
        $itemLines[] = "{$n}. {$mi['kode_barang']} - {$mi['nama_barang']} (+{$mi['qty_diterima']} {$mi['satuan']}, Sisa PO: {$mi['sisa_setelah']} {$mi['satuan']})";
        $summary[] = "- {$mi['kode_barang']} ({$mi['nama_barang']}): +{$mi['qty_diterima']} {$mi['satuan']}";
    }
    if ($spv) {
        $msgSpv = "[PERSETUJUAN GRN/RN] Kode: {$draftCode}\nPengaju: {$user['full_name']} ({$sender})\nNo. PO: {$lockedNoPo} | No. SJ: {$noSj}\nTanggal: {$tgl}\n\nDaftar Item (" . count($matchedItems) . " item):\n" . implode("\n", $itemLines) . "\n\nBalas:\n1 - Setuju\n2 - Tolak\n(Atau: 1 {$draftCode} / 2 {$draftCode})";
        exec(sprintf('/home/myadmin/.npm-global/bin/hermes send --to %s %s', escapeshellarg("whatsapp:" . $spv['phone_number']), escapeshellarg($msgSpv)));
    }
    echo "HANDLED\nSurat Jalan *{$noSj}* (PO: *{$lockedNoPo}*) diterima:\n" . implode("\n", $summary) . "\nKode Draf: *{$draftCode}* — Notifikasi persetujuan dikirim ke SPV.\n";
    exit(0);
}
echo "BYPASS\n";
