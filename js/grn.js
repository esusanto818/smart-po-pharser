document.addEventListener('DOMContentLoaded', () => {
    const selectPo = document.getElementById('selectPo');
    const rawSjText = document.getElementById('rawSjText');
    const sjImageInput = document.getElementById('sjImageInput');
    const sjImagePreview = document.getElementById('sjImagePreview');
    const btnAuditGrn = document.getElementById('btnAuditGrn');
    const btnClearGrn = document.getElementById('btnClearGrn');
    const btnConfirmGrn = document.getElementById('btnConfirmGrn');
    const grnStatusBox = document.getElementById('grnStatusBox');

    const outGrnNoPo = document.getElementById('outGrnNoPo');
    const outNoSj = document.getElementById('outNoSj');
    const outGrnProyekVendor = document.getElementById('outGrnProyekVendor');
    const outTglTerima = document.getElementById('outTglTerima');
    const grnItemsBody = document.getElementById('grnItemsBody');
    const grnAdvisorBox = document.getElementById('grnAdvisorBox');
    const grnMatchBadge = document.getElementById('grnMatchBadge');
    const grnAdvisorText = document.getElementById('grnAdvisorText');
    const grnRawJson = document.getElementById('grnRawJson');

    const monitorGrnHistoryBody = document.getElementById('monitorGrnHistoryBody');
    const monitorGrnOutstandingBody = document.getElementById('monitorGrnOutstandingBody');
    const monitorGrnStockBody = document.getElementById('monitorGrnStockBody');
    const btnRefreshGrnMonitor = document.getElementById('btnRefreshGrnMonitor');

    let currentGrnPayload = null;
    let base64SjImage = null;

    function showStatus(msg, type = 'info') {
        grnStatusBox.textContent = msg;
        grnStatusBox.className = `status-box ${type}`;
    }

    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = String(text ?? '');
        return div.innerHTML;
    }

    if (sjImageInput) {
        sjImageInput.addEventListener('change', (e) => {
            const file = e.target.files[0];
            if (!file) {
                base64SjImage = null;
                sjImagePreview.style.display = 'none';
                return;
            }
            const reader = new FileReader();
            reader.onload = () => {
                base64SjImage = reader.result;
                sjImagePreview.src = base64SjImage;
                sjImagePreview.style.display = 'block';
            };
            reader.readAsDataURL(file);
        });
    }

    async function loadGrnDashboard() {
        try {
            const res = await fetch('php/process_grn.php?action=list');
            const data = await res.json();
            if (data.status !== 'success') throw new Error(data.message || 'Gagal memuat data GRN');

            const currentVal = selectPo.value;
            selectPo.innerHTML = '<option value="">-- Pilih Purchase Order (RELEASED / PARTIAL) --</option>' +
                (data.open_pos || []).map(po => 
                    `<option value="${po.id}">${escapeHtml(po.no_po)} | ${escapeHtml(po.nama_proyek)} (${escapeHtml(po.nama_vendor)}) - [${escapeHtml(po.status)}]</option>`
                ).join('');
            if (currentVal) selectPo.value = currentVal;

            if (monitorGrnOutstandingBody) {
                monitorGrnOutstandingBody.innerHTML = (data.outstanding_pos || []).map(item => `
                    <tr>
                        <td class="text-left" style="padding: 8px;">
                            <strong>${escapeHtml(item.no_po)}</strong><br>
                            <small style="color:#64748b;">${escapeHtml(item.nama_proyek)} (${escapeHtml(item.nama_vendor)})</small>
                        </td>
                        <td class="text-left" style="padding: 8px;">
                            <strong>${escapeHtml(item.kode_barang)}</strong> - ${escapeHtml(item.nama_barang)}
                        </td>
                        <td class="num-right" style="padding: 8px;">${item.qty_po}</td>
                        <td class="num-right" style="padding: 8px;">${item.qty_received}</td>
                        <td class="num-right" style="padding: 8px; color: #dc2626; font-weight: bold;">${item.sisa_kurang}</td>
                    </tr>
                `).join('') || '<tr><td colspan="5" class="text-center" style="padding:12px; color:#16a34a;">Semua item PO sudah diterima lengkap (0 kekurangan)</td></tr>';
            }

            monitorGrnHistoryBody.innerHTML = (data.grn_history || []).map(g => {
                const poStatus = g.po_status || '-';
                const poBadgeClass = poStatus === 'COMPLETED' ? 'badge-cukup' : 'badge-kurang';

                return `
                <tr>
                    <td class="text-left" style="padding: 8px;">
                        <strong>${escapeHtml(g.no_grn)}</strong><br>
                        <small style="color:#64748b;">${escapeHtml(g.tanggal_terima)}</small>
                    </td>
                    <td class="text-left" style="padding: 8px;">
                        <div>
                            PO: <strong>${escapeHtml(g.no_po)}</strong>
                            <span class="badge ${poBadgeClass}" style="font-size: 0.7rem; padding: 2px 6px; margin-left: 4px;">${escapeHtml(poStatus)}</span>
                        </div>
                        <small style="color:#64748b;">SJ: ${escapeHtml(g.no_surat_jalan || '-')}</small> ${g.bukti_foto ? `<a href="${escapeHtml(g.bukti_foto)}" target="_blank" style="display:inline-block;margin-left:6px;padding:1px 7px;font-size:11px;font-weight:600;background:#1e293b;color:#38bdf8;border:1px solid #38bdf8;border-radius:4px;text-decoration:none;">Lihat Bukti SJ</a>` : `<span style="margin-left:6px;font-size:11px;color:#475569;">(Tanpa Foto)</span>`}
                    </td>
                    <td class="text-left" style="padding: 8px;">${escapeHtml(g.daftar_item)}</td>
                    <td class="text-center" style="padding: 8px;">
                        <span class="badge ${g.status_match === 'FULL_MATCH' ? 'badge-cukup' : 'badge-kurang'}">${escapeHtml(g.status_match)}</span>
                        ${g.bukti_foto ? `<div style="margin-top:6px;"><a href="${escapeHtml(g.bukti_foto)}" target="_blank" rel="noopener" style="font-size:0.8rem; font-weight:600; color:#2563eb; text-decoration:underline;">Lihat Bukti SJ</a></div>` : ''}
                    </td>
                </tr>
                `;
            }).join('') || '<tr><td colspan="4" class="text-center" style="padding:12px;">Belum ada riwayat penerimaan barang</td></tr>';

            monitorGrnStockBody.innerHTML = (data.inventory || []).map(item => `
                <tr>
                    <td class="text-left" style="padding: 8px;"><strong>${escapeHtml(item.kode_barang)}</strong></td>
                    <td class="text-left" style="padding: 8px;">${escapeHtml(item.nama_barang)}</td>
                    <td class="num-right" style="padding: 8px; font-weight: bold;">${item.stok_gudang} ${escapeHtml(item.satuan)}</td>
                    <td class="num-right" style="padding: 8px; color: #d97706;">${item.stok_allocated}</td>
                    <td class="num-right" style="padding: 8px; color: #16a34a; font-weight: bold;">${item.stok_free}</td>
                </tr>
            `).join('') || '<tr><td colspan="5" class="text-center" style="padding:12px;">Data stok kosong</td></tr>';

        } catch (err) {
            console.error(err);
        }
    }
    if (btnRefreshGrnMonitor) {
        btnRefreshGrnMonitor.addEventListener('click', loadGrnDashboard);
    }

    function autoSelectPoFromText(txt) {
        if (!txt || !selectPo) return '';
        const m = String(txt).match(/PO-\d{8}-[A-Z0-9]+/i);
        if (!m) return selectPo.value;
        const targetNo = m[0].toUpperCase();
        for (let i = 0; i < selectPo.options.length; i++) {
            if ((selectPo.options[i].textContent || '').toUpperCase().includes(targetNo)) {
                selectPo.value = selectPo.options[i].value;
                selectPo.dispatchEvent(new Event('change'));
                return selectPo.value;
            }
        }
        return selectPo.value;
    }

    if (rawSjText) {
        rawSjText.addEventListener('input', () => autoSelectPoFromText(rawSjText.value));
    }

    btnAuditGrn.addEventListener('click', async () => {
        const text = rawSjText.value.trim();
        const poId = autoSelectPoFromText(text) || selectPo.value;

        if (!poId && !text && !base64SjImage) {
            showStatus('Pilih Purchase Order atau masukkan teks / foto Surat Jalan.', 'error');
            return;
        }
        if (!text && !base64SjImage) {
            showStatus('Masukkan teks Surat Jalan atau unggah foto Surat Jalan.', 'error');
            return;
        }

        btnAuditGrn.disabled = true;
        btnAuditGrn.textContent = 'Mengaudit 3-Way Match...';
        grnAdvisorBox.className = 'advisor-box hidden';
        showStatus('AI sedang mencocokkan Surat Jalan dengan item PO di PostgreSQL...', 'info');

        try {
            const res = await fetch('php/process_grn.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'audit',
                    po_id: poId,
                    raw_text: text,
                    image_base64: base64SjImage
                })
            });

            const result = await res.json();
            if (!res.ok || result.status !== 'success') {
                throw new Error(result.message || 'Gagal melakukan audit GRN.');
            }

            currentGrnPayload = result;
            if (result.grn_audit && result.grn_audit.po_id && selectPo) { selectPo.value = String(result.grn_audit.po_id); }
            renderGrnAudit(result);
            showStatus(`Audit 3-Way Matching selesai! (${result.meta.model_used})`, 'info');

        } catch (err) {
            showStatus(err.message, 'error');
        } finally {
            btnAuditGrn.disabled = false;
            btnAuditGrn.textContent = 'Audit Surat Jalan (AI 3-Way Match)';
        }
    });

    function renderGrnAudit(result) {
        const grn = result.grn_audit;
        outGrnNoPo.textContent = grn.no_po || '-';
        outNoSj.textContent = grn.no_surat_jalan || 'Tidak disebutkan';
        outGrnProyekVendor.textContent = `${grn.nama_proyek || '-'} / ${grn.nama_vendor || '-'}`;
        outTglTerima.textContent = grn.tanggal_terima || '-';

        grnItemsBody.innerHTML = '';
        (grn.items || []).forEach(item => {
            const selisih = Number(item.selisih || 0);
            let badgeClass = 'badge-cukup';
            if (item.status_item === 'OVER_DELIVERY' || item.status_item === 'TIDAK_SESUAI_PO') {
                badgeClass = 'badge-tidak-ada';
            } else if (item.status_item === 'PARTIAL') {
                badgeClass = 'badge-kurang';
            }

            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td class="text-left"><strong>${escapeHtml(item.kode_barang || '-')}</strong></td>
                <td class="text-left">${escapeHtml(item.nama_barang || '-')}</td>
                <td class="num-right">${item.qty_po ?? 0}</td>
                <td class="num-right"><strong>${item.qty_diterima ?? 0}</strong></td>
                <td class="num-right">${selisih > 0 ? '+' + selisih : selisih}</td>
                <td class="text-left"><span class="badge ${badgeClass}">${escapeHtml(item.status_item)}</span></td>
            `;
            grnItemsBody.appendChild(tr);
        });

        const matchStatus = grn.status_match || 'PERINGATAN';
        grnMatchBadge.textContent = matchStatus;
        grnAdvisorText.textContent = grn.catatan_audit || '-';

        const isOver = matchStatus === 'OVER_DELIVERY';
        const isHardBlocked = matchStatus === 'REJECTED' || matchStatus === 'DUPLICATE_SJ';
        grnAdvisorBox.className = `advisor-box ${(isOver || isHardBlocked) ? 'KRITIS' : (matchStatus === 'FULL_MATCH' ? 'AMAN' : 'PERINGATAN')}`;

        let overBox = document.getElementById('grnOverDeliveryActions');
        if (!overBox) {
            overBox = document.createElement('div');
            overBox.id = 'grnOverDeliveryActions';
            overBox.style.cssText = 'display:none;margin-top:10px;padding:12px;border-radius:8px;background:#1e293b;border:1px solid #f59e0b;';
            btnConfirmGrn.parentElement.insertAdjacentElement('afterend', overBox);
        }

        if (isOver) {
            btnConfirmGrn.style.display = 'none';
            overBox.style.display = 'block';
            overBox.innerHTML = `
                <div style="font-weight:bold;color:#fbbf24;margin-bottom:8px;">⚠️ Terdeteksi Kelebihan Kirim (Over-Delivery) — Pilih Tindakan:</div>
                <div style="display:flex;flex-wrap:wrap;gap:8px;">
                    <button type="button" id="btnAcceptPoAndRetur" class="btn btn-primary" style="background:#16a34a;border:none;">1. Terima Sesuai Sisa PO & Auto-Retur Kelebihan</button>
                    <button type="button" id="btnRejectAllOver" class="btn btn-secondary" style="background:#dc2626;color:#fff;border:none;">2. Tolak Seluruh Surat Jalan</button>
                </div>`;

            document.getElementById('btnAcceptPoAndRetur').onclick = async () => {
                if (!confirm('Terima GRN sesuai sisa kuantitas PO dan buatkan dokumen Retur otomatis untuk kelebihannya?')) return;
                const btn = document.getElementById('btnAcceptPoAndRetur');
                btn.disabled = true; btn.textContent = 'Memproses GRN & Auto-Retur...';
                try {
                    const r = await fetch('php/process_grn.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ action: 'confirm_partial_retur', grn_audit: currentGrnPayload.grn_audit })
                    });
                    const j = await r.json();
                    if (!r.ok || j.status !== 'success') throw new Error(j.message || 'Gagal memproses');
                    showStatus(j.message, 'info');
                    overBox.innerHTML = `<div style="color:#22c55e;font-weight:bold;">✓ ${escapeHtml(j.message)}</div>` +
                        (j.retur_id ? `<div style="margin-top:8px;"><a href="php/print_retur.php?id=${j.retur_id}" target="_blank" class="btn btn-info btn-sm">Cetak Surat Jalan Retur (${escapeHtml(j.no_retur)})</a> <a href="retur.html" class="btn btn-secondary btn-sm">Lihat di Menu Retur →</a></div>` : '');
                    loadGrnDashboard();
                } catch (err) {
                    showStatus(err.message, 'error');
                    btn.disabled = false;
                }
            };

            document.getElementById('btnRejectAllOver').onclick = () => {
                if (!confirm('Tolak seluruh pengiriman Surat Jalan ini?')) return;
                btnClearGrn.click();
                showStatus('Surat Jalan ditolak penuh karena Over-Delivery.', 'error');
            };
        } else {
            overBox.style.display = 'none';
            btnConfirmGrn.style.display = 'inline-block';
            btnConfirmGrn.disabled = isHardBlocked;
            btnConfirmGrn.textContent = isHardBlocked
                ? '🔒 Ditolak: Duplikat Surat Jalan'
                : 'Terima Dokumen GRN';
            btnConfirmGrn.style.backgroundColor = isHardBlocked ? '#9ca3af' : '#16a34a';
            btnConfirmGrn.style.cursor = isHardBlocked ? 'not-allowed' : 'pointer';
        }

        grnRawJson.textContent = JSON.stringify(result, null, 2);
    }

    btnConfirmGrn.addEventListener('click', async () => {
        if (!currentGrnPayload) return;
        if (!confirm('Terima GRN?')) return;

        btnConfirmGrn.disabled = true;
        btnConfirmGrn.textContent = 'Menyimpan GRN & Menambah Stok...';

        try {
            const res = await fetch('php/process_grn.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'confirm',
                    grn_audit: currentGrnPayload.grn_audit,
                    image_base64: base64SjImage
                })
            });

            const result = await res.json();
            if (!res.ok || result.status !== 'success') {
                throw new Error(result.message || 'Gagal menyimpan GRN.');
            }

            showStatus(result.message, 'info');
            btnConfirmGrn.textContent = 'Dokumen GRN Tersimpan (Menunggu Putaway WHR)';
            loadGrnDashboard();

        } catch (err) {
            showStatus(err.message, 'error');
            btnConfirmGrn.disabled = false;
            btnConfirmGrn.textContent = 'Terima Dokumen GRN';
        }
    });

    btnClearGrn.addEventListener('click', () => {
        rawSjText.value = '';
        sjImageInput.value = '';
        base64SjImage = null;
        sjImagePreview.style.display = 'none';
        currentGrnPayload = null;
        outGrnNoPo.textContent = '-';
        outNoSj.textContent = '-';
        outGrnProyekVendor.textContent = '-';
        outTglTerima.textContent = '-';
        grnItemsBody.innerHTML = '<tr><td colspan="6" class="text-center">Belum ada data Surat Jalan diaudit</td></tr>';
        grnAdvisorBox.className = 'advisor-box hidden';
        grnStatusBox.className = 'status-box hidden';
        grnRawJson.textContent = '{}';
    });

    loadGrnDashboard();
});
