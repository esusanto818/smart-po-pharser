# Dark / Light Theme Toggle — Smart PO Parser

**Tanggal:** 2026-12-06
**Pembaruan 2026-12-06 (v2):** label/ikon tombol kini menunjukkan **tema tujuan** klik, dan palet light dilembutkan.

## Ringkasan Pembaruan

Ditambahkan mekanisme pergantian tema **Dark / Light** yang seragam di seluruh halaman aplikasi (`index.html`, `grn.html`, `issue.html`, `finance.html`, `setting.html`).

## Berkas Baru

| Berkas | Peran |
|---|---|
| `css/theme.css` | Seluruh styling tema light (`html[data-theme="light"]`) + gaya tombol toggle `.theme-toggle` + layout header `.header-top`. Tidak ada CSS baru yang di-inline di HTML/JS. |
| `js/theme.js` | Logika bersama: membaca & menyimpan tema ke `localStorage` (key `smartpo-theme`), menerapkan `data-theme` pada `<html>`, dan mengikat klik tombol toggle. Dimuat di `<head>` agar tema diterapkan sebelum halaman dirender (tanpa flash putih). |

## Perubahan per Halaman

Kelima halaman (`index.html`, `grn.html`, `issue.html`, `finance.html`, `setting.html`) mendapat:

1. `<link rel="stylesheet" href="css/theme.css">` dan `<script src="js/theme.js"></script>` di `<head>`.
2. Tombol toggle tema dengan markup **identik** di header (kondisi awal = tema default Dark, sehingga tombol menunjukkan tujuan klik ke Light):
   ```html
   <button type="button" class="theme-toggle" aria-label="Ganti tema gelap / terang" aria-pressed="false">
     <span class="theme-toggle-icon">☀️</span>
     <span class="theme-toggle-label">Light</span>
   </button>
   ```
   Tombol ditempatkan di sisi kanan header melalui wrapper `.header-top` (judul kiri, tombol kanan), posisi/bentuk/gaya sama di semua halaman.

   **Logika label/ikon (v2):** tombol menampilkan **tema tujuan** (aksi klik), bukan tema aktif —
   - Tema aktif **Light** → ikon 🌙 + teks `Dark` (klik untuk beralih ke gelap)
   - Tema aktif **Dark** → ikon ☀️ + teks `Light` (klik untuk beralih ke terang)

   Diatur di `updateToggleButtons()` pada `js/theme.js`.

## Aturan Tema

- **Default = Dark Mode.** Bila `localStorage` belum menyimpan preferensi (`smartpo-theme` kosong/tidak valid), `js/theme.js` memilih `dark`, sehingga halaman tidak langsung tampil putih saat pertama dibuka.
- **Persisten antar halaman.** Pilihan disimpan di `localStorage` key `smartpo-theme` (`"dark"` / `"light"`); setiap halaman membaca nilai itu saat load sehingga tema konsisten saat berpindah halaman.
- **Menghapus ketergantungan pada preferensi sistem.** `@media (prefers-color-scheme: light)` di `css/responsive-theme.css` dihapus dan digantikan oleh selector `html[data-theme="light"]` di `css/theme.css`, sehingga tema terang hanya aktif bila pengguna benar-benar memilihnya (tidak ter-override oleh setting OS).

## Palet Light yang Dilembutkan (v2)

Mengganti warna putih terang yang menyilaukan pada tema light di `css/theme.css`:

| Variabel | Lama | Baru (soft neutral) |
|---|---|---|
| `--bg-page` | `#e8eceb` | `#e8ecf2` |
| `--bg-surface` (card) | `#f4f6f5` | `#f7f8fa` |
| `--bg-surface-alt` | `#ffffff` (putih murni) | `#eef1f6` |

Kontras teks tetap jelas: `--text-primary: #1e293b` dan `--text-secondary: #475569` di atas permukaan lembut tersebut.

## Catatan Teknis

- Seluruh warna tema light (variabel CSS + komponen: badge, tabel, tombol sekunder, modal) dipindahkan utuh dari media query lama ke `css/theme.css`.
- `js/theme.js` hanya memanipulasi atribut `data-theme` dan `localStorage` — tidak ada inline style/embedded CSS.
- Bila `localStorage` tidak tersedia (mis. mode privat ekstrem), tema default dark tetap aktif untuk sesi berjalan, hanya saja tidak tersimpan.
