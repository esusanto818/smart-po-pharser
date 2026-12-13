# Fitur: Modul Issue Proyek — 1 Alur Natural Language (tanpa tombol "Cek Sisa Material")

## UI (`issue.html`, `js/issue.js`)
- Tombol "Cek Sisa Material" dihapus. Tinggal: **"Validasi Permintaan"** (primer) + **"Bersihkan"** (sekunder).
- Satu textarea menerima bahasa manusia; placeholder mencontohkan 4 pola kalimat.

## 4 Mode intent (deteksi deterministik di backend `process_issue.php` + mirroring di frontend)
| Mode | Pola | Perilaku |
|------|------|----------|
| `CEK_SISA` | mengandung cek/lihat/info/berapa + "sisa", TANPA kata kerja kirim/ambil/keluar | Tabel semua material proyek: Kode, Material, Total Alokasi, Sudah Keluar, Sisa Alokasi, Stok Fisik, Status TERSEDIA/HABIS. Tanpa BLOCKED, tanpa tombol konfirmasi. |
| `ISSUE_SEMUA_SISA` | "kirim semua sisa ..." | qty_keluar = min(sisa_alokasi, stok_fisik); pembatasan Hutang PO dicatat di advisor |
| `ISSUE_PERSENTASE` | "kirim ... XX% ..." | qty_keluar = min(ceil(sisa * persen/100), stok_fisik) |
| `ISSUE_SPESIFIK` | "proyek X ambil 10 sak semen ..." | seperti biasa, validasi sisa alokasi + stok fisik |

## Fallback lokal
Deteksi mode dilakukan sebelum AI (regex PHP), sehingga saat cloud AI offline pun 4 pola tetap dikenali.

## Uji E2E
1. Buat alokasi proyek Merr
2. "cek sisa material proyek merr" -> tabel baca saja
3. "kirim material proyek merr 50% untuk mandor A"
4. "kirim semua sisa material proyek merr penerima mandor A"
5. `php php/reset_data.php --yes` untuk bersihkan data uji