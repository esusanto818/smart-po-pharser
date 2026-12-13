# ARSITEKTUR LOGIKA SISTEM, RELASI ANTAR-MODUL & SOP KOREKSI
**Sistem:** Smart PO Parser & AI Integrator (Gudang, Pengadaan, QC, Keuangan & WhatsApp Gateway)
**Database:** PostgreSQL (`ai_integrator_test`) | **AI Agent:** Hermes Gateway (WhatsApp & Desktop)

---

## 1. PETA RELASI DATA & ARSITEKTUR ANTAR-MODUL

```text
[Master Material & RAB Proyek] (Data Pembanding Plafon Harga & Nama Material)
          │
          ▼
[1. Smart PO & Stock] ──(Stok Free Cukup)──► [Alokasi Proyek] (Kuota Maksimal Proyek)
          │                                         │
   (Stok Free Kurang)                               │ (Data Pembanding Sisa Kuota)
          ▼                                         ▼
   [Purchase Order (PO)] ◄──(Gabung/Release)── [4. Issue Material] (Potong Kuota Proyek)
          │
          │ (Data Pembanding Qty Order & Harga Satuan)
          ▼
[2. Penerimaan (GRN)] ──(Over-Delivery)──► [Opsi 1: Terima Sisa + Auto-Retur] / [Opsi 2: Tolak SJ]
          │
          │ (Data Awal Barang Masuk Area Karantina)
          ▼
[3A. Putaway (WHR)] ──► [3B. QC Inspection] ──(Qty Jelek/Reject)──► [5. Retur Vendor]
                                │                                          │
                        (Qty Bagus/Lolos)                     (Status: SELESAI_POTONG_NOTA)
                                │                                          │
                                ▼                                          ▼
                   [Stok Gudang Siap Pakai]                   [6. Finance (Potong Tagihan PO)]
```

---

## 2. PEMBAGIAN PERAN USER (`users.html`)

| Role | Peran Operasional | Wewenang Utama |
| :--- | :--- | :--- |
| **`REQUESTER`** | Mandor / Admin Lapangan / Purchasing | Mengajukan kebutuhan proyek, membuat draf PO, input GRN/Surat Jalan, mengajukan Issue, input QC & Retur. Tidak dapat melakukan ACC. |
| **`SUPERVISOR`** | Manajer Operasional (Approver Level 1) | Memverifikasi & menyetujui (**Level 1**) pengajuan Alokasi, PO, GRN, Issue, dan Pembayaran Finance. |
| **`DIREKTUR`** | Pimpinan (Approver Level 2) | Memverifikasi & menyetujui (**Level 2**) transaksi bernilai besar setelah lulus Level 1. |

---

## 3. LOGIKA DETAIL PER MODUL (VALIDASI, DAMPAK & KOREKSI)

### MODUL 1: Smart PO, Audit RAB & Alokasi Stok (`index.html` | `wa_bridge.php`)
* **Contoh Input WA:** `"butuh untuk proyek merr semen gresik pcc 40kg 100 sak"`
* **Data Pembanding:** `master_material` (validasi `MAT-001`), `rab_proyek` (pagu harga), dan `Stock Free = Stok Gudang - Sisa Alokasi Aktif`.
* **Logika Percabangan:**
  * **Jika `Stock Free >= Qty`:** Tidak membuat PO. Konfirmasi `"ya alokasikan"` menyimpan kuota ke `stock_allocations` sebagai **Data Awal Kuota** pada *Kartu Monitoring Alokasi per Proyek*.
  * **Jika `Stock Free < Qty`:** Merekomendasikan vendor & membuat PO status `OPEN` (`DRAF`). Wajib di-`release po <NO_PO>` menjadi `RELEASED` (`MENUNGGU KIRIM`) sebelum bisa diterima di GRN.
  * **Warning Audit:** Muncul jika harga vendor melebihi pagu harga RAB proyek.
* **Cara Koreksi:** Edit qty pada modal PO saat status masih `OPEN`, atau gabungkan dengan PO sejenis (`merge_po`). Jika kuota alokasi proyek kurang, ajukan kebutuhan tambahan (otomatis tercatat sebagai **Tambah Alokasi**).

### MODUL 2: Penerimaan Barang / GRN (`grn.html` | `process_grn.php` | `wa_submit_sj.php`)
* **Contoh Input WA:** Kirim **foto Surat Jalan** langsung ke WhatsApp Hermes (tanpa caption wajib).
* **Data Pembanding:** PO berstatus `RELEASED` / `PARTIAL` dan `Sisa PO = Qty Order - Total GRN Sebelumnya`.
* **Logika Percabangan:**
  * **Jika `Qty SJ <= Sisa PO`:** GRN tersimpan. Status PO otomatis menjadi `PARTIAL` (`TERIMA SEBAGIAN`) atau `COMPLETED` (`SELESAI 100%`). GRN menjadi **Data Awal** untuk Putaway (WHR).
  * **Jika `Qty SJ > Sisa PO` (*Over-Delivery*):** Transaksi ditahan. Balas **`1`** (Terima sesuai sisa PO + **Auto-Retur** selisih kelebihan) atau **`2`** (Tolak seluruh SJ).
  * **Duplikat SJ:** Ditolak otomatis (`DUPLIKAT`).

### MODUL 3: Putaway (WHR) & QC Inspection (`warehouse.html` & `qc.html` | `process_qc.php`)
* **Putaway:** Memindahkan GRN ke gudang tujuan (`master_warehouses`) dan menerbitkan nomor **`WHR-...`** sebagai **Data Awal** QC.
* **Contoh Input QC WA:** `"qc WHR-20261213-XXXX bagus 95 jelek 5 alasan sak semen robek"`
* **Logika Percabangan:**
  * **`Qty Bagus`:** Menambah saldo `warehouse_stocks` (Stok Siap Pakai).
  * **`Qty Jelek`:** Ditahan (tidak masuk stok siap pakai) dan menjadi **Data Awal** pembuatan dokumen **Retur Vendor (`REJECT_QC`)**.

### MODUL 4: Pengeluaran Barang ke Proyek / Issue (`issue.html` | `wa_submit_issue.php` | `wa_approve_issue.php`)
* **Contoh Input WA:** `"issue proyek merr semen gresik pcc 40kg 40 sak penerima pak budi"`
* **Data Pembanding (2 Lapis):** `Qty Keluar <= Sisa Alokasi Proyek` DAN `Qty Keluar <= Stok Fisik Gudang`.
* **Logika Percabangan:**
  * **Jika Belum Ada Alokasi / Sisa Kurang:** Ditolak otomatis (`DITOLAK_ALOKASI`).
  * **Jika Cukup:** Masuk antrean `PENDING_L1`. Setelah **Supervisor** ACC (balas `1` di WA atau klik `Verifikasi Masuk -> Setuju` di Desktop), stok gudang berkurang dan mutasi tercatat di *Kartu Monitoring Alokasi per Proyek*.
* **Cara Koreksi:** Jika salah input sebelum ACC, Supervisor klik **Tolak** (atau balas `2` di WA), lalu input ulang.

### MODUL 5: Retur Vendor (`retur.html` | `process_retur.php` | `wa_submit_retur.php`)
* **Contoh Input WA:** `"buat retur WHR-20261213-XXXX reject qc MAT-001 qty 5 alasan sak semen robek"`
* **Siklus Status & Efek ke Modul Lain:**
  * `SIAP_KIRIM` -> `TUNGGU_PENGGANTI` (memunculkan **Warning Retur Berjalan** di Finance).
  * `SELESAI_DIGANTI`: Vendor mengganti barang fisik baru (stok bertambah, tagihan uang tetap).
  * `SELESAI_POTONG_NOTA`: Otomatis memotong sisa tagihan PO di Modul Finance sebesar `Qty Retur x Harga Satuan PO`.

### MODUL 6: Pembayaran Finance & Approval Berjenjang (`finance.html` | `finance.api.php` | `desktop_approval.php`)
* **Logika Perhitungan:** `Sisa Tagihan Bersih = Total PO - Sudah Bayar - Total Retur (SELESAI_POTONG_NOTA)`.
* **Approval Berjenjang:**
  * `PENDING_L1`: Hanya muncul & bisa di-ACC oleh **`SUPERVISOR`** (WA atau Desktop).
  * `PENDING_L2`: Otomatis naik ke **`DIREKTUR`** jika melebihi batas nominal di `wa_approval_rules`.
  * `APPROVED`: Pembayaran sah tercatat di `finance_payments` dan status PO menjadi `LUNAS` jika sisa tagihan `Rp 0`.
