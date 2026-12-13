# Fitur "Issue All Remaining" - Dokumentasi

## Overview
Fitur ini memungkinkan pengguna mengirim perintah pengeluaran material secara massal seperti "kirim semua sisa material proyek [nama_proyek]" tanpa perlu menyebutkan item satu per satu.

## Implementasi

### 1. System Prompt AI
Backend menyertakan daftar nama proyek aktif ke system prompt AI:
```
DAFTAR PROYEK AKTIF: [Gedung A, Gudang A-sidoarjo, Proyek X]
```

AI di-instruksikan untuk:
1. Mencocokkan nama proyek dengan daftar yang diberikan
2. Meng-set `issue_all_remaining: true` jika ada kata kunci "semua sisa", "habiskan alokasi", dll.

### 2. Auto-Include Material
Jika `issue_all_remaining = true`, backend otomatis:
- Mengambil SEMUA material milik proyek tersebut dari `stock_allocations`
- Memfilter materi yang masih punya `sisa_alokasi > 0`
- Menyertakan semua items lengkap dengan:
  - `qty_diminta` = `sisa_alokasi`
  - `ambil_semana_sisa` = true
  - `issue_all_remaining` = true

### 3. Fuzzy Matching Proyek (Frontend)
Frontend mendukung pencarian proyek fleksibel:
- **Case-insensitive**: "gedung a" = "Gedung A"
- **Partial match**: "gudang" cocok dengan "Gudang A-sidoarjo"

## Contoh Penggunaan

### Skenario 1: Kirim semua sisa material
```
Input: "kirim semua sisa material proyek gudang a"
```

Hasil:
- Semua material milik "Gudang A-sidoarjo" dengan sisa alokasi > 0
- Semua items otomatis ditambahkan ke payload
- Tombol "Konfirmasi Keluar Barang" aktif

### Skenario 2: Habiskan alokasi
```
Input: "habiskan alokasi proyek gedung a hari ini"
```

Hasil:
- Sama dengan skenario 1

### Skenario 3: Proyek tidak ditemukan
```
Input: "kirim sisa material proyek proyek tidak ada"
```

Hasil:
- Error: "Proyek tidak ditemukan."

### Skenario 4: Semua alokasi habis
```
Input: "kirim semua sisa material proyek gedung a"
```
(Jika semua material sudah dikeluarkan)

Hasil:
- Error: "Semua alokasi material proyek sudah habis (0)."

## File yang Diubah

| File | Perubahan |
|------|-----------|
| `php/process_issue.php` | Tambah prompt AI, flag `issue_all_remaining`, auto-include material, pesan error spesifik |
| `js/issue.js` | Tambah fuzzy matching, deteksi intent "semua sisa", auto-include material di frontend |

## Testing Checklist
- [ ] Input "kirim semua sisa material proyek gudang a" → Semua material terikut
- [ ] Input "habiskan alokasi proyek gedung a" → Semua material terikut
- [ ] Input proyek tidak ada → Error "Proyek tidak ditemukan."
- [ ] Input semua alokasi habis → Error "Semua alokasi material proyek sudah habis (0)."
- [ ] Input "Ambil 10 sak semen" → Hanya 1 item yang disebut