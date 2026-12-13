<?php
/**
 * json_parser.php - Utility untuk parsing JSON yang robust dari AI response
 *
 * Digunakan oleh:
 * - php/process_issue.php
 * - php/wa_bridge.php
 * - php/wa_bridge_hook.php
 * - php/wa_submit_sj.php
 * - php/wa_approve.php
 * - php/extract_po.php
 * - php/process_grn.php
 */

/**
 * Parse JSON yang robust: handle markdown block (```json) dan variasi key
 *
 * @param string|null $content Teks yang mengandung JSON (bisa dalam markdown block)
 * @return array|null Hasil parsing JSON atau null jika gagal
 */
function parseAiJsonRobust($content) {
    if ($content === null || $content === '') {
        return null;
    }

    // Hapus markdown code block jika ada (```json atau ``` )
    $content = preg_replace('/^```(?:json)?\s*/i', '', $content);
    $content = preg_replace('/\s*```$/', '', $content);
    $content = trim($content);

    // Normalisasi key yang mungkin berbeda (typo di AI response)
    $content = preg_replace('/"qty_diminda"\s*:/', '"qty_diminta":', $content);
    $content = preg_replace('/"project_name"\s*:/', '"nama_proyek":', $content);
    $content = preg_replace('/"ambil_semana_sisa"\s*:/', '"ambil_semana_sisa":', $content);

    // Coba parse langsung
    $decoded = json_decode($content, true);
    if ($decoded !== null && json_last_error() === JSON_ERROR_NONE) {
        return $decoded;
    }

    // Jika gagal, coba ekstrak JSON dari teks
    if (preg_match('/\{[\s\S]*?\}/', $content, $matches)) {
        $decoded = json_decode($matches[0], true);
        if ($decoded !== null && json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }
    }

    return null;
}

/**
 * Escape string untuk ditampilkan di output terminal (hindari injection)
 *
 * @param string $text
 * @return string
 */
function escapeTerminal($text) {
    return preg_replace('/[^\x20-\x7E\n\r\t]/', '', $text);
}