document.addEventListener('DOMContentLoaded', () => {
    const finPoSelect = document.getElementById('finPoSelect');
    const finPoBody = document.getElementById('finPoBody');
    const finHistoryBody = document.getElementById('finHistoryBody');
    const finStatusBox = document.getElementById('finStatusBox');

    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const rupiah = (n) => 'Rp ' + Number(n || 0).toLocaleString('id-ID', {minimumFractionDigits: 2, maximumFractionDigits: 2});

    // Terjemahan status penerimaan barang PO -> label informatif + kelas badge (netral)
    function statusBarangBadge(status) {
        const map = {
            COMPLETED: { label: 'Diterima Penuh', cls: 'badge-barang-completed' },
            PARTIAL:   { label: 'Diterima Sebagian', cls: 'badge-barang-partial' },
            RELEASED:  { label: 'Menunggu Barang', cls: 'badge-barang-released' }
        };
        const m = map[String(status || '').toUpperCase()] || { label: esc(status || '-'), cls: 'badge-barang-default' };
        return `<span class="badge-barang ${m.cls}">${m.label}</span>`;
    }

    // Status bayar dihitung dari sudah_bayar & total_po -> {cls, label}
    function statusBayarBadge(sudahBayar, totalPo) {
        const bayar = Number(sudahBayar || 0);
        const total = Number(totalPo || 0);
        const sisa = total - bayar;
        if (bayar <= 0) return { cls: 'badge-bayar-belum', label: 'BELUM BAYAR' };
        if (sisa > 0) {
            const pct = total > 0 ? Math.floor((bayar / total) * 100) : 0;
            return { cls: 'badge-bayar-sebagian', label: `SEBAGIAN (${pct}%)` };
        }
        return { cls: 'badge-bayar-lunas', label: 'LUNAS' };
    }

    // Umur tagihan (aging) dalam hari -> teks "Umur: X hari"
    function agingLabel(hari, tanggalAcuan) {
        const h = Math.max(0, parseInt(hari, 10) || 0);
        const tgl = tanggalAcuan ? ` <span class="aging-detail">(sejak ${esc(tanggalAcuan)})</span>` : '';
        return `<span class="aging-label">Umur: ${h} hari</span>${tgl}`;
    }

    // Tombol "Bayar": pilih PO tsb di form atas + isi jumlah = sisa, lalu fokus ke form
    function bayarSekarang(poId, sisa) {
        finPoSelect.value = String(poId);
        const opt = finPoSelect.selectedOptions[0];
        if (opt) opt.dataset.sisa = String(sisa);
        document.getElementById('finJumlah').value = sisa > 0 ? sisa : '';
        document.getElementById('finCatatan').focus();
        finPoSelect.closest('.card').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    function showStatus(msg, type = 'info') {
        finStatusBox.textContent = msg;
        finStatusBox.className = `status-box ${type}`;
    }

    async function loadFinance() {
        const res = await fetch('php/finance.api.php?action=load');
        const data = await res.json();
        if (data.status !== 'success') { showStatus(data.message || 'Gagal memuat data finance.', 'error'); return; }

        document.getElementById('sumTotal').textContent = rupiah(data.summary.total_bayar);
        document.getElementById('sumCount').textContent = data.summary.jumlah_transaksi;
        document.getElementById('sumToday').textContent = rupiah(data.summary.hari_ini);

        const opts = ['<option value="">-- Pilih PO... --</option>'].concat(
            data.po_open.map(p => {
                const sisa = Math.max(0, Number(p.total_nilai) - Number(p.sudah_bayar));
                return `<option value="${p.id}" data-sisa="${sisa}">${esc(p.no_po)} — ${esc(p.nama_vendor || '')} (sisa ${rupiah(sisa)})</option>`;
            })
        );
        finPoSelect.innerHTML = opts.join('');

        finPoBody.innerHTML = data.po_open.map(p => {
            const sisa = Math.max(0, Number(p.total_nilai) - Number(p.sudah_bayar));
            const sb = statusBayarBadge(p.sudah_bayar, p.total_nilai);
            const isLunas = sisa <= 0;
            const aksi = isLunas
                ? '<span class="aksi-lunas">—</span>'
                : `<button type="button" class="btn btn-sm btn-bayar" data-po-id="${esc(p.id)}" data-sisa="${sisa}">Bayar</button>`;
            return `<tr>
                <td class="text-left"><strong>${esc(p.no_po)}</strong><br><small>${esc(p.tanggal_po || '-')}</small><br><small class="aging-cell">${agingLabel(p.aging_hari, p.tanggal_acuan)}</small></td>
                <td class="text-left">${esc(p.nama_proyek || '-')} / ${esc(p.nama_vendor || '-')}</td>
                <td class="num-right">${rupiah(p.total_nilai)}</td>
                <td class="num-right">${rupiah(p.sudah_bayar)}</td>
                <td class="num-right"><strong>${rupiah(sisa)}</strong></td>
                <td class="text-left">${statusBarangBadge(p.status)}</td>
                <td class="text-left"><span class="badge-bayar ${sb.cls}">${sb.label}</span></td>
                <td class="text-left">${aksi}</td>
            </tr>`;
        }).join('') || '<tr><td colspan="8" class="text-center">Tidak ada PO aktif.</td></tr>';

        // Pasang handler tombol "Bayar" (delegasi agar aman saat re-render)
        finPoBody.querySelectorAll('.btn-bayar').forEach(btn => {
            btn.addEventListener('click', () => {
                bayarSekarang(parseInt(btn.dataset.poId, 10), parseFloat(btn.dataset.sisa));
            });
        });

        finHistoryBody.innerHTML = data.history.map(h => `<tr>
            <td class="text-left"><strong>${esc(h.no_bayar)}</strong><br><small>${esc(h.tanggal_bayar)}</small></td>
            <td class="text-left">${esc(h.no_po || '-')}<br><small>${esc(h.nama_vendor || '')}</small></td>
            <td class="num-right"><strong>${rupiah(h.jumlah)}</strong></td>
            <td class="text-left">${esc(h.metode)}</td>
            <td class="text-left">${h.draft_code ? '<code>' + esc(h.draft_code) + '</code>' : '-'}</td>
            <td class="text-left">${esc(h.status)}</td>
        </tr>`).join('') || '<tr><td colspan="6" class="text-center">Belum ada riwayat pembayaran.</td></tr>';
    }

    finPoSelect.addEventListener('change', () => {
        const opt = finPoSelect.selectedOptions[0];
        if (opt && opt.dataset.sisa) document.getElementById('finJumlah').value = opt.dataset.sisa;
    });

    document.getElementById('btnCatatBayar').addEventListener('click', async () => {
        const payload = {
            action: 'confirm',
            po_id: parseInt(finPoSelect.value, 10) || 0,
            jumlah: parseFloat(document.getElementById('finJumlah').value || '0'),
            metode: document.getElementById('finMetode').value,
            catatan: document.getElementById('finCatatan').value
        };
        showStatus('Menyimpan pembayaran...', 'info');
        const res = await fetch('php/finance.api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        const result = await res.json();
        showStatus(result.message, result.status === 'success' ? 'info' : 'error');
        if (result.status === 'success') {
            document.getElementById('finJumlah').value = '';
            document.getElementById('finCatatan').value = '';
            loadFinance();
        }
    });

    document.getElementById('btnRefreshFin').addEventListener('click', loadFinance);
    loadFinance();
});
