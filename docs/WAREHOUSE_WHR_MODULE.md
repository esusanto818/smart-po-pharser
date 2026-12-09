# Modul Warehouse Putaway (WHR) — Tahap 2

Tanggal: 2026-12-08. Database: `ai_integrator_test` saja (isolasi proyek, lihat CLAUDE.md).

## Arsitektur

```
warehouse.html  --(fetch)-->  php/warehouse.api.php  --(PDO)-->  PostgreSQL ai_integrator_test
     |                              ^
     +--- js/warehouse.js ----------+
```

- `warehouse.html` — 3 kartu: antrean putaway (GRN `PENDING_WH`), riwayat WHR, stok per gudang. Memuat `js/sidebar.js` + `js/warehouse.js` (tanpa inline JS/CSS baru).
- `js/warehouse.js` — memanggil API, me-render tabel, tombol "📦 Putaway" per GRN (pilihan gudang via `<select>`), konfirmasi lalu POST.
- `php/warehouse.api.php` — endpoint JSON; pola mengikuti `php/finance.api.php` (`db.php` → `getDbConnection()`).

## Kontrak API `php/warehouse.api.php`

### GET `?action=list`
Response `{"status":"success", ...}` dengan:
- `warehouses` — gudang aktif dari `master_warehouses` (pilihan tujuan putaway)
- `pending_grn` — GRN `goods_receipts.putaway_status = 'PENDING_WH'` + `daftar_item` (agregasi `goods_receipt_items`)
- `whr_history` — 50 `warehouse_receipts` terbaru + kode/nama gudang + `daftar_item`
- `stocks` — `warehouse_stocks` + `stok_free = stok_fisik - stok_allocated`

### POST `{"action":"putaway", "grn_id", "warehouse_id", "penerima"?, "catatan"?}`
Satu transaksi (all-or-nothing):
1. Validasi GRN ada & masih `PENDING_WH`; validasi gudang aktif; tolak bila GRN sudah punya WHR (anti-duplikat).
2. `INSERT warehouse_receipts` (no. dokumen `WHR-<no_grn>`, suffix `-2`, `-3`... bila tabrakan).
3. `INSERT warehouse_receipt_items` menyalin item GRN (`qty_diterima > 0`).
4. Upsert `warehouse_stocks.stok_fisik += qty` per (gudang, kode_barang).
5. `UPDATE goods_receipts.putaway_status = 'PUTAWAY_DONE'`.

Respons sukses: `{"status":"success","message":...,"no_wh_receive","grn_id","warehouse_id"}`.
Error: HTTP 500 + `{"status":"error","message":...}` (transaksi di-rollback).

## Navigasi & badge

- Menu sidebar Warehouse (WHR) sudah terdaftar di keenam halaman (`index/grn/warehouse/issue/finance/setting.html`) sebagai menu **3**, label Issue/Finance/Pengaturan digeser menjadi 4/5/6.
- Badge `pending_putaway` dihitung di `php/get_sidebar_badges.php` (`COUNT goods_receipts WHERE putaway_status='PENDING_WH'`) dan di-render `js/sidebar.js` seperti badge lain (refresh 30 detik, tooltip via `.nav-tooltip`).

## Skema terkait (tahap 1, `sql/migration_warehouse_whr.sql`)

- `goods_receipts.putaway_status` (default `PENDING_WH`, indeks `idx_grn_putaway_status`)
- `warehouse_receipts`, `warehouse_receipt_items`, `warehouse_stocks`, `master_warehouses`
- Backfill GRN lama → `PUTAWAY_DONE` + WHR otomatis di gudang aktif pertama.

## Verifikasi (2026-12-08)

- `php -l` lolos untuk `warehouse.api.php` & `get_sidebar_badges.php`.
- `GET ?action=list` mengembalikan 2 gudang, 10 baris stok, status success.
- Uji end-to-end POST putaway (GRN 27 → WH-PROYEK): WHR + item terbentuk, stok WH-PROYEK bertambah 1, GRN menjadi `PUTAWAY_DONE`; uji duplikat & aksi invalid mengembalikan error yang benar; data uji di-rollback ke kondisi backfill.
- `get_sidebar_badges.php` mengembalikan key `pending_putaway` (saat ini 0 — semua GRN sudah `PUTAWAY_DONE` hasil backfill).
