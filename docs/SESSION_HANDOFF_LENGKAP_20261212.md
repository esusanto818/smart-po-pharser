# Dokumentasi & Session Handoff Lengkap — Smart PO Parser
**Tanggal:** 12 Desember 2026  
**Lokasi Proyek:** `~/integrator/smart-po-pharser` (URL: `http://127.0.0`)  
**Database:** PostgreSQL (`ai_integrator_test`)

---

## 1. Alur Bisnis End-to-End Terpadu
```text
[1. Smart PO] (index.html)
   ├── Audit AI + Rekomendasi Harga Terakhir Vendor (OPEN/RELEASED/COMPLETED)
   ├── Validasi Batas Maksimal Harga = Harga Termahal Historis + Ambang Batas %
   ├── Multi-PO Wizard (1 Jendela per Vendor + Ringkasan Peta Langkah)
   ├── Gabung PO OPEN (Vendor & Proyek Sama) + Release PO (OPEN -> RELEASED)
   └── Print PO (Watermark ORIGINAL cetakan ke-1, COPY (2), COPY (3), dst.)
         │
         ▼
[2. Penerimaan GRN] (grn.html)
   ├── Auto-Deteksi No. PO dari Teks / Foto OCR Surat Jalan
   ├── Normal Match -> Simpan Dokumen GRN (Menunggu Putaway WHR)
   └── Over-Delivery -> 2 Opsi:
         ├── 1. Terima Sesuai Sisa PO & Auto-Retur Kelebihan (RTR-... otomatis)
         └── 2. Tolak Seluruh Surat Jalan
         │
         ▼
[3. Warehouse Putaway] (warehouse.html#putaway)
   └── Terima fisik ke gudang (WH-UTAMA) -> Status WHR: PENDING_QC
         │
         ▼
[4. QC Inspection] (qc.html)
   ├── Qty Bagus (Lolos QC)  ──► [5A. Issue Proyek] (issue.html)
   └── Qty Jelek (Reject QC) ──► [5B. Retur Vendor] (retur.html)
                                       ├── Status 1: SIAP_KIRIM (Print SJ Retur)
                                       ├── Status 2: TUNGGU_PENGGANTI (Kirim ke Vendor)
                                       └── Status 3 (Selesai):
                                             ├── SELESAI_DIGANTI (Stok WHR & Master +)
                                             └── SELESAI_POTONG_NOTA (Tagihan PO Finance -)
```

---

## 2. Daftar File & Perubahan Teknis

### A. Frontend (HTML & JavaScript)
* **`index.html` & `js/po_multivendor_ext.js`**:
  * Input harga satuan editable pada modal PO dengan batas maksimal (`harga termahal + pct%`).
  * Jendela Wizard Multi-PO terpisah (1 vendor per layar) + panel ringkasan seluruh PO.
  * Kolom **Aksi** pada tabel Riwayat PO: tombol **Release**, **Gabung (N PO)**, dan **Print (Original / Copy N)**.
* **`grn.html` & `js/grn.js`**:
  * Auto-deteksi nomor PO dari teks maupun hasil OCR foto Surat Jalan.
  * Tombol konfirmasi diubah menjadi **Terima Dokumen GRN** (notifikasi: *Dokumen GRN Tersimpan (Menunggu Putaway WHR)*).
  * Kotak aksi **Over-Delivery**: **1. Terima Sesuai Sisa PO & Auto-Retur Kelebihan** dan **2. Tolak Seluruh Surat Jalan**.
* **`qc.html` & `js/qc.js`**:
  * Form pemeriksaan fisik dokumen `WHR` (input `Qty Bagus`, `Qty Jelek`, dan `textarea` alasan reject).
* **`retur.html` & `js/retur.js`**:
  * Sumber retur berbasis **Dokumen WHR** & **No. Surat Jalan Vendor** (combo input + datalist).
  * Tabel **2. Riwayat Dokumen Retur Vendor** lengkap dengan tombol siklus status (`Kirim ke Vendor` -> `Pengganti Diterima` / `Selesai (Potong Nota)`).
  * Tabel **3. Log Jejak Aktivitas & Perubahan Status Retur**.
* **`js/sidebar.js` & seluruh `*.html`**:
  * Submenu di bawah `3. Warehouse (WHR)`: `Stok & Riwayat`, `Putaway (WHR)`, `Master Gudang`, `Transfer Gudang`, `QC Inspection`, `Issue`, `Retur`.
  * Pengaman navigasi agar klik ke halaman `.html` terpisah tidak dicegat *hash-router* `warehouse.js`.

### B. Backend PHP
* **`php/vendor_recommendation.php`**: Perhitungan `highest_price`, `max_allowed_price`, dan config `multi_vendor_threshold_pct`.
* **`php/release_po.php`**: Mendukung `RELEASE_PO`, `RELEASE_PO_STATUS` (`OPEN` -> `RELEASED`), dan `MERGE_OPEN_POS` (penggabungan PO `OPEN` vendor & proyek sama).
* **`php/print_po.php` & `php/print_retur.php`**: Cetak dokumen resmi dengan counter `print_count` dan watermark diagonal `ORIGINAL` / `COPY (N)` + tombol **Cetak** & **Tutup**.
* **`php/process_grn.php`**: Auto-resolve `no_po` dari OCR jika dropdown belum dipilih + aksi `confirm_partial_retur` untuk memecah Over-Delivery menjadi GRN sah + Auto-Retur.
* **`php/process_qc.php`**: Simpan hasil inspeksi QC (`qc_inspections` & `qc_inspection_items`) dan update `warehouse_receipts.qc_status`.
* **`php/process_retur.php`**: Simpan retur (`create`), update siklus status (`update_status`), auto-tambah stok saat `SELESAI_DIGANTI`, auto-potong `purchase_orders.total_nilai` saat `SELESAI_POTONG_NOTA`, serta backfill & pencatatan `vendor_return_logs`.

---

## 3. Skema Tabel & Kolom Tambahan di PostgreSQL (`ai_integrator_test`)
* **`purchase_orders`**: Tambahan kolom `print_count INTEGER DEFAULT 0`.
* **`warehouse_receipts`**: Tambahan kolom `qc_status VARCHAR(30) DEFAULT 'PENDING_QC'`.
* **`qc_inspections` & `qc_inspection_items`**: Menyimpan header inspeksi (`no_qc`, `wh_receipt_id`, `inspector`) dan rincian (`qty_good`, `qty_reject`, `alasan_reject`).
* **`vendor_returns`**: Header retur (`no_retur`, `wh_receipt_id`, `no_wh_receive`, `warehouse_id`, `no_po`, `no_surat_jalan`, `nama_vendor`, `jenis_retur` [`OVER_DELIVERY` | `REJECT_QC`], `potong_stok`, `status_retur` [`SIAP_KIRIM` | `TUNGGU_PENGGANTI` | `SELESAI_DIGANTI` | `SELESAI_POTONG_NOTA`], `nilai_retur`, `print_count`).
* **`vendor_return_items`**: Rincian item diretur (`kode_barang`, `nama_barang`, `qty_retur`, `satuan`, `alasan_detail`).
* **`vendor_return_logs`**: Jejak audit kronologis setiap perubahan status retur (`retur_id`, `no_retur`, `aksi`, `keterangan`, `created_at`).

---

## 4. Panduan Perintah CLI Jembatan WhatsApp (Hermes Agent)
* **Audit & Buat PO:**
  * `php php/wa_bridge.php audit "butuh untuk proyek merr semen 40 kg 200 sak"`
  * `php php/wa_bridge.php confirm_po`
* **Gabung & Release PO via WA:**
  * `php php/wa_bridge.php merge_po "PO-20261212-96DA"`
  * `php php/wa_bridge.php release_po "PO-20261212-96DA"`
* **Terima Surat Jalan GRN (+ Auto-Retur Over-Delivery):**
  * `php php/wa_submit_sj.php "<no_hp>" "<path_foto>" "<no_sj>" "<no_po>" "<nama_barang>" "<qty>"`
* **QC Inspection via WA:**
  * `php php/wa_submit_retur.php qc "<no_hp>" "<no_whr>" "<qty_bagus>" "<qty_jelek>" "<alasan>"`
* **Buat & Update Status Retur via WA:**
  * `php php/wa_submit_retur.php create "<no_hp>" "<no_whr_atau_sj>" "<REJECT_QC|OVER_DELIVERY>" "<kode_barang>" "<qty>" "<alasan>"`
  * `php php/wa_submit_retur.php status "<no_hp>" "<no_retur>" "<TUNGGU_PENGGANTI|SELESAI_DIGANTI|SELESAI_POTONG_NOTA>"`

---

## 5. File Uji Coba & Daftar Tugas Sesi Berikutnya
* **File Uji Surat Jalan:** `~/integrator/smart-po-pharser/surat_jalan_test.zip` (berisi 4 gambar JPG siap OCR di folder `tmp_sj_test/`).
* **Daftar Rencana Sesi Berikutnya:**
  1. Memperbarui instruksi / skill prompt Hermes Agent agar bot WhatsApp otomatis memanggil perintah `release_po`, `merge_po`, dan `wa_submit_retur.php` dari chat natural language.
  2. Menampilkan badge / catatan **Potong Nota Retur** secara eksplisit pada rincian tagihan PO di halaman `4. Finance` (`finance.html`).
  3. Menghapus folder sementara (`tmp_sj_test/`, `surat_jalan_test.zip`, `tmp_bak/`) setelah seluruh pengujian dinyatakan selesai.

---

## 6. Detail Lengkap Sinkronisasi Pintu Masuk WhatsApp (Hermes Agent)
1. **Perilaku Over-Delivery Identik Desktop (Human-in-the-Loop):**
   - File: `php/wa_submit_sj.php` & `php/wa_bridge.php` (`cmd = over_delivery_choice`).
   - Saat foto/teks Surat Jalan di WhatsApp memiliki `qty > sisa_po`, transaksi tidak ditolak mentah dan tidak langsung dieksekusi; sistem menyimpannya ke `/tmp/hermes_over_delivery_<phone>.json` dan meminta user membalas **`1`** (*Terima Sesuai Sisa PO & Auto-Retur Kelebihan*) atau **`2`** (*Tolak Seluruh Surat Jalan*).
2. **Skrip CLI WhatsApp QC & Retur (`php/wa_submit_retur.php`):**
   - `qc`: `php php/wa_submit_retur.php qc "<phone>" "<no_whr>" "<qty_bagus>" "<qty_jelek>" "<alasan>"`
   - `create`: `php php/wa_submit_retur.php create "<phone>" "<no_whr_atau_sj>" "<REJECT_QC|OVER_DELIVERY>" "<kode_barang>" "<qty>" "<alasan>"`
   - `status`: `php php/wa_submit_retur.php status "<phone>" "<no_retur>" "<TUNGGU_PENGGANTI|SELESAI_DIGANTI|SELESAI_POTONG_NOTA>"`
3. **Perintah Tambahan di `php/wa_bridge.php`:**
   - `release_po "<NO_PO>"` (ubah `OPEN` -> `RELEASED`) & `merge_po "<NO_PO>"` (gabung PO `OPEN` vendor & proyek sama).
4. **Skill Router Hermes (`/home/myadmin/.hermes/skills/rab-smartpo-ops/SKILL.md`):**
   - Sudah diperbarui untuk mengenali seluruh alur `PO -> Release/Merge -> GRN/RN (+ 2 Opsi Over-Delivery) -> WHR -> QC -> Issue -> Retur` dan menjaga aturan format WhatsApp bebas tabel Markdown.
5. **Catatan Pengecekan Sesi Berikutnya (WhatsApp & Finance):**
   - Pastikan service Hermes Bridge (`systemctl --user status hermes*` atau proses node `scripts/whatsapp-bridge/bridge.js`) sudah me-reload `SKILL.md` terbaru saat pengujian chat WA langsung dari HP.
   - Tambahkan tampilan badge/rincian **Potong Nota Retur** pada kartu tagihan PO di `finance.html`.
   - Bersihkan folder sementara (`tmp_sj_test/`, `surat_jalan_test.zip`, `tmp_bak/`) setelah seluruh pengujian dinyatakan selesai.
