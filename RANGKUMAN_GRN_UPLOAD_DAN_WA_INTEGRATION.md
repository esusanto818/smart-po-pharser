# Rangkuman Sesi: Smart PO Parser — Upload Bukti Surat Jalan (GRN) & Integrasi WhatsApp

**Tanggal:** Sabtu, 5 Desember 2026  
**Proyek:** `smart-po-pharser` (`/home/myadmin/integrator/smart-po-pharser`)  
**URL Lokal:** `http://127.0.0.1/po-pharser/grn.html`  
**Tujuan Sesi:** Pembuatan variasi dokumen Surat Jalan untuk pengujian GRN parsial, perbaikan error penyimpanan gambar pada Apache/Ubuntu, dan pemetaan alur integrasi Gateway WhatsApp ke `process_grn.php`.

---

## 1. Dokumen Uji Surat Jalan yang Dibuat

Selama sesi ini telah dihasilkan beberapa variasi dokumen Surat Jalan (**TB Jaya Abadi**) untuk pengujian penerimaan bertahap (*partial delivery*) pada **PO-20261205-453C** / **PO-20261205-F9DB** (Material: `MAT-004` — Besi Beton Ulir 10mm):

| No. Surat Jalan | Qty | Satuan | Status Pengujian |
| :--- | :---: | :---: | :--- |
| `SJ-20261205-001` | 5 (revisi dari 20) | batang | Varian uji awal |
| `SJ-20261205-002` | 5 | batang | Tercatat di GRN (`GRN-20261205-7374`) |
| `SJ-20261205-003` | 3 | batang | Tercatat di GRN (`GRN-20261205-ABF9`) |
| `SJ-20261205-004` | 1 | batang | Varian uji |
| `SJ-20261205-005` | 1 | batang | Berhasil terunggah dengan bukti foto (`GRN-20261205-000E`) & tombol **Lihat Bukti SJ** muncul |

---

## 2. Perbaikan Error `Read-only file system` pada Apache2

### Masalah
Saat mengunggah foto Surat Jalan melalui `grn.html`, muncul peringatan PHP berikut:
```text
PHP Warning: file_put_contents(/home/myadmin/integrator/smart-po-pharser/php/../uploads/sj/SJ_...jpg): failed to open stream: Read-only file system in /home/myadmin/integrator/smart-po-pharser/php/process_grn.php on line 411
```

### Akar Masalah
Hasil pengecekan `mount` menunjukkan partisi `/` sudah `rw`, namun systemd service `apache2` memiliki konfigurasi keamanan default `ProtectHome=read-only` yang memblokir penulisan ke `/home`.

### Solusi yang Sudah Diterapkan
1. **Override konfigurasi systemd Apache2 (`ProtectHome=false`):**
   ```bash
   sudo mkdir -p /etc/systemd/system/apache2.service.d
   echo -e "[Service]\nProtectHome=false" | sudo tee /etc/systemd/system/apache2.service.d/override.conf
   sudo systemctl daemon-reload
   sudo systemctl restart apache2
   ```
2. **Pengaturan direktori & hak akses folder `uploads`:**
   ```bash
   sudo mkdir -p /home/myadmin/integrator/smart-po-pharser/uploads/sj
   sudo chown -R www-data:www-data /home/myadmin/integrator/smart-po-pharser/uploads
   sudo chmod -R 775 /home/myadmin/integrator/smart-po-pharser/uploads
   ```
3. **Verifikasi:**
   - `systemctl show apache2 | grep ProtectHome` menghasilkan `ProtectHome=no`.
   - Upload `SJ-20261205-005` berhasil tersimpan di `/uploads/sj/` dan tombol **Lihat Bukti SJ** tampil aktif di tabel GRN.

---

## 3. Arsitektur & Alur Integrasi Gateway WhatsApp ke `process_grn.php`

Hasil inspeksi `php/process_grn.php` (baris 1–60, 100–250, 380–430) memastikan bahwa backend **sudah siap menerima kiriman langsung dari Gateway WhatsApp** tanpa memerlukan sesi login browser (`$_SESSION`) dan tanpa perubahan kode PHP.

### Cara Kerja Endpoint `php/process_grn.php`
1. **Ambil Daftar PO Aktif (`GET`):**
   - **URL:** `http://127.0.0.1/po-pharser/php/process_grn.php?action=list`
   - **Output:** Mengembalikan array `open_pos` yang memuat `id` (`po_id` integer database) dan `no_po`.
   - Gateway WA mencocokkan `no_po` dari caption pesan WhatsApp untuk mendapatkan `po_id`.

2. **Kirim Foto Surat Jalan & Jalankan Audit OCR (`POST`):**
   - **URL:** `http://127.0.0.1/po-pharser/php/process_grn.php`
   - **Header:** `Content-Type: application/json`
   - **Payload JSON:**
     ```json
     {
       "action": "audit",
       "po_id": 12,
       "raw_text": "Dikirim via WhatsApp",
       "image_base64": "data:image/jpeg;base64,<STRING_BASE64_GAMBAR>"
     }
     ```
   - **Catatan Penting:** Nilai `image_base64` wajib diawali prefix `data:image/jpeg;base64,` agar lolos validasi `strpos($imgB64, 'base64,') !== false` di PHP.
   - Secara otomatis PHP akan:
     1. Memanggil AI OCR untuk membaca `no_surat_jalan` dan `items`.
     2. Menyimpan file gambar fisik ke `uploads/sj/SJ_YYYYMMDD_HHMMSS_<NOSJ>_<UNIQ>.jpg`.
     3. Menyimpan transaksi GRN serta path `uploads/sj/...` ke PostgreSQL sehingga tombol **Lihat Bukti SJ** langsung muncul di `grn.html`.

### Perintah Uji Simulasi Gateway WA (`curl`)
```bash
# 1. Cek ID PO aktif
curl -s "http://127.0.0.1/po-pharser/php/process_grn.php?action=list" | jq '.open_pos'

# 2. Simulasi kirim gambar ke action=audit (sesuaikan PO_ID)
PO_ID=12
IMG_FILE=$(ls /home/myadmin/integrator/smart-po-pharser/uploads/sj/*.jpg | head -n 1)
IMG_B64=$(base64 -w 0 "$IMG_FILE")

curl -X POST "http://127.0.0.1/po-pharser/php/process_grn.php" \
  -H "Content-Type: application/json" \
  -d "{\"action\":\"audit\",\"po_id\":$PO_ID,\"raw_text\":\"Test via WA Gateway\",\"image_base64\":\"data:image/jpeg;base64,$IMG_B64\"}"
```

---

## 4. Rencana Tindak Lanjut (Sesi Berikutnya)
1. **Menentukan Platform Gateway WA:** Menghubungkan webhook/handler WhatsApp (misalnya via n8n, WAHA, Fonnte, Hermes Agent, atau skrip Python) untuk mengunduh media WA, mengonversinya menjadi Base64 ber-prefix `data:image/jpeg;base64,`, dan menembak endpoint `action=list` lalu `action=audit`.
2. **Menangani Skenario Caption WA Tanpa Nomor PO:** Menambahkan logika fallback di sisi Gateway WA (misalnya meminta user membalas dengan Nomor PO atau menampilkan daftar PO aktif lewat balasan WA) jika pengirim hanya mengirim foto tanpa caption `no_po`.
3. **Pembersihan Minor di `process_grn.php` (Opsional):** Menghapus blok kompresi GD ganda pada baris 174–235 agar eksekusi lebih ringan dan cepat.
