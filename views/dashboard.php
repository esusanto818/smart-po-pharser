<?php
/**
 * Dashboard View - Smart PO Pharser
 * Displays KPI cards, health metrics, and stock monitoring data
 * with ambient cyan/blue lighting and glassmorphism styling
 */
require_once __DIR__ . '/../php/db.php';

header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - Smart PO Pharser</title>
    <link rel="stylesheet" href="../css/responsive-theme.css">
    <link rel="stylesheet" href="../css/theme.css">
    <link rel="stylesheet" href="../css/sidebar.css">
    <link rel="stylesheet" href="../css/app-theme.css">
    <script src="../js/theme.js"></script>
</head>
<body class="dashboard-scope">
    <div class="container">
        <header class="app-header">
            <h1>Dashboard Smart PO Pharser</h1>
            <p>Stok, PO, dan KPI Gudang dengan Pencahayaan Ambient</p>
        </header>

        <!-- Health Status Cards -->
        <section class="health-grid" style="margin-bottom: 24px;">
            <div class="dash-card health-card" style="padding:20px; margin:12px 0;">
                <div style="display:flex; justify-content:space-between; align-items:center;">
                    <h3 style="margin:0 0 8px; font-size:1.1rem;">Stok Tidak Ada</h3>
                    <span id="lowStockCount" class="badge" style="background:#ef4444; color:#fff; padding:4px 12px; border-radius:999px;">0</span>
                </div>
                <p style="margin:0; color:#94a3b8; font-size:0.9rem;">Item dengan stok mencurigakan rendah</p>
            </div>

            <div class="dash-card health-card" style="padding:20px; margin:12px 0;">
                <div style="display:flex; justify-content:space-between; align-items:center;">
                    <h3 style="margin:0 0 8px; font-size:1.1rem;">PO Menunggu GRN</h3>
                    <span id="pendingGRNCount" class="badge" style="background:#f59e0b; color:#fff; padding:4px 12px; border-radius:999px;">0</span>
                </div>
                <p style="margin:0; color:#94a3b8; font-size:0.9rem;">Purchase Order yang belum diterima barang</p>
            </div>

            <div class="dash-card health-card" style="padding:20px; margin:12px 0;">
                <div style="display:flex; justify-content:space-between; align-items:center;">
                    <h3 style="margin:0 0 8px; font-size:1.1rem;">Alokasi Aktif</h3>
                    <span id="activeAllocCount" class="badge" style="background:#3b82f6; color:#fff; padding:4px 12px; border-radius:999px;">0</span>
                </div>
                <p style="margin:0; color:#94a3b8; font-size:0.9rem;">Proyek dengan material dialokasikan</p>
            </div>
        </section>

        <!-- KPI Cards -->
        <section class="kpi-grid" style="margin-bottom: 24px;">
            <div class="dash-card kpi-card" style="padding:20px; margin:12px 0;">
                <div style="display:flex; align-items:center; gap:12px;">
                    <div style="width:48px; height:48px; border-radius:12px; background:linear-gradient(135deg, #06b6d4, #0ea5e9); display:flex; align-items:center; justify-content:center; color:#fff; font-size:1.5rem;">📦</div>
                    <div>
                        <div style="color:#94a3b8; font-size:0.8rem;">Total Material</div>
                        <div id="totalMaterials" style="font-size:1.8rem; font-weight:600; color:#fff;">0</div>
                    </div>
                </div>
            </div>

            <div class="dash-card kpi-card" style="padding:20px; margin:12px 0;">
                <div style="display:flex; align-items:center; gap:12px;">
                    <div style="width:48px; height:48px; border-radius:12px; background:linear-gradient(135deg, #10b981, #059669); display:flex; align-items:center; justify-content:center; color:#fff; font-size:1.5rem;">💰</div>
                    <div>
                        <div style="color:#94a3b8; font-size:0.8rem;">Total Nilai Stok</div>
                        <div id="totalStockValue" style="font-size:1.8rem; font-weight:600; color:#fff;">Rp 0</div>
                    </div>
                </div>
            </div>

            <div class="dash-card kpi-card" style="padding:20px; margin:12px 0;">
                <div style="display:flex; align-items:center; gap:12px;">
                    <div style="width:48px; height:48px; border-radius:12px; background:linear-gradient(135deg, #8b5cf6, #7c3aed); display:flex; align-items:center; justify-content:center; color:#fff; font-size:1.5rem;">📋</div>
                    <div>
                        <div style="color:#94a3b8; font-size:0.8rem;">PO Open</div>
                        <div id="openPOCount" style="font-size:1.8rem; font-weight:600; color:#fff;">0</div>
                    </div>
                </div>
            </div>

            <div class="dash-card kpi-card" style="padding:20px; margin:12px 0;">
                <div style="display:flex; align-items:center; gap:12px;">
                    <div style="width:48px; height:48px; border-radius:12px; background:linear-gradient(135deg, #06b6d4, #0284c7); display:flex; align-items:center; justify-content:center; color:#fff; font-size:1.5rem;">⚠️</div>
                    <div>
                        <div style="color:#94a3b8; font-size:0.8rem;">Backorder PO</div>
                        <div id="backorderTotal" style="font-size:1.8rem; font-weight:600; color:#fff;">0 rit</div>
                    </div>
                </div>
            </div>
        </section>

        <!-- Material Summary Table -->
        <div class="dash-card" style="padding:20px; margin:12px 0;">
            <h3 style="margin:0 0 16px; font-size:1.2rem;">Ringkasan Material & Stok</h3>
            <div class="table-responsive">
                <table>
                    <thead>
                        <tr>
                            <th style="text-align:left;">Kode</th>
                            <th style="text-align:left;">Material</th>
                            <th style="text-align:right;">Stok Fisik</th>
                            <th style="text-align:right;">Terpakai/Alokasi</th>
                            <th style="text-align:right;">Stok Free</th>
                            <th style="text-align:right;">Backorder</th>
                        </tr>
                    </thead>
                    <tbody id="materialSummaryTable">
                        <tr><td colspan="7" class="text-center" style="padding:24px; color:#94a3b8;">Memuat data material...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <script src="../js/sidebar.js"></script>
    <script src="../js/app.js"></script>
</body>
</html>