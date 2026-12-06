# Rekap Sesi Pengembangan: `smart-po-pharser` & Hermes WhatsApp Gateway

**Tanggal:** Minggu, 6 Desember 2026 (WIB)  
**Direktori Proyek:** `/home/myadmin/integrator/smart-po-pharser`  
**Database:** PostgreSQL (`ai_integrator_test`)  
**Status Akhir:** Siap Produksi (Zero-Latency Multi-Model SJ + Multilevel Approval + Detail Alokasi UI & Ekspor CSV)

## 1. Perubahan Utama
1. **NVIDIA NIM & Efisiensi Sesi:** Migrasi model ke `nvidia/nemotron-3.5-super-vl-120b-a12b` (`https://nvidia.com`), `max_turns: 25`, auto-reset idle 30 menit, dan `tool_progress: "off"`.
2. **Zero-Latency Bridge Hook (`php/wa_bridge_hook.php` & `bridge.js`):**
   * Foto Surat Jalan multi-model vendor & multi-item diproses dalam ~2–4 detik dan digabung menjadi 1 draf (`DRAF-XXXX`).
   * Balasan approval `1`, `2`, atau `LIST` dari SPV (`6281231788177`) diproses < 0.5 detik lewat `php/wa_approve.php`.
3. **Akurasi Alokasi, Klik 2x Detail Alokasi & Ekspor CSV:**
   * Perbaikan `php/wa_approve.php` agar approval GRN hanya menambah `stok_gudang` (tidak menggandakan `stok_allocated`).
   * Modul global `js/alloc_modal.js` + `php/get_allocation_detail.php` + `php/export_stock_csv.php` terpasang di `grn.html`, `index.html`, dan `issue.html`.
