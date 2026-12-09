/* ============================================================
   alloc_modal.js — Modul bersama Modal Detail Alokasi Material
   ------------------------------------------------------------
   Dipakai bersama oleh grn.html, index.html, dan issue.html.
   - Semua gaya (warna, tombol, layout) diatur di css/alloc-modal.css
     (TIDAK ada inline CSS di JS agar CSS terpisah dari JavaScript).
   - Modal dibuat sekali secara dinamis (id: allocDetailModal).
   - Event dblclick dipasang ke SEMUA tbody yang tabelnya memiliki
     kolom "Alokasi"; baris dengan kode "MAT-..." akan membuka modal.
   - Data diambil dari php/get_allocation_detail.php, ekspor CSV
     diarahkan ke php/export_stock_csv.php?kode_barang=...
   ============================================================ */
(function () {
  if (window.__allocModalInitialized) return;
  window.__allocModalInitialized = true;

  // ---------- Bangun struktur modal (tanpa style inline) ----------
  let modal = document.getElementById("allocDetailModal");
  if (!modal) {
    modal = document.createElement("div");
    modal.id = "allocDetailModal";
    modal.className = "alloc-modal";
    modal.innerHTML = `
      <div class="alloc-modal-dialog">
        <div class="alloc-modal-header">
          <div>
            <div id="allocModalTitle" class="alloc-modal-title">Detail Alokasi Material</div>
            <div id="allocModalSub" class="alloc-modal-sub">Memuat...</div>
          </div>
          <div class="alloc-modal-actions">
            <a id="allocExportBtn" class="alloc-btn-csv" href="php/export_stock_csv.php">⬇ CSV</a>
            <button type="button" id="allocModalCloseBtn" class="alloc-btn-close">Tutup ✕</button>
          </div>
        </div>
        <div id="allocModalBody" class="alloc-modal-body"></div>
      </div>`;
    document.body.appendChild(modal);
  }

  const titleEl = document.getElementById("allocModalTitle");
  const subEl = document.getElementById("allocModalSub");
  const bodyEl = document.getElementById("allocModalBody");
  const expBtn = document.getElementById("allocExportBtn");

  // ---------- Tutup modal ----------
  const closeModal = () => modal.classList.remove("open");
  modal.addEventListener("click", (e) => { if (e.target === modal) closeModal(); });
  const closeBtn = document.getElementById("allocModalCloseBtn");
  if (closeBtn) closeBtn.addEventListener("click", closeModal);
  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape" && modal.classList.contains("open")) closeModal();
  });

  // ---------- Escape helper agar konten dari server tetap aman ----------
  const esc = (s) => String(s == null ? "" : s)
    .replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;").replace(/'/g, "&#39;");

  // ---------- Buka modal detail alokasi untuk satu kode material ----------
  async function openAllocationDetail(kode) {
    if (expBtn) expBtn.href = `php/export_stock_csv.php?kode_barang=${encodeURIComponent(kode)}`;
    titleEl.textContent = `Detail Alokasi — ${kode}`;
    subEl.textContent = "Mengambil rincian dari server...";
    bodyEl.innerHTML = `<div class="alloc-loading">Memuat rincian alokasi...</div>`;
    modal.classList.add("open");
    try {
      const res = await fetch(`php/get_allocation_detail.php?kode_barang=${encodeURIComponent(kode)}`);
      const data = await res.json();
      if (data.status !== "success") throw new Error(data.message || "Gagal memuat data");
      const m = data.material;
      const satuan = esc(m.satuan || "");
      const fisik = parseFloat(m.stok_gudang || 0);
      const alloc = parseFloat(m.stok_allocated || 0);
      const free = fisik - alloc;

      titleEl.textContent = `${m.kode_barang} — ${m.nama_barang}`;
      subEl.textContent = m.spesifikasi ? `Spesifikasi: ${m.spesifikasi}` : `Satuan: ${m.satuan}`;

      // Tabel rincian alokasi per proyek
      const allocRowsHtml = (data.allocations && data.allocations.length > 0)
        ? data.allocations.map(a => `
            <tr>
              <td class="text-left alloc-cell-kode">${esc(a.no_alokasi)}</td>
              <td class="text-left alloc-cell-proyek">${esc(a.nama_proyek)}</td>
              <td class="num-right alloc-cell-qty">${parseFloat(a.qty).toFixed(2)} ${esc(a.satuan || m.satuan)}</td>
              <td class="text-left alloc-cell-date">${esc((a.created_at || "").slice(0, 16))}</td>
            </tr>`).join("")
        : `<tr><td colspan="4" class="text-center alloc-cell-empty">Belum ada alokasi proyek terkunci (100% Stok Free).</td></tr>`;

      // Referensi kuota RAB proyek
      const rabHtml = (data.rab && data.rab.length > 0)
        ? `<div class="alloc-rab-block">
             <div class="alloc-section-title">Referensi Kuota RAB Proyek</div>
             <div class="alloc-rab-list">${data.rab.map(r => `
               <div class="alloc-rab-item">
                 <span>Proyek <strong>${esc(r.nama_proyek)}</strong></span>
                 <span>Terpakai: <strong>${parseFloat(r.qty_terpakai).toFixed(2)}</strong> / Anggaran: <strong>${parseFloat(r.qty_anggaran).toFixed(2)} ${satuan}</strong></span>
               </div>`).join("")}
             </div>
           </div>`
        : "";

      bodyEl.innerHTML = `
        <div class="alloc-summary-grid">
          <div class="alloc-stat-card">
            <div class="alloc-stat-label">Stok Fisik Gudang</div>
            <div class="alloc-stat-value">${fisik.toFixed(2)} <span class="satuan">${satuan}</span></div>
          </div>
          <div class="alloc-stat-card">
            <div class="alloc-stat-label">Total Ter-Alokasi</div>
            <div class="alloc-stat-value is-alloc">${alloc.toFixed(2)} <span class="satuan">${satuan}</span></div>
          </div>
          <div class="alloc-stat-card">
            <div class="alloc-stat-label">Stok Free (Tersedia)</div>
            <div class="alloc-stat-value is-free">${free.toFixed(2)} <span class="satuan">${satuan}</span></div>
          </div>
        </div>
        <div class="alloc-section-title">Rincian Alokasi per Proyek</div>
        <div class="alloc-table-wrap">
          <table>
            <thead>
              <tr>
                <th class="text-left">No. Alokasi</th>
                <th class="text-left">Proyek</th>
                <th class="num-right">Qty Alokasi</th>
                <th class="text-left">Tanggal</th>
              </tr>
            </thead>
            <tbody>${allocRowsHtml}</tbody>
          </table>
        </div>
        ${rabHtml}`;
    } catch (err) {
      bodyEl.innerHTML = `<div class="alloc-error">Error: ${esc(err.message)}</div>`;
    }
  }

  // ---------- Pasang dblclick ke semua tabel "Master Material & Stok Gudang" ----------
  // Tabel dikenali dari header yang memuat kolom "Alokasi".
  function bindStockTable(tbody) {
    const table = tbody.closest("table");
    if (!table || !table.textContent.includes("Alokasi")) return;

    const markRows = () => {
      tbody.querySelectorAll("tr").forEach((tr) => {
        if (tr.children.length >= 4 && /^MAT-/i.test(tr.children[0].textContent.trim())) {
          tr.classList.add("alloc-row-clickable");
          tr.title = "Klik 2x untuk melihat detail alokasi proyek";
        }
      });
    };
    new MutationObserver(markRows).observe(tbody, { childList: true });
    markRows();

    tbody.addEventListener("dblclick", (e) => {
      const tr = e.target.closest("tr");
      if (!tr || tr.children.length < 4) return;
      const kode = tr.children[0].textContent.trim();
      if (/^MAT-/i.test(kode)) openAllocationDetail(kode);
    });
  }

  document.querySelectorAll("tbody").forEach(bindStockTable);

  // Ekspos agar halaman lain bisa membuka modal secara terprogram bila perlu
  window.AllocModal = { open: openAllocationDetail };
})();
