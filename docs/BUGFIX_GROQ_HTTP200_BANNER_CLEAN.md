# Bug Fix: Groq HTTP 200 + Banner Bersih (bukan Mode Lokal)

## Penyebab utama Mode Lokal terus muncul
1. Model Groq di konfigurasi sudah **decommissioned**: `llama-3.3-70b-versatile` (404), `llama-3.1-70b-versatile` (400 decommissioned), `llama-3.1-8b-instant` (404), `qwen/qwen3-32b` (404)
2. `ai_model_primary=llama-3.3-70b-versatile` & `ai_model_fallback=llama-3.1-8b-instant` ikut disuntik ke chain Groq -> semua 404
3. cURL PHP tanpa **User-Agent** berpotensi diblokir Cloudflare/Groq

## Verifikasi model aktif (GET /models dengan API key DB -> HTTP 200)
Model yang benar-benar aktif: `openai/gpt-oss-120b`, `openai/gpt-oss-20b`, `openai/gpt-oss-safeguard-20b`, `qwen/qwen3.8-27b`

## Perbaikan
- `php/ai.providers.php`:
  - default Groq models = `openai/gpt-oss-120b,openai/gpt-oss-20b,qwen/qwen3.8-27b`
  - `ai_model_primary/fallback` tidak lagi disuntik otomatis ke Groq (model lama 404)
  - header `User-Agent: Mozilla/5.0 ...` ditambahkan (anti Cloudflare)
- `php/test_nvidia_api.php groq` sekarang: **HTTP 200** ✅
- `js/app.js`: `showStatus(msg, type, asHtml)` — badge lokal pakai `.innerHTML`, tanpa inline style
- `css/style.css`: `.badge-lokal` (dark + light theme)
- `sql/migration_ai_providers.sql`: `provider_groq_models` diupdate

## Hasil akhir
- Banner saat cloud aktif: hijau bersih "Audit selesai via Groq / openai/gpt-oss-120b"
- Saat offline: badge kecil "Mode Lokal (Fast Parser)"