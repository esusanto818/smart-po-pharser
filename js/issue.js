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
    const btnRefreshIssueMonitor = document.getElementById("btnRefreshIssueMonitor");

    let currentIssuePayload = null;

    function showStatus(msg, type = "info") {
        issueStatusBox.textContent = msg;
        issueStatusBox.className = "status-box " + type;
    }

    function escapeHtml(text) {
        const div = document.createElement("div");
        div.textContent = String(text ?? "");
        return div.innerHTML;
    }

    async function loadIssueDashboard() {
        try {
            const res = await fetch("php/process_issue.php");
            const data = await res.json();
            if (data.status !== "success") return;

            monitorIssueHistoryBody.innerHTML = (data.issue_history || []).map(h => `
                <tr style="border-bottom:1px solid #e2e8f0;">
                    <td style="padding:8px;"><strong>${escapeHtml(h.no_issue)}</strong><br><small style="color:#64748b;">${escapeHtml(h.tanggal_keluar)}</small></td>
                    <td style="padding:8px;"><div>${escapeHtml(h.nama_proyek)}</div><small style="color:#64748b;">Penerima: ${escapeHtml(h.penerima_lapangan || "-")}</small></td>
                    <td style="padding:8px;">${escapeHtml(h.daftar_item)}</td>
                </tr>
            `).join("") || "<tr><td colspan=\"3\" style=\"padding:12px; text-align:center;\">Belum ada pengeluaran barang</td></tr>";

            monitorIssueStockBody.innerHTML = (data.inventory || []).map(it => `
                <tr style="border-bottom:1px solid #e2e8f0;">
                    <td style="padding:8px;"><strong>${escapeHtml(it.kode_barang)}</strong></td>
                    <td style="padding:8px;">${escapeHtml(it.nama_barang)}</td>
                    <td style="padding:8px; text-align:right; font-weight:bold;">${it.stok_gudang} ${escapeHtml(it.satuan)}</td>
                    <td style="padding:8px; text-align:right; color:#d97706; font-weight:bold;">${it.stok_allocated}</td>
                    <td style="padding:8px; text-align:right; color:#16a34a; font-weight:bold;">${it.stok_free}</td>
                </tr>
            `).join("");
        } catch (err) { console.error(err); }
    }

    if (btnRefreshIssueMonitor) btnRefreshIssueMonitor.addEventListener("click", loadIssueDashboard);

    btnAuditIssue.addEventListener("click", async () => {
        const text = rawIssueText.value.trim();
        if (!text) return showStatus("Masukkan teks perintah pengiriman barang.", "error");

        btnAuditIssue.disabled = true;
        btnAuditIssue.textContent = "Memvalidasi...";
        issueAdvisorBox.className = "advisor-box hidden";
        showStatus("AI sedang memvalidasi kuota alokasi proyek di PostgreSQL...", "info");

        try {
            const res = await fetch("php/process_issue.php", {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({ action: "audit", raw_text: text })
            });
            const result = await res.json();
            if (!res.ok || result.status !== "success") throw new Error(result.message);

            currentIssuePayload = result;
            const a = result.issue_audit;
            outIssueProyek.textContent = a.nama_proyek || "Tidak disebutkan";
            outIssuePenerima.textContent = a.penerima_lapangan || "Tim Lapangan";
            outIssueTanggal.textContent = a.tanggal_keluar || "-";

            issueItemsBody.innerHTML = (a.items || []).map(it => `
                <tr>
                    <td style="padding:8px;"><strong>${escapeHtml(it.kode_barang)}</strong></td>
                    <td style="padding:8px;">${escapeHtml(it.nama_barang)}</td>
                    <td style="padding:8px; text-align:right;">${it.stok_allocated}</td>
                    <td style="padding:8px; text-align:right;"><strong>${it.qty_keluar}</strong></td>
                    <td style="padding:8px; text-align:center;"><span class="badge ${it.status_validasi === "VALID" ? "badge-cukup" : "badge-tidak-ada"}">${escapeHtml(it.status_validasi)}</span></td>
                </tr>
            `).join("");

            const isReady = a.status_keseluruhan === "READY_TO_ISSUE";
            issueAdvisorBox.className = "advisor-box " + (isReady ? "AMAN" : "KRITIS");
            issueBadge.textContent = a.status_keseluruhan;
            issueAdvisorText.textContent = a.catatan_audit || "-";
            btnConfirmIssue.disabled = !isReady;
            btnConfirmIssue.style.backgroundColor = isReady ? "#2563eb" : "#9ca3af";
            btnConfirmIssue.textContent = isReady ? "Konfirmasi Keluar Barang & Potong Stok" : "Ditolak: Melebihi Kuota Alokasi / Proyek Kosong";
            showStatus("Validasi pengeluaran selesai.", "info");
        } catch (err) {
            showStatus(err.message, "error");
        } finally {
            btnAuditIssue.disabled = false;
            btnAuditIssue.textContent = "Validasi Alokasi Proyek";
        }
    });

    btnConfirmIssue.addEventListener("click", async () => {
        if (!currentIssuePayload || !confirm("Konfirmasi pengeluaran barang fisik dari gudang ke proyek?")) return;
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
    });

    loadIssueDashboard();
});