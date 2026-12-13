<?php
/**
 * ai.providers.php — Konfigurasi Multi-Provider Cloud API + Failover
 *
 * Urutan prioritas (cepat & andal, tanpa Ollama lokal — murni cloud):
 *   1. Groq          (Primary)   : https://api.groq.com/openai/v1/chat/completions
 *   2. Google Gemini (Secondary) : https://generativelanguage.googleapis.com/v1beta/openai/chat/completions
 *   3. NVIDIA NIM    (Tertiary)  : https://integrate.api.nvidia.com/v1/chat/completions
 *   4. OpenRouter    (Quaternary): https://openrouter.ai/api/v1/chat/completions
 *
 * Semua konfigurasi dibaca DINAMIS dari tabel ai_settings (bukan hard-coded),
 * sehingga bisa diatur dari UI Pengaturan AI:
 *   - provider_<name>_enabled   : '1'/'0'
 *   - provider_<name>_api_url  : endpoint chat completions
 *   - provider_<name>_api_key  : API key provider tsb
 *   - provider_<name>_models   : daftar model prioritas (dipisah koma), mis. "llama-3.3-70b-versatile,qwen/qwen3-32b"
 *   - ai_model_primary / ai_model_fallback : tetap dihormati sebagai model tambahan
 */

if (!function_exists('getAiSettings')) {
    require_once __DIR__ . '/db.php';
}

/**
 * Definisi provider cloud default. Urutan array = prioritas failover.
 */
function getCloudProviders() {
    return [
        'groq' => [
            'label'      => 'Groq',
            'default_url'=> 'https://api.groq.com/openai/v1/chat/completions',
            'default_models' => 'openai/gpt-oss-120b,openai/gpt-oss-20b,qwen/qwen3.8-27b', // diverifikasi via GET /models: llama-3.x & qwen3-32b sudah tidak ada di Groq
        ],
        'gemini' => [
            'label'      => 'Google Gemini',
            'default_url'=> 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions',
            'default_models' => 'gemini-2.5-flash,gemini-2.5-flash-lite',
        ],
        'nvidia' => [
            'label'      => 'NVIDIA NIM',
            'default_url'=> 'https://integrate.api.nvidia.com/v1/chat/completions',
            'default_models' => 'nvidia/nemotron-3.5-bolt-e4b,nvidia/nemotron-3.5-super-vl-120b-a12b',
        ],
        'openrouter' => [
            'label'      => 'OpenRouter',
            'default_url'=> 'https://openrouter.ai/api/v1/chat/completions',
            'default_models' => 'openrouter/free',
        ],
    ];
}

/**
 * Bangun daftar endpoint (provider) yang aktif beserta daftar model per provider,
 * dibaca dari ai_settings. Model khusus agen ($preferredModel) diprioritaskan
 * pada provider pertama yang mendukungnya ( heuristik: jika model mengandung
 * prefix khas provider, taruh di provider tsb; jika tidak, taruh di provider pertama aktif).
 */
function buildProviderChain($cfg, $preferredModel = null) {
    $providers = getCloudProviders();
    $chain = []; // list: ['provider'=>'groq','label'=>'Groq','url'=>...,'api_key'=>...,'models'=>[...] ]

    foreach ($providers as $key => $def) {
        $enabled = ($cfg["provider_{$key}_enabled"] ?? '1') !== '0';
        if (!$enabled) continue;
        $url = trim($cfg["provider_{$key}_api_url"] ?? '') ?: $def['default_url'];
        // Fallback ke key lama ai_api_key (dipakai setting.html lama) agar sinkron
        $apiKey = trim($cfg["provider_{$key}_api_key"] ?? '');
        if ($apiKey === '') $apiKey = trim($cfg['ai_api_key'] ?? '');
        if ($apiKey === '' && $key === 'groq') $apiKey = trim($cfg['groq_api_key'] ?? '');
        // API key kosong -> provider dilewati saat eksekusi (failover otomatis)
        $modelsRaw = trim($cfg["provider_{$key}_models"] ?? '') ?: $def['default_models'];
        $models = array_values(array_filter(array_map('trim', explode(',', $modelsRaw))));
        // Model umum dari ai_settings ikut sebagai tambahan di provider pertama
        if (empty($chain)) {
            // ai_model_primary/fallback TIDAK ikut otomatis ke Groq karena model lama
            // (llama-3.3-70b-versatile, llama-3.1-8b-instant) sudah decommissioned -> 404.
            // Model aktif Groq sudah diatur di default_models / provider_groq_models.
        }
        $models = array_values(array_unique($models));
        $chain[] = [
            'provider' => $key,
            'label'    => $def['label'],
            'url'      => $url,
            'api_key'  => $apiKey,
            'models'   => $models,
        ];
    }

    // Sisipkan model khusus agen di depan rantai (pada provider yang cocok berdasarkan prefix)
    if ($preferredModel) {
        $preferred = preg_split('/\s*,\s*/', $preferredModel, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($preferred as $pm) {
            $targetIdx = 0;
            foreach ($chain as $i => $p) {
                if (strpos($pm, 'nemotron') !== false || strpos($pm, 'nvidia/') === 0) { if ($p['provider'] === 'nvidia') { $targetIdx = $i; break; } }
                if (strpos($pm, 'gemini') !== false) { if ($p['provider'] === 'gemini') { $targetIdx = $i; break; } }
                if (strpos($pm, 'openrouter/') === 0) { if ($p['provider'] === 'openrouter') { $targetIdx = $i; break; } }
            }
            if (isset($chain[$targetIdx])) {
                array_unshift($chain[$targetIdx]['models'], $pm);
                $chain[$targetIdx]['models'] = array_values(array_unique($chain[$targetIdx]['models']));
            }
        }
    }

    return $chain;
}

/**
 * Satu kali percobaan panggilan chat completion ke satu provider+model.
 * Mengembalikan array ['ok'=>bool, 'content'=>?, 'http'=>?, 'error'=>?, 'provider'=>?, 'label'=>?, 'model'=>?]
 */
function callProviderOnce($pdo, $providerKey, $label, $url, $apiKey, $model, $messages, $temperature, $jsonMode) {
    $res = ['ok' => false, 'provider' => $providerKey, 'label' => $label, 'model' => $model];
    if ($apiKey === '') {
        $res['error'] = 'API key kosong';
        return $res;
    }

    // Normalisasi endpoint: jika URL berakhir "/v1" (tanpa path lengkap),
    // otomatis tambahkan "/chat/completions" agar tidak 404.
    $url = rtrim($url, '/');
    if (preg_match('#/v\d+$#', $url) && stripos($url, 'chat/completions') === false) {
        $url .= '/chat/completions';
    }

    $payload = [
        'model' => $model,
        'messages' => $messages,
        'temperature' => $temperature,
        'max_tokens' => 512,
    ];
    if ($jsonMode) {
        $payload['response_format'] = ['type' => 'json_object'];
    }
    // Matikan thinking untuk model NVIDIA Nemotron
    if (strpos($model, 'nemotron') !== false || strpos($model, 'nvidia/') === 0) {
        $payload['chat_template_kwargs'] = ['enable_thinking' => false];
    }

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Authorization: Bearer ' . trim($apiKey),
        // User-Agent wajib: Groq/Cloudflare sering memblokir cURL PHP tanpa UA browser
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36',
    ]);
    // Anti-timeout: koneksi cepat, total wajar agar failover tetap terasa cepat
    curl_setopt($ch, CURLOPT_TIMEOUT, 25);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    // Kompatibilitas cURL lokal (Laragon/Windows sering tanpa CA bundle):
    // matikan verifikasi SSL peer agar tidak gagal hanya karena cert lokal.
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);

    $response = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    $effectiveUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);

    $res['http'] = $httpCode;
    $res['url'] = $effectiveUrl;
    // Detail error agar muncul di Raw JSON Output / log
    if ($curlError) { $res['error'] = $curlError; $res['error_detail'] = $curlError; return $res; }
    // Failover cepat pada 429 / 5xx / 401 / 403
    if ($httpCode !== 200) {
        $res['error'] = "HTTP $httpCode";
        $res['error_detail'] = "HTTP $httpCode @ $effectiveUrl : " . substr((string)$response, 0, 400);
        return $res;
    }

    $result = json_decode((string)$response, true);
    if (isset($result['choices'][0]['message']['content'])) {
        $res['ok'] = true;
        $res['content'] = $result['choices'][0]['message']['content'];
        $res['usage'] = $result['usage'] ?? [];
    } else {
        $res['error'] = 'Respons tidak berisi choices[0].message.content';
    }
    return $res;
}

/**
 * Panggil cloud dengan failover antar provider & model.
 * Mengembalikan ['content'=>..., 'model_used'=>..., 'provider'=>..., 'provider_label'=>..., 'is_fallback'=>bool, 'usage'=>...]
 * Melempar Exception hanya jika SEMUA provider+model gagal.
 */
function callCloudWithFailover($pdo, $modul, $messages, $temperature = 0.0, $jsonMode = true, $isMasked = false, $preferredModel = null) {
    $cfg = getAiSettings($pdo);
    $chain = buildProviderChain($cfg, $preferredModel);
    if (empty($chain)) {
        throw new Exception('Semua provider cloud dinonaktifkan di Pengaturan AI.');
    }

    $lastError = '';
    $attempt = 0;
    $errorDetails = []; // dikembalikan via exception message agar muncul di Raw JSON Output

    foreach ($chain as $p) {
        foreach ($p['models'] as $model) {
            $attempt++;
            $r = callProviderOnce($pdo, $p['provider'], $p['label'], $p['url'], $p['api_key'], $model, $messages, $temperature, $jsonMode);

            if ($r['ok']) {
                // Log pemakaian token
                try {
                    $pdo->prepare("
                        INSERT INTO ai_usage_logs (modul, model_used, prompt_tokens, completion_tokens, total_tokens, is_masked)
                        VALUES (:modul, :model, :p, :c, :t, :m)
                    ")->execute([
                        ':modul' => $modul,
                        ':model' => $p['label'] . ' / ' . $model,
                        ':p' => intval($r['usage']['prompt_tokens'] ?? 0),
                        ':c' => intval($r['usage']['completion_tokens'] ?? 0),
                        ':t' => intval($r['usage']['total_tokens'] ?? 0),
                        ':m' => $isMasked ? 't' : 'f',
                    ]);
                } catch (Exception $e) { /* abaikan */ }

                return [
                    'content' => $r['content'],
                    'model_used' => $p['label'] . ' / ' . $model,
                    'provider' => $p['provider'],
                    'provider_label' => $p['label'],
                    'is_fallback' => ($attempt > 1),
                    'usage' => $r['usage'] ?? [],
                ];
            }

            // Log error lalu lanjut ke model/provider berikutnya tanpa alert
            $lastError = $p['label'] . ' / ' . $model . ' -> ' . ($r['error_detail'] ?? $r['error'] ?? 'unknown');
            $errorDetails[] = $lastError;
            try {
                $pdo->prepare("INSERT INTO ai_error_logs (modul, model_used, error_message) VALUES (:m, :mo, :e)")
                    ->execute([':m' => $modul, ':mo' => $p['label'] . ' / ' . $model, ':e' => $lastError]);
            } catch (Exception $e) { /* abaikan */ }
        }
    }

    throw new Exception("Semua provider cloud gagal. ai_error_detail: " . implode(' | ', $errorDetails));
}