(function() {
    let pendingList = [], approverList = [], selectedPhone = localStorage.getItem('rab_active_approver') || '';

    function getActiveApprover() {
        if (!approverList.length) return null;
        return approverList.find(a => a.phone_number === selectedPhone) || approverList[0];
    }

    function getFilteredPending() {
        const active = getActiveApprover();
        if (!active) return pendingList;
        const role = String(active.role || '').toUpperCase();
        return pendingList.filter(i => String(i.target_role || '').toUpperCase() === role);
    }

    function injectMenuAndModal() {
        if (!document.getElementById('da-sidebar-link')) {
            const nav = document.querySelector('nav, aside ul, .sidebar-menu, .nav-links') || document.querySelector('aside');
            if (nav) {
                const a = document.createElement('a');
                a.id = 'da-sidebar-link';
                a.href = '#approval';
                a.style.cssText = 'display:flex;justify-content:space-between;align-items:center;padding:10px 14px;margin:4px 8px;border-radius:8px;color:#f8fafc;text-decoration:none;font-size:13px;font-weight:600;background:rgba(245,158,11,0.12);border:1px solid rgba(245,158,11,0.3);';
                a.innerHTML = '<span>Verifikasi & Approval</span><span id="da-nav-cnt" style="background:#ef4444;color:#fff;padding:1px 7px;border-radius:99px;font-size:11px;">0</span>';
                a.onclick = (e) => { e.preventDefault(); openModal(); };
                nav.appendChild(a);
            }
        }

        if (document.getElementById('da-btn')) return;
        const btn = document.createElement('button');
        btn.id = 'da-btn';
        btn.type = 'button';
        btn.style.cssText = 'position:fixed;top:14px;right:18px;z-index:9998;padding:8px 14px;border-radius:8px;border:1px solid #f59e0b;background:#1e293b;color:#fff;font-weight:700;font-size:13px;cursor:pointer;display:flex;align-items:center;gap:8px;box-shadow:0 4px 12px rgba(0,0,0,.35);';
        btn.innerHTML = '<span>Verifikasi Masuk</span><span id="da-cnt" style="background:#ef4444;padding:1px 7px;border-radius:99px;font-size:12px;">0</span>';
        btn.onclick = () => openModal();
        document.body.appendChild(btn);

        const modal = document.createElement('div');
        modal.id = 'da-modal';
        modal.style.cssText = 'display:none;position:fixed;inset:0;z-index:9999;background:rgba(2,6,23,.78);align-items:center;justify-content:center;padding:16px;';
        modal.innerHTML = '<div style="width:100%;max-width:860px;max-height:88vh;overflow-y:auto;background:#0f172a;color:#f8fafc;border:1px solid #334155;border-radius:12px;padding:20px;"><div style="display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid #334155;padding-bottom:10px;margin-bottom:12px;"><div><h3 style="margin:0;font-size:17px;">Pusat Verifikasi & Approval SPV (Per Level & User)</h3><small style="opacity:.75;">Setiap user hanya melihat antrean sesuai level wewenangnya. Kelola user di menu <b>5. Pengaturan</b>.</small></div><button type="button" id="da-close" style="background:#334155;color:#fff;border:none;padding:6px 12px;border-radius:6px;cursor:pointer;">Tutup</button></div><div style="margin-bottom:14px;display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;"><div><label style="font-size:13px;">Login / Bertindak Sebagai: </label><select id="da-spv" style="padding:6px 10px;border-radius:6px;background:#1e293b;color:#fff;border:1px solid #475569;font-weight:600;"></select></div><a href="setting.html" style="font-size:12px;color:#38bdf8;text-decoration:underline;">+ Kelola User & Role Approval</a></div><div id="da-body"></div></div>';
        document.body.appendChild(modal);
        document.getElementById('da-close').onclick = () => { modal.style.display = 'none'; };
    }

    function openModal() {
        renderList();
        document.getElementById('da-modal').style.display = 'flex';
    }

    function updateBadges() {
        const filtered = getFilteredPending();
        const cnt = document.getElementById('da-cnt'), navCnt = document.getElementById('da-nav-cnt');
        if (cnt) cnt.textContent = `${filtered.length}/${pendingList.length}`;
        if (navCnt) navCnt.textContent = pendingList.length;
    }

    function renderList() {
        const sel = document.getElementById('da-spv'), body = document.getElementById('da-body');
        if (!sel || !body) return;

        sel.innerHTML = approverList.map(a => `<option value="${a.phone_number}" ${a.phone_number === (getActiveApprover()?.phone_number) ? 'selected' : ''}>${a.full_name} (${a.role})</option>`).join('');
        sel.onchange = (e) => {
            selectedPhone = e.target.value;
            localStorage.setItem('rab_active_approver', selectedPhone);
            updateBadges();
            renderList();
        };

        const active = getActiveApprover();
        const filtered = getFilteredPending();

        if (!filtered.length) {
            body.innerHTML = `<div style="padding:20px;text-align:center;opacity:.8;border:1px dashed #475569;border-radius:8px;">Tidak ada antrean untuk level <b>${active ? active.role : '-'}</b> saat ini.<br><small>(Total antrean di level lain: ${pendingList.length})</small></div>`;
            return;
        }

        body.innerHTML = filtered.map(i => `<div style="padding:12px;margin-bottom:10px;border-radius:8px;border:1px solid #334155;background:#1e293b;display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;"><div style="flex:1;min-width:260px;"><div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px;margin-bottom:4px;"><b style="color:#38bdf8;">${i.draft_code}</b><span style="background:#334155;padding:2px 6px;border-radius:4px;font-size:11px;">${i.request_type}</span><span style="background:#1d4ed8;padding:2px 6px;border-radius:4px;font-size:11px;">${i.stage_label}</span><small style="opacity:.7;">${i.waktu}</small></div><div style="margin:4px 0;font-weight:600;font-size:13px;">${i.ringkasan}</div><small style="opacity:.75;">Pengaju: ${i.requester_name} (${i.requester_phone})</small></div><div style="display:flex;gap:8px;"><button type="button" onclick="window.doDeskAcc('${i.draft_code}','SETUJU')" style="background:#059669;color:#fff;border:none;padding:7px 12px;border-radius:6px;font-weight:700;cursor:pointer;">Setuju</button><button type="button" onclick="window.doDeskAcc('${i.draft_code}','TOLAK')" style="background:#dc2626;color:#fff;border:none;padding:7px 12px;border-radius:6px;font-weight:700;cursor:pointer;">Tolak</button></div></div>`).join('');
    }

    window.doDeskAcc = async function(code, dec) {
        const active = getActiveApprover();
        if (!active) return alert('Pilih akun SPV terlebih dahulu.');
        if (!confirm(`Yakin ${dec} pengajuan ${code} sebagai ${active.full_name} (${active.role})?`)) return;
        const res = await fetch('php/desktop_approval.php', { method: 'POST', headers: {'Content-Type':'application/json'}, body: JSON.stringify({draft_code:code, decision:dec, approver_phone:active.phone_number}) });
        const d = await res.json();
        alert(d.status === 'success' ? 'Berhasil:\n' + d.message : 'Gagal: ' + d.message);
        await poll(); renderList();
    };

    async function poll() {
        try {
            const r = await fetch('php/desktop_approval.php'), d = await r.json();
            if (d.status === 'success') {
                pendingList = d.pending || []; approverList = d.approvers || [];
                updateBadges();
            }
        } catch (e) {}
    }

    const start = () => { injectMenuAndModal(); poll(); setInterval(poll, 15000); };
    document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', start) : start();
})();
