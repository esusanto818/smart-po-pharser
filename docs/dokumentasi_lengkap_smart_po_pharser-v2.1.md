# Dokumentasi Lengkap & Handover Pengembangan — Smart Vendor & Multi-PO (`~/integrator/smart-po-pharser`)

**Tanggal Pembaruan:** 11 Desember 2026 (20:40 WIB)  
**Status Proyek:**
- Backend `php/vendor_recommendation.php` **SELESAI & TERVERIFIKASI** via `curl`.
- Uji coba visual modal Multi-PO di browser sudah dilakukan (screenshot `image_KrSUwB.png`) dan menghasilkan **4 catatan penyempurnaan UI/Validasi Harga** untuk dikerjakan pada sesi besok.

---

## 1. Ringkasan Pencapaian Hari Ini (11 Desember 2026)

### A. Penyelarasan Aturan Bisnis Smart Vendor & Multi-PO
1. **Pencarian Harga Termurah Otomatis (Vendor Kosong / `Vendor Umum`):**
   - Jika user tidak menyebutkan nama vendor, sistem otomatis mencari vendor dengan harga transaksi valid (`OPEN`, `RELEASED`, `COMPLETED`) paling rendah untuk setiap material, namun tetap memprioritaskan konsolidasi **1 vendor tunggal terbaik** sebagai opsi default agar administrasi PO tetap ringkas.
2. **Penghormatan Vendor Pilihan User + Peringatan Pembanding:**
   - Jika user menyebutkan nama vendor (misalnya `TB Sumber Makmur`), sistem tetap memakai harga transaksi terbaru (`ORDER BY po.created_at DESC, po.id DESC LIMIT 1`) dari vendor tersebut, sekaligus mengecek vendor lain dan memunculkan **banner peringatan kuning + tombol pilihan** jika ada vendor lain yang lebih murah.
3. **Kontrol Dinamis via Menu Pengaturan (`ai_settings`) & Persetujuan Multi-PO di Layar:**
   - Ambang batas pemecahan Multi-PO dikontrol secara dinamis oleh user dari halaman **5. Pengaturan** (`multi_vendor_threshold_pct` default `5%` dan `multi_vendor_threshold_nominal` default `Rp 100.000`).
   - Pratinjau dan tombol persetujuan **Pecah Multi-PO** hanya disajikan di layar modal PO ketika penghematan melampaui ambang batas tersebut (`suggest_multi_vendor: true`), sehingga user memegang kendali penuh sebelum dokumen PO disimpan.

### B. Perbaikan Bug Backend (`php/vendor_recommendation.php`) — Selesai
1. **Perbaikan Fatal Error SQL (HTTP 500) pada `getVendorConfig()`:**
   - Menghapus filter kolom yang tidak ada (`AND setting_active != '0'`) pada kueri tabel `ai_settings`.
2. **Perbaikan Urutan & Agregasi Harga Historis (`BATCH MODE`):**
   - Memperbaiki bug di mana riwayat PO ganda dari vendor yang sama sempat terjumlahkan (`+=`) dan menyebabkan total biaya vendor membengkak.
   - Memastikan kueri harga terakhir vendor menggunakan urutan `ORDER BY po.created_at DESC, po.id DESC LIMIT 1`.
   - Memastikan kandidat `single_vendor_best` hanya dipilih dari vendor yang memiliki riwayat harga untuk **seluruh** item dalam permintaan (`matched_count === validItemsCount`), atau menggunakan vendor inputan user sebagai pembanding utama jika diisi.
   - Memindahkan inisialisasi `$thresholdPct` dan `$thresholdNominal` ke luar blok kondisi agar selalu terdefinisi.
3. **Pembersihan Data Uji Coba & Verifikasi `curl`:**
   - Menghapus 2 record PO percobaan lama (`id 6` dan `id 7`) dari `purchase_orders` dan `purchase_order_items` yang sempat tersimpan dengan harga master `Rp 58.000` saat endpoint masih error.
   - Verifikasi akhir via `curl` mengonfirmasi respons JSON valid:
     - `MAT-001` (`TB Sumber Makmur`): `recommended_price: 54000`, `cheaper_alternative: null`.
     - `MAT-006` (`TB Sumber Makmur`): `recommended_price: 1450000`, `cheaper_alternative: {"vendor": "UD Pasir Jaya", "harga": 1250000, "selisih_total": 2000000}`.
     - `single_vendor_best.total_cost`: `25300000` vs `multi_vendor_total`: `23300000` → `total_savings: 2000000`, `suggest_multi_vendor: true`.

---

## 2. Catatan Temuan Uji Visual & Agenda Lanjutan Besok

Dari pengujian langsung di browser (`127.0.0.1/po-pharser/index.html`) saat mengklik tombol **Pecah Multi-Vendor**, ditemukan **4 poin penyempurnaan** yang akan langsung dikerjakan di awal sesi besok:

1. **Pecah Menjadi Kartu/Form PO Terpisah per Vendor (Bukan 1 Tabel Gabungan):**
   - Saat mode **Pecah Multi-Vendor** dipilih, tampilan harus benar-benar dipecah menjadi **kartu form PO tersendiri untuk setiap vendor** (misal: *Card PO #1 — TB Sumber Makmur* subtotal `Rp 10.800.000` dan *Card PO #2 — UD Pasir Jaya* subtotal `Rp 12.500.000`).
   - Header atas modal (`Vendor` & `Total Estimasi PO`) harus ikut diperbarui secara akurat (menjadi `Multi-Vendor (2 PO)` dan `Rp 23.300.000`, bukan tertinggal di `Rp 26.100.000`), serta tabel Single-PO di bawahnya disembunyikan saat mode Multi-PO aktif.
2. **Perbaikan Pergeseran Kolom Tabel (*Column Misalignment*):**
   - Pada tabel baris item mode Multi-PO (`#poMultiVendorBody`), kolom sempat bergeser ke kiri (`Kebutuhan Proyek` kosong, `Qty PO` terisi harga, `Subtotal` kosong). Pastikan seluruh `<td>` sejajar 100% dengan `<th>` di atasnya.
3. **Kolom Harga Bisa Diedit (`<input type="number">`):**
   - Baik pada mode **1 Vendor** maupun **Pecah Multi-Vendor**, kolom **Harga** harus berupa input angka yang bisa diedit user untuk menyesuaikan harga negosiasi lapangan, dan otomatis menghitung ulang `Subtotal` item, `Subtotal per Vendor`, serta `Total Estimasi PO`.
4. **Validasi Batas Harga Tertinggi + Toleransi Dinamis dari Pengaturan (`ai_settings`):**
   - User tidak boleh mengisi harga melebihi **harga tertinggi historis di sistem (`MAX(poi.harga_satuan)`) untuk material yang sama + toleransi maksimal `X%`** (default **`10%`**, dikontrol dinamis melalui halaman **5. Pengaturan** dengan key `max_price_tolerance_pct`).
   - Rumus batas atas: `batas_maksimal = highest_price * (1 + max_price_tolerance_pct / 100)`.
   - Jika user menginput harga di atas `batas_maksimal`, tampilkan peringatan merah, tahan/kembalikan ke batas maksimal yang diizinkan, dan cegah penyimpanan PO selama melanggar batas.

---

## 3. Langkah Pertama Saat Memulai Sesi Besok

Jalankan perintah terminal berikut untuk mengambil potongan kode modal & pengaturan yang dibutuhkan, lalu tempelkan hasilnya ke chat agar bisa langsung dibuatkan skrip patch lengkapnya:

```bash
cd ~/integrator/smart-po-pharser && sed -n '240,335p' js/app.js && echo "=== PART 2 ===" && sed -n '410,540p' js/app.js && echo "=== SETTING ===" && grep -n -C 15 "multi_vendor_threshold" setting.html js/setting.js
```

### File Target yang Akan Diperbarui Besok:
1. `php/vendor_recommendation.php` — Tambahkan `highest_price` per material (`MAX(poi.harga_satuan)` dari riwayat PO valid, fallback ke `base_price`) serta ambil `max_price_tolerance_pct` (default `10`) dari `ai_settings`.
2. `setting.html` & `js/setting.js` — Tambahkan input pengaturan **`Toleransi Maksimal Harga PO (% di atas harga tertinggi sistem)`** (`max_price_tolerance_pct`, default `10`).
3. `index.html` & `js/app.js` — Ubah tampilan Multi-PO menjadi kartu form per vendor yang terpisah, jadikan kolom harga editable (`<input type="number">`) dengan validasi batas maksimal + toleransi pengaturan, dan pastikan perhitungan ulang subtotal/total berjalan real-time.

---

## 4. Skrip Seeder PHP Otomatis (`php/seed_vendor_test.php`)

Salin dan tempel perintah berikut di terminal untuk membuat file `~/integrator/smart-po-pharser/php/seed_vendor_test.php` dan langsung menyuntikkan 6 data PO uji ke PostgreSQL:

```bash
cat << 'EOF' > ~/integrator/smart-po-pharser/php/seed_vendor_test.php
<?php
require_once __DIR__ . '/db.php';

$pdo = getDbConnection();
$mode = $argv[1] ?? 'seed';

try {
    $pdo->beginTransaction();

    $pdo->exec("
        DELETE FROM purchase_order_items
        WHERE po_id IN (
            SELECT id FROM purchase_orders WHERE keterangan LIKE '[TEST-VND]%'
        )
    ");
    $pdo->exec("DELETE FROM purchase_orders WHERE keterangan LIKE '[TEST-VND]%'");

    if ($mode === '--clean') {
        $pdo->commit();
        echo "[OK] Semua data uji [TEST-VND] berhasil dibersihkan.\n";
        exit(0);
    }

    $materials = [
        ['MAT-001', 'Semen Gresik PCC 40kg', 'sak', 58000],
        ['MAT-002', 'Bata Ringan Hebel 10cm', 'm3', 680000],
        ['MAT-004', 'Besi Beton Ulir 10mm', 'btg', 74000],
        ['MAT-005', 'Kawat Bendrat BWG 21', 'kg', 22000],
        ['MAT-006', 'Pasir Lumajang', 'rit', 1450000],
    ];

    $stmtCheckMat = $pdo->prepare("SELECT COUNT(*) FROM master_material WHERE kode_barang = :kode");
    $stmtInsertMat = $pdo->prepare("
        INSERT INTO master_material (kode_barang, nama_barang, satuan, harga_satuan, stok_fisik)
        VALUES (:kode, :nama, :satuan, :harga, 50)
    ");

    foreach ($materials as [$kode, $nama, $satuan, $harga]) {
        $stmtCheckMat->execute([':kode' => $kode]);
        if ((int)$stmtCheckMat->fetchColumn() === 0) {
            $stmtInsertMat->execute([
                ':kode' => $kode,
                ':nama' => $nama,
                ':satuan' => $satuan,
                ':harga' => $harga
            ]);
        }
    }

    $dummyPOs = [
        [
            'vendor' => 'TB Sumber Makmur',
            'status' => 'COMPLETED',
            'days_ago' => 20,
            'note' => '[TEST-VND] PO lama TB Sumber Makmur (harga lama Semen 56rb)',
            'items' => [
                ['MAT-001', 'Semen Gresik PCC 40kg', 'sak', 100, 56000],
            ]
        ],
        [
            'vendor' => 'TB Sumber Makmur',
            'status' => 'COMPLETED',
            'days_ago' => 3,
            'note' => '[TEST-VND] PO paket lengkap terbaru TB Sumber Makmur (Semen 54rb)',
            'items' => [
                ['MAT-001', 'Semen Gresik PCC 40kg', 'sak', 150, 54000],
                ['MAT-002', 'Bata Ringan Hebel 10cm', 'm3', 10, 670000],
                ['MAT-004', 'Besi Beton Ulir 10mm', 'btg', 100, 74000],
                ['MAT-005', 'Kawat Bendrat BWG 21', 'kg', 50, 21500],
                ['MAT-006', 'Pasir Lumajang', 'rit', 5, 1450000],
            ]
        ],
        [
            'vendor' => 'CV Mitra Baja',
            'status' => 'COMPLETED',
            'days_ago' => 5,
            'note' => '[TEST-VND] Spesialis Besi termurah (66rb, hemat ~10.8%)',
            'items' => [
                ['MAT-001', 'Semen Gresik PCC 40kg', 'sak', 50, 58000],
                ['MAT-004', 'Besi Beton Ulir 10mm', 'btg', 200, 66000],
                ['MAT-005', 'Kawat Bendrat BWG 21', 'kg', 100, 21000],
            ]
        ],
        [
            'vendor' => 'UD Pasir Jaya',
            'status' => 'COMPLETED',
            'days_ago' => 4,
            'note' => '[TEST-VND] Spesialis Pasir termurah (1.25jt, hemat ~13.8%)',
            'items' => [
                ['MAT-006', 'Pasir Lumajang', 'rit', 12, 1250000],
            ]
        ],
        [
            'vendor' => 'PT Jaya Beton Utama',
            'status' => 'RELEASED',
            'days_ago' => 2,
            'note' => '[TEST-VND] Spesialis Bata Ringan termurah selisih tipis (655rb vs 670rb = ~2.2%)',
            'items' => [
                ['MAT-002', 'Bata Ringan Hebel 10cm', 'm3', 20, 655000],
            ]
        ],
        [
            'vendor' => 'Toko Bangunan Abadi',
            'status' => 'CANCELLED',
            'days_ago' => 1,
            'note' => '[TEST-VND] PO CANCELLED harga jebakan super murah (harus diabaikan sistem)',
            'items' => [
                ['MAT-001', 'Semen Gresik PCC 40kg', 'sak', 100, 35000],
                ['MAT-006', 'Pasir Lumajang', 'rit', 10, 800000],
            ]
        ],
    ];

    $stmtInsertPO = $pdo->prepare("
        INSERT INTO purchase_orders (nama_vendor, status, total_nilai, keterangan, created_at)
        VALUES (:vendor, :status, :total, :note, NOW() - (:days || ' days')::INTERVAL)
        RETURNING id
    ");

    $stmtInsertItem = $pdo->prepare("
        INSERT INTO purchase_order_items (po_id, kode_barang, nama_material, satuan, qty, harga_satuan, subtotal)
        VALUES (:po_id, :kode, :nama, :satuan, :qty, :harga, :subtotal)
    ");

    foreach ($dummyPOs as $po) {
        $totalNilai = 0;
        foreach ($po['items'] as $it) {
            $totalNilai += $it[3] * $it[4];
        }

        $stmtInsertPO->execute([
            ':vendor' => $po['vendor'],
            ':status' => $po['status'],
            ':total'  => $totalNilai,
            ':note'   => $po['note'],
            ':days'   => (string)$po['days_ago'],
        ]);
        $poId = $stmtInsertPO->fetchColumn();

        foreach ($po['items'] as [$kode, $nama, $satuan, $qty, $harga]) {
            $stmtInsertItem->execute([
                ':po_id'    => $poId,
                ':kode'     => $kode,
                ':nama'     => $nama,
                ':satuan'   => $satuan,
                ':qty'      => $qty,
                ':harga'    => $harga,
                ':subtotal' => $qty * $harga,
            ]);
        }
    }

    $pdo->commit();
    echo "[OK] Seeder berhasil! 6 PO uji (5 vendor + 1 PO CANCELLED pembanding) siap digunakan.\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "[ERROR] Gagal menjalankan seeder: " . $e->getMessage() . "\n");
    exit(1);
}
EOF
php ~/integrator/smart-po-pharser/php/seed_vendor_test.php
```

---

## 5. Matriks Data Uji & Daftar Skenario Pengujian E2E

### Ringkasan Harga Referensi dari Seeder (`[TEST-VND]`)

| Kode Barang | Nama Material | Vendor | Harga Satuan | Status & Catatan |
| :--- | :--- | :--- | :--- | :--- |
| **`MAT-001`** | Semen Gresik PCC 40kg | **TB Sumber Makmur** | `Rp 56.000` | `COMPLETED` (20 hari lalu — harga lama) |
| **`MAT-001`** | Semen Gresik PCC 40kg | **TB Sumber Makmur** | **`Rp 54.000`** | `COMPLETED` (3 hari lalu — **terbaru & termurah**) |
| **`MAT-001`** | Semen Gresik PCC 40kg | **CV Mitra Baja** | `Rp 58.000` | `COMPLETED` (5 hari lalu — **harga tertinggi valid**) |
| **`MAT-001`** | Semen Gresik PCC 40kg | **Toko Bangunan Abadi** | `Rp 35.000` | `CANCELLED` (**wajib diabaikan sistem**) |
| **`MAT-002`** | Bata Ringan Hebel 10cm | **TB Sumber Makmur** | `Rp 670.000` | `COMPLETED` (harga paket vendor lengkap) |
| **`MAT-002`** | Bata Ringan Hebel 10cm | **PT Jaya Beton Utama** | **`Rp 655.000`** | `RELEASED` (selisih tipis `Rp 15.000` / ~2,2%) |
| **`MAT-004`** | Besi Beton Ulir 10mm | **TB Sumber Makmur** | `Rp 74.000` | `COMPLETED` (harga paket vendor lengkap) |
| **`MAT-004`** | Besi Beton Ulir 10mm | **CV Mitra Baja** | **`Rp 66.000`** | `COMPLETED` (**termurah**, hemat ~10,8%) |
| **`MAT-005`** | Kawat Bendrat BWG 21 | **TB Sumber Makmur** | `Rp 21.500` | `COMPLETED` |
| **`MAT-005`** | Kawat Bendrat BWG 21 | **CV Mitra Baja** | **`Rp 21.000`** | `COMPLETED` (**termurah**) |
| **`MAT-006`** | Pasir Lumajang | **TB Sumber Makmur** | `Rp 1.450.000` | `COMPLETED` (harga paket vendor lengkap) |
| **`MAT-006`** | Pasir Lumajang | **UD Pasir Jaya** | **`Rp 1.250.000`** | `COMPLETED` (**termurah**, hemat ~13,8%) |

### Daftar Skenario Pengujian
1. **Skenario 1 (Vendor Tertentu + Alternatif Lebih Murah):** `order ke TB Sumber Makmur untuk proyek merr semen 40 kg 200 sak dan pasir 10 rit` → Semen terisi `Rp 54.000`, muncul peringatan `UD Pasir Jaya` (`Rp 1.250.000`, hemat `Rp 2.000.000`), dan tombol pecah menjadi 2 kartu form PO terpisah.
2. **Skenario 2 (Tanpa Vendor / Auto-Termurah):** `butuh untuk proyek merr semen 40 kg 200 sak, besi ulir 10 mm 100 btg, pasir 15 rit` → Menyajikan 3 kartu form PO terpisah (`TB Sumber Makmur`, `CV Mitra Baja`, `UD Pasir Jaya`) dengan total `Rp 36.150.000` (hemat `Rp 3.800.000`).
3. **Skenario 3 (Selisih Tipis < Ambang Batas):** `butuh untuk proyek merr semen 40 kg 50 sak dan bata ringan hebel 2 m3` → Tetap konsolidasi **1 vendor (`TB Sumber Makmur`)** tanpa opsi pecah PO.
4. **Skenario 4 (Edit Harga & Validasi Batas Atas + Toleransi Pengaturan):** Edit harga Semen (`MAT-001`, harga tertinggi valid di sistem `Rp 58.000`, toleransi default `10%` → batas maksimal `Rp 63.800`). Input `Rp 60.000` diterima & menghitung ulang subtotal; input `Rp 65.000` ditolak dengan peringatan merah.
5. **Skenario 5 (Material Baru Belum Ada Riwayat PO):** `order untuk proyek merr cat tembok dulux 10 pail` → Fallback ke `Vendor Umum` & harga `master_material`.
