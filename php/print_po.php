<?php
require_once __DIR__ . '/db.php';
$pdo = getDbConnection();
$pdo->exec("ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS print_count INTEGER DEFAULT 0");

$poId = intval($_GET['id'] ?? 0);
if ($poId <= 0) { http_response_code(400); die('ID PO tidak valid.'); }

// Naikkan counter cetakan setiap kali dokumen dibuka untuk dicetak
$upd = $pdo->prepare("UPDATE purchase_orders SET print_count = COALESCE(print_count, 0) + 1 WHERE id = :id RETURNING *");
$upd->execute([':id' => $poId]);
$po = $upd->fetch(PDO::FETCH_ASSOC);
if (!$po) { http_response_code(404); die('Dokumen PO tidak ditemukan.'); }

$printCount = intval($po['print_count']);
$isOriginal = ($printCount === 1);
$watermarkText = $isOriginal ? 'ORIGINAL' : 'COPY (' . $printCount . ')';
$badgeColor = $isOriginal ? '#15803d' : '#b45309';
$wmColor = $isOriginal ? 'rgba(22, 163, 74, 0.13)' : 'rgba(220, 38, 38, 0.14)';

$stItems = $pdo->prepare("SELECT poi.*, COALESCE(mm.nama_barang, poi.kode_barang) AS nama_barang, COALESCE(mm.satuan, '') AS satuan FROM purchase_order_items poi LEFT JOIN master_material mm ON UPPER(TRIM(mm.kode_barang)) = UPPER(TRIM(poi.kode_barang)) WHERE poi.po_id = :id ORDER BY poi.id ASC");
$stItems->execute([':id' => $poId]);
$items = $stItems->fetchAll(PDO::FETCH_ASSOC);

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function rp($n) { return 'Rp ' . number_format((float)$n, 0, ',', '.'); }
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<title>Print PO - <?= h($po['no_po']) ?> (<?= h($watermarkText) ?>)</title>
<style>
  * { box-sizing: border-box; font-family: Arial, Helvetica, sans-serif; }
  body { margin: 0; padding: 24px; background: #f1f5f9; color: #0f172a; }
  .sheet { position: relative; max-width: 820px; margin: 0 auto; background: #fff; padding: 32px 36px; border: 1px solid #cbd5e1; box-shadow: 0 4px 16px rgba(0,0,0,0.08); overflow: hidden; }
  .watermark { position: fixed; top: 44%; left: 50%; transform: translate(-50%, -50%) rotate(-32deg); font-size: 86px; font-weight: 900; color: <?= $wmColor ?>; letter-spacing: 6px; pointer-events: none; z-index: 999; white-space: nowrap; user-select: none; }
  .top-bar { max-width: 820px; margin: 0 auto 14px auto; display: flex; justify-content: space-between; align-items: center; }
  .btn-print { background: #0284c7; color: #fff; border: none; padding: 9px 16px; border-radius: 6px; font-weight: bold; cursor: pointer; }
  .header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid #0f172a; padding-bottom: 14px; margin-bottom: 18px; }
  .doc-badge { display: inline-block; padding: 4px 12px; border-radius: 4px; color: #fff; background: <?= $badgeColor ?>; font-weight: bold; font-size: 12px; letter-spacing: 1px; }
  .meta-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 18px; font-size: 13px; }
  .meta-box { border: 1px solid #e2e8f0; padding: 10px 12px; border-radius: 6px; background: #f8fafc; }
  table { width: 100%; border-collapse: collapse; font-size: 13px; margin-bottom: 18px; }
  th, td { border: 1px solid #cbd5e1; padding: 8px 10px; }
  th { background: #e2e8f0; text-align: left; }
  .num { text-align: right; }
  .sign-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 20px; margin-top: 34px; text-align: center; font-size: 12px; }
  .sign-line { margin-top: 56px; border-top: 1px solid #334155; padding-top: 4px; }
  @media print {
    body { background: #fff; padding: 0; }
    .top-bar { display: none !important; }
    .sheet { border: none; box-shadow: none; max-width: 100%; padding: 12px; }
  }
</style>
</head>
<body>
<div class="watermark"><?= h($watermarkText) ?></div>
<div class="top-bar">
  <div>Cetakan ke-<strong><?= $printCount ?></strong> &bull; Status: <strong><?= h($po['status']) ?></strong></div>
  <div style="display:flex;gap:8px;"><button class="btn-print" onclick="window.print()">Cetak / Simpan PDF</button><button type="button" onclick="window.close()" style="background:#475569;color:#fff;border:none;padding:9px 16px;border-radius:6px;font-weight:bold;cursor:pointer;">Tutup</button></div>
</div>
<div class="sheet">
  <div class="header">
    <div>
      <h2 style="margin:0 0 4px 0;">PURCHASE ORDER (PO)</h2>
      <div style="font-size:13px;color:#475569;">No. Dokumen: <strong><?= h($po['no_po']) ?></strong></div>
    </div>
    <div style="text-align:right;">
      <span class="doc-badge"><?= h($watermarkText) ?></span>
      <div style="font-size:11px;color:#64748b;margin-top:6px;">Dicetak: <?= date('d-m-Y H:i:s') ?> WIB</div>
    </div>
  </div>
  <div class="meta-grid">
    <div class="meta-box">
      <div style="color:#64748b;font-size:11px;">KEPADA VENDOR / SUPPLIER:</div>
      <div style="font-size:15px;font-weight:bold;margin-top:2px;"><?= h($po['nama_vendor']) ?></div>
    </div>
    <div class="meta-box">
      <div>Proyek: <strong><?= h($po['nama_proyek']) ?></strong></div>
      <div>Target Kirim: <strong><?= h($po['tanggal_kirim'] ?: 'Segera') ?></strong></div>
      <div>Status PO: <strong><?= h($po['status']) ?></strong></div>
    </div>
  </div>
  <table>
    <thead><tr>
      <th style="width:36px;">No</th><th>Kode</th><th>Nama Material</th>
      <th class="num">Qty PO</th><th>Satuan</th><th class="num">Harga Satuan</th><th class="num">Subtotal</th>
    </tr></thead>
    <tbody>
      <?php $grand = 0; foreach ($items as $i => $it): $sub = floatval($it['qty']) * floatval($it['harga_satuan']); $grand += $sub; ?>
      <tr>
        <td><?= $i + 1 ?></td>
        <td><?= h($it['kode_barang']) ?></td>
        <td><?= h($it['nama_barang']) ?></td>
        <td class="num"><strong><?= number_format((float)$it['qty'], 2, ',', '.') ?></strong></td>
        <td><?= h($it['satuan']) ?></td>
        <td class="num"><?= rp($it['harga_satuan']) ?></td>
        <td class="num"><strong><?= rp($sub) ?></strong></td>
      </tr>
      <?php endforeach; ?>
      <tr>
        <td colspan="6" class="num"><strong>TOTAL NILAI PURCHASE ORDER</strong></td>
        <td class="num" style="font-size:14px;"><strong><?= rp($grand ?: $po['total_nilai']) ?></strong></td>
      </tr>
    </tbody>
  </table>
  <div class="sign-grid">
    <div>Dibuat Oleh (Purchasing),<div class="sign-line">Admin Procurement</div></div>
    <div>Disetujui Oleh,<div class="sign-line">Project / Finance Manager</div></div>
    <div>Konfirmasi Vendor,<div class="sign-line"><?= h($po['nama_vendor']) ?></div></div>
  </div>
</div>
<script>window.addEventListener('load', function(){ setTimeout(function(){ window.print(); }, 300); });</script>
</body>
</html>
