# Perombakan Tabel "3. Daftar PO (Sisa Tagihan)" — Modul Finance

**Tanggal:** 2026-12-07
**File terkait:** `finance.html`, `js/finance.js`, `php/finance.api.php`, `css/finance.css` (baru)

## Latar Belakang Masalah

Sebelumnya kolom `Status` pada tabel "3. Daftar PO (Sisa Tagihan)" hanya menampilkan
status penerimaan barang PO (mis. `COMPLETED`), padahal kolom `Sudah Bayar` masih
`Rp 0,00`. Hal ini menimbulkan mispersepsi seolah-olah tagihan sudah dibayar lunas.

## Perubahan yang Dilakukan

### 1. Pemisahan status menjadi dua kolom (`finance.html`, `js/finance.js`)

- **Kolom `Status Barang`** — menerjemahkan status PO secara informatif dengan badge
  netral:
  - `COMPLETED` → `Diterima Penuh`
  - `PARTIAL` → `Diterima Sebagian`
  - `RELEASED` → `Menunggu Barang`
- **Kolom `Status Bayar`** — dihitung otomatis di client dari `sudah_bayar` dan
  `total_po`:
  - `sudah_bayar <= 0` → badge merah **`BELUM BAYAR`**
  - `sudah_bayar > 0` dan `sisa > 0` → badge kuning **`SEBAGIAN (xx%)`** (persentase
    terbayar dibulatkan ke bawah)
  - `sisa <= 0` → badge hijau **`LUNAS`**

### 2. Umur Tagihan (Aging)

Di bawah tanggal PO pada kolom pertama ditampilkan `Umur: X hari` (beserta tanggal
acuan). Data dihitung di server (`php/finance.api.php`):

- Tanggal acuan = tanggal GRN terakhir (`MAX(goods_receipts.tanggal_terima)`),
  fallback `purchase_orders.tanggal_kirim`, lalu `created_at`.
- `aging_hari = CURRENT_DATE - tanggal_acuan` (dalam hari, minimal 0).

### 3. Kolom Aksi — tombol `Bayar`

- Muncul hanya pada baris yang **belum lunas** (`sisa > 0`); baris lunas menampilkan `—`.
- Saat diklik: otomatis memilih PO tersebut pada dropdown form "2. Catat Pembayaran
  Baru" di bagian atas, mengisi `Jumlah Bayar` = sisa tagihan, lalu menggulir halaman
  ke form dan memfokuskan kolom catatan.

### 4. Styling di file CSS terpisah

Seluruh badge (`badge-barang-*`, `badge-bayar-*`), label aging, dan tombol
(`btn-bayar`) didefinisikan di **`css/finance.css`** (file baru) — tidak ada inline
CSS di JS. Mendukung **Dark/Light mode**: warna dark memakai variabel `:root` dari
`css/responsive-theme.css`, sedangkan light di-override pada
`html[data-theme="light"]` mengikuti pola yang sama dengan `css/theme.css`.
`finance.html` memuat `css/finance.css` setelah `css/theme.css`.

### 5. Perubahan API (`php/finance.api.php`, action `load`)

Query `po_open` kini juga mengembalikan:

- `tanggal_po` — `TO_CHAR(po.tanggal_kirim, 'DD-MM-YYYY')`
- `tanggal_acuan` — tanggal acuan aging (lihat poin 2)
- `aging_hari` — umur tagihan dalam hari

Skema database tidak berubah (hanya SELECT, tanpa migrasi tabel).
