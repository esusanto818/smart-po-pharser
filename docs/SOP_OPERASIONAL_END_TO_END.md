# ARSITEKTUR LOGIKA SISTEM, RELASI ANTAR-MODUL & SOP KOREKSI
**Sistem:** Smart PO Parser & AI Integrator | **Database:** PostgreSQL (`ai_integrator_test`)

## 1. Peta Relasi & Aliran Data Antar-Modul
- **Master Material & RAB Proyek** -> Menjadi **Data Pembanding** plafon harga dan validasi nama/kode barang (`MAT-xxx - Nama Material`) di seluruh modul.
- **Modul 1 (Smart PO & Alokasi)** -> Jika `Stock Free >= Qty`, menghasilkan **Alokasi Proyek** (`stock_allocations`) sebagai **Kuota Maksimal** bagi Modul Issue. Jika `Stock Free < Qty`, menghasilkan **Purchase Order (PO)** (`OPEN` -> `RELEASED`) sebagai **Data Pembanding** bagi Modul GRN.
- **Modul 2 (GRN / Penerimaan)** -> Membandingkan `Qty SJ` vs `Sisa PO`. Jika `Qty SJ > Sisa PO` (*Over-Delivery*), sistem menahan transaksi dan memberi **Opsi 1** (Terima sesuai sisa PO + Auto-Retur kelebihan) atau **Opsi 2** (Tolak SJ). GRN sah menjadi **Data Awal** bagi Putaway (WHR).
- **Modul 3 (Putaway WHR & QC Inspection)** -> Memecah kuantitas WHR menjadi `Qty Bagus` (menambah `warehouse_stocks` siap pakai) dan `Qty Jelek` (menahan stok & memicu **Data Awal Retur Vendor**).
- **Modul 4 (Issue Material)** -> Memvalidasi 2 lapis: `Qty Keluar <= Sisa Alokasi Proyek` dan `Qty Keluar <= Stok Fisik Gudang`. Jika belum dialokasikan, sistem **menolak otomatis (`DITOLAK_ALOKASI`)**. Setelah disetujui SPV (`PENDING_L1` -> `APPROVED`), memotong stok fisik dan mencatat mutasi kronologis pada **Kartu Monitoring Alokasi per Proyek**.
- **Modul 5 (Retur Vendor)** -> Siklus status `SIAP_KIRIM` -> `TUNGGU_PENGGANTI` (memunculkan **Warning Retur Berjalan** di Finance) -> `SELESAI_DIGANTI` (ganti fisik barang) atau `SELESAI_POTONG_NOTA` (otomatis memotong sisa tagihan PO di Modul Finance sebesar `Qty Retur x Harga PO`).
- **Modul 6 (Finance & Approval Berjenjang)** -> Memvalidasi pembayaran terhadap `Sisa Tagihan Bersih` (setelah potongan nota retur) dan menjalankan approval berjenjang `PENDING_L1` (**SUPERVISOR**) -> `PENDING_L2` (**DIREKTUR**) -> `APPROVED` (**LUNAS**).

## 2. Mekanisme Perbaikan & Koreksi Data
1. **Kesalahan Input Sebelum Approval (`PENDING_L1` / `PENDING_L2`):** Approver (Supervisor/Direktur) cukup menekan **Tolak** (via Desktop `Verifikasi Masuk` atau balas `2` di WhatsApp), lalu Requester menginput ulang data yang benar.
2. **Kesalahan Qty pada PO `OPEN`:** Edit langsung pada detail PO atau gabungkan (`merge_po`) sebelum status diubah menjadi `RELEASED`.
3. **Kelebihan / Kerusakan Barang Setelah GRN:** Diproses melalui dokumen **Retur Vendor** (`OVER_DELIVERY` atau `REJECT_QC`) dengan penyelesaian `SELESAI_DIGANTI` atau `SELESAI_POTONG_NOTA`.
4. **Kekurangan Kuota Alokasi Proyek:** Ajukan permintaan kebutuhan baru untuk proyek & material yang sama; sistem otomatis mencatatnya sebagai **Tambah Alokasi** pada Kartu Monitoring tanpa menghapus riwayat awal.
