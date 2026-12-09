<?php
require_once 'db.php';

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
 * Mengirim permintaan ke Cloud AI dengan dukungan:
 * - Model spesifik per agen ($preferredModel)
 * - Auto-fallback berantai ke model utama & cadangan
 * - Pencatatan pemakaian token (ai_usage_logs) & error (ai_error_logs)
 */
function callAiWithFallback($pdo, $modul, $messages, $temperature = 0.0, $jsonMode = true, $isMasked = false, $preferredModel = null) {
    $cfg = getAiSettings($pdo);
    $apiUrl = $cfg['ai_api_url'] ?? 'https://groq.com';
    $apiKey = $cfg['ai_api_key'] ?? '';

    // Susun daftar urutan model: Model Khusus Agen (jika diisi, bisa plusieurs dipisah koma) -> Model Utama -> Model Cadangan
    $preferredList = ($preferredModel !== null && $preferredModel !== '')
        ? preg_split('/\s*,\s*/', $preferredModel, -1, PREG_SPLIT_NO_EMPTY)
        : [];
    $rawModels = array_filter(array_merge(
        $preferredList,
        [$cfg['ai_model_primary'] ?? 'openai/gpt-oss-120b', $cfg['ai_model_fallback'] ?? 'llama-3.1-8b-instant']
    ));
    $models = array_values(array_unique($rawModels));

    $lastError = '';

    foreach ($models as $index => $modelName) {
        $payload = [
            'model' => $modelName,
            'messages' => $messages,
            'temperature' => $temperature,
            'max_tokens' => 512  // Cukup untuk respons JSON audit, hemat token & latensi
        ];

        if ($jsonMode) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        // Nonaktifkan mode reasoning/thinking untuk model yang mendukungnya (mempercepat respons)
        // NVIDIA NIM Nemotron mendukung chat_template_kwargs.enable_thinking = false
        if (strpos($modelName, 'nemotron') !== false || strpos($modelName, 'nvidia/') === 0) {
            $payload['chat_template_kwargs'] = ['enable_thinking' => false];
        }

        $ch = curl_init($apiUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 8);   // Timeout ketat agar fallback cepat (< 2 detik total ideal)
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        // Jika sukses (HTTP 200 dan konten balasan AI tersedia)
        if (!$curlError && $httpCode === 200) {
            $result = json_decode($response, true);
            if (isset($result['choices'][0]['message']['content'])) {
                $usage = $result['usage'] ?? [];

                // Catat rincian penggunaan token ke PostgreSQL
                try {
                    $logUsage = $pdo->prepare("
                        INSERT INTO ai_usage_logs (modul, model_used, prompt_tokens, completion_tokens, total_tokens, is_masked)
                        VALUES (:modul, :model, :p_tok, :c_tok, :t_tok, :masked)
                    ");
                    $logUsage->execute([
                        ':modul' => $modul,
                        ':model' => $modelName,
                        ':p_tok' => intval($usage['prompt_tokens'] ?? 0),
                        ':c_tok' => intval($usage['completion_tokens'] ?? 0),
                        ':t_tok' => intval($usage['total_tokens'] ?? 0),
                        ':masked' => $isMasked ? 't' : 'f'
                    ]);
                } catch (Exception $e) {
                    // Abaikan error pencatatan log agar respons utama tetap terkirim
                }

                return [
                    'content' => $result['choices'][0]['message']['content'],
                    'model_used' => $modelName,
                    'is_fallback' => ($index > 0),
                    'usage' => $usage
                ];
            }
        }

        // Jika gagal, catat ke tabel ai_error_logs lalu lanjut ke model berikutnya di dalam loop
        $lastError = $curlError ?: "HTTP $httpCode: " . substr($response, 0, 250);
        try {
            $logStmt = $pdo->prepare("
                INSERT INTO ai_error_logs (modul, model_used, error_message)
                VALUES (:modul, :model, :err)
            ");
            $logStmt->execute([
                ':modul' => $modul,
                ':model' => $modelName,
                ':err' => $lastError
            ]);
        } catch (Exception $e) {
            // Abaikan error logging
        }
    }

    throw new Exception("Semua model AI gagal merespons. Error terakhir: " . $lastError);
}
