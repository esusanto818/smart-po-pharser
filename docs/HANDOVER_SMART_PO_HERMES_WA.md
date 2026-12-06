# Handover & Ringkasan Progres: Smart PO ERP + Hermes WhatsApp Gateway
**Tanggal:** 4 Desember 2026  
**Lokasi Proyek:** `/home/myadmin/integrator/smart-po-pharser`

---

## 1. Status Sistem Web & Database PostgreSQL (Selesai 100%)
Seluruh alur utama pengadaan, penerimaan, dan pengeluaran material proyek sudah berjalan *end-to-end* dengan transaksi ACID PostgreSQL dan antarmuka 4 halaman yang seragam (*zebra striping* + menu navigasi atas):

1. **1. Smart PO & Stock (`index.html`, `js/app.js`, `php/extract_po.php`, `php/release_po.php`)**
   - Menghitung stok bebas bersih (`stok_free = stok_gudang - COALESCE(stok_allocated, 0)`).
   - **Strict Project Guardrail:** Jika `nama_proyek` tidak disebutkan pada teks input, seluruh tombol eksekusi otomatis dikunci (`disabled`).
   - **Logika 2 Tombol & 3 Kondisi:**
     - *Semua `STOK_CUKUP`:* Tombol **Setujui & Alokasi Stok** (`ALLOCATE_STOCK` -> menambah `stok_allocated`).
     - *Semua `STOK_KURANG`:* Tombol **Release PO (Beli Vendor)** (`RELEASE_PO` -> menerbitkan PO berstatus `RELEASED`).
     - *Campuran:* Menampilkan kedua tombol sekaligus.

2. **2. Penerimaan Barang / GRN (`grn.html`, `js/grn.js`, `php/process_grn.php`)**
   - Mendukung **AI 3-Way Matching** (PO vs Surat Jalan) baik lewat teks maupun unggahan foto Surat Jalan (Vision AI).
   - **Anti-Duplikat Surat Jalan:** Memblokir otomatis nomor `no_surat_jalan` yang sudah pernah tercatat (`DUPLICATE_SJ`) baik saat audit maupun melalui *unique index* PostgreSQL.
   - Mendukung penerimaan bertahap (`PARTIAL_RECEIVED`) hingga lunas (`COMPLETED`) serta menolak `OVER_DELIVERY`.

3. **3. Pengeluaran Barang Proyek (`issue.html`, `js/issue.js`, `php/process_issue.php`)**
   - Memvalidasi pengeluaran fisik barang ke lapangan terhadap kuota `stok_allocated`.
   - Mencatat dokumen `ISS-YYYYMMDD-XXXX` ke `material_issues` dan memotong `stok_allocated` serta `stok_gudang` fisik secara bersamaan.

4. **4. Pengaturan AI (`setting.html`, `php/ai.client.php`)**
   - Konfigurasi model utama dan *fallback* secara dinamis melalui database PostgreSQL.

---

## 2. Status Integrasi WhatsApp (Hermes Agent) & Akar Masalah Lambat
- **File Bridge CLI:** `/home/myadmin/integrator/smart-po-pharser/php/wa_bridge.php` (sub-perintah aktif: `status`, `audit`, `confirm_allocate`, `confirm_po`, `open_po`, `audit_grn`, `confirm_grn`).
- **Skill Hermes:** `~/.hermes/skills/smart-po-erp/SKILL.md`
- **Konfigurasi Whitelist (`~/.hermes/.env`):**
  - `WHATSAPP_MODE=allowlist`
  - `WHATSAPP_ALLOWED_USERS=6281231788177,628175299298,62818518225,628563150010,6283857082289`
- **Akar Masalah Respons Lambat (> 1 Menit):**
  1. Log `journalctl` menunjukkan `WARNING hermes_cli.kanban_db: system memory pressure is elevated; limiting to at most 1 new worker this tick` (RAM laptop 6 GB padat saat browser + VSCodium + PostgreSQL + Hermes berjalan bersamaan).
  2. Model default Hermes masih memakai model gratis ber-reasoning panjang (`upstage/solar-mini4:free`) yang lambat dan sering terkena antrean API.

---

## 3. Rencana Kerja Lanjutan Besok
1. **Percepat Respons Hermes WhatsApp (< 5 Detik):**
   - Cek key provider cepat di `~/.hermes/.env` (`grep -iE "KEY|TOKEN|PROVIDER" ~/.hermes/.env`), lalu ganti model default di `~/.hermes/config.yaml` ke model non-reasoning cepat (misal Groq `llama-3.3-70b-versatile` atau OpenRouter `google/gemini-2.0-flash-001`).
   - Pastikan perintah `wa_bridge.php` masuk daftar *auto-approve* agar tidak tertahan prompt `/approve` di WhatsApp.
2. **Uji Coba Lanjutan via WhatsApp:**
   - Tes kirim pesan dari nomor tim di daftar `WHATSAPP_ALLOWED_USERS` (`Cek stok gudang`).
   - Tes alur **GRN (`open_po` -> `audit_grn` -> `confirm_grn`)** dari chat WhatsApp (teks dan foto Surat Jalan).
3. **Ekspansi Step 6 (`issue`) ke `wa_bridge.php`:**
   - Tambahkan sub-perintah `audit_issue` dan `confirm_issue` ke `php/wa_bridge.php` serta `SKILL.md` agar mandor lapangan bisa melaporkan pengeluaran barang proyek langsung via WhatsApp.
