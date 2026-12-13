# Fitur: Mode Perhitungan "Tambah Alokasi" vs "Total Kebutuhan Proyek"

## Aturan
Deteksi kata kunci **"tambah" / "tambahan"** pada teks input:

### Mode TAMBAH_ALOKASI (ada kata "tambah"/"tambahan")
- qty_diminta = kebutuhan BARU di atas PO/alokasi yang sudah ada
- `po_terkunci_proyek` TIDAK mengurangi qty baru
- Rumus: `kurang_po = max(0, qty_diminta - (stok_free_gudang + po_bebas_global))`
- Contoh: Merr sudah PO 8 rit, input "tambah alokasi proyek merr untuk pasir 15 rit", stok_free 2
  -> kurang_po = 15 - 2 = **13 rit**

### Mode CEK_TOTAL_PROYEK (tanpa kata "tambah")
- qty_diminta = TOTAL kebutuhan proyek
- Rumus: `kurang_po = max(0, qty_diminta - (stok_free + po_terkunci_proyek + po_bebas_global))`
- Contoh: "alokasi proyek merr untuk pasir 15 rit", stok_free 2, PO terkunci 8
  -> kurang_po = 15 - (2 + 8) = **5 rit**

## Perubahan
- `php/extract_po.php`: deteksi mode via regex `\b(tambah|tambahan|extra|additional)\b`, field `mode_perhitungan` di audit & per item
- `js/app.js`: tombol "Simpan Alokasi Item Aman" hanya muncul jika ada item dengan `qty_bisa_alokasi > 0` (bukan sekadar stok_free > 0)

## Verifikasi
- `extract_po.php` ✅, `app.js` ✅