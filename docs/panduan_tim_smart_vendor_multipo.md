# Panduan Penggunaan Fitur Smart Vendor & Multi-PO Wizard

Fitur ini membantu tim Procurement membuat Purchase Order (PO) lebih cepat, membandingkan harga vendor secara otomatis, dan mencegah kesalahan input harga di atas batas wajar.

---

## Langkah 1: Input Permintaan Material (Bahasa Sehari-hari)
1. Buka menu **1. Smart PO & Stock**.
2. Ketik kebutuhan proyek dengan bahasa sehari-hari pada kolom **Deskripsi Kebutuhan Proyek**, lalu klik **Cek Stok & Ekstrak**.
   * *Contoh:* `butuh untuk proyek merr semen 40 kg 200 sak, besi ulir 10 mm 100 btg, pasir 15 rit`

---

## Langkah 2: Validasi Stok & Buka PO
1. Sistem otomatis mencocokkan material ke database, mengecek **Stok Free**, dan menghitung jumlah **Kurang (Buka PO)** beserta estimasi biayanya (`Rp 40.750.000`).
2. Klik tombol **Buka PO** di bagian bawah tabel hasil validasi.

---

## Langkah 3: Pilih Strategi 1 Vendor atau Pecah Multi-Vendor
1. Di dalam modal PO, sistem membandingkan total biaya **1 Vendor** (`Rp 40.750.000`) dengan kombinasi **Multi-Vendor** termurah.
2. Jika selisih penghematan melewati batas kebijakan (misalnya hemat **`Rp 3.800.000`**), muncul banner peringatan kuning dengan dua pilihan:
   * **Pertahankan 1 Vendor (1 Dokumen PO):** Jika ingin tetap membuat 1 PO ringkas ke satu supplier.
   * **Pecah Multi-Vendor (Hemat Rp 3.800.000):** Jika ingin memecah PO ke masing-masing vendor termurah.

---

## Langkah 4: Proses Wizard Multi-PO (1 Vendor per Jendela)
1. Setelah klik **Pecah Multi-Vendor**, terbuka jendela khusus **1 PO per layar** (`Jendela PO 1 dari 3`) agar tim fokus memeriksa satu vendor pada satu waktu.
2. Bagian **Ringkasan Seluruh Dokumen PO** di atas tabel menampilkan peta lengkap seluruh PO yang akan dibuat beserta statusnya (`● Aktif Sekarang`, `○ Langkah Berikutnya`, `✓ Tersimpan`):
   * **PO #1 — TB Sumber Makmur:** Semen Gresik PCC 40kg (200 sak) • `Rp 10.800.000`
   * **PO #2 — CV Mitra Baja:** Besi Beton Ulir 10mm (100 batang) • `Rp 6.600.000`
   * **PO #3 — UD Pasir Jaya:** Pasir Lumajang (15 rit) • `Rp 18.750.000`
3. **Edit Qty & Harga + Proteksi Batas Atas:**
   * Kolom **Qty PO** dan **Harga Satuan** dapat diedit langsung dan subtotal terhitung otomatis.
   * Setiap material memiliki **batas maksimal harga** (`Harga Termahal Sistem + Ambang Batas %` dari menu Pengaturan, misalnya `Maks: Rp 60.900` untuk Semen). Jika harga melebihi batas tersebut, input ditandai merah dan tombol simpan otomatis terkunci.
4. Klik **Simpan PO #1 & Lanjut ke PO #2 →** untuk menyimpan dokumen PO pertama berstatus `OPEN` dan otomatis berpindah ke jendela vendor berikutnya hingga seluruh PO selesai dibuat.
