(function() {
    window.MATERIAL_MAP = window.MATERIAL_MAP || {};

    window.formatMaterialLabel = function(code, existingName) {
        if (!code) return '';
        const cleanCode = String(code).trim();
        const name = (existingName && existingName !== cleanCode)
            ? existingName
            : (window.MATERIAL_MAP[cleanCode] || '');
        return name ? `${cleanCode} - ${name}` : cleanCode;
    };

    function enrichDomTextNodes(root) {
        if (!root || Object.keys(window.MATERIAL_MAP).length === 0) return;
        const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, null, false);
        const nodes = [];
        let n;
        while ((n = walker.nextNode())) {
            if (n.parentElement && ['SCRIPT', 'STYLE', 'TEXTAREA', 'INPUT'].includes(n.parentElement.tagName)) continue;
            if (/\bMAT-\d+\b/.test(n.nodeValue)) {
                nodes.push(n);
            }
        }
        nodes.forEach(node => {
            node.nodeValue = node.nodeValue.replace(/\b(MAT-\d+)\b(?!\s*-\s*[A-Za-z])/g, (match, code) => {
                const name = window.MATERIAL_MAP[code];
                return name ? `${code} - ${name}` : match;
            });
        });
    }

    async function initMaterialEnricher() {
        try {
            const res = await fetch('php/get_material_map.php');
            const data = await res.json();
            if (data && data.materials) {
                window.MATERIAL_MAP = data.materials;
                enrichDomTextNodes(document.body);

                // Pantau perubahan tabel dinamis (AJAX / Putaway / QC / Issue / Retur / Finance)
                const observer = new MutationObserver((mutations) => {
                    mutations.forEach(m => {
                        m.addedNodes.forEach(added => {
                            if (added.nodeType === 1) enrichDomTextNodes(added);
                        });
                    });
                });
                observer.observe(document.body, { childList: true, subtree: true });
            }
        } catch (err) {
            console.warn('Gagal memuat kamus material:', err);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initMaterialEnricher);
    } else {
        initMaterialEnricher();
    }
})();