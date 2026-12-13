document.addEventListener('DOMContentLoaded', function () {
    var whrSel = document.getElementById('retPoSelect');
    var sjInp = document.getElementById('retSjInput');
    var sjList = document.getElementById('retSjDatalist');
    var jenisSel = document.getElementById('retJenis');
    var vendorInp = document.getElementById('retVendor');
    var proyekInp = document.getElementById('retProyek');
    var potongChk = document.getElementById('retPotongStok');
    var itemsBody = document.getElementById('retItemsBody');
    var histBody = document.getElementById('retHistoryBody');
    var logsBody = document.getElementById('retLogsBody');
    var statusBox = document.getElementById('retStatusBox');

    var whrList = [], whStocks = [];
    jenisSel.value = 'REJECT_QC';

    function addRow(pref) {
        pref = pref || {};
        var tr = document.createElement('tr');
        var opts = whStocks.map(function (m) {
            var sel = pref.kode_barang === m.kode_barang ? ' selected' : '';
            return '<option value="' + m.kode_barang + '" data-nama="' + m.nama_barang + '" data-sat="' + m.satuan + '" data-whid="' + m.warehouse_id + '"' + sel + '>[' + m.kode_gudang + '] ' + m.kode_barang + ' - ' + m.nama_barang + ' (Stok WHR: ' + m.stok_fisik + ')</option>';
        }).join('');
        tr.innerHTML = '<td><select class="ret-mat" style="width:100%;padding:6px;border-radius:6px;"><option value="">-- Pilih Material di Gudang WHR --</option>' + opts + '</select></td>' +
            '<td class="num-right"><input type="number" class="ret-qty" min="0.01" step="any" value="' + (pref.qty || '') + '" style="width:95px;padding:6px;border-radius:6px;text-align:right;"></td>' +
            '<td><input type="text" class="ret-sat" value="' + (pref.satuan || '') + '" readonly style="width:80px;padding:6px;border-radius:6px;"></td>' +
            '<td><textarea class="ret-alasan" rows="2" placeholder="Mis: Tidak lolos QC / Lebih kirim..." style="width:100%;min-width:200px;padding:6px 8px;border-radius:6px;resize:vertical;">' + (pref.alasan || '') + '</textarea></td>' +
            '<td><button type="button" class="btn btn-secondary btn-sm btn-del-row">Hapus</button></td>';
        var matSel = tr.querySelector('.ret-mat'), satInp = tr.querySelector('.ret-sat');
        matSel.addEventListener('change', function () {
            var opt = matSel.options[matSel.selectedIndex];
            satInp.value = (opt && opt.dataset && opt.dataset.sat) || '';
        });
        tr.querySelector('.btn-del-row').addEventListener('click', function () { tr.remove(); });
        itemsBody.appendChild(tr);
    }

    function applyWhrSelection(w) {
        if (!w) return;
        if (sjInp) sjInp.value = w.no_surat_jalan || '';
        vendorInp.value = w.nama_vendor || '';
        proyekInp.value = w.nama_proyek || '';
        itemsBody.innerHTML = '';
        (w.items || []).forEach(function (it) {
            var qRej = Number(it.qty_reject || 0);
            addRow({ kode_barang: it.kode_barang, satuan: it.satuan, qty: qRej > 0 ? qRej : '', alasan: it.alasan_reject || '' });
        });
        if (itemsBody.children.length === 0) addRow();
    }
    async function loadData() {
        var r = await fetch('php/process_retur.php?action=list');
        var d = await r.json();
        if (d.status !== 'success') return;
        whrList = d.whr_list || [];
        whStocks = d.wh_stocks || [];

        whrSel.innerHTML = '<option value="">-- Pilih Dokumen WHR (' + whrList.length + ') --</option>' +
            whrList.map(function (w) {
                return '<option value="' + w.id + '">' + w.no_wh_receive + ' | SJ: ' + (w.no_surat_jalan || '-') + ' (' + (w.nama_vendor || '-') + ')</option>';
            }).join('');

        if (sjList) {
            sjList.innerHTML = whrList.filter(function (w) { return w.no_surat_jalan; }).map(function (w) {
                return '<option value="' + w.no_surat_jalan + '">' + w.no_wh_receive + ' - ' + (w.nama_vendor || '') + '</option>';
            }).join('');
        }

        if (itemsBody.children.length === 0) addRow();

        histBody.innerHTML = (d.returns || []).map(function (rt) {
            var badge = rt.jenis_retur === 'OVER_DELIVERY' ? '<span class="badge-kurang">Lebih Kirim</span>' : '<span class="badge-tidak-ada">Tidak Lolos QC</span>';
            var st = String(rt.status_retur || 'SIAP_KIRIM').toUpperCase();
            var stBadge = '<span class="badge-kurang">Siap Kirim ke Vendor</span>';
            var nextBtns = '<button type="button" class="btn btn-warning btn-sm btn-rtr-status" data-id="' + rt.id + '" data-st="TUNGGU_PENGGANTI" style="background:#d97706;color:#fff;border:none;">Kirim ke Vendor</button>';
            if (st === 'TUNGGU_PENGGANTI') {
                stBadge = '<span class="badge-kurang" style="background:#1d4ed8;color:#fff;">Dikirim • Tunggu Pengganti</span>';
                nextBtns = '<button type="button" class="btn btn-success btn-sm btn-rtr-status" data-id="' + rt.id + '" data-st="SELESAI_DIGANTI">Pengganti Diterima</button>' +
                           '<button type="button" class="btn btn-secondary btn-sm btn-rtr-status" data-id="' + rt.id + '" data-st="SELESAI_POTONG_NOTA">Selesai (Potong Nota)</button>';
            } else if (st === 'SELESAI_DIGANTI') {
                stBadge = '<span class="badge-cukup">Selesai • Diganti Vendor</span>';
                nextBtns = '';
            } else if (st === 'SELESAI_POTONG_NOTA') {
                var nrTxt = Number(rt.nilai_retur || 0) > 0 ? ' (Rp ' + Number(rt.nilai_retur).toLocaleString('id-ID') + ')' : '';
                stBadge = '<span class="badge-cukup">Selesai • Potong Tagihan' + nrTxt + '</span>';
                nextBtns = '';
            }
            var pc = Number(rt.print_count || 0), prtLbl = pc === 0 ? 'Print SJ (Original)' : 'Print SJ (Copy ' + (pc + 1) + ')';
            return '<tr><td><strong>' + rt.no_retur + '</strong><br><small>' + rt.waktu_buat + '</small></td>' +
                '<td>' + badge + '</td>' +
                '<td><strong>' + rt.nama_vendor + '</strong><br><small>WHR: ' + (rt.no_wh_receive || '-') + ' | SJ: ' + (rt.no_surat_jalan || '-') + '</small></td>' +
                '<td>' + rt.daftar_item + '</td>' +
                '<td>' + stBadge + '</td>' +
                '<td><div style="display:flex;flex-wrap:wrap;gap:4px;">' + nextBtns + '<button type="button" class="btn btn-info btn-sm btn-print-rtr" data-id="' + rt.id + '">' + prtLbl + '</button></div></td></tr>';
        }).join('') || '<tr><td colspan="6" class="text-center">Belum ada data retur vendor</td></tr>';

        if (logsBody) {
            logsBody.innerHTML = (d.logs || []).map(function (lg) {
                return '<tr><td><small>' + lg.waktu_log + '</small></td>' +
                    '<td><strong>' + lg.no_retur + '</strong></td>' +
                    '<td><span class="badge-cukup">' + lg.aksi + '</span></td>' +
                    '<td>' + lg.keterangan + '</td></tr>';
            }).join('') || '<tr><td colspan="4" class="text-center">Belum ada log aktivitas retur</td></tr>';
        }
    }

    whrSel.addEventListener('change', function () {
        var w = whrList.find(function (x) { return String(x.id) === String(whrSel.value); });
        applyWhrSelection(w);
    });

    if (sjInp) {
        sjInp.addEventListener('input', function () {
            var val = String(sjInp.value || '').trim().toLowerCase();
            var w = whrList.find(function (x) { return String(x.no_surat_jalan || '').trim().toLowerCase() === val; });
            if (w) { whrSel.value = String(w.id); applyWhrSelection(w); }
        });
    }

    document.getElementById('btnAddReturRow').addEventListener('click', function () { addRow(); });

    document.getElementById('btnSubmitRetur').addEventListener('click', async function () {
        var items = [];
        var selectedWhId = 1;
        itemsBody.querySelectorAll('tr').forEach(function (tr) {
            var sel = tr.querySelector('.ret-mat'), opt = sel.options[sel.selectedIndex], qty = parseFloat(tr.querySelector('.ret-qty').value);
            if (opt && opt.dataset && opt.dataset.whid) selectedWhId = Number(opt.dataset.whid);
            if (sel.value && qty > 0) items.push({ kode_barang: sel.value, nama_barang: (opt && opt.dataset && opt.dataset.nama) || sel.value, qty_retur: qty, satuan: tr.querySelector('.ret-sat').value, alasan_detail: tr.querySelector('.ret-alasan').value });
        });
        var w = whrList.find(function (x) { return String(x.id) === String(whrSel.value); });
        var res = await fetch('php/process_retur.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'create', wh_receipt_id: w ? w.id : null, no_wh_receive: w ? w.no_wh_receive : '', warehouse_id: w ? w.warehouse_id : selectedWhId, no_po: w ? w.no_po : '', no_surat_jalan: sjInp ? sjInp.value.trim() : '', nama_proyek: proyekInp.value, nama_vendor: vendorInp.value, jenis_retur: jenisSel.value, potong_stok: potongChk.checked, items: items })
        });
        var j = await res.json();
        if (res.ok && j.status === 'success') { statusBox.innerHTML = '<div style="color:#22c55e;font-weight:bold;">✓ ' + j.message + '</div>'; itemsBody.innerHTML = ''; loadData(); }
        else { statusBox.innerHTML = '<div style="color:#ef4444;font-weight:bold;">⛔ ' + (j.message || 'Gagal menyimpan retur') + '</div>'; }
    });

    histBody.addEventListener('click', async function (e) {
        if (e.target.classList.contains('btn-print-rtr')) { window.open('php/print_retur.php?id=' + encodeURIComponent(e.target.dataset.id), '_blank'); setTimeout(loadData, 700); }
        if (e.target.classList.contains('btn-rtr-status')) {
            var id = e.target.dataset.id, st = e.target.dataset.st;
            var msg = st === 'TUNGGU_PENGGANTI' ? 'Tandai barang retur sudah dikirim ke vendor (Menunggu Pengganti)?' : (st === 'SELESAI_DIGANTI' ? 'Konfirmasi barang pengganti diterima? Stok gudang WHR akan otomatis bertambah kembali.' : 'Tandai retur selesai melalui potong tagihan vendor?');
            if (!confirm(msg)) return;
            e.target.disabled = true;
            var r = await fetch('php/process_retur.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'update_status', id: id, status_retur: st }) });
            var j = await r.json();
            if (r.ok && j.status === 'success') { statusBox.innerHTML = '<div style="color:#22c55e;font-weight:bold;">✓ ' + j.message + '</div>'; loadData(); }
            else { alert(j.message || 'Gagal memperbarui status'); e.target.disabled = false; }
        }
    });

    loadData();
});
