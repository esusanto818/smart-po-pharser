(function() {
    if (!window.location.pathname.endsWith('index.html') && !window.location.pathname.endsWith('/')) return;
    function fmtNum(n) { return Number(n || 0).toLocaleString('id-ID', { maximumFractionDigits: 2 }); }
    async function renderAllocationMonitor() {
        try {
            const res = await fetch('php/get_allocation_monitor.php');
            const data = await res.json();
            if (!data || data.status !== 'success') return;
            let container = document.getElementById('allocation-monitor-card');
            if (!container) {
                const tables = Array.from(document.querySelectorAll('table'));
                const allocTable = tables.find(t => t.textContent.includes('No. Alokasi'));
                const anchor = allocTable ? (allocTable.closest('.card, section, div') || allocTable.parentElement) : document.body;
                container = document.createElement('div');
                container.id = 'allocation-monitor-card';
                container.style.cssText = 'margin:20px 0;padding:18px;border-radius:10px;border:1px solid rgba(148,163,184,0.25);background:rgba(15,23,42,0.55);';
                anchor.parentNode.insertBefore(container, anchor.nextSibling);
            }
            const projects = data.projects || [];
            if (projects.length === 0) {
                container.innerHTML = '<h3 style="margin:0 0 8px 0;">Kartu Monitoring Alokasi & Issue per Proyek</h3><p style="opacity:0.75;margin:0;">Belum ada data alokasi proyek.</p>';
                return;
            }
            const selectedProj = container.dataset.selectedProj || projects[0].nama_proyek;
            const current = projects.find(p => p.nama_proyek.toLowerCase() === selectedProj.toLowerCase()) || projects[0];
            const optionsHtml = projects.map(p => `<option value="${p.nama_proyek}" ${p.nama_proyek.toLowerCase() === current.nama_proyek.toLowerCase() ? 'selected' : ''}>Proyek: ${p.nama_proyek}</option>`).join('');
            const cardsHtml = current.materials.map(m => {
                const rowsHtml = m.events.map(ev => {
                    const bg = ev.jenis === 'TAMBAH_ALOKASI' ? '#047857' : (ev.jenis === 'ISSUE_KELUAR' ? '#b45309' : '#1d4ed8');
                    const pref = ev.jenis === 'ISSUE_KELUAR' ? '' : '+';
                    return `<tr style="border-bottom:1px solid rgba(148,163,184,0.12);"><td style="padding:7px 10px;white-space:nowrap;">${ev.tanggal}</td><td style="padding:7px 10px;"><span style="background:${bg};color:#fff;padding:2px 8px;border-radius:4px;font-size:11px;font-weight:600;">${ev.label}</span></td><td style="padding:7px 10px;font-family:monospace;">${ev.ref}</td><td style="padding:7px 10px;text-align:right;font-weight:600;">${pref}${fmtNum(ev.qty)} ${m.satuan}</td><td style="padding:7px 10px;text-align:right;font-weight:700;">${fmtNum(ev.saldo_setelah)} ${m.satuan}</td><td style="padding:7px 10px;opacity:0.85;">${ev.keterangan}</td></tr>`;
                }).join('');
                return `<div style="margin-top:14px;padding:14px;border-radius:8px;border:1px solid rgba(148,163,184,0.2);background:rgba(30,41,59,0.65);"><div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;margin-bottom:10px;"><div style="font-weight:700;font-size:15px;">${m.kode_barang} - ${m.nama_barang}</div><div style="display:flex;gap:14px;font-size:13px;"><span>Total Alokasi: <b>${fmtNum(m.total_alokasi)} ${m.satuan}</b></span><span>Total Issue: <b style="color:#fbbf24;">${fmtNum(m.total_issue)} ${m.satuan}</b></span><span>Sisa Kuota: <b style="color:#34d399;">${fmtNum(m.sisa)} ${m.satuan}</b></span></div></div><div style="overflow-x:auto;"><table style="width:100%;border-collapse:collapse;font-size:13px;"><thead><tr style="text-align:left;border-bottom:1px solid rgba(148,163,184,0.25);opacity:0.8;"><th style="padding:6px 10px;">Tanggal & Jam</th><th style="padding:6px 10px;">Aktivitas</th><th style="padding:6px 10px;">No. Dokumen</th><th style="padding:6px 10px;text-align:right;">Qty Mutasi</th><th style="padding:6px 10px;text-align:right;">Sisa Berjalan</th><th style="padding:6px 10px;">Keterangan</th></tr></thead><tbody>${rowsHtml}</tbody></table></div></div>`;
            }).join('');
            container.innerHTML = `<div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;"><div><h3 style="margin:0;font-size:17px;">Kartu Monitoring Alokasi & Issue per Proyek</h3><small style="opacity:0.75;">Jejak kronologis Alokasi Awal, Tambah Alokasi, Issue Keluar, dan Sisa Kuota Proyek</small></div><select id="select-monitor-proyek" style="padding:7px 12px;border-radius:6px;font-weight:600;">${optionsHtml}</select></div>${cardsHtml}`;
            document.getElementById('select-monitor-proyek').addEventListener('change', function(e) { container.dataset.selectedProj = e.target.value; renderAllocationMonitor(); });
        } catch (err) { console.warn('Gagal memuat monitor alokasi:', err); }
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', renderAllocationMonitor); else renderAllocationMonitor();
})();
