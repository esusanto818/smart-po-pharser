# Rangkuman Pengembangan & Rencana Uji E2E — Smart PO & Stock Checker (`smart-po-pharser`)

**Tanggal:** 10 Desember 2026  
**Status Proyek:** Siap Uji End-to-End (E2E) dari Nol  

---

## 1. Arsitektur & Aturan Bisnis yang Diterapkan

### A. Modul Smart PO & Stock Checker (`index.html`)
1. **Aturan B — Hard Reservation + Backorder & Netting Future PO:**
   - Setiap permintaan alokasi material proyek langsung dikunci penuh (*hard reservation*) ke proyek peminta agar kuota tidak direbut oleh proyek lain, meskipun stok fisik gudang kurang (*Hutang PO / Backorder*).
   - **Rumus Ketersediaan & Kekurangan PO:**
     - `Stok Free` = $\max(0,\ \text{Stok Fisik} - \text{Total Alokasi Aktif})$
     - `Hutang PO` = $\max(0,\ \text{Total Alokasi Aktif} - \text{Stok Fisik})$
     - `Future PO Bebas` = $\max(0,\ \text{Total Sisa PO Aktif} - \text{Hutang PO})$ *(hanya kelebihan PO/buffer yang belum terikat hutang alokasi sebelumnya)*
     - `Kurang (Buka PO)` = $\max(0,\ \text{Qty Diminta} - (\text{Stok Free} + \text{Future PO Bebas}))$
   - **Pembedaan Niat Permintaan:**
     - **Tambah Alokasi** (kata kunci `tambah` / `tambahan`): dianggap kebutuhan baru di atas PO/alokasi lama.
     - **Total Kebutuhan Proyek** (tanpa kata `tambah`): memperhitungkan PO aktif milik proyek yang sama.

2. **Buka PO Sesuai Kekurangan (Editable Buffer):**
   - Tombol **Buka PO** mem-prefill kuantitas tepat sebesar selisih kekurangan (`Kurang (Buka PO)`), namun kolom `Qty Pesan PO` pada modal tetap dapat diedit apabila pengguna ingin menambah cadangan (*buffer*) yang otomatis menjadi `Future PO Bebas` bagi proyek lain.
   - Status awal PO baru dari **Buka PO** adalah `OPEN` (menunggu penerimaan pada modul **2. Penerimaan / GRN**).

3. **Pemisahan Konteks UI Alokasi vs Pengiriman/PO:**
   - Pada mode **Alokasi**, kartu *Tanggal Kirim* dan *Vendor* disembunyikan serta diganti menjadi **Tanggal Alokasi** dan **Jenis Transaksi: Alokasi / Reservasi Stok Gudang**.

4. **Live Monitor Stok & View Semua Alokasi Proyek:**
   - Tabel **Master Material & Stok Gudang** menampilkan kolom: `Kode`, `Material`, `Stok Fisik`, `Alokasi`, `Hutang PO`, `Future PO`, dan `Stok Free`.
   - Tabel **Riwayat Alokasi Stok Gudang** dilengkapi filter proyek, tombol **Edit** (dengan validasi batas min `Sudah Di-issue` dan max `Stok Free`), tombol **Batal**, serta 3 status badge:
     - **`AKTIF`**: `Sudah Di-issue = 0`
     - **`SEBAGIAN`**: `0 < Sudah Di-issue < Qty Alokasi`
     - **`SELESAI`**: `Sisa = 0` (`Sudah Di-issue == Qty Alokasi`)

---

### B. Konfigurasi Cloud AI & Script Reset Data (`setting.html` & `php/reset_data.php`)
1. **Cloud AI Tanpa Ollama Lokal (Hemat RAM 6 GB):**
   - Menggunakan **Groq Cloud API** (`https://api.groq.com/openai/v1`) dengan model utama `llama-3.3-70b-versatile` dan model cadangan `llama-3.1-8b-instant`.
   - Dilengkapi **Mode Lokal (Fast Parser)** berbasis PHP deterministik sebagai cadangan otomatis saat koneksi jaringan terputus.
2. **Script Reset Transaksi Otomatis:**
   - Perintah terminal:
     ```bash
     php php/reset_data.php --yes
     ```
   - Membuat backup otomatis via `pg_dump` ke folder `tmp_bak/` sebelum mengosongkan tabel transaksi (`stock_allocations`, `purchase_orders`, `goods_receipts`, `material_issues`, `warehouse_receipts`, `warehouse_transfers`, `finance_payments`, `wa_pending_approvals`), sambil mempertahankan seluruh data *Master Material*, *Master Gudang*, dan *Pengaturan AI*.

---

### C. Modul Pengeluaran Barang Proyek (`issue.html`)
1. **Alur Satu Pintu (Bahasa Sehari-hari / Natural Language):**
   - Tombol terpisah *Cek Sisa Material* telah dihapus dan digabung ke satu tombol utama **Validasi Permintaan**.
   - Mendukung 4 pola perintah bahasa sehari-hari:
     - **Cek Sisa (Read-Only):** `"cek sisa material proyek merr"`
     - **Issue Semua Sisa (100%):** `"kirim semua sisa material proyek merr penerima mandor A"`
     - **Issue Persentase:** `"kirim material proyek merr 50% untuk mandor A"`
     - **Issue Item Spesifik:** `"proyek merr ambil 10 sak semen 40kg oleh mandor A"`
   - Guardrail fisik tetap memblokir pengeluaran barang apabila `Qty Keluar > Stok Fisik` (item berstatus *Hutang PO* menunggu barang masuk via GRN).

---

## 2. Langkah Lanjutan Setelah Break (Checklist Uji E2E)

### Langkah 0 — Penyelarasan Label Judul (Jika Belum Dijalankan di Claude Code)
```text
Perbarui label judul pada halaman issue.html dan index.html:
1. Di issue.html, ubah judul section "1. Input Permintaan / Cek Sisa (Bahasa Manusia)" menjadi "1. Input Permintaan / Cek Sisa (Bahasa Sehari-hari / Natural Language)".
2. Di index.html, ubah judul section "1. Input Permintaan Material" menjadi "1. Input Permintaan Material (Bahasa Sehari-hari / Natural Language)".
```

### Langkah 1 — Reset Database ke Titik Nol
```bash
php php/reset_data.php --yes
```

### Langkah 2 — Uji Alokasi & Buka PO (`http://127.0.0.1/po-pharser/index.html`)
- Tekan `Ctrl + Shift + R` di browser.
- Masukkan perintah:
  `alokasi untuk proyek merr semen 40 kg 20 sak, besi beton polos 8mm 20 btg, pasir lumajang 10 rit`
- **Verifikasi:**
  - Semen (`20 sak`) & Besi (`20 btg`) berstatus `STOK AMAN`.
  - Pasir Lumajang (`10 rit` vs `Stok Free 2 rit`) dikunci alokasinya `10 rit` (`Hutang PO = 8 rit`) dan diarahkan ke **Buka PO (`8 rit`)**.
  - Klik **Simpan Alokasi Proyek** dan **Buka PO**.
- *(Opsional Uji Isolasi Proyek)*: Ketik `alokasi proyek A untuk pasir lumajang 5 rit` dan pastikan **Proyek A** membuka PO baru sebesar `5 rit` penuh tanpa memotong PO milik Merr.

### Langkah 3 — Uji Penerimaan Barang GRN (`http://127.0.0.1/po-pharser/grn.html`)
- Terima PO milik **Proyek Merr** (`8 rit` Pasir Lumajang).
- Verifikasi di Live Monitor `index.html`: `Stok Fisik` Pasir naik menjadi `10.00 rit`, sedangkan `Hutang PO` dan `Future PO` kembali menjadi `0.00`.

### Langkah 4 — Uji Cek Sisa & Issue Bahasa Sehari-hari (`http://127.0.0.1/po-pharser/issue.html`)
1. **Cek Sisa:** `"cek sisa material proyek merr"` → Pastikan daftar Semen (`20 sak`), Besi (`20 btg`), dan Pasir (`10 rit`) tampil tanpa status `BLOCKED`.
2. **Issue 50%:** `"kirim material proyek merr 50% untuk mandor A"` → Pastikan terisi `10 sak`, `10 btg`, `5 rit`, simpan, lalu verifikasi status alokasi di `index.html` berubah menjadi **`SEBAGIAN`**.
3. **Issue Semua Sisa:** `"kirim semua sisa material proyek merr penerima mandor A"` → Pastikan sisa `10 sak`, `10 btg`, `5 rit` terisi otomatis, simpan, lalu verifikasi `Sisa = 0` dan status berubah menjadi **`SELESAI`**.
