/**
 * Barcode helpers.
 * posGenerateBarcode(inputId, button): asks the server for a new unused barcode and puts it in the box.
 * Elements <svg class="pos-barcode" data-code="..."> are drawn as scannable barcodes when JsBarcode is loaded.
 */
window.posGenerateBarcode = function (inputId, button) {
    const input = document.getElementById(inputId);
    if (!input) return;
    if (input.value.trim() !== '' && !window.confirm('Replace the current barcode "' + input.value.trim() + '" with a new one?')) {
        return;
    }
    const label = button ? button.innerHTML : '';
    if (button) { button.disabled = true; button.textContent = 'Creating…'; }
    fetch('api/generate_barcode.php', { credentials: 'same-origin', cache: 'no-store' })
        .then((r) => r.json().then((data) => ({ ok: r.ok, data })))
        .then(({ ok, data }) => {
            if (!ok || !data.success) throw new Error(data.message || 'Could not create a barcode.');
            input.value = data.barcode;
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.classList.add('is-valid');
            setTimeout(() => input.classList.remove('is-valid'), 2000);
        })
        .catch((err) => window.alert(err.message || 'Could not create a barcode. Check your connection and try again.'))
        .finally(() => { if (button) { button.disabled = false; button.innerHTML = label; } });
};

window.posRenderBarcodes = function (root) {
    if (typeof window.JsBarcode !== 'function') return;
    (root || document).querySelectorAll('svg.pos-barcode[data-code]').forEach((svg) => {
        const code = svg.dataset.code;
        const isEan13 = /^\d{13}$/.test(code);
        try {
            window.JsBarcode(svg, isEan13 ? code.slice(0, 12) : code, {
                format: isEan13 ? 'EAN13' : 'CODE128', height: 60, width: 2, fontSize: 16, margin: 8, background: '#ffffff', lineColor: '#000000'
            });
        } catch (e) {
            window.JsBarcode(svg, code, { format: 'CODE128', height: 60, width: 2, fontSize: 16, margin: 8, background: '#ffffff' });
        }
    });
};
document.addEventListener('DOMContentLoaded', () => window.posRenderBarcodes());
