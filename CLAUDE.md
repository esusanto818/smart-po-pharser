# ISOLASI PROYEK: SMART PO PARSER
- HANYA akses database `ai_integrator_test` dan folder `/home/myadmin/integrator/smart-po-pharser`.
- DILARANG KERAS mengakses, men-query, atau melihat skema database `proyekGMN`, `proyekGMN_test`, atau `proyekGMN_dev`.
- Jika data/tabel tidak ditemukan di `ai_integrator_test`, hentikan pencarian dan laporkan apa adanya.

## 6. Hermes `erp-procurement` Script Contracts (DO NOT BREAK)
- **Database:** `ai_integrator_test` (`wa_users`, `goods_receipts`, `goods_receipt_items`, `master_material`).
- **Protected CLI Entrypoints:** `php/wa_submit_sj.php` and `php/wa_approve.php`.
- **Mandatory Output Tokens:** Never alter the status keywords printed by `wa_submit_sj.php` (`OK_SUBMITTED`, `DITOLAK`, `DUPLIKAT`, `DUPLIKAT_DRAF`, `TIDAK_COCOK`, `WARNING`) or `DRAF-XXXX` format, as Hermes parses these exact tokens to reply on WhatsApp.
