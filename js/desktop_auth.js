(function() {
    window.CURRENT_RAB_USER = null;

    function showLoginOverlay() {
        if (document.getElementById('rab-login-overlay')) return;
        const ov = document.createElement('div');
        ov.id = 'rab-login-overlay';
        ov.style.cssText = 'position:fixed;inset:0;z-index:99999;background:rgba(2,6,23,0.92);backdrop-filter:blur(4px);display:flex;align-items:center;justify-content:center;padding:16px;';
        ov.innerHTML = '<div style="width:100%;max-width:380px;background:#0f172a;color:#f8fafc;border:1px solid #334155;border-radius:12px;padding:24px;box-shadow:0 20px 50px rgba(0,0,0,0.6);"><h3 style="margin:0 0 6px 0;font-size:19px;">Login Sistem Smart PO</h3><p style="margin:0 0 16px 0;font-size:13px;opacity:0.75;">Masuk menggunakan akun user Anda (default password awal: <b>123456</b>)</p><div id="rab-login-err" style="display:none;background:#7f1d1d;color:#fecaca;padding:8px 10px;border-radius:6px;font-size:12px;margin-bottom:12px;"></div><form id="rab-login-form"><div style="margin-bottom:12px;"><label style="display:block;font-size:12px;margin-bottom:4px;">Username</label><input type="text" id="rab-in-user" required autocomplete="username" style="width:100%;box-sizing:border-box;padding:9px 11px;border-radius:6px;border:1px solid #475569;background:#1e293b;color:#fff;"></div><div style="margin-bottom:16px;"><label style="display:block;font-size:12px;margin-bottom:4px;">Password</label><input type="password" id="rab-in-pass" required autocomplete="current-password" style="width:100%;box-sizing:border-box;padding:9px 11px;border-radius:6px;border:1px solid #475569;background:#1e293b;color:#fff;"></div><button type="submit" style="width:100%;padding:10px;border:none;border-radius:6px;background:#2563eb;color:#fff;font-weight:700;font-size:14px;cursor:pointer;">Masuk</button></form></div>';
        document.body.appendChild(ov);

        document.getElementById('rab-login-form').onsubmit = async (e) => {
            e.preventDefault();
            const errBox = document.getElementById('rab-login-err');
            errBox.style.display = 'none';
            const username = document.getElementById('rab-in-user').value.trim();
            const password = document.getElementById('rab-in-pass').value;
            try {
                const res = await fetch('php/desktop_auth.php?action=login', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ username, password })
                });
                const d = await res.json();
                if (d.status === 'success') {
                    window.location.reload();
                } else {
                    errBox.textContent = d.message || 'Login gagal';
                    errBox.style.display = 'block';
                }
            } catch (err) {
                errBox.textContent = 'Gagal terhubung ke server.';
                errBox.style.display = 'block';
            }
        };
    }

    function renderUserBadge(user) {
        if (document.getElementById('rab-user-pill')) return;
        const pill = document.createElement('div');
        pill.id = 'rab-user-pill';
        pill.style.cssText = 'margin:8px 10px 12px 10px;padding:9px 10px;border-radius:8px;background:rgba(30,41,59,0.9);border:1px solid rgba(56,189,248,0.35);color:#f8fafc;font-size:12px;display:flex;justify-content:space-between;align-items:center;gap:6px;';
        pill.innerHTML = `<div style="overflow:hidden;"><div style="font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${user.full_name}</div><span style="display:inline-block;margin-top:2px;background:#0284c7;padding:1px 6px;border-radius:4px;font-size:10px;font-weight:700;">${user.role}</span></div><button type="button" id="rab-logout-btn" style="background:#dc2626;color:#fff;border:none;padding:4px 8px;border-radius:5px;font-size:11px;font-weight:700;cursor:pointer;flex-shrink:0;">Logout</button>`;
        const nav = document.querySelector('aside nav, aside ul, .sidebar-menu, .nav-links');
        if (nav && nav.parentNode) {
            nav.parentNode.insertBefore(pill, nav);
        } else {
            const firstLink = document.querySelector('aside a[href="index.html"]');
            if (firstLink && firstLink.parentNode) firstLink.parentNode.insertBefore(pill, firstLink);
            else document.body.appendChild(pill);
        }
        document.getElementById('rab-logout-btn').onclick = async () => {
            await fetch('php/desktop_auth.php?action=logout');
            window.location.reload();
        };
    }

    async function checkSession() {
        try {
            const res = await fetch('php/desktop_auth.php');
            const d = await res.json();
            if (d && d.logged_in && d.user) {
                window.CURRENT_RAB_USER = d.user;
                localStorage.setItem('rab_active_approver', d.user.phone_number);
                renderUserBadge(d.user);
            } else {
                showLoginOverlay();
            }
        } catch (e) {
            showLoginOverlay();
        }
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', checkSession);
    else checkSession();
})();
