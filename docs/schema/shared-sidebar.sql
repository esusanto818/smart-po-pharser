-- Schema definitions for shared-sidebar module
-- Query for unpaid_invoices badge - REKONSTRUKSI dari php/get_sidebar_badges.php:65-72
-- Note: finance_payments table is defined in finance-module.module.json
SELECT COUNT(*)
FROM purchase_orders po
WHERE (
    po.total_nilai
    - COALESCE((SELECT SUM(fp.jumlah) FROM finance_payments fp WHERE fp.po_id = po.id), 0)
) > 0;