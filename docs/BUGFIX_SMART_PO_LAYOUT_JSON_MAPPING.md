# Bug Fix: Layout Tabel & Mapping JSON Smart PO & Stock Checker

## Masalah yang Dibetulkan

### 1. Kolom "Diminta" Masih 0 & Total Estimasi Rp 0
**Penyebab:** AI mengembalikan field kuantitas dengan nama bervariasi; frontend tidak membaca fallback.

**Solusi:** Frontend membaca dengan fallback semua variasi:
```javascript
const diminta = Number(item.qty_diminda ?? item.qty_diminta ?? item.qty ?? item.quantity ?? item.jumlah ?? 0);
```

### 2. Aturan Status Per Baris (Stok Free)
```javascript
const stokFree = Math.max(0, stokFisik - stokAllocated);
if (diminta <= stokFree) {
    bisaDialokasikan = diminta; kurang = 0;
    status = "STOK AMAN"; badge hijau
} else {
    bisaDialokasikan = 0; // DILARANG alokasi melebihi stok free
    kurang = diminta - stokFree;
    status = "LEMPAR KE PO (Kurang X satuan)"; badge merah
}
```

### 3. Struktur Tabel 8 Kolom (thead = tbody)
Kode | Nama Material | Diminta | Stok Free | Bisa Dialokasikan | Kurang (Buka PO) | Harga | Status

Kolom Harga = qty_diminta * harga_satuan. Total Estimasi = sum(qty_diminta * harga_satuan).

### 4. Tombol Aksi
- "Buka PO" — hanya item dengan kurang > 0, qty PO = kurang saja
- "Simpan Alokasi Item Aman" — item dengan status STOK AMAN

## File yang Diubah
- `js/app.js` — renderOutput: fallback qty, 8 kolom, status baru, harga per baris
- `php/extract_po.php` — prompt AI qty integer murni, stok_free/qty_po di backend
- `index.html` — thead 8 kolom, tombol aksi

## Uji E2E
Input: "alokasi untuk proyek merr semen 40 kg 20 sak, besi beton polos20 btg, pasir 10 rit"
- Semen: Dimanda 20, stokFree 105 → STOK AMAN
- Besi: Dimanda 20, stokFree 30 → STOK AMAN
- Pasir: Dimanda 10, stokFree 2 → LEMPAR KE PO (Kurang 8 rit), bisaDialokasikan 0