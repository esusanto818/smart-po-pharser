# Bug Fix: Label Tombol "Buka PO" & Tombol Aktif + Modal PO Prefill

## Perubahan

### 1. Label diubah total menjadi "Buka PO"
- `js/app.js`: badge status sekarang `STOK KURANG -> BUKA PO (Kurang X satuan)`
- `js/app.js`: tombol PO berlabel `Buka PO (Nama Material - X satuan)`
- `php/extract_po.php`: `status_stok = 'BUKA_PO'`, `label_status = 'STOK KURANG -> BUKA PO (Kurang ...)'`
- Tidak ada lagi teks "LEMPAR" di kode (diverifikasi via grep)

### 2. Tombol aktif dan bisa diklik
- `updateActionButtons()` di `js/app.js` sekarang selalu menyet:
  - `disabled = false`, `pointerEvents = 'auto'`, `cursor = 'pointer'` untuk tombol yang tampil
  - Tidak lagi tergantung pada field tanggal_kirim / vendor
- Event listener terpasang saat DOM ready (bukan saat render), plus event delegation untuk Edit/Batal alokasi

### 3. Modal Buat PO dengan prefill
- Klik "Buka PO" membuka modal `#poModal`
- Modal terisi: Nama Proyek, dan HANYA item dengan kekurangan (qty_po = qty_diminta - stok_free)
- Submit memanggil `RELEASE_PO` ke `php/release_po.php`

### 4. Tabel Riwayat Alokasi (per baris) + Edit & Batal
- `get_dashboard_data.php` mengembalikan alokasi per baris (id, sudah_issue, sisa_alokasi) + `project_list`
- `js/app.js` `renderAllocationTable()` + filter dropdown `#filterProyekAlokasi`
- Tombol Edit membuka modal edit qty; Batal memanggil `CANCEL_ALLOCATION`
- Backend `release_po.php` punya aksi `EDIT_ALLOCATION` & `CANCEL_ALLOCATION` dengan hard guardrail stok_free (HTTP 400 jika melebihi)

## File yang Diubah
- `php/extract_po.php` — fallback key qty, status BUKA_PO, label_status
- `php/release_po.php` — aksi ALLOCATE_STOCK (hanya item aman + guardrail), RELEASE_PO (qty_po saja), EDIT_ALLOCATION, CANCEL_ALLOCATION
- `php/get_dashboard_data.php` — alokasi per baris + project_list
- `index.html` — kolom aksi + filter + modal PO + modal edit
- `js/app.js` — semua logika di atas

## Uji E2E (input proyek Merr)
Input: "alokasi untuk proyek merr semen 40 kg 20 sak, besi beton polos20 btg, pasir 10 rit"
- Semen 20 & Besi 20 -> STOK AMAN -> tombol "Simpan Alokasi Item Aman" bisa diklik -> tersimpan (ALC-...)
- Pasir 10 vs stok_free 2 -> badge "STOK KURANG -> BUKA PO (Kurang 8 rit)" -> tombol "Buka PO (Pasir ... - 8 rit)" -> modal PO hanya berisi Pasir 8 rit
- Setelah uji: bersihkan data uji (hapus alokasi & PO proyek Merr)