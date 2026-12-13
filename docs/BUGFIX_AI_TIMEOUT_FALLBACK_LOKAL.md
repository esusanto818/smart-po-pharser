# Bug Fix: AI Timeout & Fallback Parser Lokal (Anti-Down)

## Masalah
Error: "Semua model AI gagal merespons. Error terakhir: Resolving timed out after 3000 milliseconds" — proses berhenti total saat koneksi LLM terputus.

## Perbaikan

### 1. Timeout cURL diperpanjang (`php/ai.client.php`)
- `CURLOPT_CONNECTTIMEOUT`: 3s → **10s**
- `CURLOPT_TIMEOUT`: 8s → **30s**
- Tambah `CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4` (hindari delay DNS IPv6 di Laragon/Windows)

### 2. Fallback Parser Deterministik (`php/fallback_parser.php`)
Jika semua model AI gagal (timeout/DNS/network), `extract_po.php` TIDAK lagi error fatal, melainkan:
- Memanggil `fallbackParseAudit($pdo, $text)` yang membaca Master Material dari PostgreSQL dan mengekstrak `(nama_material + qty + satuan)` dari teks via regex/fuzzy
- Nama proyek diekstrak via pola "proyek <nama>" atau fuzzy terhadap daftar proyek di DB
- Advisor juga diganti `fallbackAdvisor()` yang menghitung level risiko dari status stok hasil grounding
- Response JSON menandai: `meta.fallback_triggered = true`, `meta.mode = "Mode Fallback Lokal (AI Offline)"`
- Frontend menampilkan status kuning "Mode Fallback Lokal (AI Offline)" — tabel, tombol "Simpan Alokasi Item Aman", dan "Buka PO" tetap berfungsi 100%

### 3. Grounding stok tetap berjalan
Setelah fallback, proses grounding stok (stok_free, qty_bisa_alokasi, qty_kurang, status STOK_CUKUP/BUKA_PO) tetap dijalankan seperti biasa di kode deterministik PHP.

## Uji E2E
Input: "alokasi untuk proyek merr semen 40 kg 20 sak, besi beton polos20 btg, pasir 10 rit"
- Tanpa koneksi AI: tidak muncul error timeout, tabel terisi (Semen 20, Besi 20, Pasir 10), kedua tombol berfungsi
- Dengan koneksi AI: berjalan normal seperti sebelumnya

## File yang Diubah
- `php/ai.client.php` — timeout & IPv4
- `php/fallback_parser.php` — parser lokal baru
- `php/extract_po.php` — try/catch + fallback + meta.mode
- `js/app.js` — tampilkan mode fallback