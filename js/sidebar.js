/* ============================================================
   sidebar.js — Left Sidebar Menu (shared module)
   Dipakai bersama oleh seluruh halaman:
   index.html, grn.html, issue.html, finance.html, setting.html

   Tugas:
   - Menandai menu aktif berdasarkan nama file halaman saat ini
     (data-page pada setiap link sidebar).
   - Mengambil badge indikator real-time dari endpoint
     php/get_sidebar_badges.php lalu mengisi .nav-badge
     (badge dengan nilai 0 disembunyikan). Refresh berkala
     setiap 30 detik agar angka selalu up-to-date.
   - Mengisi tooltip informatif (.nav-tooltip via CSS hover saja,
     tanpa atribut title agar tidak dobel) yang menjelaskan arti
     angka pada tiap badge, mis. "8 PO memiliki sisa tagihan
     belum lunas".
   - Toggle sidebar off-canvas pada layar kecil (tombol
     #sidebarMobileToggle + overlay #sidebarOverlay + Esc).

   Key badge dari endpoint:
     low_stock -> menu 1. Smart PO & Stock
     po_waiting_grn -> menu 2. Penerimaan (GRN)
     pending_putaway -> menu 3. Warehouse (WHR)
     unpaid_invoices -> menu 5. Finance
     pending_approvals -> menu 6. Pengaturan
   ============================================================ */
(function () {
  'use strict';

  var BADGE_URL = 'php/get_sidebar_badges.php';
  var REFRESH_MS = 30000; // refresh badge setiap 30 detik

  function currentPage() {
    var file = (location.pathname.split('/').pop() || 'index.html').toLowerCase();
    return file.replace(/\.html$/, '') || 'index';
  }

  function markActive() {
    var page = currentPage();
    var hash = (location.hash || '').replace('#', '');
    var inWarehouseGroup = (page === 'warehouse' || page === 'qc' || page === 'issue' || page === 'retur');
    var links = document.querySelectorAll('.sidebar-nav a[data-page]');
    Array.prototype.forEach.call(links, function (a) {
      var subtab = a.getAttribute('data-subtab');
      var isParentWarehouse = a.parentElement && a.parentElement.classList.contains('nav-group')
        && a.getAttribute('data-page') === 'warehouse' && !subtab;
      var isActive;
      if (isParentWarehouse) {
        // Parent "3. Warehouse (WHR)" ikut aktif saat di halaman warehouse ATAU issue
        isActive = inWarehouseGroup;
      } else if (subtab === 'qc') {
        isActive = (page === 'qc');
      } else if (subtab === 'issue') {
        isActive = (page === 'issue');
      } else if (subtab === 'retur') {
        isActive = (page === 'retur');
      } else if (subtab && page === 'warehouse') {
        // Submenu warehouse: aktif sesuai hash saat ini (putaway/master/transfer/stok)
        isActive = (hash === subtab) || (!hash && subtab === 'putaway');
      } else {
        isActive = a.getAttribute('data-page') === page;
      }
      a.classList.toggle('active', isActive);
    });
  }

  function renderBadges(data) {
    var badges = data.badges || {};
    var messages = data.messages || {};
    var els = document.querySelectorAll('.nav-badge[data-badge]');
    Array.prototype.forEach.call(els, function (el) {
      var key = el.getAttribute('data-badge');
      var n = badges[key] != null ? Number(badges[key]) : 0;
      if (n > 0) {
        el.textContent = n > 99 ? '99+' : String(n);
        el.hidden = false;
      } else {
        el.textContent = '';
        el.hidden = true;
      }
      // Tooltip: HANYA .nav-tooltip kustom (CSS hover). Atribut title bawaan
      // browser sengaja dihapus agar saat di-hover tidak muncul dua kotak
      // tooltip bertumpuk (native + kustom).
      var msg = messages[key] || '';
      var link = el.closest('a');
      if (link) {
        link.removeAttribute('title');
      }
      el.removeAttribute('title');
      var tip = el.parentElement && el.parentElement.querySelector('.nav-tooltip');
      if (tip) tip.textContent = msg;
    });
  }

  function loadBadges() {
    fetch(BADGE_URL, { cache: 'no-store' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (d && d.status === 'success') renderBadges(d);
      })
      .catch(function () { /* endpoint tidak tersedia: badge dibiarkan apa adanya */ });
  }

  function bindMobileToggle() {
    var sidebar = document.getElementById('appSidebar');
    var overlay = document.getElementById('sidebarOverlay');
    var btn = document.getElementById('sidebarMobileToggle');
    if (!sidebar || !btn) return;

    function open() {
      sidebar.classList.add('open');
      if (overlay) overlay.hidden = false;
    }
    function close() {
      sidebar.classList.remove('open');
      if (overlay) overlay.hidden = true;
    }

    btn.addEventListener('click', function () {
      if (sidebar.classList.contains('open')) close(); else open();
    });
    if (overlay) overlay.addEventListener('click', close);
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') close();
    });
    // Tutup otomatis setelah memilih menu saat layar kecil
    var links = sidebar.querySelectorAll('.sidebar-nav a');
    Array.prototype.forEach.call(links, function (a) {
      a.addEventListener('click', function () {
        if (window.innerWidth <= 900) close();
      });
    });
  }

  function init() {
    // GUARD: pastikan init hanya jalan satu kali (cegah double listener)
    if (window.__sidebarInitialized) return;
    window.__sidebarInitialized = true;

    markActive();
    loadBadges();
    setInterval(loadBadges, REFRESH_MS);
    bindMobileToggle();
    // Pastikan link halaman terpisah (qc.html, issue.html, retur.html) tidak dicegat oleh hash-router warehouse.js
    document.addEventListener('click', function (e) {
      var a = e.target && e.target.closest('a.nav-sublink[href$=".html"]');
      if (a) {
        var href = a.getAttribute('href');
        if (href && location.pathname.split('/').pop() !== href) {
          e.stopImmediatePropagation();
          window.location.href = href;
        }
      }
    }, true);

    // Re-mark saat hash berubah (navigasi submenu warehouse via hash).
    // Listener diberi nama agar mudah di-off bila bentrok dengan halaman lain.
    window.addEventListener('hashchange', onHashChange);
  }

  function onHashChange() {
    markActive();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
