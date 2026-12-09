# Fix: Balasan Ganda (Double Reply) untuk Perintah "Stock" via WhatsApp — 2026-12-08

## Gejala (v1 → v2 → v3)
- **v1:** pesan `Stock` dibalas 2x dengan format BERBEDA — kartu rapi (`📦 *[ENTITY: SMART-PO] STOK GUDANG*`) dari fast-path, lalu tabel Markdown mentah (`Stok Semua Barang (master_material) | Kode | ...`) dari agen LLM via skill `erp-stock`.
- **v2 (setelah fix v1):** pesan `Stock` dibalas 2x dengan format kartu yang SAMA — event WhatsApp yang sama (`msg.key.id`) memicu handler dua kali.
- **v3 (tes 2026-12-08 08:43–08:47, mis. `Stock semen 40 kg`, `stock semen`):** MASIH dibalas 2x — balasan 1 dari `wa_bridge_hook.php` (kartu `STOK GUDANG`), balasan 2 dari agen Hermes (`📦 Stok Semen Tipe B40...`). Log bridge menunjukkan akar masalah sebenarnya: `[bridge] fast-hook fallback to agent: recentlySentIds.add is not a function` — **pengecualian di dalam blok `try` fast-hook**, sehingga `HANDLED` tidak pernah terbaca dan pesan SELALU jatuh ke agen.

## Root Cause v3 (terverifikasi, 2026-12-08 08:43–08:47)
Di `bridge.js` baris 859 (blok FAST-HOOK): `recentlySentIds.add(sent.key.id)` — padahal `createOutboundIdTracker()` (`outbound_ids.js`) hanya mengekspor `{ remember, has, size }`, **tidak ada `.add`**. Jadi setiap kali hook mengembalikan `HANDLED` dan bridge mengirim balasan, `recentlySentIds.add(...)` melempar `TypeError`, blok `catch` mencatat `fast-hook fallback to agent`, dan pesan diteruskan ke antrian agen (`messageQueue.push`) → agen membalas kedua. Inilah mengapa dedup v2 tidak menolong: eventnya memang berbeda (pesan baru), masalahnya ada di jalur `HANDLED` itu sendiri.

## Perbaikan v3 (2026-12-08)
- `bridge.js` baris 859: `recentlySentIds.add(...)` → **`recentlySentIds.remember(...)`** (API yang benar dari `createOutboundIdTracker`).
- Dedup v2 (`alreadyProcessedInbound(msg.key.id)`, TTL 60 dtk) tetap dipasang sebelum fast-hook.
- Gateway di-restart penuh: gateway baru **PID 283701**, bridge baru **PID 284260** (start 09:26:33), port 3000 LISTEN, log bersih: `🌉 listening on port 3000 (mode: allowlist)` → `✅ WhatsApp connected!`, tidak ada `fast-hook fallback` setelah restart.
- Backup: `backups/bridge.js.dedup2_20261208.bak`.

## Root Cause v2 (terverifikasi)
`scripts/whatsapp-bridge/bridge.js` tidak menduplikasi event masuk berdasarkan `msg.key.id`. Baileys dapat meng-emit ulang `messages.upsert` untuk message id yang sama, sehingga blok FAST-HOOK (pemanggilan `wa_bridge_hook.php`) dijalankan dua kali untuk satu pesan user → dua balasan `HANDLED` dengan kartu identik.

## Root Cause (terverifikasi)
1. **BUKAN dua instance gateway.** `ps aux` menunjukkan tepat 1 proses bridge
   (`bridge.js --port 3000`, PID 147649) dan 1 proses `hermes gateway run` (PID 147385, sesuai `~/.hermes/gateway.pid`). `processes.json` = `[]`.
2. **Fast-path tidak memblokir agen pada kondisi tertentu.** Di `scripts/whatsapp-bridge/bridge.js` (sekitar baris 811–833), pesan masuk memang dicek dulu ke `php/wa_bridge_hook.php`; jika outputnya diawali `HANDLED\n`, bridge langsung mengirim balasan lalu `continue` (pesan TIDAK masuk antrian agen). **Tetapi** jika skrip hook **gagal/err** (mis. PDOException), bridge mencatat `fast-hook fallback to agent` dan pesan diteruskan ke agen LLM — terbukti di `~/.hermes/whatsapp/bridge.log` (mis. error `column "approval_level" does not exist` pada 2026-12-07 13:21–14:26 untuk pesan `Stock`, `Cek stock`, `Stock semen`). Pada 2026-12-08 skema sudah benar (kolom `approval_level` tidak ada; hook memakai `role` + `is_active`) sehingga fast-path kini mengembalikan `HANDLED` dengan baik.
3. **Saat fallback terjadi, agen LLM juga memproses pesan yang sama** dan skill `erp-stock` memerintahkan penyajian **tabel Markdown** (`Kolom: Kode | Barang | ...`) — hasilnya balasan kedua yang mentah tersebut. Skill `rab-smartpo-ops` memang melarang tabel, tetapi aturan itu tidak terbaca sebagai aturan GLOBAL (SOUL.md tidak menyebut format; `erp-stock` justru memerintahkan tabel).

## Perbaikan yang diterapkan (2026-12-08)
1. **`~/.hermes/SOUL.md`** — ditambahkan aturan MUTLAK #0 (global, terbaca di setiap pesan):
   - DILARANG tabel Markdown (`|---|`) di WhatsApp; wajib daftar bernomor rapi.
   - Untuk `stock`/`stok`/`cek stok`/`cek gudang`/`info stok` (tanpa `#rab`): jalankan `php /home/myadmin/integrator/smart-po-pharser/php/wa_bridge.php status "<filter>"` dan kirim output VERBATIM; jika sudah di-handle fast-path (`HANDLED`), jangan kirim balasan kedua.
2. **`~/.hermes/skills/erp-stock/SKILL.md`** (v1 → v2) — diubah total: jalur utama adalah fast-path `wa_bridge.php status` (verbatim, tanpa tabel), psql manual hanya jadi fallback, dan output WAJIB daftar bernomor, tabel Markdown dilarang keras.
3. **`~/.hermes/skills/rab-smartpo-ops/SKILL.md`** — diperkuat: aturan "ONE REPLY ONLY" — jika fast-path sudah membalas (`HANDLED`), agen tidak boleh membalas lagi; jika agen menerima pesan stok (fallback), balas tepat satu kali dengan output verbatim `wa_bridge.php status`.

## Perbaikan v2 (dedup event WhatsApp) — 2026-12-08
**File:** `/home/myadmin/.npm-global/lib/node_modules/hermes-agent/runtime/hermes-agent/scripts/whatsapp-bridge/bridge.js`
1. Ditambahkan tracker inbound berbasis `msg.key.id` dengan **TTL 60 detik** dan batas 1024 entri (insertion-order, seperti pola `outbound_ids.js`):
   - `processedInboundIds` (Map id → expiry ms), `INBOUND_DEDUP_TTL_MS = 60_000`, fungsi `alreadyProcessedInbound(id)` (baris ±289–303).
2. Di dalam loop `messages.upsert`, SEBELUM blok FAST-HOOK (pemanggilan `wa_bridge_hook.php`), ditambahkan (baris ±835):
   `if (alreadyProcessedInbound(msg.key.id)) { emitDebugEvent({stage:'ignored', reason:'duplicate_event', ...}); continue; }`
   — sehingga event duplikat diabaikan untuk SEMUA pemrosesan (fast-hook maupun antrian agen).
3. **Restart penuh gateway (v2):** `hermes gateway stop` → semua proses lama mati (bridge PID 147649 & gateway PID 147385 hilang, port 3000 bebas) → `hermes gateway start` → bridge baru **PID 267257**, gateway **PID 266961**, port 3000 LISTEN, log startup normal.
4. **Restart penuh gateway (v3, setelah fix `.add` → `.remember`):** gateway baru **PID 283701**, bridge baru **PID 284260**, port 3000 LISTEN, log startup bersih tanpa `fast-hook fallback`.
5. Backup: `backups/bridge.js.dedup_20261208.bak`, `backups/bridge.js.dedup2_20261208.bak`, dan `backups/bridge.log.pre_dedup_20261208.bak`.

## Verifikasi
- `node --check bridge.js` → SYNTAX OK.
- Unit test logika dedup: `first:false, dup:true, other:false, empty:false` (event pertama lolos, event duplikat same-id diabaikan, id berbeda tetap diproses).
- `ps aux | grep bridge.js` → tepat **1** proses (PID 267257); `gateway.pid` = 266961; `ss -tlnp` → `127.0.0.1:3000` LISTEN oleh PID 267257.
- `php php/wa_bridge_hook.php 6281231788177 "Stock" ""` → `HANDLED` + 1 kartu stok (balasan tunggal di level hook).
- Varian `stock semen`, `stok` (role REQUESTER) → `HANDLED` juga; `#rab stok` dan pesan non-stock → `BYPASS` (diteruskan ke agen, normal).
- `php -l` lolos untuk `wa_bridge_hook.php`, `wa_bridge.php`, `wa_submit_sj.php`, `wa_approve.php`.
- Token output `wa_submit_sj.php` (`OK_SUBMITTED`, `DITOLAK`, `DUPLIKAT`, `DUPLIKAT_DRAF`, `TIDAK_COCOK`, `WARNING`, `DRAF-XXXX`) tidak diubah.

## Catatan operasional
- Dedup hanya berlaku 60 detik per `msg.key.id` — pesan baru (id baru) selalu diproses normal; pesan yang sama di-emit ulang Baileys dalam 60 dtk diabaikan (`reason: 'duplicate_event'` di debug log).
- Jika hook kembali error (mis. DB tidak bisa diakses), bridge akan fallback ke agen — dengan SOUL.md baru, agen tetap hanya mengirim 1 balasan kartu bernomor (bukan tabel).
- Pastikan hanya 1 bridge yang berjalan: cek `ps aux | grep bridge.js` harus menunjukkan tepat 1 proses.
