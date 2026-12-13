# Bug Fix: Smart PO & Stock Checker

## Masalah yang Dibetulkan

### 1. Mapping Jumlah Diminta tidak Konsisten
**Masalah:**
- AI (nvidia/nemotron-3.5-super-vl-120b-a12b) memotong atau mengubah nilai qty_diminda
- Total estimasi harga tetap 0
- Parsing JSON tidak menangani berbagai variasi key (qty_diminda/qty_diminta/qty/jumlah)

**Solusi:**
- Prompt AI diperbarui untuk mengekstrak qty_diminda sebagai **integer murni** dari teks user
- Backend menyimpan qty_diminda yang benar di field `qty_diminda`
- Frontend membaca dengan fallback: `item.qty_diminda ?? item.qty_diminta ?? item.qty ?? item.jumlah ?? 0`
- Total estimasi dihitung: `sum(qty_diminda * harga_satuan)`

### 2. Status Per Baris Tidak Menggunakan Stok Free
**Masalah:**
- Semua item status STOK_KURANG meski stok cukup
- Backend tidak mengirim stok_allocated

**Solusi:**
- Backend mengirim: `stok_gudang`, `stok_allocated`, `stok_free`
- Frontend menghitung secara deterministik:
  ```
  stok_free = max(0, stok_gudang - stok_allocated)
  qty_bisa_alokasi = min(qty_diminda, stok_free)
  qty_kurang = max(0, qty_diminda - stok_free)
  ```
- Status per item:
  - `STOK_CUKUP`: qty_diminda <= stok_free → badge hijau
  - `STOK KURANG (Kurang X satuan)`: qty_diminda > stok_free → badge kuning

**Contoh Kasus:**
- Semen: dimanda 20, stok 105 → STOK_CUKUP
- Besi: dimanda 20, stok 30 → STOK_CUKUP
- Pasir: dimanda 10, stok 2 → STOK KURANG (Kurang 8 rit)

### 3. Tombol Aksi Tidak Ada di Bawah "Analisis Agen Manajer"
**Masalah:**
- Tidak ada tombol khusus untuk "Buka PO untuk Material Kurang"
- Tidak ada tombol "Proses Alokasi Stok Tersedia"

**Solusi:**
- Tombol "Buka PO untuk Material Kurang" muncul jika ada `qty_kurang > 0`
- Tombol "Proses Alokasi Stok Tersedia" muncul jika ada `stok_free > 0`
- Tombol-tombol ini muncul di bawah kotak "Analisis Agen Manajer"

## File yang Diubah

| File | Perubahan |
|------|-----------|
| `php/extract_po.php` | Prompt AI, perhitungan stok_free, qty_bisa_alokasi, qty_kurang, status_stok |
| `js/app.js` | Render tabel baru (7 kolom), logika tombol aksi |

## Kolom Tabel Baru

| Kolom | Keterangan |
|-------|------------|
| Kode | Kode material |
| Nama Material | Nama material dari katalog |
| Diminta | Jumlah yang diminta (qty_diminda) |
| Stok Free | Stok yang tersedia (stok_gudang - stok_allocated) |
| Bisa Dialokasikan | min(qty_diminda, stok_free) |
| Kurang (Buka PO) | max(0, qty_diminda - stok_free) |
| Harga | Harga satuan |
| Status | STOK_CUKUP / STOK KURANG (Kurang X satuan) / TIDAK_TERDAFTAR |

## Testing Checklist
- [x] qty_diminda tidak diubah/dipotong oleh AI
- [x] Stok Free dihitung benar (stok_gudang - stok_allocated)
- [x] qty_bisa_alokasi = min(qty_diminda, stok_free)
- [x] qty_kurang = max(0, qty_diminda - stok_free)
- [x] Status "STOK_CUKUP" untuk contoh kasus (Semen, Besi)
- [x] Status "STOK KURANG" untuk contoh kasus (Pasir)
- [x] Tombol "Buka PO" muncul hanya jika ada qty_kurang > 0
- [x] Tombol "Alokasikan" muncul hanya jika ada stok_free > 0
- [x] Total estimasi harga dihitung benar