(function() {
    if (!window.location.pathname.endsWith('users.html')) return;

    const eyeOpen = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#38bdf8" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>';
    const eyeOff  = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#f87171" stroke-width="2"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>';

    function bindPasswordToggle(inputId, btnId) {
        const inp = document.getElementById(inputId);
        const btn = document.getElementById(btnId);
        if (!inp || !btn) return;
        btn.innerHTML = eyeOff;
        btn.onclick = () => {
            const hidden = inp.type === 'password';
            inp.type = hidden ? 'text' : 'password';
            btn.innerHTML = hidden ? eyeOpen : eyeOff;
        };
    }

    async function loadUsers() {
        const tbody = document.getElementById('users-tbody');
        if (!tbody) return;
        try {
            const res = await fetch('php/desktop_auth.php?action=list_accounts');
            const d = await res.json();
            const list = d.accounts || [];
            if (!list.length) {
                tbody.innerHTML = '<tr><td colspan="6" style="padding:16px;text-align:center;opacity:.7;">Belum ada user terdaftar.</td></tr>';
                return;
            }
            tbody.innerHTML = list.map(u => `
                <tr style="border-bottom:1px solid #1e293b;">
                    <td style="padding:10px;"><b>${u.full_name}</b></td>
                    <td style="padding:10px;font-family:monospace;">${u.phone_number}</td>
                    <td style="padding:10px;font-family:monospace;color:#38bdf8;">${u.username || '-'}</td>
                    <td style="padding:10px;"><span style="background:#1d4ed8;color:#fff;padding:2px 8px;border-radius:4px;font-size:11px;font-weight:700;">${u.role}</span></td>
                    <td style="padding:10px;"><span style="color:${u.is_active ? '#34d399' : '#f87171'};font-weight:700;">${u.is_active ? 'Aktif' : 'Nonaktif'}</span></td>
                    <td style="padding:10px;display:flex;gap:6px;">
                        <button type="button" onclick='window.editUserRow(${JSON.stringify(u)})' style="background:#0284c7;color:#fff;border:none;padding:5px 10px;border-radius:5px;font-size:12px;font-weight:600;cursor:pointer;">Edit</button>
                        <button type="button" onclick="window.deleteUserRow('${u.phone_number}','${u.full_name}')" style="background:#dc2626;color:#fff;border:none;padding:5px 10px;border-radius:5px;font-size:12px;font-weight:600;cursor:pointer;">Hapus</button>
                    </td>
                </tr>
            `).join('');
        } catch (e) {
            tbody.innerHTML = '<tr><td colspan="6" style="padding:16px;color:#f87171;">Gagal memuat daftar user.</td></tr>';
        }
    }

    window.editUserRow = function(u) {
        document.getElementById('form-title').textContent = 'Edit User: ' + u.full_name;
        document.getElementById('u-orig-phone').value = u.phone_number;
        document.getElementById('u-name').value = u.full_name;
        document.getElementById('u-phone').value = u.phone_number;
        document.getElementById('u-username').value = u.username || '';
        document.getElementById('u-password').value = '';
        document.getElementById('u-password').placeholder = 'Kosongkan jika password tidak diubah';
        document.getElementById('u-role').value = u.role;
        document.getElementById('u-active').checked = !!u.is_active;
        document.getElementById('u-cancel-btn').style.display = 'inline-block';
        window.scrollTo({ top: 0, behavior: 'smooth' });
    };

    window.resetUserForm = function() {
        document.getElementById('form-title').textContent = 'Tambah User Baru';
        document.getElementById('u-orig-phone').value = '';
        document.getElementById('u-name').value = '';
        document.getElementById('u-phone').value = '';
        document.getElementById('u-username').value = '';
        document.getElementById('u-password').value = '';
        document.getElementById('u-password').placeholder = 'Default: 123456 jika dikosongkan';
        document.getElementById('u-role').value = 'REQUESTER';
        document.getElementById('u-active').checked = true;
        document.getElementById('u-cancel-btn').style.display = 'none';
    };

    window.deleteUserRow = async function(phone, name) {
        if (!confirm(`Yakin ingin menghapus user "${name}" (${phone})?`)) return;
        const res = await fetch('php/desktop_auth.php?action=delete_account', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ phone_number: phone })
        });
        const d = await res.json();
        alert(d.status === 'success' ? d.message : 'Gagal: ' + d.message);
        if (d.status === 'success') loadUsers();
    };

    document.addEventListener('DOMContentLoaded', () => {
        bindPasswordToggle('u-password', 'u-toggle-pw');
        const form = document.getElementById('user-crud-form');
        if (form) {
            form.onsubmit = async (e) => {
                e.preventDefault();
                const payload = {
                    orig_phone: document.getElementById('u-orig-phone').value,
                    full_name: document.getElementById('u-name').value.trim(),
                    phone_number: document.getElementById('u-phone').value.trim(),
                    username: document.getElementById('u-username').value.trim(),
                    password: document.getElementById('u-password').value,
                    role: document.getElementById('u-role').value,
                    is_active: document.getElementById('u-active').checked
                };
                const res = await fetch('php/desktop_auth.php?action=save_account', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                const d = await res.json();
                alert(d.status === 'success' ? d.message : 'Gagal: ' + d.message);
                if (d.status === 'success') {
                    window.resetUserForm();
                    loadUsers();
                }
            };
        }
        loadUsers();
    });
})();
