# SOP & PANDUAN OPERASIONAL END-TO-END SMART PO PARSER & AI INTEGRATOR

## 1. Peran User (Manajemen User - users.html)
- **REQUESTER**: Pengaju lapangan (Kebutuhan proyek, PO, GRN/SJ, Issue, QC, Retur).
- **SUPERVISOR**: Approver Level 1 (Verifikasi Alokasi, PO, GRN, Issue, Finance L1).
- **DIREKTUR**: Approver Level 2 (Verifikasi berjenjang setelah lulus Level 1).

## 2. Alur Standar Operasional
1. **Kebutuhan Proyek -> Alokasi atau PO**:
   - WA: `"butuh untuk proyek merr semen gresik pcc 40kg 100 sak"`
   - Jika Stock Free cukup -> konfirmasi `"ya alokasikan"` (masuk `stock_allocations`).
   - Jika Stock Free kurang -> konfirmasi `"ya buat po"` -> `"gabung po <NO_PO>"` (opsional) -> `"release po <NO_PO>"`.
2. **Penerimaan Barang (GRN)**:
   - Kirim foto Surat Jalan ke WhatsApp Hermes.
   - Jika Over-Delivery (`qty > sisa PO`), balas **`1`** (Terima sesuai sisa PO + Auto-Retur kelebihan) atau **`2`** (Tolak SJ).
3. **Putaway WHR & QC Inspection**:
   - Web `Warehouse -> Putaway (WHR)` untuk menerbitkan nomor `WHR-...`.
   - WA QC: `"qc WHR-20261213-XXXX bagus 95 jelek 5 alasan sak robek"`.
4. **Issue Material ke Proyek**:
   - Wajib memiliki saldo pada Alokasi Proyek (`Total Alokasi - Total Issue >= Qty Keluar`).
   - WA: `"issue proyek merr semen gresik pcc 40kg 40 sak penerima pak budi"`.
   - Approval SPV via WA (balas `1`) atau Desktop (`Verifikasi Masuk` -> `Setuju`).
   - Pantau riwayat kronologis di **Kartu Monitoring Alokasi & Issue per Proyek** (`index.html`).
5. **Retur Vendor & Potong Nota**:
   - WA: `"buat retur WHR-20261213-XXXX reject qc MAT-001 qty 5 alasan sak robek"`.
   - Selesaikan retur ke `SELESAI_DIGANTI` (ganti barang) atau `SELESAI_POTONG_NOTA` (potong tagihan).
6. **Pembayaran Finance & Approval Berjenjang**:
   - Modul `4. Finance` otomatis memotong sisa tagihan PO jika ada retur `SELESAI_POTONG_NOTA`.
   - Persetujuan berjenjang mengikuti **Matriks Aturan Approval** (`SUPERVISOR` Level 1 -> `DIREKTUR` Level 2).
