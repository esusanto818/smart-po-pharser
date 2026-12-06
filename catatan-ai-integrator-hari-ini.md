# Catatan Pembelajaran & Praktik AI Integrator (Step 1 – Step 6)

## 1. Peta Arsitektur & Cara Kerja AI dengan PostgreSQL
AI (LLM) tidak terhubung langsung ke database PostgreSQL. Kode PHP bertindak sebagai jembatan (Gateway):
1. **PostgreSQL -> PHP (`SELECT`):** PHP menarik data aktual (`master_material`, `rab_proyek`, `purchase_orders`) dan mengubahnya menjadi JSON ringkas.
2. **PHP -> Cloud AI (`cURL POST`):** PHP menyisipkan data JSON database tersebut ke dalam `system` prompt dan teks pesanan user ke dalam `user` prompt.
3. **Cloud AI -> PHP (`Strict JSON`):** AI membalas hanya dengan JSON baku sesuai skema.
4. **PHP -> Browser -> PostgreSQL (`Human-in-the-Loop`):** Hasil ditampilkan ke layar untuk diperiksa manusia. Database baru diubah (`INSERT`/`UPDATE` dalam transaksi ACID) setelah manusia menekan tombol konfirmasi.

---

## 2. Daftar Fungsi Inti Proyek (`smart-po-pharser`)

| File | Nama Fungsi | Kegunaan Utama | Input -> Output |
| :--- | :--- | :--- | :--- |
| `php/db.php` | `getDbConnection()` | Membuka koneksi aman PDO ke PostgreSQL. | Konfigurasi DB -> Objek `PDO` |
| `php/privacy.guard.php` | `applyDataMasking($pdo, $text)` | Menyensor nama proyek/vendor rahasia sebelum keluar ke Cloud AI. | Teks asli -> Array `['masked_text', 'map', 'is_masked']` |
| `php/privacy.guard.php` | `restoreDataMasking($data, $map)` | Mengembalikan kode samaran (`[PROYEK_ALPHA]`) ke nama asli secara rekursif. | JSON tersensor + Map -> JSON nama asli |
| `php/ai.client.php` | `getAiSettings($pdo)` | Mengambil konfigurasi URL, API Key, Model, & Gaya Bahasa dari tabel `ai_settings`. | `$pdo` -> Array konfigurasi dinamis |
| `php/ai.client.php` | `callAiWithFallback(...)` | Mengirim payload ke Cloud AI, auto-fallback ke model cadangan, mencatat `ai_usage_logs` & `ai_error_logs`. | `$pdo, $modul, $messages, ...` -> JSON respons AI + info token |
| `php/extract_po.php` | `getRelevantInventory($pdo, $text)` | Menyaring item `master_material` memakai `ILIKE` berdasarkan kata kunci input agar hemat token. | Teks pesanan -> Maksimal 25 baris material relevan |
| `php/extract_po.php` | `getRelevantRab($pdo, $materials)` | Menyaring `rab_proyek` hanya untuk kode barang hasil filter inventory. | Daftar material relevan -> Data sisa pagu RAB |
| `js/app.js` | `renderOutput(result)` | Merender data proyek, tabel material, rekomendasi Agen 2, dan tombol Release PO ke HTML. | Objek JSON dari `extract_po.php` -> Update DOM |

---

## 3. Alur Eksekusi Multi-Agen (`extract_po.php`)
* **Agen 1 (`AGEN_1_AUDITOR`):** Menggunakan `temperature = 0.0` (dan model cepat `ai_model_agen1`). Bertugas mengekstrak item, mencocokkan ke `KATALOG`, mengecek `STOK_CUKUP` / `STOK_KURANG`, dan mengecek `AMAN_RAB` / `OVER_BUDGET_RAB`.
* **Data Passing Agen 1 -> Agen 2:** Seluruh objek JSON hasil audit Agen 1 (`$auditDataMasked`) di-encode dan dikirim sebagai pesan `user` kepada Agen 2.
* **Agen 2 (`AGEN_2_ADVISOR`):** Menggunakan `temperature = 0.1` (dan model besar `ai_model_agen2`). Mengevaluasi hasil teknis Agen 1, menentukan tingkat risiko (`AMAN`, `PERINGATAN`, `KRITIS`), serta menulis ringkasan keputusan sesuai `advisor_tone_instruction` di database.

---

## 4. Kurikulum & Status Progres (Step 1 – Step 6)
* **Step 1 (Pemula - Selesai):** REST API cURL, System Prompting, dan ekstraksi teks berantakan ke JSON valid.
* **Step 2 (Menengah - Selesai):** PostgreSQL Grounding (`master_material`), anti-halusinasi (`TIDAK_TERDAFTAR`), dan konversi tanggal dinamis.
* **Step 3 (Lanjutan - Selesai):** Orkestrasi Multi-Agen (Audit Stok + RAB), *Human-in-the-Loop* (`release_po.php`), dan *Auto-Fallback*.
* **Step 4 (Mahir - Selesai):** Pengaturan AI dinamis via UI (`setting.html`), *Data Masking*, *Token Monitoring*, dan optimasi hemat token (`getRelevantInventory`).
* **Step 5 (Inventory GRN - Siap Diuji Besok):** `grn.html` + `php/match_grn.php` untuk mencocokkan foto/teks Surat Jalan dengan PO berstatus `RELEASED`.
* **Step 6 (Finance AR/AP - Siap Diuji Besok):** `finance.html` + `php/finance.api.php` untuk ekstraksi faktur/PPN vs PO serta *Aging Analysis* prioritas bayar.

---

## 5. Checklist Memulai Praktik Besok Pagi
1. Pastikan file `php/extract _po.php` sudah tanpa spasi menjadi `php/extract_po.php`.
2. Pastikan *symlink* Apache aktif:
   `sudo ln -s /home/myadmin/integrator/smart-po-pharser /var/www/html/po-pharser`
3. Pastikan `index.html` memiliki blok `<div id="advisorBox">` dan tombol `<button id="btnRelease">` agar PO bisa dirilis ke PostgreSQL.
4. Jalankan pengujian **Step 5 (`grn.html`)** dengan skenario: PO `50 sak Semen Gresik` vs Surat Jalan `45 sak Semen Gresik`.
5. Lanjutkan pengujian **Step 6 (`finance.html`)** untuk *Aging Analysis* dan validasi selisih tagihan invoice.

