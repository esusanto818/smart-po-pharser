# Dokumentasi Perubahan: Modul Bersama Modal Detail Alokasi Material

**Tanggal:** 6 Desember 2026
**Ruang lingkup:** `grn.html`, `index.html`, `issue.html` + aset bersama
**Database:** `ai_integrator_test` (sesuai isolasi proyek — tidak ada akses ke DB lain)

## 1. Ringkasan

Fitur modal detail alokasi material (double-click pada tabel **Master Material & Stok Gudang**) yang sebelumnya hanya berjalan di `grn.html` kini telah:

1. **Direfaktor menjadi modul bersama (DRY)** — satu file JS dan satu file CSS dipakai oleh ketiga halaman.
2. **Diaktifkan di `issue.html` dan `index.html`** — event `dblclick` pada baris tabel stok (`MAT-...`) kini memicu modal detail alokasi yang identik.
3. **Dipisahkan total antara CSS dan JavaScript** — tidak ada lagi inline/embedded CSS di dalam JS; seluruh gaya memakai kelas di `css/alloc-modal.css` yang mengacu pada variabel palet tema gelap `css/responsive-theme.css`.

## 2. File yang Berubah / Ditambah

| File | Perubahan |
|---|---|
| `js/alloc_modal.js` | **Ditulis ulang (refactor).** Menghapus seluruh `style="..."`/`cssText` inline; kini murni class-based. Logika sama: buat modal sekali (`#allocDetailModal`), `dblclick` pada semua `tbody` yang tabelnya memuat kolom "Alokasi", baris `MAT-...` membuka modal. Ditambah helper `esc()` untuk escaping HTML data dari server dan ekspos `window.AllocModal.open(kode)`. |
| `css/alloc-modal.css` | **File baru.** Seluruh gaya modal: overlay `.alloc-modal`, dialog, header, tombol `⬇ CSV` (`#0284c7`, sama dengan grn.html) dan `Tutup ✕` (gaya `.btn-secondary`), kartu ringkasan 3 kolom (Stok Fisik / Total Ter-Alokasi / Stok Free), tabel rincian alokasi, blok Referensi Kuota RAB, state loading/error, serta `.alloc-row-clickable`. Menggunakan variabel tema gelap (`--bg-page`, `--bg-surface`, `--border-color`, `--text-primary`, `--text-secondary`) + aksen yang sama dengan grn.html (`#fb923c` alokasi, `#34d399` free, `#38bdf8` kode, `#f87171` error). Responsif di ≤768px. |
| `grn.html` | Tambah `<link rel="stylesheet" href="css/alloc-modal.css">` di `<head>`. Script `js/alloc_modal.js` sudah ada — **fungsi yang sudah berjalan tidak diubah** (logika & tampilan ekuivalen, hanya sumber gaya yang dipindah ke CSS). |
| `issue.html` | Tambah link `css/alloc-modal.css` di `<head>`; script `js/alloc_modal.js` sudah dipasang — kini `dblclick` pada tabel stok (`#monitorIssueStockBody`) berfungsi penuh. |
| `index.html` | Tambah link `css/alloc-modal.css` di `<head>` **dan** `<script src="js/alloc_modal.js"></script>` sebelum `</body>` — kini `dblclick` pada tabel stok (`#monitorInventoryBody`) berfungsi. |
| `php/get_allocation_detail.php` | Tidak berubah — endpoint bersama (master material + `stock_allocations` + `rab_proyek`). |
| `php/export_stock_csv.php` | Tidak berubah — endpoint ekspor CSV; tombol modal mengarah ke `?kode_barang=...`. |

## 3. Cara Kerja Modul Bersama

- `js/alloc_modal.js` adalah IIFE dengan guard `window.__allocModalInitialized` sehingga aman dimuat di banyak halaman dan tidak menduplikasi modal.
- Saat dimuat, modul membuat elemen modal sekali bila belum ada, lalu memasang listener `dblclick` ke **semua** `tbody` yang tabel induknya memiliki kolom "Alokasi" (tabel Master Material & Stok Gudang di ketiga halaman). `MutationObserver` menandai ulang baris `MAT-...` setiap kali isi tabel di-refresh, sehingga baris yang baru dimuat tetap bisa di-dblclick.
- Alur data: `dblclick` → `php/get_allocation_detail.php?kode_barang=...` → modal menampilkan ringkasan 3 kartu (Stok Fisik Gudang, Total Ter-Alokasi, Stok Free), tabel Rincian Alokasi per Proyek, dan bagian Referensi Kuota RAB Proyek; tombol `⬇ CSV` mengekspor via `php/export_stock_csv.php?kode_barang=...`.
- Penutupan modal: klik overlay, tombol "Tutup ✕", atau tombol `Escape`.

## 4. Cara Memakai di Halaman Baru (panduan singkat)

1. `<link rel="stylesheet" href="css/responsive-theme.css">` + `<link rel="stylesheet" href="css/alloc-modal.css">` di `<head>`.
2. `<script src="js/alloc_modal.js"></script>` sebelum `</body>`.
3. Pastikan tabel stok memiliki kolom header "Alokasi" dan kode material di kolom pertama berformat `MAT-...`.

## 5. Catatan Pengujian

- Verifikasi manual yang dilakukan: struktur HTML ketiga halaman memuat CSS+JS bersama; `js/alloc_modal.js` tidak lagi mengandung atribut `style=`/`cssText` (seluruh gaya via kelas di `css/alloc-modal.css`); tidak ada perubahan pada endpoint PHP.
- Pengujian end-to-end (dblclick di browser) sebaiknya dilakukan pada environment dengan koneksi ke `ai_integrator_test`.
