# RANGKUMAN SESI PENGEMBANGAN & UAT — SMART PO PARSER
**Tanggal:** 13 Desember 2026 | **Repository:** `esusanto818/smart-po-pharser` (Branch: `main`)

---

## 1. FITUR & PERBAIKAN YANG TELAH DISELESAIKAN

1. **Label Nama Material Otomatis Global (`MAT-xxx - Nama Material`):**
   - Menambahkan helper `js/material_label_helper.js` & `php/get_material_map.php` agar setiap kode material otomatis menampilkan nama barang di seluruh halaman web (dengan proteksi agar tidak merusak sel kolom `Kode` yang bersebelahan dengan kolom `Material` saat detail modal diklik).
   - Menambahkan nama material pada notifikasi WhatsApp approval (`wa_submit_issue.php`, `wa_bridge.php`).

2. **Pemisahan Alokasi Proyek vs Issue + Kartu Monitoring Kronologis (`index.html`):**
   - Mempertegas routing di `SKILL.md` Hermes: permintaan penyediaan (*"butuh / minta / sediakan / alokasi"*) masuk ke `wa_bridge.php` (`ALOKASI` / `PO`), sedangkan pengeluaran barang (*"issue / kirim ke lapangan"*) masuk ke `wa_submit_issue.php`.
   - Menambahkan validasi ketat pada `wa_submit_issue.php` (`DITOLAK_ALOKASI` jika proyek belum punya alokasi atau sisa kuota kurang).
   - Membuat **Kartu Monitoring Alokasi & Issue per Proyek** (`php/get_allocation_monitor.php` + `js/allocation_monitor.js`) yang menampilkan riwayat berurutan: **Alokasi Awal -> Tambah Alokasi -> Issue Keluar -> Sisa Kuota Berjalan**.
   - Menambahkan kolom **`Req & Approved By`** serta baris antrean **`MENUNGGU ACC`** lengkap dengan tombol **`Setuju / Tolak`** pada tabel *Riwayat Alokasi Stok Gudang* (`js/allocation_audit_ui.js`).

3. **Keterangan Status PO Bahasa Sehari-Hari (`js/po_status_helper.js` & `php/get_po_progress.php`):**
   - Mengubah label status teknis menjadi informatif: `DRAF (BELUM RILIS)`, `MENUNGGU KIRIM`, `TERIMA SEBAGIAN (Masuk X dari Y, Kurang Z)`, dan `SELESAI (100%)`.

4. **Satu Pintu Manajemen User Terpadu & Login Desktop (`users.html`, `desktop_auth.php`, `desktop_auth.js`):**
   - Menggabungkan pengelolaan user WhatsApp dan Login Desktop (ikon mata terbuka/dicoret untuk *show/hide password*) serta **Matriks Aturan Approval Berjenjang (`wa_approval_rules`)** ke dalam menu **`Manajemen User`** (`users.html`).
   - Memasang *gatekeeper* login session di semua halaman HTML dengan badge identitas user & tombol `Logout` di sidebar kiri atas.

5. **Approval Dua Arah Sinkron (WhatsApp & Desktop Head Office):**
   - Membuat endpoint `php/desktop_approval.php` dan UI tombol **`Verifikasi Masuk`** (`js/desktop_approval.js`) yang mengunci identitas approver sesuai session login dan memfilter ketat antrean **Level 1 (`SUPERVISOR`)** vs **Level 2 (`DIREKTUR`)**.
   - Menghubungkan transaksi `ALOKASI` dan `PO` di `wa_bridge.php` agar **tidak mem-bypass** aturan di `wa_approval_rules` (mengirim notifikasi WA ke Supervisor dan mendukung balasan angka singkat `1` = Setuju, `2` = Tolak).
   - Memperluas kolom `level1_approved_by` & `level2_approved_by` menjadi `VARCHAR(100)`, memasang kunci `FOR UPDATE` anti-duplikat, dan menyinkronkan `master_material.stok_allocated`.

6. **Potong Nota Retur Otomatis di Modul Finance (`finance.html`):**
   - Membuat `php/get_finance_retur_deductions.php` dan `js/finance_retur_badge.js` untuk menampilkan **Badge Hijau `Potong Nota Retur`** dan menghitung otomatis sisa tagihan bersih dari retur berstatus `SELESAI_POTONG_NOTA`.

7. **Pembersihan Direktori, GitHub Push & Dokumentasi Lengkap:**
   - Membersihkan seluruh file/folder uji coba sementara (`tmp_sj_test/`, `tmp_bak/`, arsip `.zip` lama) dan membuat template aman `php/config.example.php`.
   - Menyusun `docs/SOP_OPERASIONAL_END_TO_END.md` (arsitektur relasi modul, validasi, & SOP koreksi) serta `docs/UAT_Checklist_Smart_PO_EndToEnd.html` (checklist UAT interaktif).

---

## 2. KONDISI DATABASE & CHECKPOINT UAT SAAT INI

- **Status Data Transaksi:** Sudah di-reset bersih dan saat ini baru berisi **1 Alokasi Aktif** hasil uji coba sukses via WhatsApp:
  - Proyek **`Merr`** | `MAT-001 - Semen Gresik PCC 40kg` | Qty: **`100 sak`** (`DRAF-20261213-71E2`, disetujui oleh `Manajer Operasional (WA)`).
  - `stok_allocated` pada `master_material` sudah sinkron (`100.00 sak`, `Stok Free: 305.00 sak`).
- **Akun Login Desktop (Password Default: `123456`):**
  - `manajeroperasional` (`SUPERVISOR` — Approver Level 1, WA: `6281231788177`)
  - `direktur` (`DIREKTUR` — Approver Level 2)
  - `mandorlapangan` / `liemhoklin` (`REQUESTER`)

---

## 3. LANGKAH LANJUTAN UNTUK SESI UAT BERIKUTNYA

1. Buka `docs/UAT_Checklist_Smart_PO_EndToEnd.html` di browser untuk melanjutkan pengujian:
   - **Uji Issue Proyek `Merr`:** Kirim WA `"issue proyek merr semen gresik pcc 40kg 40 sak penerima pak budi"` -> ACC via WA (`1`) atau Desktop -> cek pengurangan kuota di **Kartu Monitoring Alokasi & Issue per Proyek**.
   - **Uji Siklus PO -> GRN (Normal & Over-Delivery) -> Putaway WHR -> QC -> Retur Potong Nota -> Finance 2-Level Approval**.
2. *(Opsional)* Tambahkan dukungan perintah WhatsApp **`terima whr GRN-... masuk <Nama Gudang>`** pada `wa_bridge.php` jika pos penerimaan GRN dan gudang fisik WHR berada di lokasi terpisah.
