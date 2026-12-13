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
    let daftarProyekAktif = [];   // Daftar nama proyek aktif untuk fuzzy matching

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
    // Fuzzy match nama proyek - case-insensitive & partial match
    // Mengembalikan nama proyek yang cocok dari daftarProyekAktif
    // ============================================================
    function matchNamaProyekFuzzy(namaInput) {
        if (!namaInput || !daftarProyekAktif || daftarProyekAktif.length === 0) {
            return namaInput;
        }
        const inputNorm = namaInput.toLowerCase().trim();

        // First, exact match
        for (const proj of daftarProyekAktif) {
            if (proj.toLowerCase().trim() === inputNorm) {
                return proj;
            }
        }

        // Partial match: input is substring of project name
        for (const proj of daftarProyekAktif) {
            if (proj.toLowerCase().includes(inputNorm)) {
                return proj;
            }
        }

        // Partial match: project name is substring of input (user typed full + extra)
        for (const proj of daftarProyekAktif) {
            if (inputNorm.includes(proj.toLowerCase().trim())) {
                return proj;
            }
        }

        // Fallback: return original input
        return namaInput;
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

            // Load daftar proyek aktif untuk fuzzy matching
            const allProyekSet = new Set();
            for (const item of projAllocData) {
                for (const proj of (item.projects || [])) {
                    if (proj.nama_proyek) {
                        allProyekSet.add(proj.nama_proyek);
                    }
                }
            }
            daftarProyekAktif = Array.from(allProyekSet);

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
            // Key sudah_keluar dari backend: "proyek_norm|KODE_NORM" (sama dgn projKey|kodeKey)
            // Filter: hanya tampilkan item dengan sisa_alokasi > 0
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
                        const histKey = projKey(namaProyek) + "|" + kodeKey(kode);
                        const sudah = parseFloat(issueHistoryPerProj[histKey]) || 0;
                        const sisa = Math.max(0, total - sudah);
                        // Filter: hanya tampilkan jika sisa_alokasi > 0
                        if (sisa <= 0) continue;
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

    // ============================================================
    // DETEKSI NIAT BAHASA MANUSIA (frontend, untuk label & tampilan mode)
    // ============================================================
    function detectIntentLocal(text) {
        const t = (text || "").toLowerCase();
        const hasIssueVerb = /\b(kirim|ambil|keluarkan|keluar|issue|keluarkan)\b/.test(t);
        const isCek = /\b(cek|lihat|info|berapa|tampilkan)\b/.test(t) && /\bsisa\b/.test(t) && !hasIssueVerb;
        const isSemuaSisa = /\bsemua\s+sisa\b|\bsisa\s+(material\s+)?(yang\s+)?tersisa\b|habiskan/.test(t) && hasIssueVerb;
        const pctMatch = t.match(/(\d+(?:[.,]\d+)?)\s*%/);
        const isPersen = hasIssueVerb && !!pctMatch;
        if (isCek) return { mode: "CEK_SISA" };
        if (isSemuaSisa) return { mode: "ISSUE_SEMUA_SISA" };
        if (isPersen) return { mode: "ISSUE_PERSENTASE", persen: parseFloat(pctMatch[1].replace(',', '.')) };
        return { mode: "ISSUE_SPESIFIK" };
    }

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
            let namaProyek = a.nama_proyek || "";

            // ============================================================
            // FUZZY MATCH: Cocokkan nama proyek dengan daftar resmi (case-insensitive & partial)
            // ============================================================
            if (namaProyek && daftarProyekAktif.length > 0) {
                const matchedProyek = matchNamaProyekFuzzy(namaProyek);
                if (matchedProyek !== namaProyek) {
                    // Update nama_proyek yang cocok
                    namaProyek = matchedProyek;
                    a.nama_proyek = matchedProyek;
                    currentIssuePayload.issue_audit.nama_proyek = matchedProyek;
                }
            }

            // Format tanggal untuk display
            let tanggalDisplay = a.tanggal_keluar || "-";
            if (tanggalDisplay !== "-") {
                try {
                    const tgl = new Date(tanggalDisplay);
                    if (!isNaN(tgl.getTime())) {
                        tanggalDisplay = tgl.toLocaleDateString('id-ID');
                    }
                } catch (e) { /* use original */ }
            }

            outIssueProyek.textContent = namaProyek || "Tidak disebutkan";
            outIssuePenerima.textContent = a.penerima_lapangan || "Tim Lapangan";
            outIssueTanggal.textContent = tanggalDisplay;

            // ============================================================
            // DETEKSI NIAT (4 mode) — sinkron dengan backend
            // ============================================================
            const intent = detectIntentLocal(text);
            const mode = a.mode || intent.mode; // backend lebih diutamakan
            const isCekSisa = mode === "CEK_SISA";
            const persen = a.persen ?? intent.persen ?? null;
            const textLower = text.toLowerCase().trim();
            const isIssueAllRemaining = mode === "ISSUE_SEMUA_SISA" || a.issue_all_remaining === true ||
                (textLower.includes('sisa') &&
                 (textLower.includes('semua') ||
                  textLower.includes('semua sisa') ||
                  textLower.includes('habiskan alokasi') ||
                  textLower.includes('kirim sisa') ||
                  textLower.includes('kirim sisa material')));

            // ============================================================
            // AUTO-INCLUDE SEMUA MATERIAL jika issue_all_remaining = true
            // Backend sudah melakukan ini secara lengkap, frontend hanya
            // memastikan semua item dengan sisa_alokasi > 0 ikut ke proses
            // ============================================================
            const itemsFromBackend = a.items || [];
            let allItemsInclude = [...itemsFromBackend];

            // Deteksi tambahan jika issue_all_remaining belum di-set oleh backend
            // (fallback untuk edge case)
            if (!a.issue_all_remaining && isIssueAllRemaining && namaProyek) {
                const namaProyekNorm = projKey(namaProyek);
                const existingKode = new Set(allItemsInclude.map(it => kodeKey(it.kode_barang)));

                // Cari semua material dengan sisa_alokasi > 0 untuk proyek ini
                for (const itemAlloc of projAllocData) {
                    const kode = itemAlloc.kode_barang || "";
                    if (existingKode.has(kodeKey(kode))) continue; // sudah ada

                    for (const proj of (itemAlloc.projects || [])) {
                        if (projKey(proj.nama_proyek) !== namaProyekNorm) continue;

                        const totalAlokasi = parseFloat(proj.qty) || 0;
                        const histKey = namaProyekNorm + "|" + kodeKey(kode);
                        const sudahKeluar = parseFloat(issueHistoryPerProj[histKey]) || 0;
                        const sisaAlokasi = Math.max(0, totalAlokasi - sudahKeluar);

                        if (sisaAlokasi > 0) {
                            // Dapatkan stok fisik dari data inventory yang sudah ada
                            let stokFisik = 0;
                            const invLookup = monitorIssueStockBody.querySelectorAll('tr');
                            for (const row of invLookup) {
                                const kodeCell = row.cells[0]?.textContent.trim();
                                if (kodeCell && kodeCell.toUpperCase() === kode.toUpperCase()) {
                                    stokFisik = parseFloat(row.cells[2]?.textContent.trim() || '0');
                                    break;
                                }
                            }

                            allItemsInclude.push({
                                kode_barang: kode,
                                nama_barang: itemAlloc.nama_barang || kode,
                                total_alokasi: totalAlokasi,
                                sudah_keluar: sudahKeluar,
                                sisa_alokasi: sisaAlokasi,
                                qty_diminta: sisaAlokasi,
                                persentase: null,
                                satuan: itemAlloc.satuan || "",
                                stok_gudang: stokFisik,
                                ambil_semana_sisa: true,
                                issue_all_remaining: true
                            });
                            existingKode.add(kodeKey(kode));
                        }
                    }
                }
            }

            // ============================================================
            // PROSES DETERMINISTIK: Hitung alokasi, sudah keluar, sisa, dan qty keluar
            // dengan rumus Math.ceil + batas maksimal (dikunci oleh kode)
            // mendukung ambil_semana_sisa (kirim sisa, habiskan alokasi)
            // ============================================================
            const processedItems = allItemsInclude.map(it => {
                const kode = it.kode_barang || "";
                const persentase = it.persentase ?? null;
                const qtyDiminta = parseFloat(it.qty_diminta ?? it.qty_keluar ?? 0) || 0;

                // Cek apakah intent "kirim sisa" (ambil_semana_sisa atau ambil_semua_sisa dari backend)
                // Backend sudah meng-set flag ini berdasarkan deteksi "sisa" di teks input
                const ambilSemanaSisa = it.ambil_semana_sisa === true || it.ambil_semua_sisa === true;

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

                // Dapatkan stok fisik untuk validasi MELEBIHI_STOK_FISIK
                const stokFisik = parseFloat(it.stok_gudang ?? 0) || 0;

                // Penentuan status per item (samakan dengan backend):
                // - HABIS: sisa_alokasi == 0 && qty == 0 (TIDAK memblokir transaksi)
                // - MELEBIHI_SISA: qty > sisa_alokasi (blokir)
                // - MELEBIHI_STOK_FISIK: qty > stok_gudang (blokir)
                // - VALID: 0 < qty <= sisa_alokasi && qty <= stok_fisik
                let statusValidasi;
                if (qtyKeluar > stokFisik + 0.0001) {
                    statusValidasi = "MELEBIHI_STOK_FISIK";
                } else if (qtyKeluar > sisaAlokasi + 0.0001) {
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
                    stok_gudang: stokFisik,
                    status_validasi: statusValidasi,
                    // Simpan flag kirim sisa (gunakan nilai yang sudah ada di response backend)
                    ambil_semana_sisa: it.ambil_semana_sisa === true || it.ambil_semua_sisa === true,
                    issue_all_remaining: it.issue_all_remaining === true || isIssueAllRemaining
                };
            });

            // Update status_keseluruhan berdasarkan validasi deterministik.
            // HABIS (sisa 0, qty 0) TIDAK memblokir; blokir hanya jika ada
            // MELEBIHI_SISA / MELEBIHI_STOK_FISIK, dan wajib ada >=1 VALID.
            // Filter: sembunyikan item dengan sisa_alokasi <= 0 (HABIS dengan qty 0)
            // Items dengan sisa_alokasi <= 0 tidak muncul di tabel (sudah habis atau tidak ada alokasi)
            const itemsToShow = processedItems.filter(it => it.sisa_alokasi > 0);
            // Blocking: ada item yang melebihi batas (MELEBIHI_SISA atau MELEBIHI_STOK_FISIK)
            const hasBlocking = processedItems.some(it =>
                it.status_validasi === "MELEBIHI_SISA" || it.status_validasi === "MELEBIHI_STOK_FISIK");
            const hasValid = processedItems.some(it => it.status_validasi === "VALID");
            const hasAnySisa = processedItems.some(it => it.sisa_alokasi > 0);
            const hasAnyWithSisa = processedItems.some(it => it.sisa_alokasi > 0);
            // Jika tidak ada item dengan sisa_alokasi > 0, proyek tidak memiliki alokasi yang tersisa
            // Status READY_TO_ISSUE hanya jika: ada >=1 VALID item, tidak ada blocking, dan ada sisa
            const isReady = !hasBlocking && hasValid && hasAnySisa && namaProyek !== "";

            // Render tabel. Mode CEK_SISA menampilkan SEMUA item (termasuk habis) + kolom Stok Fisik,
            // tanpa kolom Qty Keluar dan tanpa tombol konfirmasi.
            const showAllItems = isCekSisa;
            const rowsToShow = showAllItems ? processedItems : itemsToShow;
            issueItemsBody.innerHTML = rowsToShow.map(it => {
                const isValid = it.status_validasi === "VALID";
                const isHabis = it.status_validasi === "HABIS";
                const isMelebihiSisa = it.status_validasi === "MELEBIHI_SISA";
                const isMelebihiStok = it.status_validasi === "MELEBIHI_STOK_FISIK";
                const badgeClass = isValid ? "badge-cukup"
                    : (isHabis ? "badge-kurang"
                    : (isMelebihiSisa ? "badge-melebihi-sisa"
                    : (isMelebihiStok ? "badge-melebihi-stok" : "badge-invalid")));
                // Mode CEK_SISA: status TERSEDIA / HABIS
                const statusLabel = isCekSisa ? (it.sisa_alokasi > 0 ? "TERSEDIA" : "HABIS") : it.status_validasi;
                const statusClass = isCekSisa ? (it.sisa_alokasi > 0 ? "badge-cukup" : "badge-kurang") : badgeClass;
                const rowClass = (isValid || isHabis || isMelebihiSisa || isMelebihiStok) ? "" : " class=\"row-invalid\"";
                const qtyCell = isCekSisa
                    ? `<td class="num-right" style="padding:8px; color:#94a3b8;">${fmtNum(it.stok_gudang)} ${escapeHtml(it.satuan)}</td>`
                    : `<td class="num-right" style="padding:8px;"><strong>${fmtNum(it.qty_keluar)} ${escapeHtml(it.satuan)}</strong></td>`;
                return `
                <tr${rowClass}>
                    <td class="text-left" style="padding:8px;"><strong>${escapeHtml(it.kode_barang)}</strong></td>
                    <td class="text-left" style="padding:8px;">${escapeHtml(it.nama_barang)}</td>
                    <td class="num-right" style="padding:8px;">${fmtNum(it.total_alokasi)} ${escapeHtml(it.satuan)}</td>
                    <td class="num-right" style="padding:8px; color:#d97706;">${fmtNum(it.sudah_keluar)} ${escapeHtml(it.satuan)}</td>
                    <td class="num-right" style="padding:8px; font-weight:bold; color:#2563eb;">${fmtNum(it.sisa_alokasi)} ${escapeHtml(it.satuan)}</td>
                    ${qtyCell}
                    <td class="text-center" style="padding:8px;"><span class="badge ${statusClass}">${escapeHtml(statusLabel)}</span></td>
                </tr>
            `;
            }).join("") || "<tr><td colspan=\"7\" class=\"text-center\">Tidak ada item dengan sisa alokasi > 0</td></tr>";

            // Update payload untuk confirm - hanya item dengan sisa_alokasi > 0
            currentIssuePayload.issue_audit.items = itemsToShow;
            currentIssuePayload.issue_audit.status_keseluruhan = isReady ? "READY_TO_ISSUE" : "BLOCKED";

            // Tambahkan flag issue_all_remaining untuk reference
            currentIssuePayload.issue_audit.issue_all_remaining = isIssueAllRemaining;

            // Mode CEK_SISA: bukan BLOCKED, tombol konfirmasi disembunyikan
            const effectiveReady = isCekSisa ? false : isReady;
            issueAdvisorBox.className = "advisor-box " + (isCekSisa ? "AMAN" : (effectiveReady ? "AMAN" : "KRITIS"));
            issueBadge.textContent = isCekSisa ? "CEK_SISA" : (effectiveReady ? "READY_TO_ISSUE" : "BLOCKED");

            // Tampilkan pesan error yang jelas
            let catatanDisplay = a.catatan_audit || "-";
            if (isCekSisa) {
                const totalSisa = processedItems.reduce((s, it) => s + it.sisa_alokasi, 0);
                catatanDisplay = `Mode CEK_SISA — ${processedItems.length} material, total sisa ${fmtNum(totalSisa)} unit. (Mode baca saja, tidak ada pengeluaran.)`;
            } else if (!isReady) {
                // Periksa jenis error spesifik
                if (!hasAnyWithSisa) {
                    catatanDisplay = "Semua alokasi material proyek sudah habis (0).";
                } else if (!namaProyek || namaProyek === "Tidak disebutkan") {
                    catatanDisplay = "Proyek tidak ditemukan.";
                }
            }
            // Catatan pembatasan stok fisik (Hutang PO / belum GRN) untuk mode semua sisa / persen
            if (!isCekSisa && (isIssueAllRemaining || mode === "ISSUE_PERSENTASE")) {
                const dibatasi = processedItems.filter(it => it.sisa_alokasi > 0 && it.sisa_alokasi > it.stok_gudang + 0.0001);
                if (dibatasi.length > 0) {
                    catatanDisplay += " | Catatan: " + dibatasi.map(it =>
                        `${it.nama_barang} dibatasi stok fisik ${fmtNum(it.stok_gudang)} ${it.satuan} (sisa alokasi ${fmtNum(it.sisa_alokasi)})`
                    ).join("; ");
                }
            }
            issueAdvisorText.textContent = catatanDisplay + ` (Model: ${a.model_used || "?"}, ${elapsed}s)`;

            // Guardrail: tombol konfirmasi aktif jika ada >=1 item VALID dan tidak ada
            // item MELEBIHI_SISA / MELEBIHI_STOK_FISIK. Mode CEK_SISA -> tombol disembunyikan.
            if (isCekSisa) {
                btnConfirmIssue.style.display = "none";
                btnConfirmIssue.disabled = true;
            } else {
                btnConfirmIssue.style.display = "";
                btnConfirmIssue.disabled = !isReady;
                btnConfirmIssue.style.backgroundColor = isReady ? "#16a34a" : "#9ca3af";
                btnConfirmIssue.textContent = isReady
                    ? "Konfirmasi Keluar Barang & Potong Stok"
                    : "Tidak Dapat: Alokasi habis atau tidak ada stok tersedia";
            }
            showStatus(`Validasi selesai dalam ${elapsed}s. Model: ${a.model_used || "?"} | Mode: ${mode}`, "info");
        } catch (err) {
            showStatus(err.message, "error");
        } finally {
            btnAuditIssue.disabled = false;
            btnAuditIssue.textContent = "Validasi Permintaan";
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
        btnConfirmIssue.style.display = "";
        btnConfirmIssue.style.backgroundColor = "#9ca3af";
        btnConfirmIssue.textContent = "Konfirmasi Keluar Barang & Potong Stok";
    });

    loadIssueDashboard();
});