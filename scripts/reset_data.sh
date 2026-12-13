#!/usr/bin/env bash
# reset_data.sh — Reset data transaksi smart-po-pharser (aman & reusable)
# Hanya menyentuh database ai_integrator_test (isolasi proyek, lihat CLAUDE.md).
#
# Cara pakai:
#   ./scripts/reset_data.sh                 # reset transaksi + minta konfirmasi
#   ./scripts/reset_data.sh --yes           # tanpa konfirmasi
#   ./scripts/reset_data.sh --keep-stock    # reset alokasi/PO/GRN/issue, stok fisik dipertahankan
#   ./scripts/reset_data.sh --reset-stock   # sekaligus kembalikan stok_fisik ke nilai seed (jika ada kolom seed)
#
# Backup otomatis: tmp_bak/backup_before_reset_YYYYMMDD_HHMMSS.sql (pg_dump)
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"

cd "$PROJECT_DIR"
php php/reset_data.php "$@"