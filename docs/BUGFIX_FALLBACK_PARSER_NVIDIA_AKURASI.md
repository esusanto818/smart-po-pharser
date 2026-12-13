# Bug Fix: Akurasi Fallback Parser + NVIDIA NIM + Mode Alokasi

## 1. Fallback parser lebih akurat (`php/fallback_parser.php`)
- **Nama proyek**: regex berhenti saat bertemu kata kunci material (semen, besi, pasir, beton, batu, dll) atau angka, sehingga "proyek merr semen 40 kg 20 sak" -> **Merr** (bukan "Merr Semen 40 Kg 20 Sak")
- **Segmentasi per item**: input dipecah berdasarkan koma/baris/titik-koma menjadi segmen, mis. ["semen 40 kg 20 sak", "besi beton polos20 btg", "pasir 10 rit"]
- **Qty dari satuan transaksi di akhir segmen**: hanya angka yang diikuti satuan transaksi (sak, btg, batang, rit, m3, pcs, dus, lonjor, lembar, kgm, liter) yang diambil — angka spesifikasi di tengah (mis. "40 kg" pada semen 40kg) diabaikan. "semen 40 kg 20 sak" -> **20 sak**
- **Best match 1 material per segmen**: skor kemiripan keyword + spesifikasi, hanya material dengan skor tertinggi yang dipilih (tidak menduplikasi ke semua material yang mengandung kata "semen"/"besi"). Contoh: semen 40 kg -> hanya MAT-001; besi beton polos -> MAT-003; pasir -> MAT-006

## 2. Perbaikan pemanggilan NVIDIA NIM (`php/ai.providers.php`)
- Jika URL diakhiri `/v1` tanpa path lengkap, otomatis ditambah `/chat/completions` (hindari 404)
- Error detail (HTTP status + effective URL + body singkat) disimpan di `error_detail` dan ikut muncul di pesan exception / Raw JSON Output
- Setting baru `ai_ssl_verify` (default 1). Set `0` hanya di lokal Laragon/Windows jika CA bundle tidak ada -> `CURLOPT_SSL_VERIFYPEER=false`
- Model cepat NVIDIA didahulukan: `nvidia/nemotron-3.5-bolt-e4b`, lalu `meta/llama-3.3-70b-instruct` (di `sql/migration_ai_providers.sql`)

## 3. Mode Alokasi vs Pengiriman di frontend (`index.html` + `js/app.js`)
- Jika input mengandung kata "alokasi"/"booking"/"reservasi":
  - Label "Tanggal Kirim" -> **"Tanggal Alokasi"**
  - Label "Vendor" -> **"Jenis Transaksi"**, nilai = "Alokasi / Reservasi Stok Gudang"
- Tombol "Simpan Alokasi Item Aman" & "Buka PO" tetap berfungsi penuh dan tidak mengeksekusi pengeluaran barang

## Uji E2E
Input: "alokasi untuk proyek merr material semen 40 kg 20 sak, besi beton polos20 btg, pasir 10 rit"
Hasil yang diharapkan:
- Nama Proyek: **Merr**
- MAT-001 Semen Gresik PCC 40kg | 20 sak | STOK AMAN
- MAT-003 Besi Beton Polos 8mm | 20 batang | STOK AMAN
- MAT-006 Pasir Lumajang | 10 rit | STOK KURANG -> BUKA PO (Kurang 8 rit)
- Tidak ada duplikasi baris material