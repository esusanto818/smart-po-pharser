document.addEventListener('DOMContentLoaded', () => {
    const pendingBody      = document.getElementById('whrPendingBody');
    const historyBody      = document.getElementById('whrHistoryBody');
    const stockBody        = document.getElementById('whrStockBody');
    const statusBox        = document.getElementById('whrStatusBox');
    const btnRefresh       = document.getElementById('btnRefreshWhr');

    const formWarehouse    = document.getElementById('formWarehouse');
    const whId             = document.getElementById('whId');
    const whKode           = document.getElementById('whKode');
    const whNama           = document.getElementById('whNama');
    const whLokasi         = document.getElementById('whLokasi');
    const whPic            = document.getElementById('whPic');
    const whActive         = document.getElementById('whActive');
    const btnSaveWh        = document.getElementById('btnSaveWh');
    const btnResetWh       = document.getElementById('btnResetWh');
    const masterWhStatus   = document.getElementById('masterWhStatusBox');
    const masterWhBody     = document.getElementById('masterWhBody');

    const formTransfer     = document.getElementById('formTransfer');
    const trFrom           = document.getElementById('trFrom');
    const trTo             = document.getElementById('trTo');
    const trTanggal        = document.getElementById('trTanggal');
    const trPic            = document.getElementById('trPic');
    const trCatatan        = document.getElementById('trCatatan');
    const trItemsBody      = document.getElementById('trItemsBody');
    const btnAddTrItem     = document.getElementById('btnAddTrItem');
    const btnResetTransfer = document.getElementById('btnResetTransfer');
    const btnSubmitTr      = document.getElementById('btnSubmitTransfer');
    const transferStatus   = document.getElementById('transferStatusBox');
    const transferHistBody = document.getElementById('transferHistoryBody');

    let cachedWarehousesAll = [];
    let cachedWarehousesAct = [];
    let cachedStocks        = [];

    function showBox(box, msg, type) {
        if (!box) return;
        box.textContent = msg;
        box.className = 'status-box ' + (type || 'info');
    }

    function esc(text) {
        const div = document.createElement('div');
        div.textContent = String(text == null ? '' : text);
        return div.innerHTML;
    }

    const tabPanels = document.querySelectorAll('.tab-panel');
    const subLinks  = document.querySelectorAll('.sidebar-nav .nav-sublink[data-subtab]');

    function switchTab(tabName) {
        if (!tabName || !document.getElementById('tab-' + tabName)) tabName = 'putaway';
        tabPanels.forEach(panel => {
            panel.hidden = (panel.id !== 'tab-' + tabName);
        });
        // Highlight submenu sidebar yang sesuai hash aktif
        subLinks.forEach(link => {
            const active = link.dataset.subtab === tabName;
            link.classList.toggle('active', active);
        });
        if (history.replaceState) history.replaceState(null, '', '#' + tabName);
    }

    // Klik submenu Warehouse di sidebar -> pindah tab + update hash
    subLinks.forEach(link => {
        link.addEventListener('click', (e) => {
            const tab = link.dataset.subtab;
            if (!tab || tab === 'issue') return; // issue.html adalah halaman terpisah
            if (window.location.pathname.split('/').pop() !== 'warehouse.html') return; // biar href jalan normal ke warehouse.html#tab
            e.preventDefault();
            switchTab(tab);
        });
    });

    // Saat hash berubah (mis. klik submenu saat sudah di warehouse.html)
    window.addEventListener('hashchange', onWarehouseHashChange);

    function onWarehouseHashChange() {
        const h = window.location.hash.replace('#', '');
        if (h && document.getElementById('tab-' + h)) switchTab(h);
    }

    // Saat halaman dimuat: baca hash awal
    const initialHash = window.location.hash.replace('#', '');
    if (initialHash && document.getElementById('tab-' + initialHash)) switchTab(initialHash);
    else switchTab('putaway');

    async function loadWarehouse() {
        try {
            const res = await fetch('php/warehouse.api.php?action=list');
            const data = await res.json();
            if (data.status !== 'success') throw new Error(data.message || 'Gagal memuat data');

            cachedWarehousesAct = data.warehouses || [];
            cachedWarehousesAll = data.warehouses_all || [];
            cachedStocks        = data.stocks || [];

            const whOptions = cachedWarehousesAct.map(w =>
                '<option value="' + w.id + '">' + esc(w.kode_gudang) + ' - ' + esc(w.nama_gudang) + '</option>'
            ).join('');

            if (pendingBody) {
                pendingBody.innerHTML = (data.pending_grn || []).map(g =>
                    '<tr><td><strong>' + esc(g.no_grn) + '</strong><br><small>' + esc(g.tanggal_terima) + '</small></td>' +
                    '<td>PO: <strong>' + esc(g.no_po) + '</strong><br><small>SJ: ' + esc(g.no_surat_jalan || '-') + '</small></td>' +
                    '<td>' + esc(g.daftar_item) + '</td>' +
                    '<td><select class="whr-wh-select" data-grn="' + g.id + '" style="max-width:180px;">' + whOptions + '</select></td>' +
                    '<td><button type="button" class="btn btn-success btn-whr-putaway" data-grn="' + g.id + '" data-no-grn="' + esc(g.no_grn) + '">Putaway</button></td></tr>'
                ).join('') || '<tr><td colspan="5" class="text-center">Tidak ada GRN menunggu putaway</td></tr>';

                document.querySelectorAll('.btn-whr-putaway').forEach(btn => {
                    btn.addEventListener('click', () => doPutaway(btn));
                });
            }

            if (historyBody) {
                historyBody.innerHTML = (data.whr_history || []).map(w =>
                    '<tr><td><strong>' + esc(w.no_wh_receive) + '</strong><br><small>' + esc(w.tanggal_terima_aktual) + '</small></td>' +
                    '<td>GRN: <strong>' + esc(w.no_grn) + '</strong><br><small>PO: ' + esc(w.no_po) + '</small></td>' +
                    '<td>' + esc(w.kode_gudang) + ' - ' + esc(w.nama_gudang) + '</td>' +
                    '<td>' + esc(w.daftar_item) + '</td>' +
                    '<td><small>' + esc(w.penerima || '-') + '</small><br><small>' + esc(w.catatan || '') + '</small></td></tr>'
                ).join('') || '<tr><td colspan="5" class="text-center">Belum ada riwayat putaway</td></tr>';
            }

            renderMasterGudang();
            renderTransferSelects(whOptions);
            renderTransferHistory(data.transfer_history || []);
            renderMutasiHistory(data.mutasi_history || []);

            if (stockBody) {
                stockBody.innerHTML = cachedStocks.map(s =>
                    '<tr><td>' + esc(s.kode_gudang) + '</td><td><strong>' + esc(s.kode_barang) + '</strong></td>' +
                    '<td>' + esc(s.nama_barang) + '</td><td class="num-right">' + s.stok_fisik + '</td>' +
                    '<td class="num-right">' + s.stok_allocated + '</td><td class="num-right">' + s.stok_free + '</td></tr>'
                ).join('') || '<tr><td colspan="6" class="text-center">Data stok gudang kosong</td></tr>';
            }
        } catch (err) {
            showBox(statusBox, err.message, 'error');
        }
    }

    async function doPutaway(btn) {
        const grnId = btn.getAttribute('data-grn');
        const noGrn = btn.getAttribute('data-no-grn');
        const select = pendingBody.querySelector('.whr-wh-select[data-grn="' + grnId + '"]');
        const warehouseId = select ? select.value : '';

        if (!warehouseId) {
            showBox(statusBox, 'Pilih gudang tujuan terlebih dahulu.', 'error');
            return;
        }
        if (!confirm('Putaway GRN ' + noGrn + ' ke gudang terpilih?')) return;

        btn.disabled = true;
        btn.textContent = 'Memproses...';
        try {
            const res = await fetch('php/warehouse.api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'putaway', grn_id: grnId, warehouse_id: warehouseId, penerima: 'Staff Gudang' })
            });
            const result = await res.json();
            if (!res.ok || result.status !== 'success') throw new Error(result.message || 'Gagal putaway');
            showBox(statusBox, result.message, 'info');
            loadWarehouse();
        } catch (err) {
            showBox(statusBox, err.message, 'error');
            btn.disabled = false;
            btn.textContent = 'Putaway';
        }
    }

    function renderMasterGudang() {
        if (!masterWhBody) return;
        masterWhBody.innerHTML = cachedWarehousesAll.map(w => {
            const isActive = (w.is_active === true || w.is_active === 't' || w.is_active === 1 || w.is_active === '1');
            const badge = isActive
                ? '<span style="color:#16a34a;font-weight:bold;">Aktif</span>'
                : '<span style="color:#dc2626;font-weight:bold;">Nonaktif</span>';
            return '<tr>' +
                '<td><strong>' + esc(w.kode_gudang) + '</strong></td>' +
                '<td>' + esc(w.nama_gudang) + '</td>' +
                '<td>' + esc(w.lokasi || '-') + '</td>' +
                '<td>' + esc(w.pic_gudang || '-') + '</td>' +
                '<td>' + badge + '</td>' +
                '<td><button type="button" class="btn btn-secondary btn-sm btn-edit-wh" data-id="' + w.id + '">Edit</button> ' +
                '<button type="button" class="btn btn-secondary btn-sm btn-toggle-wh" data-id="' + w.id + '">' + (isActive ? 'Nonaktifkan' : 'Aktifkan') + '</button></td></tr>';
        }).join('') || '<tr><td colspan="6" class="text-center">Belum ada data gudang</td></tr>';

        masterWhBody.querySelectorAll('.btn-edit-wh').forEach(btn => {
            btn.addEventListener('click', () => {
                const w = cachedWarehousesAll.find(item => String(item.id) === String(btn.dataset.id));
                if (!w) return;
                const isActive = (w.is_active === true || w.is_active === 't' || w.is_active === 1 || w.is_active === '1');
                whId.value     = w.id;
                whKode.value   = w.kode_gudang;
                whNama.value   = w.nama_gudang;
                whLokasi.value = w.lokasi || '';
                whPic.value    = w.pic_gudang || '';
                whActive.value = isActive ? '1' : '0';
                showBox(masterWhStatus, 'Mode edit gudang: ' + w.kode_gudang, 'info');
                whKode.focus();
            });
        });

        masterWhBody.querySelectorAll('.btn-toggle-wh').forEach(btn => {
            btn.addEventListener('click', async () => {
                try {
                    const res = await fetch('php/warehouse.api.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ action: 'toggle_warehouse', id: btn.dataset.id })
                    });
                    const result = await res.json();
                    if (!res.ok || result.status !== 'success') throw new Error(result.message || 'Gagal ubah status gudang');
                    showBox(masterWhStatus, result.message, 'info');
                    loadWarehouse();
                } catch (err) {
                    showBox(masterWhStatus, err.message, 'error');
                }
            });
        });
    }

    function resetFormWarehouse() {
        if (!formWarehouse) return;
        formWarehouse.reset();
        if (whId) whId.value = '';
        if (whActive) whActive.value = '1';
    }

    if (whKode) {
        whKode.addEventListener('input', () => {
            whKode.value = whKode.value.toUpperCase().replace(/[^A-Z0-9-]/g, '');
        });
    }

    if (btnResetWh) {
        btnResetWh.addEventListener('click', () => {
            resetFormWarehouse();
            showBox(masterWhStatus, 'Form dibersihkan.', 'info');
        });
    }

    if (formWarehouse) {
        formWarehouse.addEventListener('submit', async (e) => {
            e.preventDefault();
            const payload = {
                action: 'save_warehouse',
                id: whId.value ? parseInt(whId.value, 10) : null,
                kode_gudang: whKode.value.trim().toUpperCase(),
                nama_gudang: whNama.value.trim(),
                lokasi: whLokasi.value.trim(),
                pic_gudang: whPic.value.trim(),
                is_active: whActive.value === '1'
            };

            if (!payload.kode_gudang || !payload.nama_gudang) {
                showBox(masterWhStatus, 'Kode Gudang dan Nama Gudang wajib diisi.', 'error');
                return;
            }

            btnSaveWh.disabled = true;
            btnSaveWh.textContent = 'Menyimpan...';
            try {
                const res = await fetch('php/warehouse.api.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                const result = await res.json();
                if (!res.ok || result.status !== 'success') throw new Error(result.message || 'Gagal menyimpan gudang');
                showBox(masterWhStatus, result.message || 'Master gudang berhasil disimpan.', 'info');
                resetFormWarehouse();
                loadWarehouse();
            } catch (err) {
                showBox(masterWhStatus, err.message, 'error');
            } finally {
                btnSaveWh.disabled = false;
                btnSaveWh.textContent = 'Simpan Gudang';
            }
        });
    }

    function renderTransferSelects(whOptions) {
        if (!trFrom || !trTo) return;
        const prevFrom = trFrom.value;
        const prevTo   = trTo.value;
        trFrom.innerHTML = '<option value="">-- Pilih Gudang Asal --</option>' + whOptions;
        trTo.innerHTML   = '<option value="">-- Pilih Gudang Tujuan --</option>' + whOptions;
        if (prevFrom) trFrom.value = prevFrom;
        if (prevTo) trTo.value = prevTo;
        if (trTanggal && !trTanggal.value) {
            trTanggal.value = new Date().toISOString().split('T')[0];
        }
    }

    function getSourceStocks() {
        if (!trFrom || !trFrom.value) return [];
        const selectedWh = cachedWarehousesAct.find(w => String(w.id) === String(trFrom.value));
        if (!selectedWh) return [];
        return cachedStocks.filter(s => s.kode_gudang === selectedWh.kode_gudang && Number(s.stok_free) > 0);
    }

    function addTransferRow() {
        if (!trItemsBody) return;
        if (!trFrom || !trFrom.value) {
            showBox(transferStatus, 'Pilih Gudang Asal terlebih dahulu sebelum menambah item.', 'error');
            return;
        }
        const availStocks = getSourceStocks();
        if (availStocks.length === 0) {
            showBox(transferStatus, 'Tidak ada stok free yang tersedia di Gudang Asal terpilih.', 'error');
            return;
        }

        const itemOptions = availStocks.map(s =>
            '<option value="' + esc(s.kode_barang) + '" data-nama="' + esc(s.nama_barang) + '" data-free="' + s.stok_free + '">' + esc(s.kode_barang) + ' - ' + esc(s.nama_barang) + '</option>'
        ).join('');

        const tr = document.createElement('tr');
        tr.innerHTML =
            '<td><select class="tr-item-select" required><option value="">-- Pilih Barang --</option>' + itemOptions + '</select></td>' +
            '<td class="tr-item-nama">-</td>' +
            '<td class="num-right tr-item-free" style="font-weight:bold;color:#16a34a;">0</td>' +
            '<td class="num-right"><input type="number" class="tr-item-qty" min="0.01" step="any" placeholder="0" style="width:100px;text-align:right;" required></td>' +
            '<td><button type="button" class="btn btn-secondary btn-sm btn-del-tr-row">Hapus</button></td>';

        const sel = tr.querySelector('.tr-item-select');
        const namaCell = tr.querySelector('.tr-item-nama');
        const freeCell = tr.querySelector('.tr-item-free');
        const qtyInput = tr.querySelector('.tr-item-qty');

        sel.addEventListener('change', () => {
            const opt = sel.options[sel.selectedIndex];
            namaCell.textContent = (opt && opt.dataset.nama) ? opt.dataset.nama : '-';
            freeCell.textContent = (opt && opt.dataset.free) ? opt.dataset.free : '0';
            if (opt && opt.dataset.free) qtyInput.max = opt.dataset.free;
        });

        tr.querySelector('.btn-del-tr-row').addEventListener('click', () => tr.remove());
        trItemsBody.appendChild(tr);
    }

    if (trFrom) {
        trFrom.addEventListener('change', () => {
            if (trItemsBody) trItemsBody.innerHTML = '';
        });
    }

    if (btnAddTrItem) btnAddTrItem.addEventListener('click', addTransferRow);

    if (btnResetTransfer) {
        btnResetTransfer.addEventListener('click', () => {
            if (formTransfer) formTransfer.reset();
            if (trItemsBody) trItemsBody.innerHTML = '';
            if (trTanggal) trTanggal.value = new Date().toISOString().split('T')[0];
            showBox(transferStatus, 'Form transfer dibersihkan.', 'info');
        });
    }

    if (formTransfer) {
        formTransfer.addEventListener('submit', async (e) => {
            e.preventDefault();
            const items = [];
            if (trItemsBody) {
                trItemsBody.querySelectorAll('tr').forEach(row => {
                    const kode = row.querySelector('.tr-item-select') ? row.querySelector('.tr-item-select').value : '';
                    const qty  = parseFloat(row.querySelector('.tr-item-qty') ? row.querySelector('.tr-item-qty').value : '0');
                    if (kode && qty > 0) items.push({ kode_barang: kode, qty: qty });
                });
            }

            if (!trFrom.value || !trTo.value) {
                showBox(transferStatus, 'Gudang Asal dan Gudang Tujuan wajib dipilih.', 'error');
                return;
            }
            if (trFrom.value === trTo.value) {
                showBox(transferStatus, 'Gudang Asal dan Gudang Tujuan tidak boleh sama.', 'error');
                return;
            }
            if (items.length === 0) {
                showBox(transferStatus, 'Tambahkan minimal 1 item transfer dengan qty > 0.', 'error');
                return;
            }

            btnSubmitTr.disabled = true;
            btnSubmitTr.textContent = 'Memproses...';
            try {
                const res = await fetch('php/warehouse.api.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        action: 'transfer',
                        from_warehouse_id: parseInt(trFrom.value, 10),
                        to_warehouse_id: parseInt(trTo.value, 10),
                        tanggal: trTanggal ? trTanggal.value : '',
                        pic_penerima: trPic ? trPic.value.trim() : '',
                        catatan: trCatatan ? trCatatan.value.trim() : '',
                        items: items
                    })
                });
                const result = await res.json();
                if (!res.ok || result.status !== 'success') throw new Error(result.message || 'Gagal memproses transfer');
                showBox(transferStatus, result.message || 'Transfer gudang berhasil.', 'info');
                formTransfer.reset();
                if (trItemsBody) trItemsBody.innerHTML = '';
                if (trTanggal) trTanggal.value = new Date().toISOString().split('T')[0];
                loadWarehouse();
            } catch (err) {
                showBox(transferStatus, err.message, 'error');
            } finally {
                btnSubmitTr.disabled = false;
                btnSubmitTr.textContent = 'Proses Transfer';
            }
        });
    }

    
    function renderMutasiHistory(list) {
        const mutasiBody = document.getElementById('whrMutasiBody');
        if (!mutasiBody) return;
        const labelMap = {
            'PUTAWAY_IN':   '<span style="color:#16a34a;font-weight:bold;">Putaway Masuk</span>',
            'TRANSFER_IN':  '<span style="color:#2563eb;font-weight:bold;">Transfer Masuk</span>',
            'TRANSFER_OUT': '<span style="color:#d97706;font-weight:bold;">Transfer Keluar</span>'
        };
        mutasiBody.innerHTML = list.map(m =>
            '<tr>' +
            '<td>' + esc(m.tanggal) + '</td>' +
            '<td>' + (labelMap[m.jenis] || esc(m.jenis)) + '</td>' +
            '<td><strong>' + esc(m.no_ref) + '</strong></td>' +
            '<td>' + esc(m.kode_gudang) + '</td>' +
            '<td><strong>' + esc(m.kode_barang) + '</strong> - ' + esc(m.nama_barang) + '</td>' +
            '<td class="num-right" style="color:#16a34a;font-weight:bold;">' + (Number(m.qty_masuk) > 0 ? '+' + m.qty_masuk : '-') + '</td>' +
            '<td class="num-right" style="color:#dc2626;font-weight:bold;">' + (Number(m.qty_keluar) > 0 ? '-' + m.qty_keluar : '-') + '</td>' +
            '<td><small>' + esc(m.keterangan || '-') + '</small></td>' +
            '</tr>'
        ).join('') || '<tr><td colspan="8" class="text-center">Belum ada riwayat mutasi stok</td></tr>';
    }

    function renderTransferHistory(list) {
        if (!transferHistBody) return;
        transferHistBody.innerHTML = list.map(t =>
            '<tr><td><strong>' + esc(t.no_transfer) + '</strong><br><small>' + esc(t.tanggal) + '</small></td>' +
            '<td>' + esc(t.from_kode) + ' -> <strong>' + esc(t.to_kode) + '</strong></td>' +
            '<td>' + esc(t.daftar_item) + '</td>' +
            '<td>' + esc(t.pic_penerima || '-') + '</td>' +
            '<td><small>' + esc(t.catatan || '-') + '</small></td></tr>'
        ).join('') || '<tr><td colspan="5" class="text-center">Belum ada riwayat transfer gudang</td></tr>';
    }

    if (btnRefresh) btnRefresh.addEventListener('click', loadWarehouse);
    const btnRefreshMaster = document.getElementById('btnRefreshMaster');
    const btnRefreshStok   = document.getElementById('btnRefreshStok');
    if (btnRefreshMaster) btnRefreshMaster.addEventListener('click', loadWarehouse);
    if (btnRefreshStok) btnRefreshStok.addEventListener('click', loadWarehouse);

    loadWarehouse();
});
