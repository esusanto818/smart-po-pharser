# Bug Fix: Banner FALLBACK_LOKAL terus muncul — NVIDIA API 403

## Hasil tes cURL langsung (php/test_nvidia_api.php)
```
Endpoint : https://integrate.api.nvidia.com/v1/chat/completions   (otomatis digabung, benar)
Model    : nvidia/nemotron-3.5-bolt-e4b
API key  : nvapi-... (panjang 59, terbaca penuh dari DB)
HTTP     : 403  {"status":403,"title":"Forbidden","detail":"Authorization failed"}
```
**Penyebab utama:** API key NVIDIA yang tersimpan di `ai_settings` ditolak (403 Authorization failed) — kemungkinan key kedaluwarsa/dicabut atau tidak punya akses model NIM. Endpoint & normalisasi URL sudah benar.

## Perbaikan yang sudah diterapkan
1. `php/ai.providers.php`:
   - Header `Authorization: Bearer ` . trim($apiKey) (tanpa spasi/karakter terpotong)
   - `CURLOPT_IPRESOLVE=CURL_IPRESOLVE_V4`, `CONNECTTIMEOUT=10`, `TIMEOUT=25`
   - `CURLOPT_SSL_VERIFYPEER=false` + `VERIFYHOST=0` (kompatibilitas cURL lokal)
   - URL berakhir `/v1` otomatis digabung `/chat/completions`
2. `php/test_nvidia_api.php` (baru): tes 1x cURL via CLI untuk diagnosa cepat.
3. `js/app.js` banner status:
   - Cloud AI aktif -> hijau bersih: "Audit selesai via NVIDIA NIM / nvidia/nemotron-3.5-bolt-e4b"
   - Fallback lokal -> badge kecil ringkas: "Mode Lokal (Fast Parser)" (tanpa ikon besar)

## Tindak lanjut yang diperlukan
Perbarui `provider_nvidia_api_key` (atau `provider_groq_api_key` / `provider_gemini_api_key`) di halaman Pengaturan AI dengan API key yang masih valid, lalu jalankan ulang:
`php php/test_nvidia_api.php` — harus menunjukkan HTTP 200.