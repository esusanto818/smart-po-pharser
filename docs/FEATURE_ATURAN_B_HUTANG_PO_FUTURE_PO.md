# Fitur: Aturan B — Hard Reservation + Hutang PO + Future PO + Netting

## 1. Tabel Master Material & Stok Gudang — kolom baru
`index.html` + `get_dashboard_data.php` + `js/app.js`:
Kode | Material | Stok Fisik | Alokasi | **Hutang PO** | **Future PO** | Stok Free

Rumus per material (PostgreSQL):
- `stok_fisik = COALESCE(stok_gudang,0)`
- `total_alokasi = COALESCE(stok_allocated,0)`
- `hutang_po = GREATEST(0, total_alokasi - stok_fisik)` (merah/oranye jika > 0)
- `future_po = SUM(qty_po - qty_diterima)` dari PO aktif (status NOT IN COMPLETED/CANCELLED/REJECTED/CLOSED)
- `stok_free = GREATEST(0, stok_fisik - total_alokasi)`

## 2. Aturan B saat alokasi baru (`extract_po.php`)
- Alokasi dikunci **penuh** sebesar qty_diminta (hard reservation) meski stok fisik kurang → status `MENUNGGU_PO`
- `future_po_bebas = max(0, future_po - hutang_po)`
- `kurang_po = max(0, qty_diminta - (stok_free + future_po_bebas))`
- Tombol "Simpan Alokasi Proyek" menyimpan seluruh qty_diminta; tombol "Buka PO (Kurang X)" default qty = kurang_po (editable di modal untuk buffer)

## 3. Guardrail issue.html
`process_issue.php` sudah memblokir `MELEBIHI_STOK_FISIK` saat qty_keluar > stok_gudang — alokasi MENUNGGU_PO tidak bisa dikeluarkan fisik sebelum GRN.

## 4. Tanpa hardcode model
`ai.providers.php` tidak lagi menyuntik `qwen/qwen3.8-27b`; Groq default = model aktif terverifikasi (`openai/gpt-oss-120b,...`), selebihnya dari `ai_settings`.

## Uji simulasi
1. Merr minta 10 rit, stok fisik 2 → Alokasi 10, Hutang PO 8, Stok Free 0, Buka PO 8, Future PO 8
2. Merr tambah 10 rit → future bebas 0 → Buka PO 10
3. Proyek lain dengan buffer PO
Setelah PASS, data uji dibersihkan.