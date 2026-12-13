# 📘 MASTER SOP OPERASIONAL & ARSITEKTUR LOGIKA SISTEM (END-TO-END)
**Aplikasi:** Smart PO Parser & AI Integrator (Pengadaan, Gudang, QC, Retur, Keuangan & WhatsApp Gateway)  
**Database:** PostgreSQL (`ai_integrator_test`) | **AI Agent:** Hermes Gateway (WhatsApp & Desktop)

---

## BAGIAN I: ARSITEKTUR RELASI DATA ANTAR-MODUL

Sistem bekerja dengan prinsip **Cascading Validation (Validasi Berantai)**. Keluaran valid dari satu modul menjadi **Dokumen Induk (Data Awal)** atau **Batas Kontrol (Data Pembanding)** bagi modul berikutnya:

```text
[TAHAP 0: SETUP MASTER]
  ├── Master Material (Kode & Nama Otomatis: MAT-xxx - Nama)
  ├── RAB Proyek (Data Pembanding Plafon Harga & Volume)
  ├── Master Gudang (Lokasi Fisik Penyimpanan)
  └── Manajemen User & Matriks Approval (Hak Akses & Jenjang ACC)
          │
          ▼
[MODUL 1: SMART PO & ALOKASI] (index.html / WA)
  ├── Cek Stock Free = Stok Fisik Gudang - Total Sisa Alokasi Aktif
  ├── JIKA Stock Free >= Qty ──► Simpan Alokasi Proyek (Kuota Maksimal Proyek)
  └── JIKA Stock Free < Qty  ──► Buat PO (OPEN -> Gabung PO -> RELEASED)
          │                                         │
          │ (Data Pembanding Qty & Harga)           │ (Data Pembanding Sisa Kuota)
          ▼                                         │
[MODUL 2: PENERIMAAN / GRN] (grn.html / Foto SJ WA) │
  ├── JIKA Qty SJ <= Sisa PO ──► Terbit GRN (PO: PARTIAL / COMPLETED)
  └── JIKA Qty SJ > Sisa PO  ──► Over-Delivery: Opsi 1 (Terima Sisa + Auto-Retur) / Opsi 2 (Tolak)
          │                                         │
          │ (Data Awal Area Karantina)              │
          ▼                                         │
[MODUL 3A: PUTAWAY WHR & TRANSFER GUDANG]           │
  ├── Putaway: GRN ──► Terbit WHR (Gudang Tujuan)   │
  └── Transfer: Mutasi Stok Antar-Gudang            │
          │                                         │
          ▼                                         │
[MODUL 3B: QC INSPECTION] (qc.html / WA)            │
  ├── Qty Bagus ──► Masuk Stok Gudang Siap Pakai ───┤
  └── Qty Jelek ──► Ditahan (Data Awal Retur) ──┐   │
                                                │   ▼
[MODUL 5: RETUR VENDOR] (retur.html / WA) ◄─────┘ [MODUL 4: ISSUE MATERIAL] (issue.html / WA)
  ├── SIAP_KIRIM -> TUNGGU_PENGGANTI (Warning)      ├── Validasi: Qty <= Sisa Alokasi & Stok Fisik
  ├── SELESAI_DIGANTI (Ganti Fisik Barang)          ├── Approval SPV Level 1 (WA / Desktop)
  └── SELESAI_POTONG_NOTA ──┐                       └── Potong Stok & Catat Kartu Monitoring
                            │
                            ▼
[MODUL 6: FINANCE & APPROVAL BERJENJANG] (finance.html / Desktop)
  ├── Hitung Tagihan Bersih = Total PO - Sudah Bayar - Total Retur (SELESAI_POTONG_NOTA)
  └── Approval Berjenjang: Level 1 (SUPERVISOR) -> Level 2 (DIREKTUR) -> LUNAS
```

---

## BAGIAN II: TAHAP 0 — PERSIAPAN AWAL & PENGATURAN OTORITAS

### 1. Manajemen User Terpadu (`users.html`)
Semua user WhatsApp dan Login Desktop dikelola di satu halaman **`Manajemen User`**:
* **`REQUESTER` (Mandor / Admin Lapangan / Purchasing):** Mengajukan kebutuhan proyek, draf PO, penerimaan GRN/SJ, pengajuan Issue, QC, dan Retur. *Tidak memiliki akses tombol ACC.*
* **`SUPERVISOR` (Manajer Operasional — Level 1):** Memverifikasi dan menyetujui transaksi tingkat pertama (`PENDING_L1`).
* **`DIREKTUR` (Pimpinan — Level 2):** Memverifikasi transaksi bernilai besar (`PENDING_L2`) **hanya setelah lulus persetujuan Level 1**.

### 2. Matriks Aturan Approval Berjenjang (`wa_approval_rules` di `users.html`)
Admin menentukan jumlah level persetujuan per tipe transaksi (`ALOKASI`, `PO`, `GRN`, `ISSUE`, `FINANCE`) beserta batas nominal (`min_amount_for_l2`) yang otomatis mewajibkan persetujuan Direktur.

### 3. Pengaturan AI & Privacy Guard (`setting.html`)
* Mengatur API Provider AI (Groq / NVIDIA / Fallback Lokal) dan aturan penyamaran data sensitif (*Privacy Guard*).

---

## BAGIAN III: PROSEDUR OPERASIONAL MODUL 1 SAMPAI 4

### MODUL 1: Smart PO, Audit RAB & Alokasi Stok (`index.html` | `wa_bridge.php`)
* **Tujuan:** Memenuhi kebutuhan proyek dengan memprioritaskan stok bebas gudang sebelum membeli baru ke vendor.
* **Langkah Input:**
  * **Via WA:** Kirim pesan alami: `"butuh untuk proyek merr semen gresik pcc 40kg 100 sak"`
  * **Via Web:** Ketik kebutuhan pada kolom *Smart Input AI* di halaman `1. Smart PO & Stock` -> klik **Audit & Proses**.
* **Efek & Percabangan Logika:**
  1. **Jika `Stock Free >= Qty Permintaan`:** Sistem tidak membuat PO baru, melainkan menawarkan **Alokasi Stok**. Setelah dikonfirmasi (`"ya alokasikan"` atau klik *Simpan Alokasi*), kuota masuk ke `stock_allocations` dan muncul sebagai **Alokasi Awal** (atau **Tambah Alokasi**) pada **Kartu Monitoring Alokasi & Issue per Proyek**.
  2. **Jika `Stock Free < Qty Permintaan`:** Sistem merekomendasikan vendor terbaik dan membuat PO berstatus **`DRAF (BELUM RILIS)` / `OPEN`**.
     * **Gabung PO (Opsional):** Jika ada >= 2 PO `OPEN` untuk vendor & proyek yang sama, gabungkan dengan `"gabung po PO-20261213-XXXX"` atau tombol **Gabung PO**.
     * **Release PO (Wajib):** Ubah status menjadi **`MENUNGGU KIRIM` / `RELEASED`** lewat `"release po PO-20261213-XXXX"` atau tombol **Release PO** agar PO terbuka di modul GRN.
  3. **Warning RAB:** Jika harga satuan vendor > harga RAB proyek, sistem memberi peringatan *Over-Budget*.
* **Cara Koreksi jika Salah Input:**
  * PO `OPEN`: Edit qty langsung di modal PO sebelum dirilis.
  * Kurang Alokasi: Ajukan permintaan kebutuhan baru untuk proyek & material sama (otomatis tercatat sebagai *Tambah Alokasi*).

### MODUL 2: Penerimaan Barang / GRN (`grn.html` | `process_grn.php` | `wa_submit_sj.php`)
* **Tujuan:** Mencatat kedatangan fisik barang dari vendor dan mencocokkannya dengan PO `RELEASED` / `PARTIAL`.
* **Langkah Input:**
  * **Via WA:** Kirim **foto Surat Jalan** langsung ke WhatsApp Hermes (OCR otomatis membaca nomor SJ, vendor, item, dan qty).
  * **Via Web:** Buka `2. Penerimaan (GRN)`, pilih PO aktif, isi No. SJ & qty diterima, lalu simpan.
* **Efek & Percabangan Logika:**
  1. **Normal Match (`Qty SJ <= Sisa PO`):** Terbit dokumen GRN. Status PO otomatis berubah menjadi **`TERIMA SEBAGIAN` (`PARTIAL`)** jika masih ada sisa kirim, atau **`SELESAI 100%` (`COMPLETED`)** jika lunas kirim.
  2. **Over-Delivery (`Qty SJ > Sisa PO`):** Sistem menahan GRN dan memberi 2 pilihan:
     * **Balas `1`:** Terima maksimal sebesar `Sisa PO` (PO menjadi `COMPLETED`) **DAN otomatis menerbitkan dokumen Retur (`RTR-...`)** untuk selisih kelebihannya.
     * **Balas `2`:** Tolak seluruh Surat Jalan (tidak ada data tersimpan).
  3. **Duplikat SJ:** Ditolak otomatis (`DUPLIKAT`) jika nomor SJ sudah pernah diproses.

### MODUL 3: Putaway (WHR), Transfer Gudang & QC Inspection (`warehouse.html` & `qc.html`)
* **Tahap 3A — Putaway (GRN -> WHR):**
  * Buka `3. Warehouse (WHR) -> Putaway (WHR)`, pilih dokumen GRN masuk dan tentukan lokasi gudang (`master_warehouses`), lalu simpan untuk menerbitkan nomor **`WHR-...`**.
* **Tahap 3B — Transfer Antar-Gudang (Opsional):**
  * Buka tab **Transfer Gudang**, pilih gudang asal, gudang tujuan, material, dan qty transfer. Memindahkan saldo `warehouse_stocks` antar-lokasi tanpa mengubah kuota alokasi proyek.
* **Tahap 3C — QC Inspection (Pemeriksaan Kualitas):**
  * **Via WA:** `"qc WHR-20261213-XXXX bagus 95 jelek 5 alasan sak semen robek"`
  * **Via Web:** Buka `QC Inspection`, pilih nomor `WHR-...`, isi `Qty Bagus` dan `Qty Jelek`.
  * **Efek:** Hanya `Qty Bagus` yang masuk ke `warehouse_stocks` (Stok Siap Pakai). `Qty Jelek` ditahan sebagai **Data Awal Retur Vendor (`REJECT_QC`)**.

### MODUL 4: Pengeluaran Barang ke Proyek / Issue (`issue.html` | `wa_submit_issue.php`)
* **Tujuan:** Mengeluarkan material dari gudang ke tim lapangan proyek berdasarkan kuota alokasi proyek.
* **Langkah Input:**
  * **Via WA:** `"issue proyek merr semen gresik pcc 40kg 40 sak penerima pak budi"`
  * **Via Web:** Buka `3. Warehouse (WHR) -> Issue`, pilih Proyek, Material, Qty Keluar, dan Penerima.
* **Validasi Ketat (2 Lapis) & Efek:**
  1. Sistem membandingkan `Qty Keluar <= Sisa Alokasi Proyek` DAN `Qty Keluar <= Stok Fisik Gudang`. Jika belum dialokasikan atau sisa kurang, **otomatis ditolak (`DITOLAK_ALOKASI`)**.
  2. Jika valid, terbentuk draf `DRAF-XXXX` (`PENDING_L1`) dan notifikasi dikirim ke WhatsApp Supervisor.
  3. Setelah **Supervisor (Level 1)** menyetujui via WA (balas `1`) atau via Desktop (`Verifikasi Masuk -> Setuju`), stok fisik gudang berkurang dan **Kartu Monitoring Alokasi per Proyek** langsung mencatat baris mutasi `Issue Keluar (-Qty)` beserta sisa kuota terbaru.

---

## BAGIAN IV: PROSEDUR OPERASIONAL MODUL 5 & 6

### MODUL 5: Retur Vendor & Penyelesaian Tagihan (`retur.html` | `process_retur.php` | `wa_submit_retur.php`)
* **Tujuan:** Menangani barang cacat/rusak hasil QC (`REJECT_QC`) atau kelebihan kirim dari Surat Jalan (`OVER_DELIVERY`).
* **Langkah Input:**
  * **Via WA:** `"buat retur WHR-20261213-XXXX reject qc MAT-001 qty 5 alasan sak semen robek"`
  * **Via Web:** Buka `3. Warehouse (WHR) -> Retur`, pilih referensi dokumen (`WHR-...` atau `SJ-...`), item barang, qty retur, dan alasan detail, lalu simpan.
* **Siklus Status Retur & Efek ke Modul Finance:**
  1. **`SIAP_KIRIM`:** Dokumen retur siap dicetak (`php/print_retur.php`) sebagai bukti serah terima barang kembali ke ekspedisi vendor.
  2. **`TUNGGU_PENGGANTI`:** Barang retur sudah dibawa vendor; sistem otomatis menampilkan **Warning kuning `Retur Berjalan`** pada baris PO di halaman `4. Finance` agar bagian keuangan menahan pelunasan penuh.
  3. **Penyelesaian Akhir (Pilih Salah Satu):**
     * **`SELESAI_DIGANTI`:** Vendor mengirim barang fisik baru sebagai pengganti -> stok gudang bertambah kembali, **nilai tagihan PO di Finance tetap (tidak dipotong)**.
     * **`SELESAI_POTONG_NOTA`:** Vendor menerbitkan Nota Kredit / memotong faktur tagihan -> **Efek otomatis ke Modul Finance:** Sistem menghitung `Nilai Potong Nota = Qty Retur x Harga Satuan PO` dan **otomatis memotong Sisa Tagihan PO** di `finance.html`.

### MODUL 6: Pembayaran Finance & Approval Berjenjang (`finance.html` | `finance.api.php` | `desktop_approval.php`)
* **Tujuan:** Mencatat pembayaran ke vendor berdasarkan tagihan bersih (setelah potongan nota retur) dengan pengawasan approval berjenjang.
* **Rumus Tagihan Bersih:**
  $$\text{Sisa Tagihan Bersih} = \text{Total Nilai PO} - \text{Sudah Dibayar} - \text{Total Retur (SELESAI\_POTONG\_NOTA)}$$
* **Langkah Input & Alur Persetujuan:**
  1. Buka menu `4. Finance`, periksa tabel **Daftar PO (Sisa Tagihan)** (jika ada retur `SELESAI_POTONG_NOTA`, otomatis tampil **Badge Hijau `Potong Nota Retur: -Rp ...`**).
  2. Klik tombol **`Bayar`** pada baris PO (nominal bersih otomatis terisi), pilih metode transfer/tunai, lalu simpan. Sistem membuat antrean `DRAF-XXXX` (`PENDING_L1`).
  3. **Approval Level 1 (`SUPERVISOR`):** Manajer Operasional menyetujui via WhatsApp (balas `1`) atau via Desktop (`Verifikasi Masuk` -> `Setuju`). Jika nominal pembayaran melebihi batas pada `wa_approval_rules`, status naik menjadi `PENDING_L2`.
  4. **Approval Level 2 (`DIREKTUR`):** Direktur login ke Desktop (atau via WA), membuka **`Verifikasi Masuk`** (yang otomatis hanya menampilkan antrean yang sudah lulus Level 1), lalu klik **`Setuju`**. Status pembayaran menjadi **`APPROVED`**, dan jika sisa tagihan `Rp 0`, status bayar PO berubah menjadi **`LUNAS`**.

---

## BAGIAN V: MATRIKS DAMPAK, VALIDASI & SOP KOREKSI KESALAHAN

| Kondisi / Skenario | Modul Sumber | Reaksi Sistem | Efek ke Modul Tujuan | Cara Perbaikan / Koreksi |
| :--- | :--- | :--- | :--- | :--- |
| **Salah Qty/Harga sebelum Approval** | Semua Modul (`PENDING_L1` / `L2`) | Ditahan di `wa_pending_approvals` | Belum memengaruhi stok maupun keuangan | Approver klik **Tolak** (Desktop) atau balas **`2`** (WA), lalu Requester input ulang yang benar. |
| **Salah Item/Qty pada PO `OPEN`** | Modul 1 (`Smart PO`) | PO berstatus `DRAF (BELUM RILIS)` | Belum bisa diterima di GRN | Edit item pada modal detail PO atau gabungkan (`merge_po`) sebelum klik **Release PO**. |
| **Vendor Kirim Melebihi Sisa PO** | Modul 2 (`GRN`) | Warning *Over-Delivery* (2 Opsi) | GRN ditahan sampai user memilih `1` atau `2` | Balas **`1`** untuk terima sesuai sisa PO + **Auto-Retur** selisih lebihnya, atau **`2`** untuk tolak SJ. |
| **Barang Rusak Saat Cek Fisik** | Modul 3B (`QC`) | Memisahkan `Qty Bagus` vs `Qty Jelek` | `Qty Jelek` tidak masuk stok siap pakai | Ajukan dokumen **Retur Vendor (`REJECT_QC`)** lalu selesaikan ke `SELESAI_DIGANTI` atau `SELESAI_POTONG_NOTA`. |
| **Issue Melebihi Sisa Alokasi Proyek** | Modul 4 (`Issue`) | **Ditolak Otomatis (`DITOLAK_ALOKASI`)** | Stok gudang tidak berkurang | Ajukan permintaan kebutuhan tambahan di Modul 1 (`butuh untuk proyek ...`) untuk menambah kuota alokasi. |
| **Salah Status Penyelesaian Retur** | Modul 5 (`Retur`) | Mengubah perhitungan tagihan PO | `SELESAI_POTONG_NOTA` memotong sisa tagihan Finance | Ubah status retur di halaman `Retur` atau via WA (`update status retur RTR-... menjadi ...`). |

---

## BAGIAN VI: PEMELIHARAAN, TROUBLESHOOTING & RESET DATA

1. **Cek Layanan WhatsApp Gateway (Jika Bot Tidak Merespons):**
   ```bash
   systemctl --user status hermes-gateway.service
   systemctl --user restart hermes-gateway.service
   ```
2. **Reset Data Transaksi Uji Coba (Sebelum Operasional Nyata):**
   * Menjalankan `php ~/integrator/smart-po-pharser/php/reset_data.php` (atau `bash scripts/reset_data.sh`) akan mengosongkan seluruh data transaksi (`purchase_orders`, `goods_receipts`, `warehouse_receipts`, `warehouse_stocks`, `stock_allocations`, `material_issues`, `qc_inspections`, `vendor_returns`, `finance_payments`, `wa_pending_approvals`) sambil **tetap mempertahankan** `master_material`, `master_warehouses`, `wa_users`, `wa_approval_rules`, dan `ai_settings`.
