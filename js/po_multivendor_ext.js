(function () {
    function fmtRp(v) { return 'Rp ' + Number(v || 0).toLocaleString('id-ID'); }
    function esc(s) { var d = document.createElement('div'); d.textContent = String(s == null ? '' : s); return d.innerHTML; }

    function getLimit(kode, fallbackPrice) {
        var cfg = (window.currentVendorRecs && window.currentVendorRecs.config) || {};
        var tol = Number(cfg.pct !== undefined ? cfg.pct : 5);
        var det = (window.currentBatchItems && window.currentBatchItems[kode]) || {};
        var highest = Number(det.highest_price || det.base_price || fallbackPrice || 0);
        var maxAllowed = highest > 0 ? Math.round(highest * (1 + tol / 100)) : 0;
        return { tol: tol, highest: highest, maxAllowed: maxAllowed };
    }

    function closeAllModals() {
        window.multiVendorMode = false;
        var modal = document.getElementById('poModal');
        var mvWin = document.getElementById('poMultiWizardModal');
        if (modal) modal.style.display = 'none';
        if (mvWin) mvWin.style.display = 'none';
    }
    function enhanceSingleTable() {
        var tbody = document.getElementById('poModalItemsBody');
        if (!tbody || window.multiVendorMode) return;
        var rows = tbody.querySelectorAll('tr'), total = 0;
        rows.forEach(function (tr) {
            var cells = tr.querySelectorAll('td');
            if (cells.length < 8) return;
            var kode = cells[0].textContent.trim(), nama = cells[1].textContent.trim();
            var qtyInp = cells[3].querySelector('input'), qty = parseFloat(qtyInp ? qtyInp.value : 0) || 0;
            var rawPrice = Number(String(cells[6].textContent).replace(/[^\d]/g, '')) || 0;
            var lim = getLimit(kode, rawPrice), priceInp = cells[6].querySelector('input');
            if (!priceInp) {
                cells[6].innerHTML = '<input type="number" class="single-price-inp" data-kode="' + esc(kode) + '" data-nama="' + esc(nama) + '" min="1" step="any" value="' + rawPrice + '" style="width:120px;padding:4px 6px;border:1px solid #475569;border-radius:6px;background:#1e293b;color:#f8fafc;text-align:right;"><div style="font-size:11px;color:#94a3b8;">Maks: ' + fmtRp(lim.maxAllowed) + '</div>';
                priceInp = cells[6].querySelector('input');
                priceInp.addEventListener('input', enhanceSingleTable);
            }
            if (qtyInp && !qtyInp.dataset.extBound) { qtyInp.dataset.extBound = '1'; qtyInp.addEventListener('input', function () { setTimeout(enhanceSingleTable, 15); }); }
            var sub = qty * (parseFloat(priceInp.value) || 0);
            cells[7].innerHTML = '<strong>' + fmtRp(sub) + '</strong>';
            total += sub;
        });
        var totEl = document.getElementById('poModalTotal');
        if (totEl && rows.length > 0 && rows[0].querySelectorAll('td').length >= 8) totEl.textContent = fmtRp(total);
        validateSingle();
    }

    function validateSingle() {
        var alertEl = document.getElementById('poSinglePriceValidationAlert'), btn = document.getElementById('btnSubmitPO'), errs = [];
        document.querySelectorAll('.single-price-inp').forEach(function (inp) {
            var val = parseFloat(inp.value), lim = getLimit(inp.dataset.kode, val);
            if (isNaN(val) || val <= 0) { inp.style.borderColor = '#ef4444'; errs.push(inp.dataset.nama + ': Harga harus > 0.'); }
            else if (lim.maxAllowed > 0 && val > lim.maxAllowed) { inp.style.borderColor = '#ef4444'; errs.push(inp.dataset.nama + ': Harga ' + fmtRp(val) + ' melebihi maks ' + fmtRp(lim.maxAllowed) + ' (termahal ' + fmtRp(lim.highest) + ' + ' + lim.tol + '%).'); }
            else { inp.style.borderColor = '#22c55e'; }
        });
        if (alertEl) { alertEl.style.display = errs.length ? 'block' : 'none'; alertEl.innerHTML = errs.length ? '<strong>Batas Harga Terlampaui:</strong><br>' + errs.map(esc).join('<br>') : ''; }
        if (btn) btn.disabled = errs.length > 0;
        return errs.length === 0;
    }
    function ensureWizardModal() {
        var existing = document.getElementById('poMultiWizardModal');
        if (existing) return existing;
        var div = document.createElement('div');
        div.id = 'poMultiWizardModal';
        div.style.cssText = 'display:none;position:fixed;inset:0;background:rgba(2,6,23,0.85);z-index:10050;align-items:center;justify-content:center;padding:16px;';
        div.innerHTML = '<div style="background:#1e293b;border:1px solid #334155;border-radius:12px;width:100%;max-width:760px;max-height:90vh;overflow-y:auto;padding:20px;color:#f8fafc;box-shadow:0 20px 45px rgba(0,0,0,0.6);">' +
            '<div style="display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid #334155;padding-bottom:12px;margin-bottom:14px;">' +
            '<div><span id="mvWizStepBadge" style="background:#0284c7;color:#fff;padding:3px 10px;border-radius:999px;font-size:12px;font-weight:700;">PO 1 dari 2</span>' +
            '<h3 style="margin:6px 0 0 0;font-size:18px;">Buat Purchase Order — <span id="mvWizVendorTitle" style="color:#38bdf8;">-</span></h3></div>' +
            '<button type="button" id="btnMvWizCloseX" style="background:transparent;border:none;color:#94a3b8;font-size:22px;cursor:pointer;">&times;</button></div>' +
            '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px;margin-bottom:14px;background:#0f172a;padding:12px;border-radius:8px;border:1px solid #334155;">' +
            '<div><small style="color:#94a3b8;">Nama Proyek</small><div id="mvWizProyek" style="font-weight:700;">-</div></div>' +
            '<div><small style="color:#94a3b8;">Vendor PO Ini</small><div id="mvWizVendorBox" style="font-weight:700;color:#38bdf8;">-</div></div>' +
            '<div><small style="color:#94a3b8;">Total PO Ini</small><div id="mvWizTotalBox" style="font-weight:700;color:#22c55e;font-size:16px;">Rp 0</div></div></div>' +
            '<div id="mvWizRoadmap" style="display:flex;flex-direction:column;gap:6px;margin-bottom:14px;background:#0f172a;padding:10px 12px;border-radius:8px;border:1px solid #334155;"></div><div id="mvWizAlert" style="display:none;margin-bottom:12px;padding:10px 12px;border-radius:6px;background:#7f1d1d;border:1px solid #ef4444;color:#fee2e2;font-size:13px;"></div>' +
            '<div class="table-responsive"><table><thead><tr><th class="text-left">Kode</th><th class="text-left">Material</th><th class="num-right">Kebutuhan</th><th class="num-right">Qty PO (editable)</th><th class="num-right">Harga Satuan (editable)</th><th class="num-right">Subtotal</th></tr></thead><tbody id="mvWizBody"></tbody></table></div>' +
            '<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-top:16px;padding-top:12px;border-top:1px solid #334155;">' +
            '<div class="btn-group"><button type="button" id="btnMvWizBackSingle" class="btn btn-secondary btn-sm">← Kembali ke 1 Vendor</button><button type="button" id="btnMvWizCancel" class="btn btn-secondary btn-sm">Batal</button></div>' +
            '<div class="btn-group"><button type="button" id="btnMvWizPrev" class="btn btn-secondary" style="display:none;">← PO Sebelumnya</button><button type="button" id="btnMvWizSaveNext" class="btn btn-primary">Simpan PO Ini & Lanjut →</button></div></div></div>';
        document.body.appendChild(div);
        return div;
    }

    function renderWizardRoadmap() {
        var box = document.getElementById('mvWizRoadmap');
        var groups = window.mvGroupsEditable || [];
        var curIdx = window.mvWizardIdx || 0;
        if (!box || !groups.length) return;
        box.innerHTML = '<div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;color:#94a3b8;margin-bottom:2px;">Ringkasan Seluruh Dokumen PO (' + groups.length + ' Vendor):</div>' +
            groups.map(function (g, i) {
                var isCur = (i === curIdx);
                var sub = g.items.reduce(function (s, it) { return s + (Number(it.qty_po) * Number(it.harga)); }, 0);
                var itemTxt = g.items.map(function (it) { return esc(it.nama_material) + ' (' + it.qty_po + ' ' + esc(it.satuan) + ')'; }).join(', ');
                var badge = g.saved ? '<span style="background:#16a34a;color:#fff;padding:1px 7px;border-radius:4px;font-size:11px;">✓ Tersimpan</span>'
                    : (isCur ? '<span style="background:#0284c7;color:#fff;padding:1px 7px;border-radius:4px;font-size:11px;">● Aktif Sekarang</span>'
                    : '<span style="background:#334155;color:#cbd5e1;padding:1px 7px;border-radius:4px;font-size:11px;">○ Langkah Berikutnya</span>');
                var border = isCur ? '1px solid #38bdf8' : '1px solid #1e293b';
                var bg = isCur ? 'rgba(14,165,233,0.12)' : 'rgba(15,23,42,0.6)';
                return '<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px;padding:6px 10px;border-radius:6px;border:' + border + ';background:' + bg + ';font-size:12px;">' +
                    '<div><strong>PO #' + (i + 1) + ' — ' + esc(g.vendor) + '</strong> ' + badge + '<div style="color:#cbd5e1;margin-top:2px;">Material: ' + itemTxt + '</div></div>' +
                    '<div style="font-weight:700;color:' + (isCur ? '#38bdf8' : '#94a3b8') + ';">' + fmtRp(sub) + '</div></div>';
            }).join('');
    }

    function openWizardStep(idx) {
        var groups = window.mvGroupsEditable || [];
        if (!groups.length || !groups[idx]) return;
        window.mvWizardIdx = idx;
        var g = groups[idx], totalSteps = groups.length, win = ensureWizardModal();
        var mainModal = document.getElementById('poModal');
        if (mainModal) mainModal.style.display = 'none';
        win.style.display = 'flex';
        document.getElementById('mvWizStepBadge').textContent = 'Jendela PO ' + (idx + 1) + ' dari ' + totalSteps + (g.saved ? ' ✓ Tersimpan' : '');
        document.getElementById('mvWizVendorTitle').textContent = g.vendor;
        document.getElementById('mvWizVendorBox').textContent = g.vendor;
        document.getElementById('mvWizProyek').textContent = (document.getElementById('poModalProyek') && document.getElementById('poModalProyek').textContent) || '-';
        var tbody = document.getElementById('mvWizBody');
        tbody.innerHTML = g.items.map(function (it, ii) {
            return '<tr><td class="text-left">' + esc(it.kode_barang) + '</td><td class="text-left">' + esc(it.nama_material) + '</td><td class="num-right"><strong>' + it.qty + ' ' + esc(it.satuan) + '</strong></td>' +
                '<td class="num-right"><input type="number" class="wiz-qty" data-ii="' + ii + '" min="' + it.qty + '" step="any" value="' + it.qty_po + '" style="width:85px;padding:4px 6px;border:1px solid #475569;border-radius:6px;background:#0f172a;color:#fff;text-align:right;"></td>' +
                '<td class="num-right"><input type="number" class="wiz-prc" data-ii="' + ii + '" min="1" step="any" value="' + it.harga + '" style="width:120px;padding:4px 6px;border:1px solid #475569;border-radius:6px;background:#0f172a;color:#fff;text-align:right;"><div style="font-size:11px;color:#94a3b8;">Maks: ' + fmtRp(it.maxAllowed) + '</div></td>' +
                '<td class="num-right" id="wizSub-' + ii + '"><strong>' + fmtRp(it.qty_po * it.harga) + '</strong></td></tr>';
        }).join('');
        var prevBtn = document.getElementById('btnMvWizPrev'), nextBtn = document.getElementById('btnMvWizSaveNext');
        if (prevBtn) prevBtn.style.display = idx > 0 ? 'inline-block' : 'none';
        if (nextBtn) nextBtn.textContent = (idx + 1 < totalSteps) ? ('Simpan PO #' + (idx + 1) + ' & Lanjut ke PO #' + (idx + 2) + ' →') : ('Simpan PO #' + (idx + 1) + ' & Selesai ✓');
        tbody.querySelectorAll('.wiz-qty, .wiz-prc').forEach(function (inp) { inp.addEventListener('input', recalcWizardStep); });
        recalcWizardStep();
        renderWizardRoadmap();
    }
    function recalcWizardStep() {
        var idx = window.mvWizardIdx || 0, g = (window.mvGroupsEditable || [])[idx];
        if (!g) return false;
        var alertEl = document.getElementById('mvWizAlert'), btn = document.getElementById('btnMvWizSaveNext'), tot = 0, errs = [];
        g.items.forEach(function (it, ii) {
            var qInp = document.querySelector('.wiz-qty[data-ii="' + ii + '"]'), pInp = document.querySelector('.wiz-prc[data-ii="' + ii + '"]');
            var q = parseFloat(qInp ? qInp.value : 0) || 0, p = parseFloat(pInp ? pInp.value : 0) || 0;
            it.qty_po = q; it.harga = p;
            if (q < Number(it.qty)) { if (qInp) qInp.style.borderColor = '#ef4444'; errs.push(it.nama_material + ': Qty minimal ' + it.qty); } else if (qInp) qInp.style.borderColor = '#22c55e';
            if (p <= 0 || (it.maxAllowed > 0 && p > it.maxAllowed)) { if (pInp) pInp.style.borderColor = '#ef4444'; errs.push(it.nama_material + ': Harga ' + fmtRp(p) + ' melebihi maks ' + fmtRp(it.maxAllowed) + ' (termahal ' + fmtRp(it.highest) + ' + ' + it.tol + '%)'); } else if (pInp) pInp.style.borderColor = '#22c55e';
            var sub = q * p; tot += sub;
            var sc = document.getElementById('wizSub-' + ii); if (sc) sc.innerHTML = '<strong>' + fmtRp(sub) + '</strong>';
        });
        var totBox = document.getElementById('mvWizTotalBox'); if (totBox) totBox.textContent = fmtRp(tot);
        renderWizardRoadmap();
        if (alertEl) { alertEl.style.display = errs.length ? 'block' : 'none'; alertEl.innerHTML = errs.length ? '<strong>Validasi Gagal:</strong><br>' + errs.map(esc).join('<br>') : ''; }
        if (btn) btn.disabled = errs.length > 0;
        return errs.length === 0;
    }

    async function saveCurrentWizardPO() {
        if (!recalcWizardStep()) return;
        var idx = window.mvWizardIdx || 0, groups = window.mvGroupsEditable || [], g = groups[idx];
        if (!g) return;
        var btn = document.getElementById('btnMvWizSaveNext'), orig = btn.textContent;
        btn.disabled = true; btn.textContent = 'Menyimpan PO #' + (idx + 1) + '...';
        try {
            var namaProyek = (document.getElementById('poModalProyek') && document.getElementById('poModalProyek').textContent) || '';
            var tanggalKirim = (document.getElementById('outTanggal') && document.getElementById('outTanggal').textContent) || '';
            var payload = { action_type: 'RELEASE_PO', audit: { nama_proyek: namaProyek, tanggal_kirim: (tanggalKirim && tanggalKirim !== 'Tidak disebutkan') ? tanggalKirim : null, nama_vendor: g.vendor, total_estimasi_harga: g.items.reduce(function (s, i) { return s + (i.qty_po * i.harga); }, 0), items: g.items.map(function (i) { return { kode_barang: i.kode_barang, nama_barang: i.nama_material, qty_po: i.qty_po, qty_kebutuhan_proyek: Number(i.qty), harga_satuan: i.harga, satuan: i.satuan, vendor: g.vendor }; }) } };
            var res = await fetch('php/release_po.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
            var json = await res.json();
            if (!res.ok || json.status !== 'success') throw new Error(json.message || 'Gagal menyimpan PO');
            g.saved = true;
            var refreshBtn = document.getElementById('btnRefreshMonitor'); if (refreshBtn) refreshBtn.click();
            if (idx + 1 < groups.length) { openWizardStep(idx + 1); }
            else { alert('Semua ' + groups.length + ' dokumen PO terpisah berhasil disimpan!'); closeAllModals(); }
        } catch (err) { alert('Gagal menyimpan PO ' + g.vendor + ': ' + err.message); btn.disabled = false; btn.textContent = orig; }
    }

    document.addEventListener('DOMContentLoaded', function () {
        var tbody = document.getElementById('poModalItemsBody');
        if (tbody) new MutationObserver(function () { enhanceSingleTable(); }).observe(tbody, { childList: true });
        document.addEventListener('click', function (e) {
            var id = e.target && e.target.id;
            if (!id) return;
            if (id === 'btnSplitMultiVendor') {
                e.preventDefault(); e.stopImmediatePropagation();
                var groups = (window.currentVendorRecs && window.currentVendorRecs.multi_vendor_groups) || [];
                window.mvGroupsEditable = groups.map(function (g) { return { vendor: g.vendor, saved: false, items: (g.items || []).map(function (it) { var lim = getLimit(it.kode_barang, it.harga); return Object.assign({}, it, { qty_po: Number(it.qty), harga: Number(it.harga), highest: lim.highest, maxAllowed: lim.maxAllowed, tol: lim.tol }); }) }; });
                window.multiVendorMode = true;
                openWizardStep(0);
            }
            if (id === 'btnMvWizPrev' && (window.mvWizardIdx || 0) > 0) openWizardStep(window.mvWizardIdx - 1);
            if (id === 'btnMvWizSaveNext') saveCurrentWizardPO();
            if (id === 'btnMvWizBackSingle') {
                window.multiVendorMode = false;
                var wiz = document.getElementById('poMultiWizardModal'), main = document.getElementById('poModal'), sec = document.getElementById('poSingleVendorSection'), mv = document.getElementById('poMultiVendorTable');
                if (wiz) wiz.style.display = 'none'; if (mv) mv.style.display = 'none'; if (sec) sec.style.display = 'block'; if (main) main.style.display = 'flex';
                enhanceSingleTable();
            }
            if (id === 'btnMvWizCancel' || id === 'btnMvWizCloseX' || id === 'btnCloseMultiPO' || id === 'btnClosePOModal') { e.preventDefault(); e.stopImmediatePropagation(); closeAllModals(); }
        }, true);
    });
})();

// === [MODUL RELEASE & PRINT PO DENGAN WATERMARK] ===
(function () {
    async function enhancePoHistoryActions() {
        var tbody = document.getElementById('monitorPoBody');
        if (!tbody || tbody.dataset.enhancing === '1') return;
        var rows = tbody.querySelectorAll('tr');
        if (!rows.length || rows[0].querySelectorAll('td').length < 5) return;
        tbody.dataset.enhancing = '1';
        try {
            var res = await fetch('php/get_dashboard_data.php');
            var data = await res.json();
            var list = (data && data.purchase_orders) || [];
            rows.forEach(function (tr, idx) {
                var cells = tr.querySelectorAll('td');
                if (cells.length < 5) return;
                var po = list[idx];
                if (!po) return;
                var st = String(po.status || '').toUpperCase();
                var pc = Number(po.print_count || 0);
                var relBtn = (st === 'OPEN')
                    ? '<button type="button" class="btn btn-success btn-sm btn-release-po" data-id="' + po.id + '" data-nopo="' + po.no_po + '" style="margin-right:4px;padding:4px 8px;font-size:11px;">Release</button>'
                    : '';
                var prtLabel = pc === 0 ? 'Print (Original)' : 'Print (Copy ' + (pc + 1) + ')';
                var prtBtn = '<button type="button" class="btn btn-info btn-sm btn-print-po" data-id="' + po.id + '" style="padding:4px 8px;font-size:11px;">' + prtLabel + '</button>';
                if (cells.length === 5) {
                    var td = document.createElement('td');
                    td.innerHTML = relBtn + prtBtn;
                    tr.appendChild(td);
                } else {
                    cells[5].innerHTML = relBtn + prtBtn;
                }
            });
        } catch (e) {}
        tbody.dataset.enhancing = '0';
    }

    document.addEventListener('DOMContentLoaded', function () {
        var poBody = document.getElementById('monitorPoBody');
        if (poBody) {
            new MutationObserver(function () { enhancePoHistoryActions(); }).observe(poBody, { childList: true });
            setTimeout(enhancePoHistoryActions, 400);
        }
        document.addEventListener('click', async function (e) {
            if (!e.target) return;
            if (e.target.classList.contains('btn-release-po')) {
                var id = e.target.dataset.id, noPo = e.target.dataset.nopo;
                if (!confirm('Release ' + noPo + ' sekarang agar siap diterima di GRN?')) return;
                e.target.disabled = true; e.target.textContent = 'Releasing...';
                var r = await fetch('php/release_po.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action_type: 'RELEASE_PO_STATUS', po_id: id })
                });
                var j = await r.json();
                if (r.ok && j.status === 'success') {
                    alert(j.message);
                    var ref = document.getElementById('btnRefreshMonitor');
                    if (ref) ref.click();
                } else {
                    alert('Gagal release: ' + (j.message || 'Error'));
                    e.target.disabled = false; e.target.textContent = 'Release';
                }
            }
            if (e.target.classList.contains('btn-print-po')) {
                var pid = e.target.dataset.id;
                window.open('php/print_po.php?id=' + encodeURIComponent(pid), '_blank');
                setTimeout(enhancePoHistoryActions, 800);
            }
        });
    });
})();

// === [MODUL GABUNG PO OPEN DENGAN VENDOR & PROYEK SAMA] ===
(function () {
    async function injectMergePoButtons() {
        var tbody = document.getElementById('monitorPoBody');
        if (!tbody) return;
        var rows = tbody.querySelectorAll('tr');
        if (!rows.length || rows[0].querySelectorAll('td').length < 6) return;

        try {
            var res = await fetch('php/get_dashboard_data.php');
            var data = await res.json();
            var list = (data && data.purchase_orders) || [];

            // Hitung jumlah PO OPEN per pasangan (proyek + vendor)
            var openGroups = {};
            list.forEach(function (po) {
                if (String(po.status || '').toUpperCase() === 'OPEN') {
                    var key = String(po.nama_proyek || '').trim().toLowerCase() + '||' + String(po.nama_vendor || '').trim().toLowerCase();
                    openGroups[key] = (openGroups[key] || 0) + 1;
                }
            });

            rows.forEach(function (tr, idx) {
                var po = list[idx];
                var cells = tr.querySelectorAll('td');
                if (!po || cells.length < 6) return;
                var actionTd = cells[5];
                if (actionTd.querySelector('.btn-merge-po')) return;

                var st = String(po.status || '').toUpperCase();
                var key = String(po.nama_proyek || '').trim().toLowerCase() + '||' + String(po.nama_vendor || '').trim().toLowerCase();
                if (st === 'OPEN' && (openGroups[key] || 0) >= 2) {
                    var btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'btn btn-warning btn-sm btn-merge-po';
                    btn.dataset.id = po.id;
                    btn.dataset.vendor = po.nama_vendor;
                    btn.dataset.count = openGroups[key];
                    btn.style.cssText = 'margin-left:4px;padding:4px 8px;font-size:11px;background:#d97706;color:#fff;border:none;';
                    btn.textContent = 'Gabung (' + openGroups[key] + ' PO)';
                    actionTd.appendChild(btn);
                }
            });
        } catch (e) {}
    }

    document.addEventListener('DOMContentLoaded', function () {
        var poBody = document.getElementById('monitorPoBody');
        if (poBody) {
            new MutationObserver(function () { setTimeout(injectMergePoButtons, 250); }).observe(poBody, { childList: true });
            setTimeout(injectMergePoButtons, 650);
        }
        document.addEventListener('click', async function (e) {
            if (!e.target || !e.target.classList.contains('btn-merge-po')) return;
            var id = e.target.dataset.id;
            var vendor = e.target.dataset.vendor;
            var cnt = e.target.dataset.count;
            if (!confirm('Gabungkan ' + cnt + ' PO berstatus OPEN milik vendor "' + vendor + '" menjadi 1 dokumen PO?')) return;
            e.target.disabled = true;
            e.target.textContent = 'Menggabung...';
            try {
                var r = await fetch('php/release_po.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action_type: 'MERGE_OPEN_POS', po_id: id })
                });
                var j = await r.json();
                if (r.ok && j.status === 'success') {
                    alert(j.message);
                    var ref = document.getElementById('btnRefreshMonitor');
                    if (ref) ref.click();
                } else {
                    alert('Gagal menggabung PO: ' + (j.message || 'Error'));
                    e.target.disabled = false;
                    e.target.textContent = 'Gabung (' + cnt + ' PO)';
                }
            } catch (err) {
                alert('Error: ' + err.message);
                e.target.disabled = false;
            }
        });
    });
})();
