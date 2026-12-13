---
name: issue-all-remaining-feature
description: Implementasi fitur kirim semua sisa material proyek
metadata:
  type: project
---

# Implementasi Fitur "Issue All Remaining" & "Cek Sisa Material"

## Ringkasan
Dua fitur baru untuk pengeluaran material proyek:

### 1. Issue All Remaining
Fitur memungkinkan pengguna mengirim perintah pengeluaran material secara massal seperti "kirim semua sisa material proyek [nama_proyek]" tanpa perlu menyebutkan item satu per satu.

### 2. Cek Sisa Material (Instan)
Fitur memungkinkan pengguna mengecek sisa material proyek secara instan tanpa AI - respons cepat (< 100ms).

## Perubahan yang Dilakukan

### 1. Backend (`php/process_issue.php`)
- ✅ **Tambahan prompt AI**: Daftar proyek aktif (`DAFTAR PROYEK AKTIF`) dimasukkan ke system prompt AI
- ✅ **Properti baru**: `issue_all_remaining` pada JSON response
- ✅ **Auto-include material**: Jika `issue_all_remaining = true`, semua material proyek dengan `sisa_alokasi > 0` otomatis ikut
- ✅ **Pesan error spesifik**:
  - "Proyek tidak ditemukan." - jika proyek tidak ada di database
  - "Semua alokasi material proyek sudah habis (0)." - jika semua alokasi habis

### 2. Frontend (`js/issue.js`)
- ✅ **Fuzzy matching proyek**: Case-insensitive & partial match untuk nama proyek
- ✅ **Deteksi intent "semua sisa"**: Auto-set flag `issue_all_remaining`
- ✅ **Auto-include material**: Frontend mendukung semua material dengan sisa alokasi > 0
- ✅ **Error message konsisten**: Menampilkan pesan error yang jelas
- ✅ **Cek Sisa Material (tanpa AI)**: Logika cek sisa instan dengan autocompete

### 3. HTML (`issue.html`)
- ✅ **Tombol baru**: "Cek Sisa Material" di section 1
- ✅ **Section baru**: "Cek Sisa Material Proyek" (section 2)
- ✅ **Input dengan autocompete**:Nama proyek dengan dropdown pilihan
- ✅ **Section urutan diubah**: 1.Input, 2.Cek Sisa, 3.Hasil Validasi, 4.Sisa Proyek, 5.Monitor

### 4. CSS (`css/issue.css`)
- ✅ **Badge success/warning**: Untuk status "Tersedia"/"Habis" di cek sisa
- ✅ **Autocomplete dropdown**: Styling dropdown pilihan proyek

## Contoh Penggunaan

### Fitur Issue All Remaining
| Input | Hasil |
|-------|-------|
| "kirim semua sisa material proyek gudang a" | Semua material Gudang A-sidoarjo dengan sisa ikut |
| "habiskan alokasi proyek gedung a hari ini" | Semua material Gedung A yang belum dikeluarkan |
| "ambil 10 sak semen untuk gedung a" | Hanya 10 sak semen saja |
| "kirim sisa material proyek xyz" | Error: "Proyek tidak ditemukan" |
| (semua alokasi sudah habis) | Error: "Semua alokasi material proyek sudah habis (0)" |

### Fitur Cek Sisa Material
1. Klik tombol "Cek Sisa Material"
2. Ketik nama proyek (mis: "gudang a")
3. Pilih dari dropdown atau klik "Cek"
4. Lihat tabel semua material dengan total, sudah keluar, sisa, status

## File yang Diubah
1. `php/process_issue.php` - Logika backend utama
2. `js/issue.js` - Logika frontend utama
3. `issue.html` - UI baru
4. `css/issue.css` - Styling baru

## File Dokumentasi yang Dibuat
1. `memory/issue-all-remaining-feature.md` - Memory implementasi
2. `docs/FEATURE_ISSUE_ALL_REMAINING.md` - Dokumentasi fitur Issue All Remaining
3. `docs/FEATURE_CEK_SISA_MATERIAL.md` - Dokumentasi fitur Cek Sisa Material