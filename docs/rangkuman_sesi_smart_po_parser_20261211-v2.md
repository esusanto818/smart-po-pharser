# Rangkuman Sesi & Handover Pengembangan — Smart PO Parser (`~/integrator/smart-po-pharser`)

**Tanggal:** 11 Desember 2026  
**Status Proyek:** Siap dilanjutkan ke tahap debug akhir `php/vendor_recommendation.php` & verifikasi E2E Modal PO Multi-Vendor.

---

## 1. Poin Pencapaian & Perubahan Selesai pada Sesi Ini

1. **Perbaikan Logika Alokasi Proyek (Aturan B: Hard Reservation + Backorder / Hutang PO):**
   - Menghapus pemblokiran backend PHP saat `qty_diminta > stok_free`.
   - Memperbaiki pemetaan kolom `qty` agar tidak mengirim `null` (`SQLSTATE[23502]`).
   - Kolom **Bisa Dialokasikan** pada `index.html` kini terisi penuh sesuai `qty_diminta`, sementara selisih kekurangan dicatat sebagai **Hutang PO (Backorder)** dan tombol simpan diperbarui menjadi **`Simpan Alokasi Proyek`**.

2. **Pembaruan Branding, Favicon Anti-Cache & Logo Sidebar:**
   - Membuat ikon geometris vektor modern (3 baris dokumen terstruktur + kilau AI emas di atas gradasi *Sapphire-Teal*) di `assets/img/favicon-16x16.png`, `assets/img/favicon-32x32.png`, `assets/img/apple-touch-icon.png`, dan `favicon.ico`.
   - Menyematkan favicon secara *inline* (`data:image/png;base64`) ke seluruh 6 file HTML (`index.html`, `grn.html`, `warehouse.html`, `issue.html`, `finance.html`, `setting.html`) agar tidak tertimpa oleh `/var/www/html/favicon.ico` milik root Apache (`rab-project`).
   - Mengganti ikon kardus lama (`📦`) di header sidebar kiri atas semua file HTML dengan `assets/img/apple-touch-icon.png`.

3. **Pelebaran Modal Purchase Order (`index.html` & CSS):**
   - Modal **"Buat Purchase Order — Item Kekurangan"** diperlebar (`max-width: 920px`) sehingga seluruh kolom tabel (`Kode`, `Material`, `Kebutuhan Proyek`, `Qty Pesan PO`, `Vendor`, `Kelebihan PO`, `Harga`, `Subtotal`) tampil utuh tanpa terpotong ke samping.

4. **Konfigurasi Kebijakan Multi-Vendor di Halaman Pengaturan (`setting.html` & `js/setting.js`):**
   - Menambahkan parameter ambang batas selisih harga Multi-Vendor pada `setting.html` yang tersimpan ke tabel `ai_settings`:
     - `multi_vendor_threshold_pct` (default: `5`%)
     - `multi_vendor_threshold_nominal` (default: `100000` / Rp 100.000)

5. **Data Dummy Riwayat PO di PostgreSQL (`PO-TRIAL-001` s/d `PO-TRIAL-004`):**
   - Menyuntikkan 4 transaksi historis berstatus `COMPLETED` ke `purchase_orders` dan `purchase_order_items` untuk bahan uji coba pencarian harga terendah & multi-vendor:
     - **MAT-001 (Semen Gresik PCC 40kg):**
       - `TB Sumber Makmur`: `Rp 56.000` (15 hari lalu) & **`Rp 54.000`** (3 hari lalu — *terbaru & termurah*)
       - `CV Mitra Baja`: `Rp 58.000`
     - **MAT-004 (Besi Beton Ulir 10mm):**
       - `TB Sumber Makmur`: `Rp 74.000`
       - `CV Mitra Baja`: **`Rp 66.000`** (*termurah*)
     - **MAT-006 (Pasir Lumajang):**
       - `TB Sumber Makmur`: `Rp 1.450.000`
       - `UD Pasir Jaya`: **`Rp 1.250.000`** (*termurah*)

---

## 2. Spesifikasi Logika Smart Vendor & Pencarian Harga Terendah PO (6 Aturan Utama)

Logika pencarian harga terendah pada modal pembuatan Purchase Order (`php/vendor_recommendation.php` & `js/app.js`) bekerja berdasarkan **6 aturan keputusan berurutan**:

| No | Kondisi / Skenario | Aturan Keputusan Sistem | Perilaku & Pilihan Interaktif ke User |
| :--- | :--- | :--- | :--- |
| **1** | **Sumber Data Riwayat Harga** | Sistem hanya membaca transaksi PO yang valid dari database (`purchase_order_items` JOIN `purchase_orders`) dengan status **`OPEN`**, **`RELEASED`**, atau **`COMPLETED`**. | Transaksi yang dibatalkan (`CANCELLED`) atau draf tidak ikut dihitung sebagai acuan harga pasar. |
| **2** | **User Tidak Menyebut Vendor** *(Vendor kosong / "Vendor Umum")* | Sistem mencari **vendor dengan harga satuan paling rendah** (`ORDER BY harga_satuan ASC, created_at DESC LIMIT 1`) dari seluruh riwayat PO untuk masing-masing material. | Nama vendor dan harga default di modal PO langsung diisi otomatis dari pemenang harga terendah tersebut. *(Jika belum pernah ada riwayat PO sama sekali, fallback ke `Vendor Umum` & harga `master_material`)*. |
| **3** | **User Menyebut Nama Vendor Tertentu** *(misal: `TB Sumber Makmur`)* | Sistem **menghormati pilihan vendor user** dan mengambil **harga transaksi terakhir** (`ORDER BY created_at DESC LIMIT 1`) dari vendor tersebut untuk tiap material, **bukan** harga termahal atau harga lama. | Jika vendor pilihan user belum pernah memasok material tersebut sebelumnya, harga default mengambil dari `master_material` (dan tetap dapat diedit manual). |
| **4** | **Peringatan Harga Lebih Murah (Saat Vendor Dipilih User)** | Setelah memakai harga terakhir dari vendor pilihan user, sistem tetap membandingkannya dengan **harga termurah dari vendor lain** di riwayat PO. | Jika ditemukan vendor lain yang lebih murah, muncul **banner peringatan kuning** berisi selisih penghematan dan 2 tombol pilihan: **`[Pakai Harga Termurah (Nama Vendor - Rp X)]`** atau **`[Tetap Vendor Ini]`**. |
| **5** | **Prioritas Konsolidasi 1 Vendor (Multi-Material)** | Jika dalam satu permintaan terdapat **lebih dari 1 material** (misal: Semen + Besi + Pasir), sistem secara default memprioritaskan **1 vendor tunggal terbaik** yang total biayanya paling efisien untuk semua item. | Menjaga administrasi pengadaan, pengiriman, dan penagihan tetap ringkas dalam **1 dokumen PO**. |
| **6** | **Opsi Pecah Multi-Vendor (Ambang Batas Pengaturan)** | Sistem menghitung perbandingan biaya antara **1 Vendor Tunggal** vs **Gabungan Vendor Termurah per Material**, lalu mengecek selisih per item terhadap ambang batas di halaman **5. Pengaturan** (`ai_settings`). | Jika selisih harga melebihi **`> 5%`** (`multi_vendor_threshold_pct`) **ATAU** **`> Rp 100.000`** (`multi_vendor_threshold_nominal`), sistem menampilkan opsi pilihan:<br>• **`[Pertahankan 1 Vendor (1 Dokumen PO)]`**<br>• **`[Pecah Multi-Vendor (Hemat Rp X)]`** → memecah otomatis menjadi beberapa dokumen PO terpisah (`action=create_multi_vendor_pos`) sesuai vendor termurah masing-masing item. |

### Contoh Penerapan Praktis (Menggunakan Data Dummy `PO-TRIAL`)
Misalkan proyek membutuhkan **200 sak Semen** (`MAT-001`) dan **10 rit Pasir** (`MAT-006`):
- **Jika user mengetik *"order ke TB Sumber Makmur..."*:**
  - Semen diisi **`Rp 54.000`** (harga terakhir `TB Sumber Makmur`, mengabaikan harga lamanya `Rp 56.000` dan harga master `Rp 58.000`).
  - Pasir diisi **`Rp 1.450.000`** (harga `TB Sumber Makmur`), lalu sistem memunculkan **peringatan** bahwa `UD Pasir Jaya` punya harga **`Rp 1.250.000/rit`** (selisih **Rp 2.000.000** > batas Rp 100.000 di Pengaturan) beserta tombol untuk memilih **1 PO (`TB Sumber Makmur`)** atau **Pecah Multi-Vendor (`TB Sumber Makmur` + `UD Pasir Jaya`)**.

---

## 3. Kendala Terakhir yang Belum Selesai (Titik Lanjut Berikutnya)

### Masalah Utama
Endpoint `php/vendor_recommendation.php?action=get_recommendations` masih mengembalikan **respons kosong (HTTP 500 Fatal Error PHP)** saat diuji via `curl`, sehingga banner peringatan harga lebih murah, pembaruan harga terakhir vendor (`Rp 54.000`), dan tombol pilihan **Pertahankan 1 Vendor** vs **Pecah Multi-Vendor** belum muncul di modal PO.

### Temuan Awal pada `php/vendor_recommendation.php`
- Sudah diperbaiki: typo `v kontak` → `v.kontak`, penghapusan join ke tabel `master_vendors` (yang tidak ada di DB; skema asli menyimpan `nama_vendor` di `purchase_orders`), perbaikan `PHP_float_MAX` → `PHP_FLOAT_MAX`, alias `base_price`, dan pemanggilan `getUserVendorLatestPrice()`.
- **Belum dicek:** Baris **265–345** pada `php/vendor_recommendation.php` (bagian akhir pembentukan JSON `get_recommendations` setelah loop `multiVendorGroupsByVendor`) masih memicu Fatal Error PHP.

---

## 4. Langkah Eksekusi Saat Melanjutkan Sesi Berikutnya

### Langkah 1 — Tampilkan Pesan Fatal Error Baris 265–345 `php/vendor_recommendation.php`
Jalankan perintah berikut di terminal `~/integrator/smart-po-pharser`:

```bash
cd ~/integrator/smart-po-pharser && sed -n '265,345p' php/vendor_recommendation.php && echo "=== DIRECT RUN ERROR ===" && php -d display_errors=1 -d error_reporting=E_ALL -r '
$_SERVER["REQUEST_METHOD"] = "POST";
$_GET["action"] = "get_recommendations";
require "php/vendor_recommendation.php";
'
```

### Langkah 2 — Verifikasi Respons JSON via `curl`
Setelah error pada baris 265–345 diperbaiki, pastikan perintah `curl` ini mengembalikan JSON `status: "success"`:

```bash
curl -s -X POST "http://localhost/po-pharser/php/vendor_recommendation.php?action=get_recommendations"   -H "Content-Type: application/json"   -d '{"vendor_input":"TB Sumber Makmur","items":[{"kode_barang":"MAT-001","nama_material":"Semen Gresik PCC 40kg","qty":200},{"kode_barang":"MAT-006","nama_material":"Pasir Lumajang","qty":10}]}' && echo ""
```

### Langkah 3 — Uji E2E di Browser (`http://127.0.0.1/po-pharser/index.html`)
1. Tekan **`Ctrl + Shift + R`** untuk memuat `js/app.js?v=2`.
2. **Uji Kasus Vendor Tertentu:**
   - Input: `order ke TB Sumber Makmur untuk proyek merr semen 40 kg 200 sak dan pasir 10 rit`
   - Verifikasi: `MAT-001` otomatis memakai harga terakhir `TB Sumber Makmur` (**`Rp 54.000`**), muncul banner peringatan bahwa **`UD Pasir Jaya`** punya harga Pasir lebih murah (**`Rp 1.250.000`** vs `Rp 1.450.000`), serta opsi **Pertahankan 1 Vendor** vs **Pecah Multi-Vendor (Hemat Rp 2.000.000)**.
3. **Uji Kasus Tanpa Vendor (Auto-Termurah):**
   - Input: `butuh untuk proyek merr semen 40 kg 200 sak, besi ulir 10 mm 100 btg, pasir 15 rit`
   - Verifikasi: Sistem memilih rekomendasi harga termurah historis dan menawarkan opsi pecah multi-vendor (`TB Sumber Makmur`, `CV Mitra Baja`, `UD Pasir Jaya`) menjadi 3 dokumen PO terpisah.
