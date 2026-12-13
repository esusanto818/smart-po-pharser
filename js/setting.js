document.addEventListener('DOMContentLoaded', () => {
    const formContainer = document.getElementById('settingsFormContainer');
    const maskTableBody = document.getElementById('maskTableBody');
    const logsTableBody = document.getElementById('logsTableBody');
    const totalTokensSummary = document.getElementById('totalTokensSummary');
    const statusBox = document.getElementById('statusBox');
    const waStatusBox = document.getElementById('waStatusBox');
    const vendorPolicyStatus = document.getElementById('vendorPolicyStatus');
    const waUsersTableBody = document.getElementById('waUsersTableBody');
    const waRulesTableBody = document.getElementById('waRulesTableBody');

    function showStatus(msg, type = 'info') {
        statusBox.textContent = msg;
        statusBox.className = `status-box ${type}`;
    }

    function showWaStatus(msg, type = 'info') {
        if (!waStatusBox) return;
        waStatusBox.textContent = msg;
        waStatusBox.className = `status-box ${type}`;
    }

    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const rupiah = (n) => 'Rp ' + Number(n || 0).toLocaleString('id-ID', {minimumFractionDigits: 2, maximumFractionDigits: 2});

    /* ---------- WA Users & Approval Rules (dinamis, zero hardcode) ---------- */
    async function apiWa(action, payload) {
        const isGet = payload === undefined;
        const res = await fetch('php/wa_approval_setting.php?action=' + action, isGet
            ? undefined
            : { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
        return res.json();
    }

    async function loadWaUsers() {
        const data = await apiWa('load_users');
        if (data.status !== 'success') { waUsersTableBody.innerHTML = '<tr><td colspan="5" class="text-center">Gagal memuat user.</td></tr>'; return; }
        waUsersTableBody.innerHTML = data.users.map(u => `
            <tr>
                <td class="text-left"><code>${esc(u.phone_number)}</code></td>
                <td class="text-left">${esc(u.full_name)}</td>
                <td class="text-left"><span class="badge-role badge-${esc(u.role.toLowerCase())}">${esc(u.role)}</span></td>
                <td class="text-left">${u.is_active ? '<span class="badge-status badge-aktif">Aktif</span>' : '<span class="badge-status badge-nonaktif">Nonaktif</span>'}</td>
                <td class="text-left">
                    <button type="button" class="btn btn-secondary btn-sm" data-edit-user="${esc(u.phone_number)}">Ubah</button>
                    <button type="button" class="btn btn-danger btn-sm" data-del-user="${esc(u.phone_number)}">Hapus</button>
                </td>
            </tr>
        `).join('') || '<tr><td colspan="5" class="text-center">Belum ada user.</td></tr>';

        waUsersTableBody.querySelectorAll('[data-edit-user]').forEach(btn => btn.addEventListener('click', () => {
            const u = data.users.find(x => x.phone_number === btn.dataset.editUser);
            if (!u) return;
            document.getElementById('waPhone').value = u.phone_number;
            document.getElementById('waName').value = u.full_name;
            document.getElementById('waRole').value = u.role;
            document.getElementById('waActive').value = u.is_active ? '1' : '0';
        }));
        waUsersTableBody.querySelectorAll('[data-del-user]').forEach(btn => btn.addEventListener('click', async () => {
            if (!confirm('Hapus user ' + btn.dataset.delUser + '?')) return;
            const r = await apiWa('delete_user', { phone_number: btn.dataset.delUser });
            showWaStatus(r.message, r.status === 'success' ? 'info' : 'error');
            if (document.getElementById("waUsersBody")) loadWaUsers();
        }));
    }

    async function loadWaRules() {
        const data = await apiWa('load_rules');
        if (data.status !== 'success') { waRulesTableBody.innerHTML = '<tr><td colspan="8" class="text-center">Gagal memuat aturan.</td></tr>'; return; }
        waRulesTableBody.innerHTML = data.rules.map(r => `
            <tr>
                <td class="text-left"><strong>${esc(r.request_type)}</strong></td>
                <td class="text-left">${esc(r.description)}</td>
                <td class="text-left">${r.approval_levels === 2 ? '2-Level' : '1x Approval'}</td>
                <td class="num-right">${rupiah(r.min_amount_for_l2)}</td>
                <td class="text-left">${esc(r.level1_role)}</td>
                <td class="text-left">${esc(r.level2_role || '-')}</td>
                <td class="text-left">${r.is_active ? '<span class="badge-status badge-aktif">Aktif</span>' : '<span class="badge-status badge-nonaktif">Nonaktif</span>'}</td>
                <td class="text-left"><button type="button" class="btn btn-secondary btn-sm" data-edit-rule="${esc(r.request_type)}">Ubah</button></td>
            </tr>
        `).join('') || '<tr><td colspan="8" class="text-center">Belum ada aturan.</td></tr>';

        waRulesTableBody.querySelectorAll('[data-edit-rule]').forEach(btn => btn.addEventListener('click', () => {
            const r = data.rules.find(x => x.request_type === btn.dataset.editRule);
            if (!r) return;
            document.getElementById('ruleType').value = r.request_type;
            document.getElementById('ruleDesc').value = r.description || '';
            document.getElementById('ruleLevels').value = String(r.approval_levels);
            document.getElementById('ruleMinAmount').value = r.min_amount_for_l2;
            document.getElementById('ruleL1Role').value = r.level1_role;
            document.getElementById('ruleL2Role').value = r.level2_role || 'DIREKTUR';
            document.getElementById('ruleActive').value = r.is_active ? '1' : '0';
        }));
    }

    document.getElementById('btnSaveWaUser').addEventListener('click', async () => {
        const r = await apiWa('save_user', {
            phone_number: document.getElementById('waPhone').value,
            full_name: document.getElementById('waName').value,
            role: document.getElementById('waRole').value,
            is_active: document.getElementById('waActive').value === '1'
        });
        showWaStatus(r.message + (r.phone_number ? ' (ternormalisasi: ' + r.phone_number + ')' : ''), r.status === 'success' ? 'info' : 'error');
        if (r.status === 'success') { document.getElementById('btnResetWaUser').click(); if (document.getElementById("waUsersBody")) loadWaUsers(); }
    });
    document.getElementById('btnResetWaUser').addEventListener('click', () => {
        document.getElementById('waPhone').value = '';
        document.getElementById('waName').value = '';
        document.getElementById('waRole').value = 'REQUESTER';
        document.getElementById('waActive').value = '1';
    });

    document.getElementById('btnSaveRule').addEventListener('click', async () => {
        const r = await apiWa('save_rule', {
            request_type: document.getElementById('ruleType').value,
            description: document.getElementById('ruleDesc').value,
            approval_levels: parseInt(document.getElementById('ruleLevels').value, 10),
            min_amount_for_l2: parseFloat(document.getElementById('ruleMinAmount').value || '0'),
            level1_role: document.getElementById('ruleL1Role').value,
            level2_role: document.getElementById('ruleL2Role').value,
            is_active: document.getElementById('ruleActive').value === '1'
        });
        showWaStatus(r.message, r.status === 'success' ? 'info' : 'error');
        if (r.status === 'success') if (document.getElementById("waRulesBody")) loadWaRules();
    });
    document.getElementById('btnResetRule').addEventListener('click', () => {
        document.getElementById('ruleType').value = '';
        document.getElementById('ruleDesc').value = '';
        document.getElementById('ruleLevels').value = '1';
        document.getElementById('ruleMinAmount').value = '0';
        document.getElementById('ruleL1Role').value = 'SUPERVISOR';
        document.getElementById('ruleL2Role').value = 'DIREKTUR';
        document.getElementById('ruleActive').value = '1';
    });

    if (document.getElementById("waUsersBody")) loadWaUsers();
    if (document.getElementById("waRulesBody")) loadWaRules();

    async function loadAllData() {
        const res = await fetch('php/setting.api.php?action=load');
        const data = await res.json();
        if (data.status !== 'success') return;

        formContainer.innerHTML = '';
        data.settings.forEach(s => {
            const isLong = s.setting_key.includes('instruction');
            const inputHtml = isLong
                ? `<textarea data-key="${s.setting_key}" rows="3" style="margin-bottom:10px;">${s.setting_value}</textarea>`
                : `<input type="text" data-key="${s.setting_key}" value="${s.setting_value}" style="width:100%; padding:8px; margin-bottom:10px; border:1px solid #cbd5e1; border-radius:6px;">`;

            formContainer.innerHTML += `
                <div style="margin-bottom:6px;">
                    <label style="font-size:0.85rem; font-weight:600; display:block;">${s.description} (<code>${s.setting_key}</code>)</label>
                    ${inputHtml}
                </div>
            `;
        });

        maskTableBody.innerHTML = data.masks.map(m => `
            <tr><td class="text-left">${m.real_text}</td><td class="text-left"><code>${m.masked_token}</code></td></tr>
        `).join('');

        totalTokensSummary.textContent = Number(data.summary.total_tokens).toLocaleString('id-ID');
        logsTableBody.innerHTML = data.logs.map(l => `
            <tr>
                <td class="text-left"><small>${l.waktu}</small></td>
                <td class="text-left">${l.modul}</td>
                <td class="text-left"><small>${l.model_used}</small></td>
                <td class="num-right"><strong>${l.total_tokens}</strong></td>
                <td class="text-left">${l.is_masked ? 'Ya' : 'Tidak'}</td>
            </tr>
        `).join('');
    }

    document.getElementById('btnSaveSettings').addEventListener('click', async () => {
        const inputs = formContainer.querySelectorAll('[data-key]');
        const settingsObj = {};
        inputs.forEach(el => settingsObj[el.dataset.key] = el.value);

        const res = await fetch('php/setting.api.php?action=save_settings', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ settings: settingsObj })
        });
        const result = await res.json();
        showStatus(result.message, 'info');
    });

    document.getElementById('btnAddMask').addEventListener('click', async () => {
        const realText = document.getElementById('newRealText').value.trim();
        const maskedToken = document.getElementById('newMaskedToken').value.trim();
        if (!realText || !maskedToken) return;

        const res = await fetch('php/setting.api.php?action=add_mask', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ real_text: realText, masked_token: maskedToken })
        });
        const result = await res.json();
        document.getElementById('newRealText').value = '';
        document.getElementById('newMaskedToken').value = '';
        showStatus(result.message, 'info');
        loadAllData();
    });

    // ===== VENDOR POLICY CONFIGURATION =====
    vendorPolicyStatus = document.getElementById('vendorPolicyStatus');

    // Load vendor policy configuration
    async function loadVendorPolicy() {
        try {
            const res = await fetch('php/vendor_recommendation.php?action=get_config');
            const data = await res.json();
            console.log('Vendor config loaded:', data);
            // Defaults are already set in HTML
        } catch (err) {
            console.error('Gagal memuat konfigurasi vendor:', err);
        }
    }

    // Save vendor policy configuration
    document.getElementById('btnSaveVendorPolicy').addEventListener('click', async () => {
        const pct = document.getElementById('multiVendorThresholdPct').value;
        const nominal = document.getElementById('multiVendorThresholdNominal').value;

        try {
            const res = await fetch('php/vendor_recommendation.php?action=save_config', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    multi_vendor_threshold_pct: pct,
                    multi_vendor_threshold_nominal: nominal
                })
            });
            const result = await res.json();
            if (vendorPolicyStatus) {
                vendorPolicyStatus.textContent = result.message;
                vendorPolicyStatus.className = `status-box ${result.status === 'success' ? 'info' : 'error'}`;
            }
            showStatus(result.message, result.status === 'success' ? 'info' : 'error');
        } catch (err) {
            if (vendorPolicyStatus) {
                vendorPolicyStatus.textContent = 'Gagal menyimpan: ' + err.message;
                vendorPolicyStatus.className = 'status-box error';
            }
            showStatus('Gagal menyimpan: ' + err.message, 'error');
        }
    });

    // Initialize vendor policy settings
    if (document.getElementById("vendorPolicyForm")) loadVendorPolicy();

    loadAllData();
});

document.addEventListener('DOMContentLoaded', () => {
    const tolEl = document.getElementById('maxPriceTolerancePct');
    if (!tolEl) return;
    fetch('php/vendor_recommendation.php?action=get_config').then(r => r.json()).then(d => {
        if (d.status === 'success' && d.config) tolEl.value = d.config.max_price_tolerance_pct ?? 10;
    });
    document.querySelectorAll('button').forEach(btn => {
        if (/simpan kebijakan/i.test(btn.textContent || '')) {
            btn.addEventListener('click', () => {
                const pctEl = document.querySelector('input[id*="pct" i]:not(#maxPriceTolerancePct)');
                const nomEl = document.querySelector('input[id*="nominal" i]');
                setTimeout(() => {
                    fetch('php/vendor_recommendation.php?action=save_config', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            multi_vendor_threshold_pct: parseFloat(pctEl?.value || 5),
                            multi_vendor_threshold_nominal: parseFloat(nomEl?.value || 100000),
                            max_price_tolerance_pct: parseFloat(tolEl.value || 10)
                        })
                    });
                }, 150);
            });
        }
    });
});
