document.addEventListener('DOMContentLoaded', () => {
    const rawTextEl = document.getElementById('rawText');
    const btnExtract = document.getElementById('btnExtract');
    const btnClear = document.getElementById('btnClear');

    const btnAllocate = document.getElementById('btnAllocate');
    const btnAllocateSafe = document.getElementById('btnAllocateSafe');
    const btnReleasePO = document.getElementById('btnReleasePO');

    const statusBox = document.getElementById('statusBox');
    const advisorBox = document.getElementById('advisorBox');
    const riskLevelEl = document.getElementById('riskLevel');
    const advisorTextEl = document.getElementById('advisorText');

    const outProyek = document.getElementById('outProyek');
    const outTanggal = document.getElementById('outTanggal');
    const outVendor = document.getElementById('outVendor');
    const outTotalHarga = document.getElementById('outTotalHarga');
    const itemsTableBody = document.getElementById('itemsTableBody');
    const rawJsonOutput = document.getElementById('rawJsonOutput');

    const monitorInventoryBody = document.getElementById('monitorInventoryBody');
    const monitorPoBody = document.getElementById('monitorPoBody');
    const monitorAllocationBody = document.getElementById('monitorAllocationBody');
    const btnRefreshMonitor = document.getElementById('btnRefreshMonitor');

    let currentPayload = null;
    let allAllocations = [];
    let editingAllocId = null;

    function formatRupiah(angka) {
        return 'Rp ' + Number(angka || 0).toLocaleString('id-ID');
    }

    function showStatus(message, type = 'info', asHtml = false) {
        if (asHtml) {
            statusBox.innerHTML = message; // mode HTML (mis. badge lokal)
        } else {
            statusBox.textContent = message;
        }
        statusBox.className = `status-box ${type}`;
    }

    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = String(text ?? '');
        return div.innerHTML;
    }

    async function loadDashboardData() {
        if (!monitorInventoryBody || !monitorPoBody) return;

        try {
            const res = await fetch('php/get_dashboard_data.php');
            const data = await res.json();
            if (data.status !== 'success') {
                throw new Error(data.message || 'Gagal memuat data');
            }

            monitorInventoryBody.innerHTML = (data.inventory || []).map(item => {
                const hutang = Number(item.hutang_po || 0);
                const future = Number(item.future_po || 0);
                const sat = escapeHtml(item.satuan || '');
                const stokFisik = Number(item.stok_gudang || 0);
                const alloc = Number(item.stok_allocated || 0);

                // Tampilkan Hutang PO jika ada (Aturan B: backorder)
                const hutangDisplay = hutang > 0
                    ? `<span style="color:#ef4444; font-weight:bold;">${hutang.toFixed(2)} ${sat} Hutang PO ⚠</span>`
                    : '-';

                return `
                <tr>
                    <td class="text-left" style="padding: 8px;"><strong>${escapeHtml(item.kode_barang)}</strong></td>
                    <td class="text-left" style="padding: 8px;">${escapeHtml(item.nama_barang)}</td>
                    <td class="num-right" style="padding: 8px;">${stokFisik.toFixed(2)} ${sat}</td>
                    <td class="num-right" style="padding: 8px; color: #d97706; font-weight: bold;">${alloc.toFixed(2)} ${sat}</td>
                    <td class="num-right" style="padding: 8px;">${hutangDisplay}</td>
                    <td class="num-right" style="padding: 8px; color: ${future > 0 ? '#0ea5e9' : '#94a3b8'};">${future.toFixed(2)} ${sat}</td>
                    <td class="num-right" style="padding: 8px; color: #16a34a; font-weight: bold;">${item.stok_free}</td>
                </tr>`;
            }).join('') || '<tr><td colspan="7" class="text-center" style="padding:12px;">Data material kosong</td></tr>';

            allAllocations = data.allocations || [];
            renderAllocationTable();

            // Isi filter dropdown proyek
            const sel = document.getElementById('filterProyekAlokasi');
            if (sel) {
                const prev = sel.value;
                sel.innerHTML = '<option value="">Semua Proyek</option>' +
                    (data.project_list || []).map(p => `<option value="${escapeHtml(p)}">${escapeHtml(p)}</option>`).join('');
                if (prev) sel.value = prev;
            }

            monitorPoBody.innerHTML = (data.purchase_orders || []).map(po => `
                <tr>
                    <td class="text-left" style="padding: 8px;">
                        <strong>${escapeHtml(po.no_po)}</strong><br>
                        <small style="color:#64748b;">${escapeHtml(po.waktu_buat)}</small>
                    </td>
                    <td class="text-left" style="padding: 8px;">
                        <div>${escapeHtml(po.nama_proyek)}</div>
                        <small style="color:#64748b;">Vendor: ${escapeHtml(po.nama_vendor)}</small>
                    </td>
                    <td class="text-left" style="padding: 8px;">${escapeHtml(po.daftar_item)}</td>
                    <td class="num-right" style="padding: 8px;">${formatRupiah(po.total_nilai)}</td>
                    <td class="text-center" style="padding: 8px;">
                        <span class="badge badge-cukup">${escapeHtml(po.status)}</span>
                    </td>
                </tr>
            `).join('') || '<tr><td colspan="5" class="text-center" style="padding:12px;">Belum ada transaksi PO</td></tr>';

        } catch (err) {
            console.error('Gagal memuat dashboard:', err);
            monitorInventoryBody.innerHTML = `<tr><td colspan="5" class="text-center" style="padding:12px; color:#dc2626;">Error: ${escapeHtml(err.message)}</td></tr>`;
            monitorPoBody.innerHTML = `<tr><td colspan="5" class="text-center" style="padding:12px; color:#dc2626;">Error: ${escapeHtml(err.message)}</td></tr>`;
        }
    }

    if (btnRefreshMonitor) {
        btnRefreshMonitor.addEventListener('click', loadDashboardData);
    }

    // ============================================================
    // Tabel Riwayat Alokasi (per baris) + filter proyek + Edit/Batal
    // ============================================================
    const filterProyekAlokasi = document.getElementById('filterProyekAlokasi');

    function renderAllocationTable() {
        if (!monitorAllocationBody) return;
        const filter = filterProyekAlokasi ? filterProyekAlokasi.value : '';
        const rows = (allAllocations || []).filter(a => !filter || a.nama_proyek === filter);
        monitorAllocationBody.innerHTML = rows.map(a => {
            const sudah = Number(a.sudah_issue || 0);
            const sisa = Math.max(0, Number(a.qty || 0) - sudah);
            const statusBadge = sudah > 0 ? '<span class="badge badge-kurang">SEBAGIAN</span>' : '<span class="badge badge-cukup">AKTIF</span>';
            return `
                <tr>
                    <td class="text-left" style="padding:8px;"><strong>${escapeHtml(a.no_alokasi)}</strong><br><small style="color:#64748b;">${escapeHtml(a.waktu_alokasi)}</small></td>
                    <td class="text-left" style="padding:8px;">${escapeHtml(a.nama_proyek)}</td>
                    <td class="text-left" style="padding:8px;"><strong>${escapeHtml(a.kode_barang)}</strong></td>
                    <td class="text-left" style="padding:8px;">${escapeHtml(a.nama_barang)}</td>
                    <td class="num-right" style="padding:8px;">${a.qty} ${escapeHtml(a.satuan || '')}</td>
                    <td class="num-right" style="padding:8px; color:#d97706;">${sudah}</td>
                    <td class="num-right" style="padding:8px; color:#16a34a; font-weight:bold;">${sisa}</td>
                    <td class="text-center" style="padding:8px;">${statusBadge}</td>
                    <td class="text-left" style="padding:8px; white-space:nowrap;">
                        <button type="button" class="btn btn-secondary btn-sm btn-edit-alloc" data-id="${a.id}" style="padding:4px 10px;font-size:12px;">Edit</button>
                        <button type="button" class="btn btn-danger btn-sm btn-cancel-alloc" data-id="${a.id}" style="padding:4px 10px;font-size:12px;background:#dc2626;color:#fff;">Batal</button>
                    </td>
                </tr>`;
        }).join('') || '<tr><td colspan="9" class="text-center" style="padding:12px;">Belum ada riwayat alokasi stok</td></tr>';
    }

    if (filterProyekAlokasi) {
        filterProyekAlokasi.addEventListener('change', renderAllocationTable);
    }

    // Event delegation untuk tombol Edit / Batal alokasi
    if (monitorAllocationBody) {
        monitorAllocationBody.addEventListener('click', (e) => {
            const editBtn = e.target.closest('.btn-edit-alloc');
            const cancelBtn = e.target.closest('.btn-cancel-alloc');
            if (editBtn) {
                const id = Number(editBtn.dataset.id);
                const alc = (allAllocations || []).find(a => Number(a.id) === id);
                if (alc) openEditAllocModal(alc);
            }
            if (cancelBtn) {
                const id = Number(cancelBtn.dataset.id);
                const alc = (allAllocations || []).find(a => Number(a.id) === id);
                if (alc && confirm(`Batalkan alokasi ${alc.no_alokasi} (${alc.nama_barang}, ${alc.qty} ${alc.satuan}) untuk Proyek ${alc.nama_proyek}? Kuota akan dikembalikan ke Stok Free.`)) {
                    submitAllocationAction('CANCEL_ALLOCATION', { alloc_id: id });
                }
            }
        });
    }

    async function submitAllocationAction(actionType, extra) {
        try {
            const res = await fetch('php/release_po.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(Object.assign({ action_type: actionType }, extra || {}))
            });
            const result = await res.json();
            if (!res.ok || result.status !== 'success') throw new Error(result.message);
            showStatus(result.message, 'info');
            loadDashboardData();
        } catch (err) {
            showStatus(err.message, 'error');
            alert('Gagal: ' + err.message);
        }
    }

    // ============================================================
    // Modal Edit Alokasi
    // ============================================================
    const editAllocModal = document.getElementById('editAllocModal');
    const editAllocQty = document.getElementById('editAllocQty');
    const editAllocInfo = document.getElementById('editAllocInfo');
    const editAllocStatus = document.getElementById('editAllocStatus');

    function openEditAllocModal(alc) {
        editingAllocId = Number(alc.id);
        editAllocInfo.textContent = `${alc.no_alokasi} — ${alc.nama_proyek} — ${alc.nama_barang} (sudah di-issue: ${alc.sudah_issue || 0} ${alc.satuan || ''})`;
        editAllocQty.value = alc.qty;
        editAllocQty.min = Number(alc.sudah_issue || 0);
        editAllocStatus.textContent = '';
        if (editAllocModal) editAllocModal.style.display = 'flex';
    }

    const btnCloseEditModal = document.getElementById('btnCloseEditModal');
    const btnSaveEditAlloc = document.getElementById('btnSaveEditAlloc');
    if (btnCloseEditModal) btnCloseEditModal.addEventListener('click', () => { editAllocModal.style.display = 'none'; editingAllocId = null; });
    if (btnSaveEditAlloc) btnSaveEditAlloc.addEventListener('click', async () => {
        if (!editingAllocId) return;
        const qtyBaru = parseFloat(editAllocQty.value);
        if (isNaN(qtyBaru) || qtyBaru <= 0) { editAllocStatus.textContent = 'Qty harus > 0.'; editAllocStatus.style.color = '#ef4444'; return; }
        await submitAllocationAction('EDIT_ALLOCATION', { alloc_id: editingAllocId, qty_baru: qtyBaru });
        editAllocModal.style.display = 'none';
        editingAllocId = null;
    });

    // ============================================================
    // Modal Buat PO (prefill item kekurangan saja)
    // ============================================================
    const poModal = document.getElementById('poModal');
    const poModalItemsBody = document.getElementById('poModalItemsBody');
    const poModalProyek = document.getElementById('poModalProyek');
    const poModalVendor = document.getElementById('poModalVendor');
    const poModalTotal = document.getElementById('poModalTotal');
    const poModalStatus = document.getElementById('poModalStatus');

    let poModalItemsData = []; // [{kode, nama, satuan, kebutuhan, harga, vendor, qty_po}]

    function renderPOModalItems() {
        let total = 0;
        const isMultiVendor = window.multiVendorMode === true;

        poModalItemsBody.innerHTML = poModalItemsData.map((it, idx) => {
            const qtyPo = parseFloat(document.getElementById(`poQtyInput-${idx}`)?.value ?? it.kebutuhan) || it.kebutuhan;
            const kelebihan = Math.max(0, qtyPo - it.kebutuhan);
            const sub = qtyPo * it.harga;
            const vendorText = isMultiVendor ? (it.vendor || 'Vendor Umum') : '-';
            const vendorColor = isMultiVendor ? '#3b82f6' : '#94a3b8';

            total += sub;
            return `<tr>
                <td class="text-left">${escapeHtml(it.kode)}</td>
                <td class="text-left">${escapeHtml(it.nama)}</td>
                <td class="num-right"><strong>${it.kebutuhan} ${escapeHtml(it.satuan)}</strong></td>
                <td class="num-right">
                    <input type="number" id="poQtyInput-${idx}" data-idx="${idx}" min="${it.kebutuhan}" step="any" value="${it.kebutuhan}"
                        style="width:90px;padding:4px 6px;border:1px solid #475569;border-radius:6px;background:#1e293b;color:#f8fafc;text-align:right;">
                </td>
                <td class="num-right"><span style="color:${vendorColor};">${escapeHtml(vendorText)}</span></td>
                <td class="num-right" style="color:#16a34a;">${kelebihan > 0 ? '+' + kelebihan + ' ' + escapeHtml(it.satuan) : '0'}</td>
                <td class="num-right">${formatRupiah(it.harga)}</td>
                <td class="num-right">${formatRupiah(sub)}</td>
            </tr>`;
        }).join('') || '<tr><td colspan="8" class="text-center">Tidak ada item kekurangan</td></tr>';
        poModalTotal.textContent = formatRupiah(total);

        // pasang listener real-time pada semua input qty PO
        poModalItemsData.forEach((it, idx) => {
            const inp = document.getElementById(`poQtyInput-${idx}`);
            if (inp && !inp.dataset.bound) {
                inp.dataset.bound = '1';
                inp.addEventListener('input', () => {
                    const v = parseFloat(inp.value);
                    if (isNaN(v) || v < it.kebutuhan) {
                        inp.style.borderColor = '#ef4444';
                        inp.title = `Minimal ${it.kebutuhan} ${it.satuan} (kebutuhan proyek)`;
                    } else {
                        inp.style.borderColor = '#22c55e';
                        inp.title = '';
                    }
                    renderPOModalItems(); // hitung ulang kelebihan & total real-time
                });
            }
        });
    }

    function openPOModal() {
        if (!currentPayload) return;
        const data = currentPayload.audit;
        const items = (data.items || []).filter(it => {
            const d = Number(it.qty_diminda ?? it.qty_diminta ?? it.qty ?? 0);
            const sf = Math.max(0, Number(it.stok_gudang || 0) - Number(it.stok_allocated || 0));
            return Math.max(0, d - sf) > 0;
        });
        poModalProyek.textContent = data.nama_proyek || '-';
        poModalVendor.textContent = data.nama_vendor || 'Vendor Umum';

        // Get default vendor from audit or use first vendor from vendor history
        const defaultVendor = data.nama_vendor || 'Vendor Umum';

        poModalItemsData = items.map(it => {
            const d = Number(it.qty_diminda ?? it.qty_diminta ?? it.qty ?? 0);
            const sf = Math.max(0, Number(it.stok_gudang || 0) - Number(it.stok_allocated || 0));
            return {
                kode: it.kode_barang || '',
                nama: it.nama_barang || '',
                satuan: it.satuan || '',
                kebutuhan: d - sf,          // kekurangan (read-only)
                harga: Number(it.harga_satuan || 0),
                vendor_input: it.nama_vendor || defaultVendor,
                vendor: defaultVendor  // Initialize with default vendor
            };
        });

        // Reset multi-vendor mode flag
        window.multiVendorMode = false;

        renderPOModalItems();
        poModalStatus.textContent = '';

        // Get vendor recommendations for items - batch request
        const vendorRecElem = document.getElementById('poVendorBanner');
        const multiVendorElem = document.getElementById('poMultiVendorBanner');
        const multiVendorTable = document.getElementById('poMultiVendorTable');
        const poItemVendorDisplay = document.getElementById('poItemVendorDisplay');

        // Extract vendor_input from user text if available
        const vendorInput = (currentPayload?.audit?.nama_vendor || defaultVendor || 'Vendor Umum');

        if (vendorRecElem || multiVendorElem) {
            getVendorRecommendationsForItems(poModalItemsData, vendorInput).then(batchResult => {
                window.currentVendorRecs = batchResult;
                window.currentBatchItems = batchResult.items || {};

                // Update poModalItemsData with recommended price and vendor from batch result
                if (batchResult.items) {
                    items.forEach(item => {
                        const itemResult = batchResult.items[item.kode];
                        if (itemResult) {
                            // Use recommended_price and recommended_vendor from batch result
                            const mpd = poModalItemsData.find(it => it.kode === item.kode);
                            if (mpd) {
                                mpd.harga = itemResult.recommended_price || mpd.harga;
                                mpd.vendor = itemResult.recommended_vendor || mpd.vendor || 'Vendor Umum';
                            }
                        }
                    });
                }

                // Re-render items table to reflect updated prices
                renderPOModalItems();

                renderVendorRecommendationBanner(batchResult, items);

                // Update vendor display if single vendor mode
                if (!batchResult.suggest_multi_vendor && batchResult.single_vendor_best) {
                    if (poItemVendorDisplay) {
                        poItemVendorDisplay.textContent = batchResult.single_vendor_best.vendor;
                    }
                }
            });
        }

        poModal.style.display = 'flex';
    }

    const btnClosePOModal = document.getElementById('btnClosePOModal');
    const btnSubmitPO = document.getElementById('btnSubmitPO');
    const btnSubmitMultiPO = document.getElementById('btnSubmitMultiPO');
    const btnCloseMultiPO = document.getElementById('btnCloseMultiPO');

    if (btnClosePOModal) btnClosePOModal.addEventListener('click', () => { poModal.style.display = 'none'; window.multiVendorMode = false; });

    if (btnSubmitPO) btnSubmitPO.addEventListener('click', async () => {
        // Check if multi-vendor mode is active
        if (window.multiVendorMode && btnSubmitMultiPO) {
            btnSubmitMultiPO.click();
            return;
        }

        // Kumpulkan qty_po aktual dari input (default = kebutuhan)
        const poItems = poModalItemsData.map((it, idx) => {
            const inp = document.getElementById(`poQtyInput-${idx}`);
            const qtyPo = parseFloat(inp?.value ?? it.kebutuhan) || it.kebutuhan;
            return {
                kode_barang: it.kode,
                nama_barang: it.nama,
                qty_kebutuhan: it.kebutuhan,
                qty_po: Math.max(it.kebutuhan, qtyPo),
                harga_satuan: it.harga,
                satuan: it.satuan,
                vendor: it.vendor || (window.currentVendorRecs?.single_vendor_best?.vendor || 'Vendor Umum')
            };
        });
        if (!currentPayload) return;
        // sisipkan qty_po per item ke payload audit agar backend menyimpan qty_po & qty_kebutuhan_proyek
        currentPayload.audit.items.forEach(ai => {
            const match = poItems.find(p => p.kode_barang === ai.kode_barang);
            if (match) {
                ai.qty_po = match.qty_po;
                ai.qty_kebutuhan_proyek = match.qty_kebutuhan;
                ai.vendor = match.vendor;
            }
        });
        poModal.style.display = 'none';
        handleActionSubmit('RELEASE_PO', btnSubmitPO,
            'Simpan PO berstatus OPEN sesuai Qty Pesan PO pada modal?',
            'Menyimpan PO...', 'PO Tersimpan (OPEN)');
    });

    // Multi-vendor PO submission handler
    if (btnSubmitMultiPO) btnSubmitMultiPO.addEventListener('click', async () => {
        if (!currentPayload || !window.multiVendorMode) {
            if (multiVendorTable) multiVendorTable.style.display = 'none';
            return;
        }

        const groupName = `PO_${Date.now()}`;
        const vendorGroups = {};

        // Group items by vendor
        poModalItemsData.forEach((it, idx) => {
            const vendor = it.vendor || 'Vendor Umum';
            if (!vendorGroups[vendor]) {
                vendorGroups[vendor] = [];
            }
            vendorGroups[vendor].push({
                kode_barang: it.kode,
                nama_barang: it.nama,
                qty_po: it.kebutuhan,
                harga_satuan: it.harga,
                satuan: it.satuan,
                vendor: vendor,
                qty_kebutuhan_proyek: it.kebutuhan
            });
        });

        // Create separate PO for each vendor
        let successCount = 0;
        let errorMsg = '';

        for (const [vendor, items] of Object.entries(vendorGroups)) {
            try {
                const vendorPayload = JSON.parse(JSON.stringify(currentPayload));
                vendorPayload.audit.nama_vendor = vendor;
                vendorPayload.audit.items = items;
                vendorPayload.audit.total_estimasi_harga = items.reduce((sum, i) => sum + (i.qty_po * i.harga_satuan), 0);

                const response = await fetch('php/release_po.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        action_type: 'RELEASE_PO',
                        audit: vendorPayload.audit
                    })
                });

                const result = await response.json();
                if (response.ok && result.status === 'success') {
                    successCount++;
                } else {
                    errorMsg += `Vendor ${vendor}: ${result.message || 'Gagal'}\n`;
                }
            } catch (e) {
                errorMsg += `Vendor ${vendor}: ${e.message}\n`;
            }
        }

        if (successCount > 0) {
            alert(`Berhasil buat ${successCount} PO untuk masing-masing vendor.`);
            multiVendorTable.style.display = 'none';
            poModal.style.display = 'none';
            window.multiVendorMode = false;
            loadDashboardData();
        } else {
            alert(`Gagal membuat PO multi-vendor: ${errorMsg}`);
        }
    });

    if (btnCloseMultiPO) btnCloseMultiPO.addEventListener('click', () => {
        const multiVendorTable = document.getElementById('poMultiVendorTable');
        if (multiVendorTable) multiVendorTable.style.display = 'none';
        window.multiVendorMode = false;
    });

    btnExtract.addEventListener('click', async () => {
        const text = rawTextEl.value.trim();
        if (!text) {
            showStatus('Silakan masukkan teks permintaan material.', 'error');
            return;
        }

        btnExtract.disabled = true;
        btnExtract.textContent = 'Mengaudit...';
        advisorBox.className = 'ai-eval-box advisor-box hidden'; advisorBox.style.cssText = 'display:none;';
        showStatus('Agen 1 & Agen 2 sedang mengaudit ketersediaan stok...', 'info');

        try {
            const response = await fetch('php/extract_po.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ raw_text: text })
            });

            const result = await response.json();
            if (!response.ok || result.status !== 'success') {
                throw new Error(result.message || 'Gagal memproses audit multi-agen.');
            }

            currentPayload = result;
            renderOutput(result);

            const isFallback = !!result.meta.fallback_triggered;
            const modelName = (result.meta.agen1_model || '').toString();
            // Jika cloud AI aktif: banner hijau bersih "via <provider/model>"
            // Jika fallback lokal: badge kecil ringkas "Mode Lokal (Fast Parser)"
            if (isFallback) {
                showStatus('<span class="badge badge-lokal">Mode Lokal (Fast Parser)</span>', 'info', true);
            } else {
                // modelName mis. "Groq / openai/gpt-oss-120b" -> "Audit selesai via Groq (openai/gpt-oss-120b)"
                const parts = modelName.split('/');
                const providerName = (parts[0] || 'AI').trim();
                const modelOnly = parts.slice(1).join('/').trim() || modelName;
                showStatus(`Audit selesai via ${escapeHtml(providerName)} (${escapeHtml(modelOnly)})`, 'success');
            }

        } catch (error) {
            showStatus(error.message, 'error');
            alert('Gagal: ' + error.message);
        } finally {
            btnExtract.disabled = false;
            btnExtract.textContent = 'Cek Stok & Ekstrak';
        }
    });

    async function handleActionSubmit(actionType, buttonEl, confirmMsg, loadingText, doneText) {
        if (!currentPayload) return;
        if (!confirm(confirmMsg)) return;

        const originalText = buttonEl.textContent;
        buttonEl.disabled = true;
        buttonEl.textContent = loadingText;

        try {
            // Normalisasi payload sebelum kirim ke backend
            // Pastikan semua item memiliki qty yang valid (fallback chain)
            const normalizedAudit = JSON.parse(JSON.stringify(currentPayload.audit));
            if (Array.isArray(normalizedAudit?.items)) {
                normalizedAudit.items.forEach(item => {
                    // Urutan prioritas: qty_bisa_alokasi > qty_diminda > qty_diminta > qty_alokasi > qty
                    if (item.qty == null || item.qty <= 0) {
                        item.qty = item.qty_bisa_alokasi ?? item.qty_diminda ?? item.qty_diminta ?? item.qty_alokasi ?? 0;
                    }
                });
            }

            const response = await fetch('php/release_po.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action_type: actionType,
                    audit: normalizedAudit,
                    advisor: currentPayload.advisor
                })
            });

            const result = await response.json();
            if (!response.ok || result.status !== 'success') {
                throw new Error(result.message || 'Gagal memproses transaksi.');
            }

            showStatus(result.message, 'info');
            buttonEl.textContent = doneText;

            loadDashboardData();

        } catch (error) {
            showStatus(error.message, 'error');
            alert('Gagal: ' + error.message);
            buttonEl.disabled = false;
            buttonEl.textContent = originalText;
        }
    }

    if (btnAllocate) {
        btnAllocate.addEventListener('click', () => {
            handleActionSubmit(
                'ALLOCATE_STOCK',
                btnAllocate,
                'Konfirmasi: Simpan alokasi penuh untuk proyek ini? (Termasuk backorder/Hutang PO untuk stok yang kurang).',
                'Mengalokasikan...',
                'Alokasi Proyek Tersimpan'
            );
        });
    }

    if (btnReleasePO) {
        btnReleasePO.addEventListener('click', () => {
            openPOModal(); // buka modal PO dengan prefill item kekurangan saja
        });
    }

    btnClear.addEventListener('click', () => {
        rawTextEl.value = '';
        currentPayload = null;
        outProyek.textContent = '-';
        outTanggal.textContent = '-';
        outVendor.textContent = '-';
        outTotalHarga.textContent = 'Rp 0';
        itemsTableBody.innerHTML = '<tr><td colspan="7" class="text-center">Belum ada data divalidasi</td></tr>';
        rawJsonOutput.textContent = '{}';
        advisorBox.className = 'ai-eval-box advisor-box hidden'; advisorBox.style.cssText = 'display:none;';
        statusBox.className = 'status-box hidden';
    });

    function updateActionButtons(data, advisor) {
        if (!btnAllocate || !btnReleasePO) return;

        btnAllocate.style.display = 'none';
        btnReleasePO.style.display = 'none';
        btnAllocate.disabled = false;
        btnReleasePO.disabled = false;

        const items = Array.isArray(data.items) ? data.items : [];

        // Handle items kosong - set bisa_release false
        if (items.length === 0) {
            const canRelease = false;
            const isKritis = true;

            [btnAllocate, btnReleasePO].forEach(btn => {
                btn.disabled = true;
                btn.style.backgroundColor = '#7f1d1d'; // danger
                btn.style.cursor = 'not-allowed';
                btn.style.opacity = '0.7';
            });
            btnAllocate.textContent = '🔒 Tidak Ada Item';
            btnReleasePO.textContent = '🔒 Tidak Ada Item';
            return;
        }

        const namaProyek = (data.nama_proyek || '').trim();
        const isProyekValid = namaProyek !== '' && namaProyek.toLowerCase() !== 'tidak disebutkan';

        const hasAllocatableStock = items.some(item => {
            // cukup jika ada bisa_dialokasikan > 0 (bukan hanya cek stok_free mentah)
            const bisa = Number(item.qty_bisa_alokasi ?? 0);
            if (bisa > 0) return true;
            const diminta = Number(item.qty_diminda ?? item.qty_diminta ?? item.qty ?? 0);
            const stokTersedia = Math.max(0, Number(item.stok_gudang || 0) - Number(item.stok_allocated || 0));
            return diminta > 0 && diminta <= stokTersedia;
        });

        const hasShortage = items.some(item => {
            const diminta = Number(item.qty_diminda || 0);
            const stokTersedia = Number(item.stok_free || 0);
            const kurang = Math.max(0, diminta - stokTersedia);
            return kurang > 0;
        });

        if (hasAllocatableStock) {
            btnAllocate.style.display = 'inline-block';
        }
        if (hasShortage) {
            btnReleasePO.style.display = 'inline-block';
        }

        if (!isProyekValid) {
            [btnAllocate, btnReleasePO].forEach(btn => {
                btn.disabled = true;
                btn.style.backgroundColor = '#9ca3af';
                btn.style.cursor = 'not-allowed';
                btn.style.opacity = '0.7';
                btn.title = 'Wajib mencantumkan Nama Proyek pada teks permintaan!';
            });
            btnAllocate.textContent = '🔒 Alokasi Terkunci (Proyek Wajib Diisi)';
            btnReleasePO.textContent = '🔒 Release PO Terkunci (Proyek Wajib Diisi)';
            return;
        }

        // Gunakan bisa_release dari advisor, default true jika tidak ada
        const canRelease = advisor?.bisa_release !== false;
        const isKritis = advisor?.level_risiko === 'KRITIS';

        btnAllocate.disabled = !canRelease;
        btnReleasePO.disabled = !canRelease;

        // Label tombol dinamis sesuai item kurang & aman
        const itemsKurang = items.filter(it => {
            const d = Number(it.qty_diminda ?? it.qty_diminta ?? it.qty ?? 0);
            const sf = Math.max(0, Number(it.stok_gudang || 0) - Number(it.stok_allocated || 0));
            return Math.max(0, d - sf) > 0;
        });
        const ringkasKurang = itemsKurang.map(it => {
            const d = Number(it.qty_diminda ?? it.qty_diminta ?? it.qty ?? 0);
            const sf = Math.max(0, Number(it.stok_gudang || 0) - Number(it.stok_allocated || 0));
            return `${it.nama_barang || it.kode_barang} - ${d - sf} ${it.satuan || ''}`;
        }).join(', ');

        if (hasAllocatableStock && hasShortage) {
            btnAllocate.textContent = 'Simpan Alokasi Proyek';
            btnReleasePO.textContent = `Buka PO (${ringkasKurang})`;
        } else if (hasShortage) {
            btnAllocate.style.display = 'none';
            btnReleasePO.textContent = `Buka PO (${ringkasKurang})`;
        } else {
            btnReleasePO.style.display = 'none';
            btnAllocate.textContent = 'Simpan Alokasi Proyek';
        }

        // Pastikan kedua tombol aktif & bisa diklik (tidak tergantung tanggal/vendor)
        [btnAllocate, btnReleasePO].forEach(btn => {
            if (btn.style.display !== 'none') {
                btn.disabled = false;
                btn.style.pointerEvents = 'auto';
                btn.style.cursor = 'pointer';
                btn.style.opacity = '1';
            }
            btn.title = '';
        });

        btnAllocate.style.backgroundColor = isKritis ? '#dc2626' : '#2563eb';
        btnReleasePO.style.backgroundColor = isKritis ? '#dc2626' : '#16a34a';
    }

    function renderOutput(result) {
        const data = result.audit;
        const advisor = result.advisor;

        // Deteksi mode alokasi vs pengiriman dari teks input
        const inputText = (rawTextEl.value || '').toLowerCase();
        const isAlokasi = /\b(alokasi|booking|reservasi)\b/.test(inputText);
        const labelTanggal = document.getElementById('labelTanggal');
        const labelVendor = document.getElementById('labelVendor');
        if (labelTanggal) labelTanggal.textContent = isAlokasi ? 'Tanggal Alokasi' : 'Tanggal Kirim';
        if (labelVendor) labelVendor.textContent = isAlokasi ? 'Jenis Transaksi' : 'Vendor';

        outProyek.textContent = data.nama_proyek || 'Tidak disebutkan';
        outTanggal.textContent = data.tanggal_kirim || 'Tidak disebutkan';
        outVendor.textContent = isAlokasi ? 'Alokasi / Reservasi Stok Gudang' : (data.nama_vendor || 'Tidak disebutkan');
        outTotalHarga.textContent = formatRupiah(data.total_estimasi_harga);

        itemsTableBody.innerHTML = '';

        // Hitung total estimasi harga di frontend secara deterministik
        let totalEstimasiFrontend = 0;

        if (Array.isArray(data.items) && data.items.length > 0) {
            data.items.forEach((item) => {
                // Baca qty dengan fallback semua variasi
                const diminta = Number(item.qty_diminda ?? item.qty_diminta ?? item.qty ?? item.quantity ?? item.jumlah ?? 0);
                const stokFisik = Number(item.stok_gudang || 0);
                const stokAllocated = Number(item.stok_allocated || 0);
                const stokFree = Math.max(0, stokFisik - stokAllocated);
                const harga = Number(item.harga_satuan || 0);
                const sat = item.satuan || '';
                const totalHargaItem = diminta * harga;
                totalEstimasiFrontend += totalHargaItem;

                // Hitung bisa dialokasikan & kekurangan sesuai Aturan B
                // Bisa Dialokasikan = qty diminta (penuh)
                // Kurang = qty_dimanda - stok_free (backorder / Hutang PO)
                let bisaDialokasikan, kurang, statusStok, badgeClass;

                if (diminta <= stokFree) {
                    // STOK AMAN - semua bisa dialokasikan
                    bisaDialokasikan = diminta;
                    kurang = 0;
                    statusStok = 'STOK AMAN';
                    badgeClass = 'badge-cukup';
                } else {
                    // ATURAN B: Hard Reservation + Backorder
                    // Bisa dialokasikan = qty_dimanda (penuh), kurang = backorder
                    bisaDialokasikan = diminta;
                    kurang = diminta - stokFree;
                    statusStok = `STOK KURANG (Backorder ${kurang} ${sat})`;
                    badgeClass = 'badge-kurang';
                }

                const namaBarang = item.nama_barang || 'Tidak dikenal';
                const kodeBarang = item.kode_barang || 'Tidak dikenal';
                const totalHarga = diminta * harga;

                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td class="text-left"><strong>${escapeHtml(kodeBarang)}</strong></td>
                    <td class="text-left">${escapeHtml(namaBarang)}</td>
                    <td class="num-right">${diminta} ${escapeHtml(sat)}</td>
                    <td class="num-right">${stokFree} ${escapeHtml(sat)}</td>
                    <td class="num-right">${bisaDialokasikan} ${escapeHtml(sat)}</td>
                    <td class="num-right">${kurang} ${escapeHtml(sat)}</td>
                    <td class="num-right">${formatRupiah(totalHarga)}</td>
                    <td class="text-left"><span class="badge ${badgeClass}">${escapeHtml(statusStok)}</span></td>
                `;
                itemsTableBody.appendChild(tr);
            });
        } else {
            // Render pesan jika items kosong (8 kolom)
            itemsTableBody.innerHTML = '<tr><td colspan="8" class="text-center" style="padding:12px;">Tidak ada item yang diekstrak</td></tr>';
        }

        if (advisor) {
            const level = (advisor.level_risiko || 'PERINGATAN').toUpperCase();
            advisorBox.className = `ai-eval-box advisor-box ${level}`;
            riskLevelEl.textContent = level;

            const themeMap = {
                AMAN:       { bg: '#14532d', border: '#22c55e', text: '#dcfce7' },
                PERINGATAN: { bg: '#78350f', border: '#f59e0b', text: '#fef3c7' },
                KRITIS:     { bg: '#7f1d1d', border: '#ef4444', text: '#fee2e2' }
            };
            const pal = themeMap[level] || themeMap.PERINGATAN;
            advisorBox.style.cssText = `display:block; padding:14px 16px; margin-bottom:16px; border-radius:8px; background-color:${pal.bg}; border:1px solid ${pal.border}; border-left:6px solid ${pal.border}; color:${pal.text};`;

            // Info rincian hanya tentang stok fisik dan ketersediaan
            const infoRincian = (Array.isArray(data.items) ? data.items : []).map(it => {
                const diminta = Number(it.qty_diminda || 0);
                const stokFree = Number(it.stok_free || 0);
                const bisaDialokasikan = Number(it.qty_bisa_alokasi || 0);
                const kurang = Number(it.qty_kurang || 0);
                const sat = it.satuan || '';
                const status = it.status_stok || 'TIDAK_TERDAFTAR';

                // Hanya tampilkan rincian bila item terdaftar di katalog
                if (status !== 'TIDAK_TERDAFTAR' && stokFree > 0) {
                    const keterangan = status === 'STOK_CUKUP' ? 'stok cukup' : (status === 'STOK_KURANG' || status === 'STOK_KURANG_TIDAK_ADA' ? 'stok kurang' : 'status lain');
                    return `Stok ${it.nama_barang || '-'}: ${diminta} ${sat} diminta, ${stokFree} ${sat} tersedia (${keterangan}).`;
                }
                return '';
            }).filter(Boolean).join(' ');

            // Tampilkan info tambahan tentang kekurangan
            const penjelasanKurang = advisor.buka_po_dibutuhkan && (Array.isArray(advisor.detail?.stok_kurang) && advisor.detail.stok_kurang.length > 0)
                ? `<br><small style="display:block;margin-top:6px;">⚠️ Kelebihan stok tersedia untuk dialokasikan, sisa kekurangan wajib dibuat PO.</small>`
                : '';

            const baseMsg = advisor.ringkasan_eksekutif || '-';
            advisorTextEl.innerHTML = `${escapeHtml(baseMsg)}${infoRincian ? `<br><strong style="display:inline-block;margin-top:6px;">📌 ${escapeHtml(infoRincian)}</strong>` : ''}${penjelasanKurang}`;
        }

        updateActionButtons(data, advisor);

        rawJsonOutput.textContent = JSON.stringify(result, null, 2);
    }

    // ============================================================
    // VENDOR RECOMMENDATION FUNCTIONS
    // ============================================================

    async function getVendorRecommendationsForItems(items, vendorInput = 'Vendor Umum') {
        if (!items || items.length === 0) {
            return {
                status: 'success',
                items: {},
                single_vendor_best: null,
                multi_vendor_groups: [],
                multi_vendor_total: 0,
                total_savings: 0,
                suggest_multi_vendor: false,
                config: { pct: 5, nominal: 100000 }
            };
        }

        try {
            const res = await fetch('php/vendor_recommendation.php?action=get_recommendations', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    items: items.map(it => ({
                        kode_barang: it.kode,
                        nama_material: it.nama,
                        qty: it.kebutuhan
                    })),
                    vendor: vendorInput,
                    nama_proyek: outProyek.textContent
                })
            });
            const data = await res.json();
            return data;
        } catch (err) {
            console.error('Error fetching vendor recommendations:', err);
            return {
                status: 'error',
                message: err.message,
                items: {},
                single_vendor_best: null,
                multi_vendor_groups: [],
                multi_vendor_total: 0,
                total_savings: 0,
                suggest_multi_vendor: false,
                config: { pct: 5, nominal: 100000 }
            };
        }
    }

    function renderVendorRecommendationBanner(batchResult, items) {
        const vendorBanner = document.getElementById('poVendorBanner');
        const multiVendorBanner = document.getElementById('poMultiVendorBanner');
        const multiVendorTable = document.getElementById('poMultiVendorTable');
        const btnSubmitMultiPO = document.getElementById('btnSubmitMultiPO');

        if (!items || items.length === 0) return;

        // Parse batch result
        const isBatchMode = batchResult.action === 'batch_recommendations';
        const itemResults = isBatchMode ? batchResult.items : {};

        // Check for cheaper alternatives per item
        let hasCheaperAlternative = false;
        let cheaperInfo = null;

        items.forEach(item => {
            const itemResult = itemResults[item.kode];
            if (itemResult && itemResult.cheaper_alternative) {
                hasCheaperAlternative = true;
                cheaperInfo = {
                    item: item,
                    vendor: itemResult.cheaper_alternative.vendor,
                    harga: itemResult.cheaper_alternative.harga,
                    selisih: itemResult.cheaper_alternative.selisih_total
                };
            }
        });

        // Render cheaper alternative banner
        if (hasCheaperAlternative && vendorBanner) {
            vendorBanner.style.display = 'block';
            vendorBanner.className = 'ai-eval-box' + (hasCheaperAlternative ? ' banner-cheaper' : '');
            vendorBanner.innerHTML = `
                <strong style="color:#f59e0b;">💡 Rekomendasi Harga Lebih Murah</strong>
                <p style="margin:6px 0 0 0; color:#cbd5e1;">Vendor lain menawarkan harga lebih murah untuk <strong>${escapeHtml(cheaperInfo.item.nama)}</strong>.</p>
                <div class="btn-group" style="margin-top:8px;">
                    <button type="button" id="btnUseCheaperPrice" class="btn btn-success btn-sm">Pakai Harga Termurah (${escapeHtml(cheaperInfo.vendor)} - ${formatRupiah(cheaperInfo.harga)})</button>
                    <button type="button" id="btnKeepUserVendor" class="btn btn-secondary btn-sm">Tetap Vendor Ini</button>
                </div>
            `;

            const btnUseCheaper = document.getElementById('btnUseCheaperPrice');
            const btnKeepUser = document.getElementById('btnKeepUserVendor');

            if (btnUseCheaper) {
                btnUseCheaper.addEventListener('click', () => {
                    // Update vendor and price in modal
                    poModalVendor.textContent = cheaperInfo.vendor;
                    // Find and update the data
                    const idx = poModalItemsData.findIndex(it => it.kode === cheaperInfo.item.kode);
                    if (idx >= 0) {
                        poModalItemsData[idx].vendor = cheaperInfo.vendor;
                        poModalItemsData[idx].harga = cheaperInfo.harga;
                    }
                    vendorBanner.style.display = 'none';
                    renderPOModalItems(); // recalculate total
                });
            }

            if (btnKeepUser) {
                btnKeepUser.addEventListener('click', () => {
                    vendorBanner.style.display = 'none';
                });
            }
        }

        // Reset multi-vendor banner if exists
        if (multiVendorBanner) {
            multiVendorBanner.style.display = 'none';
        }

        // Handle multi-vendor scenario from batch result
        const suggestMultiVendor = batchResult.suggest_multi_vendor || false;
        const singleVendorBest = batchResult.single_vendor_best || null;
        const multiVendorGroups = Array.isArray(batchResult.multi_vendor_groups) ? batchResult.multi_vendor_groups : [];

        if (suggestMultiVendor && multiVendorBanner && singleVendorBest && multiVendorGroups.length > 0) {
            const totalSavings = batchResult.total_savings || 0;
            const singleVendorTotal = singleVendorBest.total_cost || 0;

            multiVendorBanner.style.display = 'block';
            multiVendorBanner.innerHTML = `
                <strong style="color:#f59e0b;">⚠️ Kemungkinan Hemat dengan Multi-Vendor</strong>
                <p id="poMultiVendorText" style="margin:6px 0 0 0; color:#fef3c7;">
                    Memilih vendor termmurah masing-masing material dapat menghemat <strong>${formatRupiah(totalSavings)}</strong>.
                    <br><small>Batas: ${batchResult.thresholds?.pct || 5}% atau Rp ${formatRupiah(batchResult.thresholds?.nominal || 100000)}</small>
                </p>
                <div class="btn-group" style="margin-top:8px;">
                    <button type="button" id="btnKeepOneVendor" class="btn btn-info btn-sm">Pertahankan 1 Vendor (1 Dokumen PO)</button>
                    <button type="button" id="btnSplitMultiVendor" class="btn btn-success btn-sm">Pecah Multi-Vendor (Hemat ${formatRupiah(totalSavings)})</button>
                </div>
            `;

            // Multi-vendor group selection
            const btnSplitMulti = document.getElementById('btnSplitMultiVendor');
            const btnKeepOneVendor = document.getElementById('btnKeepOneVendor');

            if (btnSplitMulti) {
                btnSplitMulti.addEventListener('click', (e) => {
                    e.preventDefault();
                    handleMultiVendorSplit(multiVendorGroups, items);
                });
            }

            if (btnKeepOneVendor) {
                btnKeepOneVendor.addEventListener('click', (e) => {
                    e.preventDefault();
                    multiVendorBanner.style.display = 'none';
                    // Set vendor to single best vendor for all items
                    items.forEach(item => {
                        const itemResult = itemResults[item.kode];
                        if (itemResult) {
                            itemResult.vendor = singleVendorBest.vendor;
                        }
                    });
                });
            }
        }
    }

    function handleMultiVendorSplit(groups, items) {
        const multiVendorBanner = document.getElementById('poMultiVendorBanner');
        const multiVendorTable = document.getElementById('poMultiVendorTable');
        const multiVendorBody = document.getElementById('poMultiVendorBody');
        const poModalProyek = document.getElementById('poModalProyek');

        if (multiVendorBanner) {
            multiVendorBanner.style.display = 'none';
        }

        if (multiVendorTable) {
            multiVendorTable.style.display = 'block';
        }

        // Populate multi-vendor table
        if (multiVendorBody) {
            multiVendorBody.innerHTML = '';
            groups.forEach(group => {
                const vendorRow = document.createElement('tr');
                vendorRow.innerHTML = `
                    <td colspan="7" class="text-left" style="font-weight:bold; background:#1e293b;">
                        Vendor: ${escapeHtml(group.vendor)} - Total: ${formatRupiah(group.total_cost)}
                    </td>
                `;
                multiVendorBody.appendChild(vendorRow);

                group.items.forEach(item => {
                    const row = document.createElement('tr');
                    row.innerHTML = `
                        <td class="text-left">${escapeHtml(item.kode_barang)}</td>
                        <td class="text-left">${escapeHtml(item.nama_material)}</td>
                        <td class="num-right">${item.qty}</td>
                        <td class="num-right">${formatRupiah(item.harga)}</td>
                        <td class="num-right">${escapeHtml(item.vendor)}</td>
                        <td class="num-right">${formatRupiah(item.subtotal)}</td>
                    </tr>`;
                    multiVendorBody.appendChild(row);
                });
            });
        }

        // Update poModalItemsData with vendor info for each item
        items.forEach(item => {
            const itemResult = window.currentBatchItems?.[item.kode];
            if (itemResult) {
                // Use recommended_vendor or cheapest_vendor from batch result
                const selectedVendor = itemResult.vendor_input || itemResult.recommended_vendor || itemResult.cheapest_vendor || 'Vendor Umum';
                const selectedPrice = itemResult.recommended_price || itemResult.cheapest_price || itemResult.base_price || 0;

                poModalItemsData.forEach(mpd => {
                    if (mpd.kode === item.kode) {
                        mpd.vendor = selectedVendor;
                        mpd.harga = selectedPrice;
                    }
                });
            }
        });

        // Render updated items table
        renderPOModalItems();

        // Set flag for multi-vendor mode
        window.multiVendorMode = true;
    }

    loadDashboardData();
});