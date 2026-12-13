# Bug Fix: Alur Lempar PO pada Smart PO & Stock Checker

## Masalah yang Dibetulkan

### 1. Bug Kuantitas "Diminta" yang Terbaca 0 & Total Estimasi Harga Rp 0
**Masalah:**
- AI (nvidia/nemotron-3.5-super-vl-120b-a12b) tidak membaca qty dengan akurat
- Parsing JSON tidak menangani berbagai variasi format

**Solusi:**
- Prompt AI diperbarui untuk mengekstrak qty_diminda sebagai **integer murni**
- Backend menyimpan `qty_diminda` yang benar
- Frontend membaca dengan fallback: `item.qty_diminda ?? item.qty_diminta ?? item.qty ?? item.jumlah ?? 0`
- Total estimasi dihitung: `sum(qty_diminda * harga_satuan)`

### 2. Logika Status Per Baris Menggunakan Stok Free
**Masalah:**
- Semua item status STOK_KURANG meski stok cukup

**Solusi:**
- Backend mengirim: `stok_gudang`, `stok_allocated`, `stok_free`
- Frontend menghitung secara deterministik:
  ```
  stok_free = max(0, stok_gudang - stok_allocated)
  qty_bisa_alokasi = min(qty_diminda, stok_free)
  qty_kurang = max(0, qty_diminda - stok_free)
  ```
- Status per item:
  - **STOK_CUKUP**: qty_diminda <= stok_free → badge hijau
  - **STOK_KURANG (Kurang X satuan)**: qty_diminda > stok_free → badge kuning

### 3. Tombol Aksi Alokasi & Lempar PO Otomatis
**Perubahan:**
- **"Simpan Alokasi Proyek"**: Menyimpan reservasi stok
- **"Buka PO"**: Otomatis mengisi PO hanya untuk item yang kekurang
- **"Simpan Alokasi Item Aman"**: Khusus untuk item yang stoknya mencukupi

## Rumus Pasti Lempar PO

```
stok_free = Math.max(0, stok_gudang - total_teralokasi_aktif)

Jika qty_diminda > stok_free:
  qty_po = qty_diminda - stok_free
  Status = "STOK_KURANG — PO " + qty_po + " " + satuan
```

## Contoh Penggunaan: Uji E2E Proyek Merr

**Input:**
"alokasi untuk proyek merr material semen 40kg 20 sak, pasir lumajang 10 rit, beton ulir 10mm 40 btg"

**Hasil yang Diharapkan:**

| Material | Dimanda | Stok Free | Bisa Dialokasikan | Kurang | Status |
|----------|---------|-----------|-------------------|--------|--------|
| Semen-40KG | 20 sak | 105 sak | 20 sak | 0 sak | STOK_CUKUP |
| Pasir Lumajang | 10 rit | 2 rit | 2 rit | 8 rit | STOK KURANG (Kurang 8 rit) |
| Beton Ulir 10mm | 40 btg | 50 btg | 40 btg | 0 btg | STOK_CUKUP |

**Aksi:**
- Semen & Beton: Masuk ke "Simpan Alokasi Item Aman"
- Pasir: Masuk ke "Buka PO" dengan qty_po = 8 rit

## File yang Diubah

| File | Perubahan |
|------|-----------|
| `php/extract_po.php` | Prompt AI, stok_free, qty_bisa_alokasi, qty_kurang, qty_po, status_stok |
| `js/app.js` | Render tabel baru (7 kolom), logika tombol aksi |
| `index.html` | Kolom tabel baru, tombol aksi baru |

## Hard Guardrail Backend PHP

Endpoint simpan dan edit alokasi menolak keras (HTTP 400) setiap upaya:
```php
if ($qtyAlokasi > $stokFree) {
    throw new Exception("Gagal: Qty alokasi melebihi stok free yang tersedia.");
}
```

## Langkah Uji E2E

1. Buka halaman Smart PO & Stock Checker
2. Masukkan teks: "alokasi untuk proyek merr material semen 40kg 20 sak, pasir lumajang 10 rit, beton ulir 10mm 40 btg"
3. Klik "Cek Stok & Ekstrak"
4. Verifikasi:
   - Semen: Status STOK_CUKUP, tidak ada kekurangan
   - Pasir: Status STOK_KURANG (Kurang 8 rit)
   - Beton: Status STOK_CUKUP, tidak ada kekurangan
5. Klik "Buka PO"
6. Pada form PO, verifikasi:
   - Hanya Pasir Lumajang yang ada
   - Qty PO = 8 rit (bukan 10 rit)
7. Klik "Simpan Alokasi Item Aman" untuk Semen & Beton
8. Refresh & verifikasi data tersimpan
9. **BERSIHKAN** data uji: Hapus alokasi dan PO yang dibuat

## File Dokumentasi

- `docs/BUGFIX_PO_LEMPAR_STOK_KURANG.md`