# KATALOG MODUL - SMART PO PARSER

**Project:** Smart PO Parser (AI Integrator untuk Gudang dan Keuangan)  
**Version:** 2026.12  
**Database:** `ai_integrator_test` (isolasi project)  
**Generated:** 2026-12-09

---

## Ringkasan Tabel (Summary Table)

| Modul | Stack | Deskripsi | Dependensi Utama | Keterikatan | Extract Ease (1-5) |
|-------|-------|-----------|------------------|-------------|-------------------|
| shared-sidebar | HTML/CSS/JS | Navigasi sidebar kiri dengan badge real-time | sidebar.css, sidebar.js, get_sidebar_badges.php | TINGGI | 3 |
| shared-theme-toggle | HTML/CSS/JS | Toggle tema Dark/Light dengan persistance | theme.js, theme.css | TINGGI | 4 |
| shared-ai-client | PHP | Multi-model AI client dengan fallback & logging | db.php, ai_settings | TINGGI | 2 |
| shared-auth | PHP/JS | Sistem otentikasi berbasis WhatsApp | wa_users table, wa_bridge.php | MEDIUM | 3 |
| smart-po-stock | HTML/CSS/JS/PHP | Input permintaan material & ekstraksi AI | extract_po.php, release_po.php, ai.client.php | SANGAT TINGGI | 2 |
| grn-process | HTML/CSS/JS/PHP | Goods Receipt dengan 3-way matching AI | process_grn.php, wa_bridge.php | SANGAT TINGGI | 2 |
| warehouse-whr | HTML/CSS/JS/PHP | Putaway, Transfer, Master Gudang | warehouse.api.php | TINGGI | 3 |
| issue-process | HTML/CSS/JS/PHP | Pengeluaran barang proyek dengan validasi | process_issue.php, stock_allocations | SANGAT TINGGI | 2 |
| finance-module | HTML/CSS/JS/PHP | Pembayaran PO dengan workflow WA | finance.api.php, wa_approve.php | SANGAT TINGGI | 2 |
| settings-module | HTML/CSS/JS/PHP | Konfigurasi AI & pengaturan WA | setting.api.php, wa_approval_setting.php | SANGAT TINGGI | 3 |

---

## Detail Modul

### 1. Shared Components

#### shared-sidebar
**Deskripsi:** Navigasi sidebar kiri yang digunakan oleh semua halaman dengan badge indikator real-time.

**File Frontend:**
- `css/sidebar.css` - Styling sidebar (fixed kiri, brand, menu, badge, footer tema, mode mobile)
- `js/sidebar.js` - Logika menu aktif, badge real-time (refresh 30 detik), toggle mobile

**File Backend:**
- `php/get_sidebar_badges.php` - Endpoint JSON badge indikator

**Database Tables:** Tidak ada (read-only)

**API Endpoints:**
- GET `php/get_sidebar_badges.php?action=badges` → `{"status":"success","badges":{"index":X,"grn":Y,"issue":Z,"finance":W,"setting":V}}`

**Badge Sources:**
| Menu | Sumber Badge |
|------|--------------|
| Smart PO & Stock | `COUNT(master_material)` where stok_free <= 0 |
| GRN | `COUNT(purchase_orders)` where status = 'RELEASED' |
| Issue Proyek | `COUNT(purchase_orders)` where status = 'PARTIAL' |
| Finance | `COUNT(purchase_orders)` where remaining_invoice > 0 |
| Pengaturan | `COUNT(wa_pending_approvals)` where status LIKE 'PENDING%' |

**CSS Tokens:** `--bg-surface`, `--text-primary`, `--accent-primary`, `.nav-badge`, `.nav-tooltip`

**Menu Entry:** Present pada semua halaman (1. Smart PO & Stock, 2. Penerimaan, 3. Warehouse, 4. Finance, 5. Pengaturan)

**Dependencies:** Semua modul utama

**Coupling:** TINGGI (used by all modules)

---

#### shared-theme-toggle
**Deskripsi:** Toggle tema Dark/Light dengan persistance di localStorage.

**File Frontend:**
- `css/theme.css` - Styling tema light (`html[data-theme="light"]`)
- `js/theme.js` - Logika baca/tulis localStorage (`smartpo-theme`), apply `data-theme` pada `<html>`

**File Backend:** Tidak ada

**Database Tables:** Tidak ada

**API Endpoints:** Tidak ada

**Config:** localStorage key `smartpo-theme`, default: `dark`

**CSS Tokens:** `--bg-page`, `--text-primary`, `.theme-toggle`

**Menu Entry:** Built into sidebar footer

**Dependencies:** `css/responsive-theme.css`

**Coupling:** TINGGI (used by all modules)

---

#### shared-ai-client
**Deskripsi:** Multi-model AI client dengan chain-of-responsibility fallback, token logging, dan support untuk multiple models.

**File Backend:**
- `php/ai.client.php` - AI client utama dengan fallback mechanism
- `php/config.php` - Konfigurasi API keys & database

**Database Tables:**
- `ai_settings` - Konfigurasi model, API URL, API key
- `ai_usage_logs` - Pencatatan penggunaan token
- `ai_error_logs` - Error logging
- `ai_masking_rules` - Data privacy rules

**AI Models:**
- Primary: `openai/gpt-oss-120b` (Groq)
- Fallback: `llama-3.1-8b-instant`
- Vision: `qwen/qwen3.8-27b` (GRN OCR)
- Issue: `nvidia/nemotron-3.5-bolt-e4b`, `nvidia/nemotron-3.5-super-vl-120b-a12b`

**Prompts:**
- Extract PO: `php/extract_po.php` lines 181-334 (2 agen: ekstraksi entitas + advisor)
- GRN OCR: `php/process_grn.php` lines 199-205
- Issue audit: `php/process_issue.php` lines 203-205

**Config/API Keys:** `ai_api_url`, `ai_api_key`, `ai_model_primary`, `ai_model_fallback` di tabel `ai_settings`

**Coupling:** SANGAT TINGGI (dependency semua modul AI)

---

#### shared-auth
**Deskripsi:** Sistem otentikasi berbasis WhatsApp untuk approval workflow.

**File Backend:**
- `php/wa_approve.php` - CLI entry point untuk persetujuan
- `php/wa_submit_sj.php` - CLI entry point untuk submission GRN
- `php/wa_bridge.php` - Bridge CLI untuk status/check
- `php/wa_bridge_hook.php` - Hook untuk fast-path & OCR processing

**Database Tables:**
- `wa_users` - Pengguna WhatsApp (phone_number, full_name, role, is_active)
- `wa_approval_rules` - Matriks approval (request_type, approval_levels, level1_role, level2_role, min_amount_for_l2)
- `wa_pending_approvals` - Queue approval (draft_code, status, payload_json, required_levels, current_level)

**API Endpoints:** Nilai bersama (internal)

**Menu Entry:** Terintegrasi dalam modul setting

**Coupling:** MEDIUM (tergantung finance & grn)

---

### 2. Main Modules

#### smart-po-stock
**Deskripsi:** Modul utama Smart PO & Stock Checker untuk input permintaan material, pengecekan stok, dan pembuatan Purchase Order.

**File Frontend:**
- `index.html` - Halaman utama dengan form input
- `js/app.js` - Logika ekstraksi PO & dashboard
- `js/alloc_modal.js` - Modal detail alokasi (shared)
- `js/sidebar.js` - Navigasi sidebar

**File Backend:**
- `php/extract_po.php` - Ekstraksi entitas via AI (POST)
- `php/release_po.php` - Pembuatan PO (POST)
- `php/get_dashboard_data.php` - Data dashboard (GET)
- `php/export_stock_csv.php` - Export CSV stok (GET)
- `php/get_allocation_detail.php` - Detail alokasi (GET)

**Database Tables:**
- `master_material` - Katalog material (kode_barang, nama_barang, satuan, stok_gudang, harga_satuan)
- `purchase_orders` - PO header (no_po, nama_proyek, nama_vendor, status, total_nilai)
- `purchase_order_items` - Item PO (kode_barang, qty, harga_satuan, subtotal)
- `stock_allocations` - Alokasi stok (no_alokasi, nama_proyek, kode_barang, qty, satuan)
- `rab_proyek` - Anggaran biaya proyek

**AI Model & Prompts:**
- Agen 1 (Ekstraktor): Multi-agent entity extraction dengan inventory matching
- Agen 2 (Advisor): Evaluasi risiko stok fisik

**CSS Tokens:** `.advisor-box.AMAN`, `.advisor-box.PERINGATAN`, `.advisor-box.KRITIS`

**Menu Entry:** 1. Smart PO & Stock

**Dependencies:** shared-sidebar, shared-theme-toggle, shared-ai-client, shared-auth, shared-ai-client

**Coupling:** SANGAT TINGGI

---

#### grn-process
**Deskripsi:** Goods Receipt & 3-Way Matching dengan dukungan AI untuk OCR Surat Jalan.

**File Frontend:**
- `grn.html` - Halaman GRN dengan form audit
- `js/grn.js` - Logika frontend GRN

**File Backend:**
- `php/process_grn.php` - Endpoint utama GRN (GET/POST)

**Database Tables:**
- `purchase_orders` - PO header
- `purchase_order_items` - Item PO
- `goods_receipts` - GRN records (no_grn, po_id, no_surat_jalan, status_match, bukti_foto)
- `goods_receipt_items` - Item GRN (grn_id, kode_barang, qty_po, qty_diterima, selisih)
- `master_material` - Master material reference

**AI Model:**
- Vision: `qwen/qwen3.8-27b` (OCR/Vision model)

**Prompt (process_grn.php lines 199-205):**
```
Anda adalah sistem OCR dokumen logistik gudang. Ekstrak data dari Surat Jalan ini.
ATURAN KETAT:
1. Baca angka kuantitas fisik (qty) dan nomor surat jalan.
2. Nama perusahaan di kop surat = Vendor, BUKAN Supir.
3. Supplier biasanya tidak mencantumkan kode material; isi kode_barang=null jika tidak ada.
4. Kembalikan HANYA format JSON valid: {"no_surat_jalan": "string", "no_po": "string", "items": [...]}
```

**CLI Protected Entry Points:** `php/wa_submit_sj.php`, `php/wa_approve.php`

**Status Keywords (Hermes parsing):** `OK_SUBMITTED`, `DITOLAK`, `DUPLIKAT`, `DUPLIKAT_DRAF`, `TIDAK_COCOK`, `WARNING`, `DRAF-XXXX`

**Menu Entry:** 2. Penerimaan (GRN)

**Dependencies:** shared-sidebar, shared-theme-toggle, shared-ai-client, shared-auth

**Coupling:** SANGAT TINGGI

---

#### warehouse-whr
**Deskripsi:** Modul Warehouse Putaway (WHR) dan Transfer Gudang.

**File Frontend:**
- `warehouse.html` - Halaman warehouse dengan 4 sub-tab
- `js/warehouse.js` - Logika frontend warehouse

**File Backend:**
- `php/warehouse.api.php` - API utama warehouse

**Database Tables:**
- `master_warehouses` - Master gudang (kode_gudang, nama_gudang, lokasi, pic_gudang, is_active)
- `goods_receipts` - GRN dengan putaway_status
- `goods_receipt_items` - Item GRN
- `warehouse_receipts` - Putaway dokumen (no_wh_receive, grn_id, warehouse_id)
- `warehouse_receipt_items` - Item putaway
- `warehouse_stocks` - Stock per gudang (stok_fisik, stok_allocated)
- `warehouse_transfers` - Transfer gudang (no_transfer, from_warehouse_id, to_warehouse_id)
- `warehouse_transfer_items` - Item transfer

**API Endpoints:**
- GET `?action=list` → warehouses, pending_grn, whr_history, stocks, transfer_history, mutasi_history
- POST `?action=putaway` → Create WHR & update stok
- POST `?action=transfer` → Transfer antar gudang (atomik)
- POST `?action=save_warehouse` → Add/edit master gudang
- POST `?action=toggle_warehouse` → Activate/deactivate gudang

**Badge Source:** `pending_putaway` = COUNT goods_receipts where putaway_status='PENDING_WH'

**Menu Entry:** 3. Warehouse (WHR)
- Sub-menu: Stok & Riwayat, Putaway, Master Gudang, Transfer, Issue Proyek

**Dependencies:** shared-sidebar, shared-theme-toggle

**Coupling:** TINGGI

---

#### issue-process
**Deskripsi:** Pengeluaran barang proyek dengan validasi terhadap alokasi stok.

**File Frontend:**
- `issue.html` - Halaman issue proyek
- `js/issue.js` - Logika frontend issue

**File Backend:**
- `php/process_issue.php` - Endpoint processing issue

**Database Tables:**
- `stock_allocations` - Alokasi stok proyek (kode_barang, nama_proyek, qty)
- `material_issues` - Dokumen issue (no_issue, nama_proyek, penerima_lapangan, tanggal_keluar)
- `material_issue_items` - Item issue (issue_id, kode_barang, qty_keluar)
- `master_material` - Master material (stok_gudang, stok_allocated)

**API Endpoints:**
- GET (load dashboard)
- POST `?action=audit` - AI audit pengeluaran
- POST `?action=confirm` - Konfirmasi & transaksi

**AI Model:** `nvidia/nemotron-3.5-bolt-e4b`, `nvidia/nemotron-3.5-super-vl-120b-a12b`

**Prompt (process_issue.php lines 203-205):**
```
Hari ini {today}. Data: {inventory_json}
Ekstrak teks berikut ke JSON: {"nama_proyek":"","penerima_lapangan":"","tanggal_keluar":"YYYY-MM-DD","items":[...]}
ATURAN:
1. Output HANYA JSON tanpa markdown.
2. Jika input menyebut "kirim sisa", set "ambil_semua_sisa": true dan gunakan sisa_alokasi.
```

**Menu Entry:** 3. Warehouse (WHR) → Sub-menu: Issue Proyek

**Dependencies:** shared-sidebar, shared-theme-toggle, shared-ai-client, shared-auth

**Coupling:** SANGAT TINGGI

---

#### finance-module
**Deskripsi:** Pembayaran Purchase Order dengan workflow persetujuan WhatsApp.

**File Frontend:**
- `finance.html` - Halaman finance
- `js/finance.js` - Logika frontend finance

**File Backend:**
- `php/finance.api.php` - API finance

**Database Tables:**
- `finance_payments` - Pembayaran (no_bayar, po_id, jumlah, metode, tanggal_bayar, bukti_foto)
- `purchase_orders` - PO reference
- `goods_receipts` - GRN reference
- `wa_pending_approvals` - Approval queue
- `wa_users` - Approver list

**API Endpoints:**
- GET `?action=load` → summary, po_open, history
- POST `?action=confirm` → Catat pembayaran & buat draf approval WA

**Workflow:**
1. User klik "Bayar" di tabel PO
2. Backend catat pembayaran di `finance_payments`
3. Buat draf di `wa_pending_approvals` dengan request_type='FINANCE'
4. Kirim notifikasi WA ke approver sesuai `wa_approval_rules`
5. Approver balas SETUJU|TOLAK + kode draf
6. `php/wa_approve.php` memproses persetujuan

**Menu Entry:** 4. Finance

**Dependencies:** shared-sidebar, shared-theme-toggle, shared-auth

**Coupling:** SANGAT TINGGI

---

#### settings-module
**Deskripsi:** Pengaturan AI provider, privacy masking rules, dan manajemen pengguna WA.

**File Frontend:**
- `setting.html` - Halaman settings dengan 4 tab utama
- `js/setting.js` - Logika frontend settings

**File Backend:**
- `php/setting.api.php` - API settings utama
- `php/wa_approval_setting.php` - API manajemen WA users & rules

**Database Tables:**
- `ai_settings` - Konfigurasi AI (api_url, api_key, model_primary, model_fallback)
- `ai_masking_rules` - Data privacy rules
- `ai_usage_logs` - Token usage tracking
- `ai_error_logs` - Error logging
- `wa_users` - WhatsApp users & roles
- `wa_approval_rules` - Approval workflow rules
- `wa_pending_approvals` - Pending approvals queue

**API Endpoints:**
- `setting.api.php?action=load|save_settings|add_mask`
- `wa_approval_setting.php?action=load_users|save_user|delete_user|load_rules|save_rule`

**Tab Utama:**
1. AI Provider Settings
2. Privacy Mask Rules
3. WA Users Management
4. Approval Rules Matrix

**Menu Entry:** 5. Pengaturan

**Dependencies:** shared-sidebar, shared-theme-toggle, shared-ai-client

**Coupling:** SANGAT TINGGI

---

## 3. Cross-Module Dependencies & Coupling Analysis

### Dependency Graph (High Coupling)

```
smart-po-stock ─────────────────────────────┐
    │                                         │
    ├──> shared-sidebar                       │
    ├──> shared-theme-toggle                  │
    ├──> shared-ai-client ──────────────────┐  │
    │                                         │  │
grn-process ──────────────────────────────────┘  │
    │                                             │
    ├──> shared-sidebar                          │
    ├──> shared-theme-toggle                       │
    ├──> shared-ai-client ──────────────────────┐  │
    │                                             │  │
warehouse-whr ───────────────────────────────────┘  │
    │                                               │
    ├──> shared-sidebar                              │
    ├──> shared-theme-toggle                           │
    │                                                 │
issue-process ──────────────────────────────────────┐ │
    │                                                 │ │
    ├──> shared-sidebar                               │ │
    ├──> shared-theme-toggle                          │ │
    ├──> shared-ai-client ──────────────────────────┘ │
    │                                                   │
finance-module ───────────────────────────────────────┘
    │
    ├──> shared-sidebar
    ├──> shared-theme-toggle
    └──> shared-auth

settings-module
    │
    ├──> shared-sidebar
    ├──> shared-theme-toggle
    └──> shared-ai-client
```

### Data Flow Chain

```
Smart PO → GRN → Putaway → Stock
   │                            │
   ├──> Issue Proyek <─────────┘
   │
   └──> Finance (Payment)
```

### Hard-to-Extract Modules

1. **smart-po-stock** - Sangat terikat pada shared-ai-client, extract membutuhkan migrasi prompt AI
2. **grn-process** - Tergantung AI client & WhatsApp bridge, Hermes token harus dijaga
3. **issue-process** - Sama seperti smart-po-stock
4. **finance-module** - Terintegrasi dengan WA approval workflow

### Overlap with rab-project

Berdasarkan analisis, modul berikut memiliki potensi overlap dengan rab-project:
- `master_warehouses` - Sama dengan master gudang di rab-project
- `warehouse_stocks` - Stock card mirip dengan inventory tracking rab-project
- `stock_allocations` - Alokasi proyek mirip dengan budget allocation rab-project

---

## 4. Recommendations for Extract & Refactor

### Order of Extraction (Easiest to Hardest)

1. **shared-theme-toggle** - Terpisah paling mudah, hanya CSS + JS statis
2. **shared-sidebar** - Membutuhkan API endpoint badge, tapi bisa dipisah
3. **settings-module** - Self-contained, hanya perlu API eksternal untuk WA users
4. **warehouse-whr** - Bisa diekstrak jika master_warehouses dipisah
5. **finance-module** - Tergantung WA approval workflow
6. **smart-po-stock** - Paling sulit, sangat terikat AI client & database master_material
7. **grn-process** - Tergantung AI vision & WhatsApp bridge
8. **issue-process** - Mirip smart-po-stock, tergantung stock_allocations

### Prerequisites Before Extract

1. **Database Isolation:** Semua tabel harus ada di `ai_integrator_test`, tidak boleh mengakses proyekGMN
2. **WhatsApp Token:** Hermes WA integration harus dipertahankan untuk `wa_submit_sj.php` & `wa_approve.php`
3. **AI Provider:** Pastikan API key & model tersedia di environment target
4. **Migration:** Buat skema tabel standar untuk master_material, stock_allocations, purchase_orders

### Candidate for Merge with rab-project

- `master_warehouses` ↔ Master Gudang rab-project
- `warehouse_stocks` ↔ Stock Card rab-project
- `stock_allocations` ↔ Budget Allocation rab-project

---

## 5. File Manifest Location

Setiap manifest modul tersimpan di: `docs/modules/<nama>.module.json`

Contoh: `docs/modules/smart-po-stock.module.json`

---

## Ringkasan Akhir

- **Total Modul:** 10 (4 shared + 6 utama)
- **5 Modul Paling Mudah Di-Extract:**
  1. shared-theme-toggle (CSS/JS statis)
  2. shared-sidebar (dengan API terpisah)
  3. settings-module (self-contained)
  4. warehouse-whr (tergantung master gudang)
  5. finance-module (tergantung WA, tapi bisa diekstrak dengan mock)

- **5 Modul Paling Sulit Di-Extract:**
  1. smart-po-stock (terikat AI client & database master material)
  2. grn-process (tergantung AI vision & Hermes tokens)
  3. issue-process (mirip smart-po-stock)
  4. shared-ai-client (inti dari semua AI functionality)
  5. shared-auth (inti WhatsApp integration)