document.addEventListener("DOMContentLoaded", () => {
    const rawIssueText = document.getElementById("rawIssueText");
    const btnAuditIssue = document.getElementById("btnAuditIssue");
    const btnClearIssue = document.getElementById("btnClearIssue");
    const btnConfirmIssue = document.getElementById("btnConfirmIssue");
    const issueStatusBox = document.getElementById("issueStatusBox");

    const outIssueProyek = document.getElementById("outIssueProyek");
    const outIssuePenerima = document.getElementById("outIssuePenerima");
    const outIssueTanggal = document.getElementById("outIssueTanggal");
    const issueItemsBody = document.getElementById("issueItemsBody");
    const issueAdvisorBox = document.getElementById("issueAdvisorBox");
    const issueBadge = document.getElementById("issueBadge");
    const issueAdvisorText = document.getElementById("issueAdvisorText");

    const monitorIssueHistoryBody = document.getElementById("monitorIssueHistoryBody");
    const monitorIssueStockBody = document.getElementById("monitorIssueStockBody");
    const sisaProyekBody = document.getElementById("sisaProyekBody");
    const btnRefreshIssueMonitor = document.getElementById("btnRefreshIssueMonitor");

    let currentIssuePayload = null;
    let projAllocData = [];       // Alokasi per proyek dari stock_allocations
    let issueHistoryPerProj = {}; // History sudah keluar per "proyek|kode"

    function showStatus(msg, type = "info") {
        issueStatusBox.textContent = msg;
        issueStatusBox.className = "status-box " + type;
    }

    function escapeHtml(text) {
        const div = document.createElement("div");
        div.textContent = String(text ?? "");
        return div.innerHTML;
    }

    function fmtNum(n) {
        const v = parseFloat(n ?? 0);
        return Number.isInteger(v) ? String(v) : v.toFixed(2);
    }

    // ============================================================
    // RUMUS PEMBULATAN DETERMINISTIK (dikunci oleh kode, bukan LLM)
    // qty_keluar = min(ceil(sisa_alokasi * (persentase/100)), sisa_alokasi)
    // ============================================================
    function calcQtyKeluar(sisaAlokasi, persentase, qtyDiminta) {
        const sisa = parseFloat(sisaAlokasi) || 0;
        if (sisa <= 0) return 0;

        let qty;
        if (persentase != null && persentase !== "" && !isNaN(parseFloat(persentase))) {
            // Bersihkan nilai persentase dari kemungkinan string "50%"
            const pct = parseFloat(String(persentase).replace("%", ""));
            qty = Math.min(Math.ceil(sisa * (pct / 100)), sisa);
        } else if (qtyDiminta != null && qtyDiminta !== "" && !isNaN(parseFloat(qtyDiminta))) {
            qty = parseFloat(qtyDiminta);
        } else {
            qty = 0;
        }
        // Batas maksimal: tidak boleh melebihi sisa alokasi
        qty = Math.min(qty, sisa);
        return Math.max(0, qty);
    }

    // ============================================================
    // Key helper: samakan normalisasi dengan backend
    // backend key = LOWER(TRIM(nama_proyek)) + "|" + UPPER(TRIM(kode))
    // ============================================================
    function projKey(namaProyek) {
        return (namaProyek || "").toLowerCase().trim();
    }
    function kodeKey(kodeBarang) {
        return (kodeBarang || "").toUpperCase().trim();
    }

    // ============================================================
    // Hitung Total Alokasi, Sudah Keluar, dan Sisa Alokasi
    // untuk kombinasi (nama_proyek, kode_barang) — exact match pada
    // nama proyek yang dinormalisasi (TIDAK LIKE, tidak tercampur
    // antara "Gedung A" dan "Gudang A-Sidoarjo").
    // ============================================================
    function getAllocationInfo(namaProyek, kodeBarang, itemsData = []) {
        const pKey = projKey(namaProyek);
        const kKey = kodeKey(kodeBarang);
        let totalAlokasi = 0;

        for (const item of projAllocData) {
            if (kodeKey(item.kode_barang) === kKey) {
                for (const proj of (item.projects || [])) {
                    if (projKey(proj && proj.nama_proyek) === pKey) {
                        totalAlokasi += parseFloat(proj.qty) || 0;
                    }
                }
            }
        }

        // sudah_keluar: key dari backend sudah "proyek_norm|KODE_NORM"
        const histKey = pKey + "|" + kKey;
        const sudahKeluar = parseFloat(issueHistoryPerProj[histKey]) || 0;

        const sisaAlokasi = Math.max(0, totalAlokasi - sudahKeluar);

        // Jika backend sudah mengirim sisa_alokasi (mis. hasil auto-fill kirim sisa), pakai itu
        const updatedItem = (itemsData || []).find(it => kodeKey(it.kode_barang) === kKey);
        if (updatedItem && updatedItem.sisa_alokasi !== undefined) {
            return {
                total_alokasi: parseFloat(updatedItem.total_alokasi) || totalAlokasi,
                sudah_keluar: parseFloat(updatedItem.sudah_keluar) || sudahKeluar,
                sisa_alokasi: parseFloat(updatedItem.sisa_alokasi) || 0,
                satuan: getSatuan(kodeBarang)
            };
        }

        return {
            total_alokasi: totalAlokasi,
            sudah_keluar: sudahKeluar,
            sisa_alokasi: sisaAlokasi,
            satuan: getSatuan(kodeBarang)
        };
    }

    function getSatuan(kodeBarang) {
        for (const item of projAllocData) {
            if ((item.kode_barang || "").toUpperCase() === (kodeBarang || "").toUpperCase()) {
                return item.satuan || "";
            }
        }
        return "";
    }

    // Cari nama material dari data stok lokal (case-insensitive), fallback ke nama dari AI
    function getNamaBarang(kodeBarang, fallback) {
        const kode = (kodeBarang || "").toUpperCase();
        for (const item of projAllocData) {
            if ((item.kode_barang || "").toUpperCase() === kode) {
                return item.nama_barang || fallback || kode;
            }
        }
        // fallback dari inventory monitor jika ada
        const inv = document.querySelectorAll("#monitorIssueStockBody tr");
        for (const row of inv) {
            const k = (row.cells[0]?.textContent || "").trim().toUpperCase();
            if (k === kode) return row.cells[1]?.textContent.trim() || fallback || kode;
        }
        return fallback || kode;
    }

    async function loadIssueDashboard() {
        try {
            const res = await fetch("php/process_issue.php");
            const data = await res.json();
            if (data.status !== "success") return;

            // Simpan data alokasi per proyek dan history
            projAllocData = data.proj_alloc || [];
            issueHistoryPerProj = data.issue_history_per_proj || {};

            monitorIssueHistoryBody.innerHTML = (data.issue_history || []).map(h => `
                <tr>
                    <td class="text-left" style="padding:8px;"><strong>${escapeHtml(h.no_issue)}</strong><br><small style="color:#64748b;">${escapeHtml(h.tanggal_keluar)}</small></td>
                    <td class="text-left" style="padding:8px;"><div>${escapeHtml(h.nama_proyek)}</div><small style="color:#64748b;">Penerima: ${escapeHtml(h.penerima_lapangan || "-")}</small></td>
                    <td class="text-left" style="padding:8px;">${escapeHtml(h.daftar_item)}</td>
                </tr>
            `).join("") || "<tr><td colspan=\"3\" class=\"text-center\" style=\"padding:12px;\">Belum ada pengeluaran barang</td></tr>";

            monitorIssueStockBody.innerHTML = (data.inventory || []).map(it => `
                <tr>
                    <td class="text-left" style="padding:8px;"><strong>${escapeHtml(it.kode_barang)}</strong></td>
                    <td class="text-left" style="padding:8px;">${escapeHtml(it.nama_barang)}</td>
                    <td class="num-right" style="padding:8px; font-weight:bold;">${it.stok_gudang} ${escapeHtml(it.satuan)}</td>
                    <td class="num-right" style="padding:8px; color:#d97706; font-weight:bold;">${it.stok_allocated}</td>
                    <td class="num-right" style="padding:8px; color:#16a34a; font-weight:bold;">${it.stok_free}</td>
                </tr>
            `).join("");

            // Tabel 3: Sisa Material Proyek Belum Di-Issue (per proyek x material)
            if (sisaProyekBody) {
                const rows = [];
                for (const item of projAllocData) {
                    const kode = item.kode_barang || "";
                    const satuan = item.satuan || "";
                    const nama = item.nama_barang || getNamaBarang(kode, "");
                    for (const proj of (item.projects || [])) {
                        const namaProyek = (proj && proj.nama_proyek) || "";
                        const total = parseFloat(proj.qty) || 0;
                        if (total <= 0) continue;
                        const histKey = Object.keys(issueHistoryPerProj).find(k => {
                            const i = k.lastIndexOf("|");
                            return (k.slice(0, i) || "").toLowerCase().trim() === namaProyek.toLowerCase().trim()
                                && (k.slice(i + 1) || "").toUpperCase() === kode.toUpperCase();
                        });
                        const sudah = histKey ? (parseFloat(issueHistoryPerProj[histKey]) || 0) : 0;
                        const sisa = Math.max(0, total - sudah);
                        if (sisa <= 0 && sudah <= 0) continue;
                        rows.push({ namaProyek, kode, nama, total, sudah, sisa, satuan });
                    }
                }
                sisaProyekBody.innerHTML = rows.map(r => `
                    <tr>
                        <td class="text-left" style="padding:8px;">${escapeHtml(r.namaProyek)}</td>
                        <td class="text-left" style="padding:8px;"><strong>${escapeHtml(r.kode)}</strong></td>
                        <td class="text-left" style="padding:8px;">${escapeHtml(r.nama)}</td>
                        <td class="num-right" style="padding:8px;">${fmtNum(r.total)} ${escapeHtml(r.satuan)}</td>
                        <td class="num-right" style="padding:8px; color:#d97706;">${fmtNum(r.sudah)} ${escapeHtml(r.satuan)}</td>
                        <td class="num-right" style="padding:8px; font-weight:bold; color:${r.sisa > 0 ? '#16a34a' : '#dc2626'};">${fmtNum(r.sisa)} ${escapeHtml(r.satuan)}</td>
                    </tr>
                `).join("") || "<tr><td colspan=\"6\" class=\"text-center\" style=\"padding:12px;\">Tidak ada sisa material</td></tr>";
            }
        } catch (err) { console.error(err); }
    }

    if (btnRefreshIssueMonitor) btnRefreshIssueMonitor.addEventListener("click", loadIssueDashboard);

    btnAuditIssue.addEventListener("click", async () => {
        const text = rawIssueText.value.trim();
        if (!text) return showStatus("Masukkan teks perintah pengiriman barang.", "error");

        btnAuditIssue.disabled = true;
        btnAuditIssue.textContent = "Memvalidasi...";
        issueAdvisorBox.className = "advisor-box hidden";
        showStatus("AI sedang memvalidasi alokasi proyek di PostgreSQL...", "info");

        const startTime = performance.now();

        try {
            const res = await fetch("php/process_issue.php", {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({ action: "audit", raw_text: text })
            });
            const result = await res.json();
            if (!res.ok || result.status !== "success") throw new Error(result.message);

            const elapsed = ((performance.now() - startTime) / 1000).toFixed(2);
            currentIssuePayload = result;
            const a = result.issue_audit;
            const namaProyek = a.nama_proyek || "";
            outIssueProyek.textContent = namaProyek || "Tidak disebutkan";
            outIssuePenerima.textContent = a.penerima_lapangan || "Tim Lapangan";
            outIssueTanggal.textContent = a.tanggal_keluar || "-";

            // ============================================================
            // PROSES DETERMINISTIK: Hitung alokasi, sudah keluar, sisa, dan qty keluar
            // dengan rumus Math.ceil + batas maksimal (dikunci oleh kode)
            // mendukung ambil_semana_sisa (kirim sisa, habiskan alokasi)
            // ============================================================
            const processedItems = (a.items || []).map(it => {
                const kode = it.kode_barang || "";
                const persentase = it.persentase ?? null;
                const qtyDiminta = parseFloat(it.qty_diminta ?? it.qty_keluar ?? 0) || 0;

                // Cek apakah intent "ambil_semana_sisa" (kirim sisa, semua sisa, habiskan alokasi)
                const ambilSemanaSisa = it.ambil_semana_sisa === true ||
                    /kirim\s*sisa|kirimsisa|semua\s*sisa|habiskan\s*alokasi/i.test(it.pernyataan || "");

                // Gunakan nilai dari backend (total_alokasi, sudah_keluar, sisa_alokasi)
                const totalAlokasi = parseFloat(it.total_alokasi) || 0;
                const sudahKeluar = parseFloat(it.sudah_keluar) || 0;
                let sisaAlokasi = parseFloat(it.sisa_alokasi) || 0;
                let qtyKeluar;

                if (ambilSemanaSisa && sisaAlokasi > 0) {
                    // Jika "kirim semua sisa", pakai seluruh sisa alokasi
                    qtyKeluar = sisaAlokasi;
                } else {
                    // Rumus: qty_keluar = min(ceil(sisa * pct/100), sisa) atau qty_diminta (dibatasi sisa)
                    qtyKeluar = calcQtyKeluar(sisaAlokasi, persentase, qtyDiminta);
                }

                // Penentuan status per item (samakan dengan backend):
                // - HABIS: sisa_alokasi == 0 && qty == 0 (TIDAK memblokir transaksi)
                // - MELEBIHI_SISA: qty > sisa_alokasi (blokir)
                // - VALID: 0 < qty <= sisa_alokasi
                let statusValidasi;
                if (qtyKeluar > sisaAlokasi + 0.0001) {
                    statusValidasi = "MELEBIHI_SISA";
                } else if (sisaAlokasi <= 0 && qtyKeluar <= 0) {
                    statusValidasi = "HABIS";
                } else if (qtyKeluar <= 0) {
                    statusValidasi = "HABIS";
                } else {
                    statusValidasi = "VALID";
                }

                return {
                    kode_barang: kode,
                    nama_barang: getNamaBarang(kode, it.nama_barang || ""),
                    total_alokasi: totalAlokasi,
                    sudah_keluar: sudahKeluar,
                    sisa_alokasi: sisaAlokasi,
                    qty_keluar: qtyKeluar,
                    satuan: it.satuan || "",
                    status_validasi: statusValidasi,
                    ambil_semana_sisa: ambilSemanaSisa
                };
            });

            // Update status_keseluruhan berdasarkan validasi deterministik.
            // HABIS (sisa 0, qty 0) TIDAK memblokir; blokir hanya jika ada
            // MELEBIHI_SISA / MELEBIHI_STOK_FISIK, dan wajib ada >=1 VALID.
            const hasBlocking = processedItems.some(it =>
                it.status_validasi === "MELEBIHI_SISA" || it.status_validasi === "MELEBIHI_STOK_FISIK");
            const hasValid = processedItems.some(it => it.status_validasi === "VALID");
            const isReady = !hasBlocking && hasValid && namaProyek !== "";

            // Render tabel dengan kolom baru: Kode, Material, Total Alokasi, Sudah Keluar, Sisa Alokasi, Qty Keluar, Status
            issueItemsBody.innerHTML = processedItems.map(it => {
                const isValid = it.status_validasi === "VALID";
                const isHabis = it.status_validasi === "HABIS";
                const badgeClass = isValid ? "badge-cukup"
                    : (it.status_validasi === "HABIS" ? "badge-kurang"
                    : (it.status_validasi === "MELEBIHI_SISA" ? "badge-melebihi-sisa" : "badge-invalid"));
                const rowClass = (isValid || isHabis) ? "" : " class=\"row-invalid\"";
                return `
                <tr${rowClass}>
                    <td class="text-left" style="padding:8px;"><strong>${escapeHtml(it.kode_barang)}</strong></td>
                    <td class="text-left" style="padding:8px;">${escapeHtml(it.nama_barang)}</td>
                    <td class="num-right" style="padding:8px;">${fmtNum(it.total_alokasi)} ${escapeHtml(it.satuan)}</td>
                    <td class="num-right" style="padding:8px; color:#d97706;">${fmtNum(it.sudah_keluar)} ${escapeHtml(it.satuan)}</td>
                    <td class="num-right" style="padding:8px; font-weight:bold; color:#2563eb;">${fmtNum(it.sisa_alokasi)} ${escapeHtml(it.satuan)}</td>
                    <td class="num-right" style="padding:8px;"><strong>${fmtNum(it.qty_keluar)} ${escapeHtml(it.satuan)}</strong></td>
                    <td class="text-center" style="padding:8px;"><span class="badge ${badgeClass}">${escapeHtml(it.status_validasi)}</span></td>
                </tr>
            `;
            }).join("") || "<tr><td colspan=\"7\" class=\"text-center\">Tidak ada item terdeteksi</td></tr>";

            // Update payload untuk confirm
            currentIssuePayload.issue_audit.items = processedItems;
            currentIssuePayload.issue_audit.status_keseluruhan = isReady ? "READY_TO_ISSUE" : "BLOCKED";

            issueAdvisorBox.className = "advisor-box " + (isReady ? "AMAN" : "KRITIS");
            issueBadge.textContent = isReady ? "READY_TO_ISSUE" : "BLOCKED";
            issueAdvisorText.textContent = (a.catatan_audit || "-") + ` (Model: ${a.model_used || "?"}, ${elapsed}s)`;

            // Guardrail: tombol konfirmasi aktif jika ada >=1 item VALID dan tidak ada
            // item MELEBIHI_SISA / MELEBIHI_STOK_FISIK (item HABIS tidak memblokir).
            btnConfirmIssue.disabled = !isReady;
            btnConfirmIssue.style.backgroundColor = isReady ? "#16a34a" : "#9ca3af";
            btnConfirmIssue.textContent = isReady
                ? "Konfirmasi Keluar Barang & Potong Stok"
                : "Ditolak: Ada item MELEBIHI SISA / STOK / Proyek Kosong";
            showStatus(`Validasi selesai dalam ${elapsed}s. Model: ${a.model_used || "?"}`, "info");
        } catch (err) {
            showStatus(err.message, "error");
        } finally {
            btnAuditIssue.disabled = false;
            btnAuditIssue.textContent = "Validasi Alokasi Proyek";
        }
    });

    btnConfirmIssue.addEventListener("click", async () => {
        if (!currentIssuePayload || !confirm("Konfirmasi pengeluaran barang fisik dari gudang ke proyek?")) return;

        // Double-check guardrail sebelum submit: blokir hanya jika ada item
        // MELEBIHI_SISA / MELEBIHI_STOK_FISIK. HABIS tidak memblokir.
        const items = currentIssuePayload.issue_audit?.items || [];
        const hasBlocking = items.some(it =>
            it.status_validasi === "MELEBIHI_SISA" || it.status_validasi === "MELEBIHI_STOK_FISIK");
        if (hasBlocking) {
            showStatus("Tidak dapat konfirmasi: masih ada item yang MELEBIHI SISA ALOKASI atau MELEBIHI STOK FISIK.", "error");
            return;
        }

        btnConfirmIssue.disabled = true;
        try {
            const res = await fetch("php/process_issue.php", {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({ action: "confirm", issue_audit: currentIssuePayload.issue_audit })
            });
            const result = await res.json();
            if (!res.ok || result.status !== "success") throw new Error(result.message);
            showStatus(result.message, "info");
            btnConfirmIssue.textContent = "Barang Sudah Keluar & Stok Terpotong";
            loadIssueDashboard();
        } catch (err) {
            showStatus(err.message, "error");
            btnConfirmIssue.disabled = false;
        }
    });

    btnClearIssue.addEventListener("click", () => {
        rawIssueText.value = "";
        currentIssuePayload = null;
        issueAdvisorBox.className = "advisor-box hidden";
        issueStatusBox.className = "status-box hidden";
        issueItemsBody.innerHTML = "<tr><td colspan=\"7\" class=\"text-center\">Belum ada data pengeluaran diaudit</td></tr>";
        btnConfirmIssue.disabled = true;
        btnConfirmIssue.style.backgroundColor = "#9ca3af";
        btnConfirmIssue.textContent = "Konfirmasi Keluar Barang & Potong Stok";
    });

    loadIssueDashboard();
});