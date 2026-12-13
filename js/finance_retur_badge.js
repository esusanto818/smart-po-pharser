(function() {
    if (!window.location.pathname.endsWith('finance.html')) return;

    const rupiah = (n) => 'Rp ' + Number(n || 0).toLocaleString('id-ID', { minimumFractionDigits: 0, maximumFractionDigits: 0 });
    function parseRp(str) {
        const clean = String(str || '').replace(/Rp/gi, '').replace(/\./g, '').replace(/,/g, '.').replace(/[^\d.-]/g, '');
        return parseFloat(clean) || 0;
    }

    let deductionsMap = {};

    function applyReturBadges() {
        const tbody = document.getElementById('finPoBody');
        const sel = document.getElementById('finPoSelect');
        if (!tbody) return;

        tbody.querySelectorAll('tr').forEach(tr => {
            if (tr.dataset.returBadged === '1') return;
            const tds = tr.querySelectorAll('td');
            if (tds.length < 6) return;

            const poMatch = tds[0].textContent.match(/PO-[A-Z0-9-]+/);
            if (!poMatch) return;
            const noPo = poMatch[0];
            const info = deductionsMap[noPo];
            if (!info) return;

            tr.dataset.returBadged = '1';
            const pot = Number(info.total_potong_nota || 0);

            if (pot > 0 && info.potong_nota_list.length > 0) {
                const detailLines = info.potong_nota_list.map(x =>
                    `<div>• <b>${x.no_retur}</b>: -${rupiah(x.nilai)} <span style="opacity:.8;">(${x.items})</span></div>`
                ).join('');

                const badgeBox = document.createElement('div');
                badgeBox.style.cssText = 'margin-top:6px;padding:6px 8px;border-radius:6px;background:rgba(16,185,129,0.14);border:1px solid rgba(16,185,129,0.45);color:#6ee7b7;font-size:11px;line-height:1.4;';
                badgeBox.innerHTML = `<div style="font-weight:700;">Potong Nota Retur: -${rupiah(pot)}</div>${detailLines}`;
                tds[0].appendChild(badgeBox);

                // Hitung ulang Sisa Tagihan Bersih pada kolom ke-5 (index 4) & tombol Bayar
                const sisaAwal = parseRp(tds[4].textContent);
                const sisaBersih = Math.max(0, sisaAwal - pot);
                tds[4].innerHTML = `<div style="text-decoration:line-through;opacity:.6;font-size:11px;">${rupiah(sisaAwal)}</div><strong style="color:#34d399;">${rupiah(sisaBersih)}</strong><div style="font-size:10px;opacity:.8;">(Net Potong Nota)</div>`;

                const btnBayar = tr.querySelector('.btn-bayar');
                if (btnBayar) {
                    if (sisaBersih <= 0) {
                        btnBayar.outerHTML = '<span class="aksi-lunas" style="color:#34d399;font-weight:700;">Lunas (Potong Nota)</span>';
                    } else {
                        btnBayar.dataset.sisa = String(sisaBersih);
                    }
                }
            }

            if (info.pending_retur_list && info.pending_retur_list.length > 0) {
                const warnLines = info.pending_retur_list.map(x => `${x.no_retur} (${x.status})`).join(', ');
                const warnBox = document.createElement('div');
                warnBox.style.cssText = 'margin-top:5px;padding:4px 8px;border-radius:5px;background:rgba(245,158,11,0.15);border:1px solid rgba(245,158,11,0.45);color:#fcd34d;font-size:11px;';
                warnBox.textContent = `Retur Berjalan: ${warnLines}`;
                tds[0].appendChild(warnBox);
            }
        });

        // Perbarui juga nominal sisa pada dropdown Pilih PO (#finPoSelect)
        if (sel) {
            Array.from(sel.options).forEach(opt => {
                if (!opt.value || opt.dataset.returAdjusted === '1') return;
                const poMatch = opt.textContent.match(/PO-[A-Z0-9-]+/);
                if (!poMatch) return;
                const info = deductionsMap[poMatch[0]];
                if (info && Number(info.total_potong_nota) > 0) {
                    opt.dataset.returAdjusted = '1';
                    const pot = Number(info.total_potong_nota);
                    const sisaAwal = Number(opt.dataset.sisa || 0);
                    const sisaBersih = Math.max(0, sisaAwal - pot);
                    opt.dataset.sisa = String(sisaBersih);
                    opt.textContent += ` [Potong Nota -${rupiah(pot)} -> Net ${rupiah(sisaBersih)}]`;
                }
            });
        }
    }

    async function initFinanceReturBadge() {
        try {
            const res = await fetch('php/get_finance_retur_deductions.php');
            const d = await res.json();
            if (d && d.status === 'success') {
                deductionsMap = d.deductions || {};
                applyReturBadges();
                const tbody = document.getElementById('finPoBody');
                if (tbody) {
                    const obs = new MutationObserver(() => applyReturBadges());
                    obs.observe(tbody, { childList: true, subtree: true });
                }
            }
        } catch (e) {
            console.warn('Gagal memuat potong nota retur:', e);
        }
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initFinanceReturBadge);
    else initFinanceReturBadge();
})();
