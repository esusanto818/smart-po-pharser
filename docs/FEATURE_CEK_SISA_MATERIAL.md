# Fitur "Cek Sisa Material" - Dokumentasi

## Overview
Fitur ini memungkinkan pengguna untuk mengecek sisa material proyek secara instan tanpa perlu melalui proses AI validasi. Responsinya cepat (0ms) karena tidak memanggil API LLM.

## Fitur Utama

### 1. UI & Tombol Aksi
- **Tombol "Cek Sisa Material"**: Sekunder di samping tombol "Validasi Alokasi Proyek"
- **Autocompletion Nama Proyek**: Pencarian otomatis dengan fuzzy matching (case-insensitive & partial match)
- **Styling**: Konsisten dengan tema gelap/terang aplikasi

### 2. Logika Cek Sisa Material (Tanpa AI)

#### Alur Kerja:
1. User mengklik tombol "Cek Sisa Material"
2. Section "Cek Sisa Material Proyek" muncul
3. User mengetik nama proyek di input dengan autocompete
4. User mengklik tombol "Cek"
5. Frontend langsung mencari di data yang sudah ada (tidak panggil AI)
6. Hasil ditampilkan dalam tabel

#### Hasil yang Ditampilkan:
- **Kode**: Kode material
- **Material**: Nama material
- **Total Alokasi**: Jumlah total alokasi proyek
- **Sudah Keluar**: Jumlah yang sudah dikeluarkan
- **Sisa Alokasi**: Sisa yang masih tersedia
- **Status**: "Tersedia" atau "Habis"

### 3. Fuzzy Matching Proyek
Frontend mendukung pencarian fleksibel:
- **Case-insensitive**: "gudang a" = "Gudang A"
- **Partial match**: "gudang" cocok dengan "Gudang A-sidoarjo"
- **Autocompletion**: Dropdown proyek yang cocok muncul saat mengetik

## Contoh Penggunaan

### Skenario 1: Cek semua material proyek
```
1. Klik tombol "Cek Sisa Material"
2. Ketik "gudang a" di input
3. Pilih "Gudang A-sidoarjo" dari dropdown
4. Klik tombol "Cek"
5. Lihat semua material beserta sisa alokasinya
```

### Skenario 2: Cek proyek dengan nama lengkap
```
1. Klik tombol "Cek Sisa Material"
2. Ketik "Gedung A"
3. Klik tombol "Cek"
4. Hasil: Semua material Gedung A yang masih tersedia
```

## File yang Diubah

| File | Perubahan |
|------|-----------|
| `issue.html` | Tambah tombol "Cek Sisa Material", section baru, input + autocompletion |
| `js/issue.js` | Logika cek sisa (tanpa AI), fuzzy matching, autocompete dropdown |
| `css/issue.css` | Styling badge success/warning, styling autocomplete dropdown |

## Teknis Detail

### Endpoint yang Digunakan
- `GET php/process_issue.php` - Untuk data dashboard (udah ada)

### Data yang Diperlukan
- `proj_alloc` - Data alokasi per proyek
- `issue_history_per_proj` - History sudah keluar per proyek+kode
- `inventory` - Stok gudang (untuk cek stok fisik)

### Kinerja
- Respons instan (< 100ms) karena tidak memanggil API eksternal
- Data di-load sekali di `loadIssueDashboard()` dan disimpan di memory

## Error Handling
- **Proyek tidak ditemukan**: "Proyek 'xxx' tidak ditemukan. Silakan pilih dari daftar proyek yang tersedia."
- **Tidak ada material**: "Proyek 'xxx' tidak memiliki material yang terdaftar."

## Catatan
- Fitur ini **tidak** mengubah data database
- Hanya **membaca** data yang sudah ada
- Tidak memerlukan konfirmasi atau transaksi