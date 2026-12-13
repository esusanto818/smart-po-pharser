# Perbaikan Logika Ekstraksi & Validasi Stok - Smart PO & Stock Checker

## Overview
Perbaikan fokus pada tiga masalah utama:
1. AI memotong/mengubah nilai qty_diminda
2. Validasi tidak menggunakan Stok Free (stok_fisik - stok_alokasi)
3. Sistem tidak mengarahkan untuk buka PO saat stok kurang

## Implementasi

### 1. AI Ekstraksi Qty yang Deterministik (`php/extract_po.php`)

#### Perubahan Prompt AGEN 1
- AI hanya **mengekstrak entitas** dari input user
- **Tidak mengubah atau memotong** qty_diminda asli
- AI tidak melakukan perhitungan stok

#### Perubahan Query Database
- Query `getRelevantInventory()` sekarang mengembalikan:
  - `stok_gudang` - Stok fisik total
  - `stok_allocated` - Sudah dialokasikan
  - (Stok free dihitung di backend)

#### Format JSON Output Baru
```json
{
  "nama_proyek": "Gedung A",
  "tanggal_kirim": "2024-01-15",
  "nama_vendor": "PT Xyz",
  "total_estimasi_harga": 0,
  "items": [
    {
      "kode_barang": "SEMEN-40KG",
      "nama_barang": "Semen Gresik 40kg",
      "qty_diminda": 50,  // NILAI ASLI dari user, tidak diubah
      "qty_alokasi": 50,  // sama dengan qty_diminda jika tidak disebut terpisah
      "stok_gudang": 100, // Stok fisik total
      "stok_allocated": 30, // Sudah dialokasikan
      "stok_free": 70,     // Baru: stok yang tersedia untuk dialokasikan
      "qty_bisa_alokasi": 50,  // Baru: min(qty_alokasi, stok_free)
      "qty_kurang": 0,     // Baru: max(0, qty_alokasi - stok_free)
      "satuan": "sak",
      "status_stok": "STOK_CUKUP",
      "harga_satuan": 150000,
      "subtotal": 7500000
    }
  ]
}
```

### 2. Penggunaan Stok Free untuk Validasi

#### Rumus Perhitungan (dijalankan di backend + frontend)
```
stok_free = stok_gudang - stok_allocated

qty_bisa_alokasi = min(qty_alokasi, max(0, stok_free))
qty_kurang = max(0, qty_alokasi - max(0, stok_free))
```

#### Status Stok Baru
| Status | Kondisi |
|--------|---------|
| STOK_CUKUP | qty_bisa_alokasi == qty_alokasi & stok_free > 0 |
| STOK_KURANG | qty_bisa_alokasi < qty_alokasi & stok_free > 0 |
| STOK_KURANG_TIDAK_ADA | qty_alokasi > 0 & stok_free == 0 |
| TIDAK_TERDAFTAR | kode_barang null atau tidak di katalog |

### 3. UI & Tombol Aksi

#### Tabel Kolom Baru
| Kolom | Keterangan |
|-------|------------|
| Kode | Kode material |
| Nama Material | Nama material dari katalog |
| Diminta | Jumlah yang diminta (qty_diminda) |
| Stok Free | Stok yang tersedia untuk dialokasikan |
| Bisa Dialokasikan | qty_bisa_alokasi |
| Kurang (Buka PO) | qty_kurang - wajib dibuat PO |
| Harga | Harga satuan |
| Status | STOK_CUKUP / STOK_KURANG / STOK_KURANG_TIDAK_ADA / TIDAK_TERDAFTAR |

#### Tombol Aksi
- **Alokasikan Stok Tersedia**: Hanya tampil jika ada material dengan stok_free > 0
- **Buka PO untuk Material Kurang**: Hanya tampil jika ada material dengan qty_kurang > 0

### 4. Status & Pengarahan Otomatis

#### Level Risiko Baru
| Level | Kondisi |
|-------|---------|
| AMAN | Semua material: STOK_CUKUP |
| PERINGATAN | Ada material: STOK_KURANG atau STOK_KURANG_TIDAK_ADA |
| KRITIS | Ada material: TIDAK_TERDAFTAR |

#### Prompt AGEN 2 Diperbarui
- `buka_po_dibutuhkan`: true jika ada qty_kurang > 0
- `detail.stok_kurang`: array item dengan kekurangan
- `detail.stok_cukup`: array item lengkap
- `detail.tidak_terdaftar`: array item tidak terdaftar

#### Advisor Box
- Menampilkan ringkasan berapa yang bisa dialokasikan vs kekurangan
- Warna kuning untuk PERINGATAN (ada kekurangan, buka PO)
- Tombol "Buka PO untuk Material Kurang" otomatis muncul

## File yang Diubah

| File | Perubahan |
|------|-----------|
| `php/extract_po.php` | Prompt AI, perhitungan stok_free, qty_bisa_alokasi, qty_kurang, status baru |
| `js/app.js` | Render tabel baru (7 kolom), logika tombol aksi |
| `index.html` | Kolom tabel baru, colspan update |
| `docs/FEATURE_SMART_PO_STOCK_REFINEMENT.md` | Dokumentasi ini |

## Contoh Penggunaan

### Skenario 1: Semua stok cukup
```
Input: "Proyek Gedung A butuh 50 sak Semen Gresik 40kg"

Output:
- Semen-40KG | Dimanda: 50 | Stok Free: 70 | Bisa: 50 | Kurang: 0 | Status: STOK_CUKUP
- Advisor: AMAN
- Tombol: Hanya "Alokasikan Stok Tersedia"
```

### Skenario 2: Ada stok kurang
```
Input: "Proyek Gedung A butuh 100 sak Semen Gresik 40kg"
(Dengan stok 70 tersedia)

Output:
- Semen-40KG | Dimanda: 100 | Stok Free: 70 | Bisa: 70 | Kurang: 30 | Status: STOK_KURANG
- Advisor: PERINGATAN
- Ringkasan: "Stok 70 sak tersedia, kekurangan 30 sak yang wajib dibuat PO"
- Tombol: "1. Alokasikan Stok Tersedia" | "2. Buka PO Sisa Kekurangan"
```

### Skenario 3: Material tidak terdaftar
```
Input: "Proyek Gedung A butuh 10 sak MaterialX yang tidak ada"

Output:
- MaterialX | Dimanda: 10 | Stok Free: 0 | Bisa: 0 | Kurang: 10 | Status: TIDAK_TERDAFTAR
- Advisor: KRITIS
- Tombol: Semua terkunci
```

## Testing Checklist
- [ ] Input qty asli tidak diubah/dipotong oleh AI
- [ ] Stok Free dihitung benar (stok_gudang - stok_allocated)
- [ ] qty_bisa_alokasi = min(qty_alokasi, stok_free)
- [ ] qty_kurang = max(0, qty_alokasi - stok_free)
- [ ] Tombol "Buka PO" muncul hanya jika ada qty_kurang > 0
- [ ] Tombol "Alokasikan" muncul hanya jika ada stok_free > 0
- [ ] Pesan error "Proyek tidak ditemukan" ditampilkan jika nama_proyek kosong/null