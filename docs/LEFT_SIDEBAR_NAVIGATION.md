# LEFT SIDEBAR NAVIGATION — Dokumentasi Perubahan & Hasil Simulasi

Tanggal: 2026-12-07
Cakupan: `index.html`, `grn.html`, `issue.html`, `finance.html`, `setting.html`

## 1. Ringkasan Perubahan

Navigasi utama (sebelumnya `<nav class="nav-tabs">` horizontal di bawah header) diubah
menjadi **Left Sidebar Menu** yang clean & profesional, dengan:

- **Modul bersama** (dipakai ulang oleh seluruh halaman):
  - `css/sidebar.css` — styling sidebar (fixed kiri, brand, menu, badge, footer tema, responsif off-canvas ≤ 900px). Mengikuti variabel tema dari `css/responsive-theme.css` (dark default) dan `css/theme.css` (`html[data-theme="light"]`), sehingga sidebar otomatis ikut tema aktif.
  - `js/sidebar.js` — menandai menu aktif dari nama file halaman (`data-page`), mengambil badge real-time dari endpoint, refresh tiap 30 detik, toggle off-canvas di layar kecil (tombol ☰ + overlay + Esc).
  - `php/get_sidebar_badges.php` — endpoint JSON badge indikator.
- **Badge indikator real-time** pada tiap menu (diisi `js/sidebar.js`, nilai 0 disembunyikan, >99 ditampilkan `99+`):
  | Menu | Sumber badge (database `ai_integrator_test`) |
  |---|---|
  | 1. Smart PO & Stock (`index`) | jumlah material dengan stok free ≤ 0 |
  | 2. Penerimaan (GRN) (`grn`) | PO berstatus `RELEASED` (menunggu barang) |
  | 3. Issue Proyek (`issue`) | PO berstatus `PARTIAL` |
  | 4. Finance (`finance`) | PO aktif dengan sisa tagihan > 0 (belum lunas) |
  | 5. Pengaturan (`setting`) | antrean `wa_pending_approvals` berstatus `PENDING%` |
- **Tombol toggle tema Dark/Light dipindahkan ke bagian bawah sidebar** (`.sidebar-footer`); tombol lama di header dihapus. Logika tema tidak berubah — tetap ditangani `js/theme.js` (localStorage `smartpo-theme`, default dark) yang otomatis mengikat semua `.theme-toggle`, termasuk yang di footer sidebar.
- Struktur baru per halaman: `body.app-layout > .app-shell > aside.sidebar + .sidebar-overlay + main.main-content > (.sidebar-mobile-toggle + .container)`. Konten lama tetap berada di dalam `.container` tanpa perubahan fungsional.

## 2. Berkas yang Dibuat / Diubah

| Berkas | Perubahan |
|---|---|
| `css/sidebar.css` | Baru — seluruh styling left sidebar + badge + footer tema + mode mobile |
| `js/sidebar.js` | Baru — menu aktif, badge real-time (refresh 30s), toggle mobile |
| `php/get_sidebar_badges.php` | Baru — endpoint JSON badge dari PostgreSQL `ai_integrator_test` |
| `index.html` | nav-tabs diganti sidebar; `<link>`/`<script>` modul baru; toggle tema ke footer sidebar |
| `grn.html` | sama |
| `issue.html` | sama |
| `finance.html` | sama |
| `setting.html` | sama |

Catatan isolasi proyek: endpoint baru hanya membaca database `ai_integrator_test`
sesuai aturan `CLAUDE.md`.

## 3. Hasil Simulasi Uji (MCP Playwright)

Skenario dijalankan langsung pada `http://127.0.0.1/po-pharser/finance.html`
(web root `/var/www/html/po-pharser` → direktori proyek ini).

### 3.1 Console & HTTP error
- Console messages level `error`: **0 error, 0 warning** (finance.html, setting.html, index.html).
- Network: seluruh request `po-pharser` mengembalikan **200 OK** — tidak ada 404/500.
  Termasuk `php/get_sidebar_badges.php` (200) dan `php/finance.api.php?action=load` (200).
- `php -l php/get_sidebar_badges.php` → no syntax errors.
- Semua halaman (index/grn/issue/finance/setting) + `css/sidebar.css` + `js/sidebar.js` → HTTP 200 via curl.

### 3.2 Left Sidebar & badge Finance
- `aside.sidebar` muncul; menu aktif `4. Finance` (kelas `active`).
- Badge pada menu Finance terisi angka **"8"** (terlihat, tidak hidden) — sesuai hasil
  endpoint: `{"status":"success","badges":{"index":1,"grn":0,"issue":0,"finance":8,"setting":0}}`
  dan sesuai 8 PO aktif belum lunas di database.
- Badge lain: `index=1` tampil; `grn`, `issue`, `setting` hidden (nilai 0).
- Tombol tema ditemukan di `.sidebar-footer .theme-toggle`; tidak ada lagi `.nav-tabs`
  maupun `.theme-toggle` di header (0 instance).

### 3.3 Klik tombol "Bayar" baris pertama tabel Daftar PO
- Baris pertama: PO id `9` (PO-20261205-EF0B — TB Jaya Abadi), sisa `14500000`.
- Setelah klik `.btn-bayar`:
  - `#finPoSelect.value = "9"`, option terpilih "PO-20261205-EF0B — TB Jaya Abadi (sisa Rp 14.500.000,00)"
  - `#finJumlah.value = "14500000"` (sisa tagihan terisi otomatis)
  - fokus berpindah ke `#finCatatan` dan form di-scroll into view.
- **Lulus**: form pembayaran atas terisi nomor PO + sisa tagihan secara otomatis.

### 3.4 Toggle tema Dark/Light
- Tema awal `dark` (default). Klik `.sidebar-footer .theme-toggle` →
  `data-theme="light"`, localStorage `smartpo-theme="light"`, label tombol menjadi 🌙 "Dark".
- **Lulus**.

### 3.5 Navigasi via sidebar ke setting.html & index.html
- Klik menu "5. Pengaturan" → URL berubah ke `/po-pharser/setting.html`, halaman termuat
  ("Matriks Aturan Approval" tampil), menu `setting` aktif, tema `light` tetap tersimpan
  (`data-theme="light"`, localStorage="light"), badge finance tetap "8", tombol tema tetap
  ada di footer sidebar. Console error: 0. Semua request 200.
- Klik menu "1. Smart PO & Stock" → URL `/po-pharser/index.html`, halaman termuat
  ("Input Permintaan Material" tampil), menu `index` aktif, tema tetap `light`.
  Badge: `index=1`, `finance=8`, sisanya hidden. Console error: 0.
- **Lulus**.

### 3.6 Screenshot
- `docs/screenshots/finance-sidebar-light.png` (index.html tema light, full page)
- `docs/screenshots/finance-sidebar-light-full.png` (finance.html tema light, full page)

## 4. Catatan Teknis

- Badge di-refresh otomatis setiap 30 detik oleh `js/sidebar.js`; jika endpoint gagal,
  badge dibiarkan apa adanya (tidak memunculkan error di console).
- Pada layar ≤ 900px, sidebar menjadi off-canvas: tombol "☰ Menu Navigasi" membuka/menutup,
  overlay mengembalikan fokus, Esc menutup, dan klik menu otomatis menutup sidebar.
- Perilaku `js/finance.js` (tombol Bayar, load data) tidak diubah — hanya struktur
  pembungkus halaman yang berubah.
