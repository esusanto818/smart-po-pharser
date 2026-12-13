(function() {
    if (!window.location.pathname.endsWith('users.html')) return;
    const rupiah = (n) => 'Rp ' + Number(n || 0).toLocaleString('id-ID');
    function mountRulesSection() {
        const main = document.querySelector('main.main-content') || document.querySelector('main') || document.body;
        if (!main || document.getElementById('approval-rules-section')) return;
        const sec = document.createElement('div');
        sec.id = 'approval-rules-section';
        sec.style.cssText = 'margin-top:24px;padding:18px;border-radius:10px;border:1px solid #334155;background:#0f172a;';
        sec.innerHTML = '<h3 style="margin:0 0 4px 0;font-size:17px;">Matriks Aturan Approval Berjenjang (WA & Desktop)</h3><p style="margin:0 0 14px 0;font-size:12px;opacity:.75;">Atur 1x approval (Supervisor) atau 2-Level (Supervisor -> Direktur) per tipe transaksi, serta batas nominal otomatis naik ke Level 2.</p><form id="ur-form" style="margin-bottom:16px;"><div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin-bottom:12px;"><div><label style="display:block;font-size:12px;margin-bottom:4px;">Tipe Transaksi *</label><select id="ur-type" style="width:100%;padding:8px;border-radius:6px;border:1px solid #475569;background:#1e293b;color:#fff;"><option value="ALOKASI">ALOKASI</option><option value="PO">PO</option><option value="GRN">GRN</option><option value="ISSUE">ISSUE</option><option value="FINANCE">FINANCE</option></select></div><div><label style="display:block;font-size:12px;margin-bottom:4px;">Deskripsi</label><input type="text" id="ur-desc" placeholder="Deskripsi singkat" style="width:100%;box-sizing:border-box;padding:8px;border-radius:6px;border:1px solid #475569;background:#1e293b;color:#fff;"></div><div><label style="display:block;font-size:12px;margin-bottom:4px;">Jumlah Level</label><select id="ur-levels" style="width:100%;padding:8px;border-radius:6px;border:1px solid #475569;background:#1e293b;color:#fff;"><option value="1">1x Approval (Level 1)</option><option value="2">2-Level (Level 1 -> Level 2)</option></select></div><div><label style="display:block;font-size:12px;margin-bottom:4px;">Batas Nominal ke L2 (Rp)</label><input type="number" id="ur-min" value="0" min="0" step="1000" style="width:100%;box-sizing:border-box;padding:8px;border-radius:6px;border:1px solid #475569;background:#1e293b;color:#fff;"></div><div><label style="display:block;font-size:12px;margin-bottom:4px;">Role Level 1</label><select id="ur-l1" style="width:100%;padding:8px;border-radius:6px;border:1px solid #475569;background:#1e293b;color:#fff;"><option value="SUPERVISOR">SUPERVISOR</option><option value="DIREKTUR">DIREKTUR</option></select></div><div><label style="display:block;font-size:12px;margin-bottom:4px;">Role Level 2</label><select id="ur-l2" style="width:100%;padding:8px;border-radius:6px;border:1px solid #475569;background:#1e293b;color:#fff;"><option value="DIREKTUR">DIREKTUR</option><option value="SUPERVISOR">SUPERVISOR</option></select></div></div><div style="display:flex;align-items:center;gap:14px;"><label style="display:flex;align-items:center;gap:6px;font-size:13px;cursor:pointer;"><input type="checkbox" id="ur-active" checked> Aturan Aktif</label><button type="submit" style="background:#10b981;color:#fff;border:none;padding:8px 16px;border-radius:6px;font-weight:700;cursor:pointer;">Simpan Aturan</button></div></form><div style="overflow-x:auto;"><table style="width:100%;border-collapse:collapse;font-size:13px;"><thead><tr style="text-align:left;border-bottom:1px solid #334155;opacity:.85;"><th style="padding:9px;">Tipe</th><th style="padding:9px;">Deskripsi</th><th style="padding:9px;">Level</th><th style="padding:9px;">Batas L2 (Rp)</th><th style="padding:9px;">L1 Role</th><th style="padding:9px;">L2 Role</th><th style="padding:9px;">Status</th><th style="padding:9px;">Aksi</th></tr></thead><tbody id="ur-tbody"><tr><td colspan="8" style="padding:12px;">Memuat aturan approval...</td></tr></tbody></table></div>';
        main.appendChild(sec);
        document.getElementById('ur-form').onsubmit = async (e) => {
            e.preventDefault();
            const payload = { request_type: document.getElementById('ur-type').value, description: document.getElementById('ur-desc').value.trim(), approval_levels: parseInt(document.getElementById('ur-levels').value, 10), min_amount_for_l2: parseFloat(document.getElementById('ur-min').value || '0'), level1_role: document.getElementById('ur-l1').value, level2_role: document.getElementById('ur-l2').value, is_active: document.getElementById('ur-active').checked };
            const res = await fetch('php/wa_approval_setting.php?action=save_rule', { method: 'POST', headers: {'Content-Type':'application/json'}, body: JSON.stringify(payload) });
            const d = await res.json();
            alert(d.status === 'success' ? (d.message || 'Aturan disimpan!') : ('Gagal: ' + d.message));
            if (d.status === 'success') loadRules();
        };
        loadRules();
    }
    async function loadRules() {
        const tbody = document.getElementById('ur-tbody');
        if (!tbody) return;
        try {
            const res = await fetch('php/wa_approval_setting.php?action=load_rules');
            const d = await res.json();
            const rules = d.rules || [];
            if (!rules.length) { tbody.innerHTML = '<tr><td colspan="8" style="padding:12px;opacity:.7;">Belum ada aturan approval.</td></tr>'; return; }
            tbody.innerHTML = rules.map(r => `<tr style="border-bottom:1px solid #1e293b;"><td style="padding:9px;"><b>${r.request_type}</b></td><td style="padding:9px;">${r.description || '-'}</td><td style="padding:9px;">${r.approval_levels} Level</td><td style="padding:9px;">${rupiah(r.min_amount_for_l2)}</td><td style="padding:9px;"><span style="background:#0284c7;color:#fff;padding:2px 7px;border-radius:4px;font-size:11px;">${r.level1_role || '-'}</span></td><td style="padding:9px;"><span style="background:#d97706;color:#fff;padding:2px 7px;border-radius:4px;font-size:11px;">${r.level2_role || '-'}</span></td><td style="padding:9px;"><span style="color:${r.is_active ? '#34d399' : '#f87171'};font-weight:700;">${r.is_active ? 'Aktif' : 'Nonaktif'}</span></td><td style="padding:9px;"><button type="button" onclick='window.fillRuleForm(${JSON.stringify(r)})' style="background:#0284c7;color:#fff;border:none;padding:4px 10px;border-radius:5px;font-size:12px;cursor:pointer;">Edit</button></td></tr>`).join('');
        } catch (e) { tbody.innerHTML = '<tr><td colspan="8" style="padding:12px;color:#f87171;">Gagal memuat aturan approval.</td></tr>'; }
    }
    window.fillRuleForm = function(r) {
        document.getElementById('ur-type').value = r.request_type;
        document.getElementById('ur-desc').value = r.description || '';
        document.getElementById('ur-levels').value = String(r.approval_levels || 1);
        document.getElementById('ur-min').value = r.min_amount_for_l2 || 0;
        if (r.level1_role) document.getElementById('ur-l1').value = r.level1_role;
        if (r.level2_role) document.getElementById('ur-l2').value = r.level2_role;
        document.getElementById('ur-active').checked = !!r.is_active;
        document.getElementById('approval-rules-section').scrollIntoView({ behavior: 'smooth' });
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mountRulesSection);
    else mountRulesSection();
})();
