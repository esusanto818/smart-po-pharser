# Dokumentasi Fitur: Smart Vendor & Multi-PO Wizard

**Proyek:** `smart-po-pharser`
**Tanggal Pembaruan:** 12 Desember 2026
**Status:** Terpasang & Siap Uji Coba (Trial)

---

## 1. Ringkasan Tujuan Bisnis
Fitur ini mengotomatiskan pemilihan harga dan vendor pada pembuatan Purchase Order (PO) berdasarkan riwayat transaksi valid (`OPEN`, `RELEASED`, `COMPLETED`), mengendalikan risiko *overprice* dengan batas atas harga dinamis, serta memecah pembuatan Multi-PO menjadi jendela wizard bertahap (1 vendor per layar) agar user fokus dan minim kesalahan input.

---

## 2. Arsitektur & File Terkait

| File | Peran & Perubahan Utama |
| :--- | :--- |
| `php/vendor_recommendation.php` | • Mengambil harga transaksi valid terbaru per vendor (`ORDER BY po.created_at DESC, po.id DESC LIMIT 1`).<br>• Menghitung harga termahal historis (`highest_price`) dan batas atas harga (`max_allowed_price = highest_price * (1 + pct/100)`).<br>• Membandingkan opsi konsolidasi **1 Vendor Terbaik** vs **Multi-Vendor** berdasarkan ambang batas dinamis (`multi_vendor_threshold_pct` & `multi_vendor_threshold_nominal`). |
| `setting.html` & `js/setting.js` | • Menyediakan pengaturan dinamis **Ambang Batas Selisih Harga Multi-Vendor (%)** (default `5%`) dan **Ambang Batas Selisih Nominal (Rp)** (default `Rp 100.000`) pada menu **5. Pengaturan**. |
| `index.html` | • Menambahkan kontainer validasi harga (`#poSinglePriceValidationAlert`) dan memuat skrip ekstensi `js/po_multivendor_ext.js`. |
| `js/po_multivendor_ext.js` | • Mengubah kolom **Harga Satuan** menjadi `<input type="number">` editable pada mode 1 Vendor maupun Multi-Vendor dengan hitung ulang subtotal real-time.<br>• Memblokir penyimpanan jika harga melebihi `harga termahal sistem + ambang batas %`.<br>• Menyediakan **Jendela Wizard Multi-PO Terpisah** (1 vendor per layar) dilengkapi **Panel Ringkasan Seluruh Dokumen PO** (vendor, daftar material, qty, subtotal, dan status langkah).<br>• Memastikan tombol **Batal** menutup seluruh modal dengan bersih. |

---

## 3. Aturan Bisnis & Validasi

1. **Prioritas Vendor:**
   - **Vendor dikosongkan:** Sistem otomatis memilih 1 vendor tunggal terbaik yang memiliki riwayat harga untuk seluruh item kekurangan.
   - **Vendor ditentukan user:** Sistem tetap memakai harga terakhir vendor tersebut, namun memunculkan banner peringatan kuning + tombol **Pecah Multi-Vendor** jika penghematan melewati ambang batas pengaturan.
2. **Validasi Batas Atas Harga:**
   - Rumus batas atas: `Batas Maksimal = Harga Termahal Historis Material × (1 + Ambang Batas %)`.
   - Jika input harga melebihi batas maksimal atau `<= 0`, border input berubah merah, muncul daftar peringatan spesifik, dan tombol **Simpan PO** otomatis terkunci.
3. **Alur Wizard Multi-PO (1 Vendor per Layar):**
   - Klik **Pecah Multi-Vendor** membuka modal khusus `Jendela PO 1 dari N`.
   - Panel **Ringkasan Seluruh Dokumen PO** menampilkan status (`● Aktif Sekarang`, `○ Langkah Berikutnya`, `✓ Tersimpan`), nama vendor, rincian material + qty, dan subtotal setiap PO.
   - Setiap klik **Simpan PO #X & Lanjut** langsung menyimpan PO berstatus `OPEN` ke database melalui `php/release_po.php` dan berpindah otomatis ke vendor berikutnya hingga selesai.

---

## 4. Skenario Pengujian (QA Checklist)

- **Uji 1 (Vendor Spesifik + Alternatif Lebih Murah):** Input `order ke TB Sumber Makmur untuk proyek merr semen 40 kg 200 sak dan pasir 10 rit` → muncul banner hemat `Rp 2.000.000` dengan `UD Pasir Jaya`.
- **Uji 2 (Multi-PO Wizard 3 Vendor):** Input `butuh untuk proyek merr semen 40 kg 200 sak, besi ulir 10 mm 100 btg, pasir 15 rit` → memecah ke 3 jendela PO terpisah (`TB Sumber Makmur`, `CV Mitra Baja`, `UD Pasir Jaya`).
- **Uji 3 (Batas Maksimal Harga):** Pada `MAT-001` (harga termahal `Rp 58.000`, ambang batas `5%` → maks `Rp 60.900`), input `60000` diterima (hijau), sedangkan `61000` ditolak (merah & tombol simpan nonaktif).
- **Uji 4 (Tombol Batal):** Klik **Batal** pada modal Single-PO maupun Wizard Multi-PO → modal langsung tertutup bersih.
