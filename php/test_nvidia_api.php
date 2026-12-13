<?php
/**
 * test_nvidia_api.php — Tes langsung 1x cURL ke endpoint NVIDIA NIM
 * Jalankan via CLI:  php php/test_nvidia_api.php
 * Membaca ai_settings dari PostgreSQL (ai_integrator_test) sesuai aturan proyek.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/ai.providers.php';
require_once __DIR__ . '/ai.client.php'; // untuk getAiSettings()

$pdo = getDbConnection();
$cfg = getAiSettings($pdo);

// Tes provider sesuai argumen CLI: groq (default) | gemini | nvidia | openrouter
// Contoh: php php/test_nvidia_api.php groq
$which = strtolower($argv[1] ?? 'groq');
$map = [
    'groq'       => ['provider_groq_api_url',       'provider_groq_api_key',       'provider_groq_models',       'https://api.groq.com/openai/v1/chat/completions',   'openai/gpt-oss-120b'],
    'gemini'     => ['provider_gemini_api_url',     'provider_gemini_api_key',     'provider_gemini_models',     'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions', 'gemini-2.5-flash'],
    'nvidia'     => ['provider_nvidia_api_url',     'provider_nvidia_api_key',     'provider_nvidia_models',     'https://integrate.api.nvidia.com/v1',                'nvidia/nemotron-3.5-bolt-e4b'],
    'openrouter' => ['provider_openrouter_api_url', 'provider_openrouter_api_key', 'provider_openrouter_models', 'https://openrouter.ai/api/v1/chat/completions',     'openrouter/free'],
];
$m = $map[$which] ?? $map['groq'];
$url = trim($cfg[$m[0]] ?? $cfg['ai_api_url'] ?? $m[3]);
$apiKey = trim($cfg[$m[1]] ?? $cfg['ai_api_key'] ?? '');
$models = preg_split('/\s*,\s*/', trim($cfg[$m[2]] ?? $m[4]), -1, PREG_SPLIT_NO_EMPTY);
$model = $models[0] ?? $m[4];

// Normalisasi endpoint: akhiri /v1 -> tambah /chat/completions
$url = rtrim($url, '/');
if (preg_match('#/v\d+$#', $url) && stripos($url, 'chat/completions') === false) {
    $url .= '/chat/completions';
}

echo "Provider : $which\n";
echo "Endpoint : $url\n";
echo "Model    : $model\n";
echo "API key  : " . ($apiKey === '' ? '(KOSONG!)' : substr($apiKey, 0, 6) . '...panjang=' . strlen($apiKey)) . "\n\n";

if ($apiKey === '') {
    echo "HASIL: GAGAL — API key kosong. Isi provider_nvidia_api_key / ai_api_key di Pengaturan AI.\n";
    exit(1);
}

$payload = [
    'model' => $model,
    'messages' => [
        ['role' => 'system', 'content' => 'Balas HANYA JSON: {"ok":true}'],
        ['role' => 'user', 'content' => 'tes koneksi'],
    ],
    'temperature' => 0.0,
    'max_tokens' => 32,
];

$ch = curl_init($url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE));
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Content-Type: application/json',
    'Authorization: Bearer ' . trim($apiKey),
    'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36',
]);
curl_setopt($ch, CURLOPT_TIMEOUT, 25);
curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);

$response = curl_exec($ch);
$httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlError = curl_error($ch);
$effUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
curl_close($ch);

echo "HTTP     : $httpCode\n";
echo "cURL err : " . ($curlError ?: '(none)') . "\n";
echo "URL eff  : $effUrl\n";
echo "Body     : " . substr((string)$response, 0, 500) . "\n\n";

if (!$curlError && $httpCode === 200) {
    echo "HASIL: SUKSES (HTTP 200) — NVIDIA NIM aktif.\n";
    exit(0);
} else {
    echo "HASIL: GAGAL — penyebab: " . ($curlError ?: "HTTP $httpCode") . "\n";
    exit(2);
}