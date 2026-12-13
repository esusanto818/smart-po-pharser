# Panduan: Script Reset Data Transaksi (aman & reusable)

## File
- `scripts/reset_data.sh` — wrapper bash (sudah executable)
- `php/reset_data.php` — logic utama (backup + truncate + ringkasan)

## Keamanan
- Hanya berjalan jika `DB_NAME = ai_integrator_test` (isolasi proyek, lihat CLAUDE.md). DB lain langsung ditolak.
- **Backup otomatis** sebelum reset: `pg_dump` ke `tmp_bak/backup_before_reset_YYYYMMDD_HHMMSS.sql`
- Konfirmasi manual (ketik `YES`) kecuali dengan flag `--yes`

## Cara menjalankan
```bash
./scripts/reset_data.sh                 # reset transaksi, konfirmasi manual
./scripts/reset_data.sh --yes           # tanpa konfirmasi (otomatis)
./scripts/reset_data.sh --keep-stock    # reset alokasi/PO/GRN/issue; stok fisik dipertahankan
./scripts/reset_data.sh --reset-stock   # reset juga stok_fisik ke nilai seed (jika ada kolom seed)
```

## Yang di-reset (TRUNCATE ... RESTART IDENTITY CASCADE)
`stock_allocations`, `purchase_orders`, `purchase_order_items`, `goods_receipts`,
`goods_receipt_items`, `material_issues`, `material_issue_items`,
`warehouse_receipts`, `warehouse_receipt_items`, `warehouse_transfers`,
`warehouse_transfer_items`, `finance_payments`, `wa_pending_approvals`

+ `UPDATE master_material SET stok_allocated = 0`

## Yang DIPERTAHANKAN (jangan disentuh)
`master_material` (data & stok fisik), `master_warehouses`, `ai_settings`,
`ai_masking_rules`, `wa_users`, `wa_approval_rules`, `rab_proyek`

## Restore jika diperlukan
```bash
psql -h <host> -U <user> -d ai_integrator_test -f tmp_bak/backup_before_reset_YYYYMMDD_HHMMSS.sql
```

## Hasil eksekusi terakhir (2026-12-10 15:47)
- Backup: `tmp_bak/backup_before_reset_20261210_154702.sql` (151 KB)
- Semua tabel transaksi = 0 rows; master_material = 10 material, stok_fisik total 319, stok_allocated = 0