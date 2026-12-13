document.addEventListener('DOMContentLoaded', function () {
    var whrSel = document.getElementById('qcWhrSelect');
    var inspInp = document.getElementById('qcInspector');
    var catInp = document.getElementById('qcCatatan');
    var metaBox = document.getElementById('qcWhrMeta');
    var itemsBody = document.getElementById('qcItemsBody');
    var histBody = document.getElementById('qcHistoryBody');
    var statusBox = document.getElementById('qcStatusBox');
    var btnGoRetur = document.getElementById('btnGoRetur');
    var pendingList = [];

    async function loadQcData() {
        var r = await fetch('php/process_qc.php?action=list');
        var d = await r.json();
        if (d.status !== 'success') return;
        pendingList = d.pending_whr || [];
        whrSel.innerHTML = '<option value="">-- Pilih WHR Menunggu QC (' + pendingList.length + ') --</option>' +
            pendingList.map(function (w) {
                return '<option value="' + w.id + '">' + w.no_wh_receive + ' | SJ: ' + (w.no_surat_jalan || '-') + ' | ' + (w.nama_vendor || '-') + '</option>';
            }).join('');

        histBody.innerHTML = (d.history || []).map(function (h) {
            return '<tr><td><strong>' + h.no_qc + '</strong><br><small>' + h.waktu_qc + '</small></td>' +
                '<td><strong>' + h.no_wh_receive + '</strong><br><small>SJ: ' + (h.no_surat_jalan || '-') + ' | PO: ' + (h.no_po || '-') + '</small></td>' +
                '<td>' + (h.kode_gudang || '-') + '</td>' +
                '<td>' + h.ringkasan + '</td>' +
                '<td>' + (h.inspector || '-') + '</td></tr>';
        }).join('') || '<tr><td colspan="5" class="text-center">Belum ada riwayat pemeriksaan QC</td></tr>';
    }

    whrSel.addEventListener('change', function () {
        var w = pendingList.find(function (x) { return String(x.id) === String(whrSel.value); });
        if (!w) {
            metaBox.textContent = '';
            itemsBody.innerHTML = '<tr><td colspan="6" class="text-center">Pilih dokumen WHR di atas</td></tr>';
            return;
        }
        metaBox.innerHTML = 'Vendor: <strong>' + (w.nama_vendor || '-') + '</strong> &bull; No. SJ: <strong>' + (w.no_surat_jalan || '-') + '</strong> &bull; Gudang: <strong>' + w.kode_gudang + ' - ' + w.nama_gudang + '</strong>';
        itemsBody.innerHTML = (w.items || []).map(function (it) {
            var q = Number(it.qty_whr || 0);
            return '<tr data-kode="' + it.kode_barang + '" data-nama="' + it.nama_barang + '" data-sat="' + it.satuan + '" data-max="' + q + '">' +
                '<td>' + it.kode_barang + '</td>' +
                '<td>' + it.nama_barang + '</td>' +
                '<td class="num-right"><strong>' + q + ' ' + it.satuan + '</strong></td>' +
                '<td class="num-right"><input type="number" class="qc-good" min="0" max="' + q + '" step="any" value="' + q + '" style="width:95px;padding:5px;border-radius:6px;text-align:right;"></td>' +
                '<td class="num-right"><input type="number" class="qc-rej" min="0" max="' + q + '" step="any" value="0" style="width:95px;padding:5px;border-radius:6px;text-align:right;"></td>' +
                '<td><textarea class="qc-alasan" rows="2" placeholder="Alasan jika ada yang jelek..." style="width:100%;min-width:200px;padding:6px 8px;border-radius:6px;resize:vertical;"></textarea></td></tr>';
        }).join('');

        itemsBody.querySelectorAll('tr').forEach(function (tr) {
            var max = Number(tr.dataset.max || 0);
            var gd = tr.querySelector('.qc-good'), rj = tr.querySelector('.qc-rej');
            gd.addEventListener('input', function () {
                var v = Math.min(max, Math.max(0, parseFloat(gd.value) || 0));
                rj.value = Math.max(0, max - v);
            });
            rj.addEventListener('input', function () {
                var v = Math.min(max, Math.max(0, parseFloat(rj.value) || 0));
                gd.value = Math.max(0, max - v);
            });
        });
    });

    document.getElementById('btnSubmitQc').addEventListener('click', async function () {
        var whrId = whrSel.value;
        if (!whrId) { alert('Pilih dokumen WHR terlebih dahulu.'); return; }
        var items = [];
        itemsBody.querySelectorAll('tr[data-kode]').forEach(function (tr) {
            items.push({
                kode_barang: tr.dataset.kode,
                nama_barang: tr.dataset.nama,
                satuan: tr.dataset.sat,
                qty_good: parseFloat(tr.querySelector('.qc-good').value) || 0,
                qty_reject: parseFloat(tr.querySelector('.qc-rej').value) || 0,
                alasan_reject: tr.querySelector('.qc-alasan').value
            });
        });
        var r = await fetch('php/process_qc.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'submit_qc', wh_receipt_id: whrId, inspector: inspInp.value, catatan: catInp.value, items: items })
        });
        var j = await r.json();
        if (r.ok && j.status === 'success') {
            statusBox.innerHTML = '<div style="color:#22c55e;font-weight:bold;">✓ ' + j.message + '</div>';
            if (btnGoRetur) btnGoRetur.style.display = j.has_reject ? 'inline-block' : 'none';
            itemsBody.innerHTML = '<tr><td colspan="6" class="text-center">Pilih dokumen WHR berikutnya</td></tr>';
            loadQcData();
        } else {
            statusBox.innerHTML = '<div style="color:#ef4444;font-weight:bold;">⛔ ' + (j.message || 'Gagal simpan QC') + '</div>';
        }
    });

    loadQcData();
});
