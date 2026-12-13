# Bug Fix: Sinkronisasi ai_settings Groq — dari "Mode Lokal" ke HTTP 200

## Penyebab utama Mode Lokal terus muncul
- `setting.html` menyimpan API key ke `ai_api_key` (key lama), sedangkan
  `ai.providers.php` hanya membaca `provider_groq_api_key` -> terbaca **kosong**
  -> semua provider fail dengan "API key kosong" -> jatuh ke FALLBACK_LOKAL.
- Model lama (`llama-3.3-70b-versatile`, `llama-3.1-8b-instant`, `qwen/qwen3-32b`)
  sudah decommissioned di Groq (404/400) — diverifikasi via `GET /models`.

## Perbaikan
1. `php/ai.providers.php`:
   - Fallback key: `provider_<x>_api_key` -> jika kosong pakai `ai_api_key` (sinkron dengan setting.html)
   - Default Groq models = `openai/gpt-oss-120b,openai/gpt-oss-20b,qwen/qwen3.8-27b` (aktif, terverifikasi)
   - `ai_model_primary/fallback` tidak lagi disuntik ke Groq (model lama 404)
   - Header `User-Agent: Mozilla/5.0 ...` (anti Cloudflare)
   - URL `/v1` otomatis digabung `/chat/completions`
2. Verifikasi end-to-end via `callAiWithFallback` (endpoint yang sama dipakai tombol "Cek Stok & Ekstrak"):
   - `OK model_used=Groq / openai/gpt-oss-120b provider=groq fallback=false`
   - `php php/test_nvidia_api.php groq` -> **HTTP 200**
3. Banner `js/app.js`: saat cloud aktif -> "Audit selesai via Groq (openai/gpt-oss-120b)" (hijau); saat offline -> badge kecil "Mode Lokal (Fast Parser)"

## Sumber konfigurasi sama
Kedua sisi membaca tabel yang sama: `ai_integrator_test.ai_settings`
- setting.html -> `setting.api.php` (UPDATE ai_settings)
- index.html -> `extract_po.php` -> `ai.client.php` -> `ai.providers.php` (SELECT ai_settings)