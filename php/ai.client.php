<?php
require_once 'db.php';
require_once __DIR__ . '/ai.providers.php';

/**
 * Mengambil seluruh konfigurasi AI dinamis dari tabel ai_settings di PostgreSQL.
 */
function getAiSettings($pdo) {
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM ai_settings");
    $rows = $stmt->fetchAll();
    $settings = [];
    foreach ($rows as $r) {
        $settings[$r['setting_key']] = $r['setting_value'];
    }
    return $settings;
}

/**
 * Mengirim permintaan ke Cloud AI dengan dukungan MULTI-PROVIDER failover:
 * - Urutan provider dibaca dinamis dari ai_settings (Groq -> Gemini -> NVIDIA NIM -> OpenRouter)
 * - Model spesifik per agen ($preferredModel) diprioritaskan
 * - Pindah otomatis saat timeout / DNS / HTTP 429 / 5xx / API key kosong, tanpa alert tengah jalan
 * - Pencatatan pemakaian token (ai_usage_logs) & error (ai_error_logs)
 * - cURL: IPv4 only, connect timeout 8s, total timeout 20s agar failover tetap cepat
 *
 * Jika SEMUA provider gagal, pelempar Exception akan ditangkap pemanggil
 * (mis. extract_po.php) yang kemudian menjalankan fallback parser lokal.
 */
function callAiWithFallback($pdo, $modul, $messages, $temperature = 0.0, $jsonMode = true, $isMasked = false, $preferredModel = null) {
    return callCloudWithFailover($pdo, $modul, $messages, $temperature, $jsonMode, $isMasked, $preferredModel);
}
