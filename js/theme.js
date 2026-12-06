/* ============================================================
   theme.js — Logika Dark / Light theme toggle (shared module)
   Dipakai bersama oleh seluruh halaman (index, grn, issue,
   finance, setting). Seluruh styling ada di css/theme.css —
   file ini HANYA mengatur atribut data-theme & localStorage.

   Aturan:
   - localStorage key : "smartpo-theme" ("dark" | "light")
   - Default: DARK, bila pengguna belum pernah memilih.
   ============================================================ */
(function () {
  'use strict';

  var STORAGE_KEY = 'smartpo-theme';
  var root = document.documentElement;

  function getStoredTheme() {
    try {
      var v = localStorage.getItem(STORAGE_KEY);
      return v === 'light' || v === 'dark' ? v : null;
    } catch (e) {
      return null;
    }
  }

  function persistTheme(theme) {
    try {
      localStorage.setItem(STORAGE_KEY, theme);
    } catch (e) {
      /* localStorage tidak tersedia (mode privat dsb.) — tema tetap aktif di sesi ini */
    }
  }

  function updateToggleButtons(theme) {
    var isLight = theme === 'light';
    var buttons = document.querySelectorAll('.theme-toggle');
    Array.prototype.forEach.call(buttons, function (btn) {
      btn.setAttribute('aria-pressed', isLight ? 'true' : 'false');
      btn.title = isLight ? 'Beralih ke tema gelap' : 'Beralih ke tema terang';
      /* Ikon & label menampilkan TEMA TUJUAN (aksi klik), bukan tema aktif:
         - tema aktif Light  -> tombol menunjukkan 🌙 "Dark"  (klik untuk gelap)
         - tema aktif Dark   -> tombol menunjukkan ☀️ "Light" (klik untuk terang) */
      var icon = btn.querySelector('.theme-toggle-icon');
      var label = btn.querySelector('.theme-toggle-label');
      if (icon) icon.textContent = isLight ? '🌙' : '☀️';
      if (label) label.textContent = isLight ? 'Dark' : 'Light';
    });
  }

  function applyTheme(theme) {
    var t = theme === 'light' ? 'light' : 'dark'; // selain "light" selalu dark (default aman)
    root.setAttribute('data-theme', t);
    updateToggleButtons(t);
    return t;
  }

  function toggleTheme() {
    var next = root.getAttribute('data-theme') === 'light' ? 'dark' : 'light';
    persistTheme(next);
    applyTheme(next);
  }

  /* Terapkan tema sedini mungkin (script dimuat di <head> agar tidak ada flash) */
  var initialTheme = getStoredTheme() || 'dark'; // default DARK
  applyTheme(initialTheme);

  function bindButtons() {
    updateToggleButtons(root.getAttribute('data-theme') === 'light' ? 'light' : 'dark');
    var buttons = document.querySelectorAll('.theme-toggle');
    Array.prototype.forEach.call(buttons, function (btn) {
      btn.addEventListener('click', toggleTheme);
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bindButtons);
  } else {
    bindButtons();
  }
})();
