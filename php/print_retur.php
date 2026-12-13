<?php
require_once __DIR__ . '/db.php';
$pdo = getDbConnection();
$id = intval($_GET['id'] ?? 0);
if ($id <= 0) die('ID Retur tidak valid.');

$st = $pdo->prepare("UPDATE vendor_returns SET print_count = COALESCE(print_count, 0) + 1 WHERE id = :id RETURNING *");
$st->execute([':id' => $id]);
$r = $st->fetch(PDO::FETCH_ASSOC);
if (!$r) die('Dokumen retur tidak ditemukan.');

$pc = intval($r['print_count']);
$wm = ($pc === 1) ? 'ORIGINAL' : 'COPY (' . $pc . ')';
$wmColor = ($pc === 1) ? 'rgba(22, 163, 74, 0.13)' : 'rgba(220, 38, 38, 0.14)';
$badgeBg = ($pc === 1) ? '#15803d' : '#b45309';
$jenisLabel = ($r['jenis_retur'] === 'OVER_DELIVERY') ? 'RETUR LEBIH KIRIM (OVER-DELIVERY)' : 'RETUR TIDAK LOLOS QC (REJECT QC)';

$stIt = $pdo->prepare("SELECT * FROM vendor_return_items WHERE retur_id = :id ORDER BY id ASC");
$stIt->execute([':id' => $id]);
$items = $stIt->fetchAll(PDO::FETCH_ASSOC);
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="id"><head><meta charset="UTF-8"><title>Surat Jalan Retur - <?= h($r['no_retur']) ?></title>
<style>
  * { box-sizing: border-box; font-family: Arial, sans-serif; }
  body { margin: 0; padding: 24px; background: #f1f5f9; color: #0f172a; }
  .sheet { max-width: 820px; margin: 0 auto; background: #fff; padding: 32px; border: 1px solid #cbd5e1; }
  .watermark { position: fixed; top: 44%; left: 50%; transform: translate(-50%, -50%) rotate(-32deg); font-size: 84px; font-weight: 900; color: <?= $wmColor ?>; letter-spacing: 6px; pointer-events: none; z-index: 999; }
  .top-bar { max-width: 820px; margin: 0 auto 12px auto; display: flex; justify-content: space-between; align-items: center; }
  .header { display: flex; justify-content: space-between; border-bottom: 2px solid #0f172a; padding-bottom: 12px; margin-bottom: 16px; }
  .badge { padding: 4px 12px; border-radius: 4px; color: #fff; background: <?= $badgeBg ?>; font-weight: bold; font-size: 12px; }
  .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 16px; font-size: 13px; }
  .box { border: 1px solid #e2e8f0; padding: 10px; border-radius: 6px; background: #f8fafc; }
  table { width: 100%; border-collapse: collapse; font-size: 13px; margin-bottom: 18px; }
  th, td { border: 1px solid #cbd5e1; padding: 8px 10px; }
  th { background: #e2e8f0; text-align: left; }
  .sign { display: grid; grid-template-columns: repeat(3, 1fr); gap: 20px; margin-top: 34px; text-align: center; font-size: 12px; }
  .line { margin-top: 54px; border-top: 1px solid #334155; padding-top: 4px; }
  @media print { body { background: #fff; padding: 0; } .top-bar { display: none; } .sheet { border: none; } }
</style></head><body>
<div class="watermark"><?= h($wm) ?></div>
<div class="top-bar">
  <div>Cetakan ke-<strong><?= $pc ?></strong></div>
  <div style="display:flex;gap:8px;">
    <button onclick="window.print()" style="background:#0284c7;color:#fff;border:none;padding:8px 14px;border-radius:6px;font-weight:bold;cursor:pointer;">Cetak / Simpan PDF</button>
    <button onclick="window.close()" style="background:#475569;color:#fff;border:none;padding:8px 14px;border-radius:6px;font-weight:bold;cursor:pointer;">Tutup</button>
  </div>
</div>
<div class="sheet">
  <div class="header">
    <div><h2 style="margin:0;">SURAT JALAN RETUR VENDOR</h2><div style="font-size:13px;">No. Retur: <strong><?= h($r['no_retur']) ?></strong></div></div>
    <div style="text-align:right;"><span class="badge"><?= h($wm) ?></span><div style="font-size:11px;color:#64748b;margin-top:6px;"><?= date('d-m-Y H:i') ?> WIB</div></div>
  </div>
  <div class="grid">
    <div class="box"><div style="font-size:11px;color:#64748b;">DIKEMBALIKAN KEPADA VENDOR:</div><strong style="font-size:15px;"><?= h($r['nama_vendor']) ?></strong></div>
    <div class="box"><div>Kategori: <strong><?= h($jenisLabel) ?></strong></div><div>Ref. PO / SJ: <strong><?= h($r['no_po'] ?: '-') ?> / <?= h($r['no_surat_jalan'] ?: '-') ?></strong></div><div>Proyek: <strong><?= h($r['nama_proyek'] ?: '-') ?></strong></div></div>
  </div>
  <table><thead><tr><th>No</th><th>Kode</th><th>Nama Material</th><th style="text-align:right;">Qty Retur</th><th>Satuan</th><th>Keterangan / Alasan QC</th></tr></thead><tbody>
    <?php foreach ($items as $i => $it): ?>
    <tr><td><?= $i + 1 ?></td><td><?= h($it['kode_barang']) ?></td><td><?= h($it['nama_barang']) ?></td><td style="text-align:right;"><strong><?= number_format((float)$it['qty_retur'], 2, ',', '.') ?></strong></td><td><?= h($it['satuan']) ?></td><td><?= h($it['alasan_detail'] ?: $r['catatan']) ?></td></tr>
    <?php endforeach; ?>
  </tbody></table>
  <div class="sign">
    <div>Gudang / QC,<div class="line">Admin Warehouse & QC</div></div>
    <div>Supir / Pembawa Barang,<div class="line">Tanda Tangan & Nama Terang</div></div>
    <div>Diterima Vendor,<div class="line"><?= h($r['nama_vendor']) ?></div></div>
  </div>
</div>
<script>window.addEventListener('load', function(){ setTimeout(function(){ window.print(); }, 300); });</script>
</body></html>
