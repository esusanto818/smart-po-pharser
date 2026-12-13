# Fitur: Modal PO Editable + Hak PO (Terkunci vs Bebas) + Diagnosa Error NVIDIA

## 1. Modal "Buka PO" dengan Qty Pesan PO editable
- Tiap item kekurangan tampil dua kolom kuantitas:
  - **Kebutuhan Proyek** (read-only, = kurang_po, mis. 8 rit)
  - **Qty Pesan PO** (input editable, default = kebutuhan, min = kebutuhan)
- Saat diubah (8 -> 10), real-time muncul:
  - "Kelebihan PO (Free On-Order): +2 rit"
  - Total Harga PO dihitung ulang dari Qty Pesan PO aktual

## 2. Penyimpanan PO di PostgreSQL (hak terpisah)
- `purchase_order_items` kini punya kolom `qty_kebutuhan_proyek` dan `qty_diterima`
- PO baru disimpan dengan `status = 'OPEN'`
- `qty_kebutuhan_proyek` = porsi terkunci untuk proyek tsb; sisanya = PO bebas

## 3. Rumus ketersediaan hak (di `extract_po.php`)
```
stok_free_gudang   = max(0, stok_fisik - total_alokasi_aktif)
po_terkunci_proyek = SUM(min(sisa_po, qty_kebutuhan)) milik proyek YANG SAMA
po_bebas_global    = SUM(sisa_po - terkunci) dari PO aktif proyek LAIN
total_hak_tersedia = stok_free_gudang + po_terkunci_proyek + po_bebas_global
kurang_po          = max(0, qty_diminta - total_hak_tersedia)
```
Skenario: Merr PO 10 rit (kebutuhan 8) -> bebas 2 rit; Proyek A minta 5 rit dengan stok_free 0 -> kurang_po = 5 - 2 = **3 rit**.

## 4. Diagnosa error NVIDIA
- URL `/v1` otomatis digabung `/chat/completions`
- `ai_error_reason` ikut muncul di Raw JSON Output saat jatuh ke FALLBACK_LOKAL
- `ai_ssl_verify=0` untuk lokal Laragon

## File
- `index.html` — kolom modal PO baru
- `js/app.js` — `renderPOModalItems()` real-time, kirim `qty_po` & `qty_kebutuhan_proyek`
- `php/release_po.php` — simpan PO OPEN + kolom baru
- `php/extract_po.php` — perhitungan hak PO + `ai_error_reason`

## Uji E2E
1. Merr: semen 20 sak, besi 20 btg, pasir 10 rit (stok_free 2) -> PO pasir 8 rit
2. Edit Qty Pesan PO pasir jadi 10 rit -> kelebihan +2 rit, total update
3. Simpan PO (OPEN)
4. Input Proyek A minta 5 rit pasir (stok_free 0) -> kekurangan = 3 rit
5. Bersihkan data uji setelah PASS