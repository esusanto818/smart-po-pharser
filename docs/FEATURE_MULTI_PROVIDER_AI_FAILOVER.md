# Fitur: Multi-Provider Cloud AI Failover + Fallback Lokal

## Ringkasan
Backend kini mendukung failover otomatis antar 4 provider cloud tanpa Ollama lokal (murni cloud + parser PHP saat offline total).

## 1. Optimasi cURL & DNS (Anti-Timeout)
Di `php/ai.providers.php` (`callProviderOnce`):
- `CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4` — paksa IPv4, hindari delay DNS IPv6
- `CURLOPT_CONNECTTIMEOUT => 8` detik
- `CURLOPT_TIMEOUT => 20` detik — cukup singkat agar pindah ke provider cadangan tetap terasa cepat

## 2. Urutan Failover Cloud (otomatis saat timeout / 429 / 5xx / key kosong)
Di `php/ai.providers.php` (`buildProviderChain`), dibaca DINAMIS dari `ai_settings`:
1. **Groq** (Primary) — `llama-3.3-70b-versatile`, `qwen/qwen3-32b`
2. **Google Gemini** (Secondary) — `gemini-2.5-flash`, `gemini-2.5-flash-lite`
3. **NVIDIA NIM** (Tertiary) — `nvidia/nemotron-3.5-bolt-e4b`, `nvidia/nemotron-3.5-super-vl-120b-a12b`
4. **OpenRouter** (Quaternary) — `openrouter/free`

Jika satu provider gagal (DNS/timeout, HTTP 429, 5xx, atau API key kosong), langsung lanjut ke berikutnya tanpa alert tengah jalan. Provider & model yang berhasil dicatat di footer status: "Audit selesai via Groq / llama-3.3-70b-versatile".

## 3. Fallback Terakhir: Parser Regex Lokal (0 MB RAM)
Jika SEMUA provider cloud gagal (mis. internet putus total), `extract_po.php` menjalankan `fallback_parser.php`:
- Membaca Master Material & Proyek dari PostgreSQL
- Ekstrak nama proyek + (material, qty, satuan) via regex/fuzzy dari teks user
- Response menandai `meta.mode = "Mode Fallback Lokal (AI Offline)"` — aplikasi tetap jalan 100% offline

## 4. Sinkronisasi UI Pengaturan AI
Konfigurasi provider baru di tabel `ai_settings` (via `sql/migration_ai_providers.sql`):
- `provider_groq_enabled/api_url/api_key/models`
- `provider_gemini_enabled/api_url/api_key/models`
- `provider_nvidia_enabled/api_url/api_key/models`
- `provider_openrouter_enabled/api_url/api_key/models`
- `ai_failover_order`, `ai_curl_connect_timeout`, `ai_curl_timeout`, `ai_local_fallback_enabled`

Karena UI Pengaturan (`setting.api.php?action=load`) membaca semua baris `ai_settings`, semua konfigurasi ini otomatis muncul dan bisa diedit dari UI tanpa hard-code.

## File Baru / Diubah
- `php/ai.providers.php` (baru) — rantai provider + pemanggil dengan failover + cURL optimal
- `php/ai.client.php` — `callAiWithFallback` kini delegasi ke `callCloudWithFailover`
- `sql/migration_ai_providers.sql` (baru) — seed konfigurasi provider ke `ai_settings`
- `php/extract_po.php` — try/catch fallback lokal + `meta.mode`
- `php/fallback_parser.php` — parser regex offline
- `js/app.js` — tampilkan "via <provider/model>" di status