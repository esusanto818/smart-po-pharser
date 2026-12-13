(function() {
    if (!window.location.pathname.endsWith('index.html') && !window.location.pathname.endsWith('/')) return;

    const LABELS = {
        'OPEN':      { title: 'DRAF (BELUM RILIS)', desc: 'Bisa digabung / menunggu rilis ke vendor' },
        'RELEASED':  { title: 'MENUNGGU KIRIM',     desc: 'PO sudah ke vendor, belum ada pengiriman' },
        'PARTIAL':   { title: 'TERIMA SEBAGIAN',    desc: 'Baru diterima sebagian dari vendor' },
        'COMPLETED': { title: 'SELESAI (100%)',     desc: 'Seluruh barang PO sudah diterima' }
    };

    let poProgressMap = {};

    function enhancePoStatusBadges() {
        const tables = Array.from(document.querySelectorAll('table'));
        const poTable = tables.find(t => t.textContent.includes('No. PO'));
        if (!poTable) return;

        poTable.querySelectorAll('tbody tr').forEach(tr => {
            if (tr.dataset.statusEnhanced === '1') return;
            const cells = Array.from(tr.querySelectorAll('td'));
            if (cells.length < 5) return;

            const poMatch = cells[0].textContent.match(/PO-[A-Z0-9-]+/);
            const noPo = poMatch ? poMatch[0] : '';
            const statusCell = cells[4];
            const rawStatus = statusCell.textContent.trim().toUpperCase();

            if (!LABELS[rawStatus]) return;
            tr.dataset.statusEnhanced = '1';

            const info = LABELS[rawStatus];
            const prog = poProgressMap[noPo];
            let subText = info.desc;

            if (rawStatus === 'PARTIAL' && prog && prog.order > 0) {
                subText = `Masuk ${prog.terima} dari ${prog.order} (Kurang ${prog.sisa})`;
            } else if (rawStatus === 'RELEASED' && prog && prog.order > 0) {
                subText = `Menunggu kirim ${prog.order} dari vendor`;
            }

            const badge = statusCell.querySelector('span, .badge') || statusCell;
            if (badge !== statusCell) {
                badge.textContent = info.title;
                badge.title = subText;
            } else {
                statusCell.innerHTML = `<span style="font-weight:700;">${info.title}</span>`;
            }

            const note = document.createElement('div');
            note.style.cssText = 'font-size:11px; margin-top:4px; opacity:0.8; line-height:1.3;';
            note.textContent = subText;
            statusCell.appendChild(note);
        });
    }

    async function initPoStatusHelper() {
        try {
            const res = await fetch('php/get_po_progress.php');
            const data = await res.json();
            if (data && data.progress) poProgressMap = data.progress;
        } catch (e) {}

        enhancePoStatusBadges();
        const obs = new MutationObserver(() => enhancePoStatusBadges());
        obs.observe(document.body, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initPoStatusHelper);
    else initPoStatusHelper();
})();
