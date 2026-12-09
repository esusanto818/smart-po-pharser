document.addEventListener('DOMContentLoaded', () => {
    const rawTextEl = document.getElementById('rawText');
    const btnExtract = document.getElementById('btnExtract');
    const btnClear = document.getElementById('btnClear');
    
    const btnAllocate = document.getElementById('btnAllocate');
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

    function formatRupiah(angka) {
        return 'Rp ' + Number(angka || 0).toLocaleString('id-ID');
    }

    function showStatus(message, type = 'info') {
        statusBox.textContent = message;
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

            monitorInventoryBody.innerHTML = (data.inventory || []).map(item => `
                <tr>
                    <td class="text-left" style="padding: 8px;"><strong>${escapeHtml(item.kode_barang)}</strong></td>
                    <td class="text-left" style="padding: 8px;">${escapeHtml(item.nama_barang)}</td>
                    <td class="num-right" style="padding: 8px;">${item.stok_gudang} ${escapeHtml(item.satuan)}</td>
                    <td class="num-right" style="padding: 8px; color: #d97706; font-weight: bold;">${item.stok_allocated}</td>
                    <td class="num-right" style="padding: 8px; color: #16a34a; font-weight: bold;">${item.stok_free}</td>
                </tr>
            `).join('') || '<tr><td colspan="5" class="text-center" style="padding:12px;">Data material kosong</td></tr>';

            if (monitorAllocationBody) {
                monitorAllocationBody.innerHTML = (data.allocations || []).map(alc => `
                    <tr>
                        <td class="text-left" style="padding: 8px;">
                            <strong>${escapeHtml(alc.no_alokasi)}</strong><br>
                            <small style="color:#64748b;">${escapeHtml(alc.waktu_alokasi)}</small>
                        </td>
                        <td class="text-left" style="padding: 8px;">${escapeHtml(alc.nama_proyek)}</td>
                        <td class="text-left" style="padding: 8px;">${escapeHtml(alc.daftar_item)}</td>
                        <td class="text-center" style="padding: 8px;">
                            <span class="badge badge-cukup">ALLOCATED</span>
                        </td>
                    </tr>
                `).join('') || '<tr><td colspan="4" class="text-center" style="padding:12px;">Belum ada riwayat alokasi stok</td></tr>';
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

            const fbNote = result.meta.fallback_triggered ? ' [Mode Fallback Aktif]' : '';
            showStatus(`Audit Multi-Agen selesai! (${result.meta.agen1_model})${fbNote}`, 'info');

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
            const response = await fetch('php/release_po.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action_type: actionType,
                    audit: currentPayload.audit,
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
                'Konfirmasi Human-in-the-Loop: Alokasikan stok free gudang yang tersedia untuk proyek ini?',
                'Mengalokasikan...',
                'Stok Sudah Dialokasikan'
            );
        });
    }

    if (btnReleasePO) {
        btnReleasePO.addEventListener('click', () => {
            handleActionSubmit(
                'RELEASE_PO',
                btnReleasePO,
                'Konfirmasi Human-in-the-Loop: Buat & Release PO ke vendor hanya untuk sisa kekurangan stok?',
                'Menyimpan PO...',
                'PO Sisa Sudah Released'
            );
        });
    }

    btnClear.addEventListener('click', () => {
        rawTextEl.value = '';
        currentPayload = null;
        outProyek.textContent = '-';
        outTanggal.textContent = '-';
        outVendor.textContent = '-';
        outTotalHarga.textContent = 'Rp 0';
        itemsTableBody.innerHTML = '<tr><td colspan="6" class="text-center">Belum ada data divalidasi</td></tr>';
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
            const diminta = Number(item.qty_diminta || 0);
            const stokTersedia = Number(item.stok_gudang || 0);
            return diminta > 0 && stokTersedia > 0;
        });

        const hasShortage = items.some(item => {
            const diminta = Number(item.qty_diminta || 0);
            const stokTersedia = Number(item.stok_gudang || 0);
            return diminta > stokTersedia;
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

        if (hasAllocatableStock && hasShortage) {
            btnAllocate.textContent = '1. Alokasikan Stok Tersedia';
            btnReleasePO.textContent = '2. Release PO Sisa Kekurangan';
        } else {
            btnAllocate.textContent = 'Setujui & Alokasi Stok';
            btnReleasePO.textContent = 'Release PO (Beli Vendor)';
        }

        [btnAllocate, btnReleasePO].forEach(btn => {
            btn.style.cursor = canRelease ? 'pointer' : 'not-allowed';
            btn.style.opacity = canRelease ? '1' : '0.6';
            btn.title = '';
        });

        btnAllocate.style.backgroundColor = isKritis ? '#dc2626' : '#2563eb';
        btnReleasePO.style.backgroundColor = isKritis ? '#dc2626' : '#16a34a';
    }

    function renderOutput(result) {
        const data = result.audit;
        const advisor = result.advisor;

        outProyek.textContent = data.nama_proyek || 'Tidak disebutkan';
        outTanggal.textContent = data.tanggal_kirim || 'Tidak disebutkan';
        outVendor.textContent = data.nama_vendor || 'Tidak disebutkan';
        outTotalHarga.textContent = formatRupiah(data.total_estimasi_harga);

        itemsTableBody.innerHTML = '';
        if (Array.isArray(data.items) && data.items.length > 0) {
            data.items.forEach((item) => {
                let badgeClass = 'badge-tidak-ada';
                if (item.status_stok === 'STOK_CUKUP') badgeClass = 'badge-cukup';
                else if (item.status_stok === 'STOK_KURANG') badgeClass = 'badge-kurang';
                // TIDAK_TERDAFTAR tetap pakai badge-tidak-ada

                const diminta = Number(item.qty_diminta || 0);
                const stok = Number(item.stok_gudang || 0);
                const splitHint = (stok > 0 && diminta > stok)
                    ? `<br><small style="color:#d97706;">Alokasi: ${stok} | PO Sisa: ${diminta - stok}</small>`
                    : '';

                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td class="text-left"><strong>${escapeHtml(item.kode_barang || 'Tidak dikenal')}</strong></td>
                    <td class="text-left">${escapeHtml(item.nama_barang || 'Tidak dikenal')}</td>
                    <td class="num-right">${diminta} ${escapeHtml(item.satuan || '')}${splitHint}</td>
                    <td class="num-right">${stok}</td>
                    <td class="num-right">${formatRupiah(item.harga_satuan)}</td>
                    <td class="text-left"><span class="badge ${badgeClass}">${escapeHtml(item.status_stok)}</span></td>
                `;
                itemsTableBody.appendChild(tr);
            });
        } else {
            // Render pesan jika items kosong
            itemsTableBody.innerHTML = '<tr><td colspan="6" class="text-center" style="padding:12px;">Tidak ada item yang diekstrak</td></tr>';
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
                const diminta = Number(it.qty_diminta || 0);
                const stokTersedia = Number(it.stok_gudang || 0);
                const sat = it.satuan || '';
                const status = it.status_stok || 'TIDAK_TERDAFTAR';

                // Hanya tampilkan rincian bila item terdaftar di katalog
                if (status !== 'TIDAK_TERDAFTAR' && stokTersedia > 0) {
                    const keterangan = status === 'STOK_CUKUP' ? 'stok cukup' : (status === 'STOK_KURANG' ? 'stok kurang' : 'status lain');
                    return `Stok ${it.nama_barang || '-'}: ${diminta} ${sat} diminta, ${stokTersedia} ${sat} tersedia (${keterangan}).`;
                }
                return '';
            }).filter(Boolean).join(' ');

            const baseMsg = advisor.ringkasan_eksekutif || '-';
            advisorTextEl.innerHTML = `${escapeHtml(baseMsg)}${infoRincian ? `<br><strong style="display:inline-block;margin-top:6px;">📌 ${escapeHtml(infoRincian)}</strong>` : ''}`;
        }

        updateActionButtons(data, advisor);

        rawJsonOutput.textContent = JSON.stringify(result, null, 2);
    }

    loadDashboardData();
});
