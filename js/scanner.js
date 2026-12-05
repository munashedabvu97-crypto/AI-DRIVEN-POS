/**
 * POSScanner — one phone-camera barcode / QR scanner for the whole POS (adding products and selling).
 *
 *   POSScanner.open({
 *       title: 'Scan product barcode',
 *       hint: 'Point the back camera at the barcode.',
 *       manualLabel: 'Look up',                 // optional: shows a "type the barcode" box
 *       buttons: [{ label, className, onClick(ctrl) }], // optional extra footer buttons
 *       onScan(code, ctrl) { ... }              // called once per scan; scanning pauses until ctrl.resume()
 *   });
 *
 * ctrl: status(textOrNode, kind) · resume() · close() · busy(bool)
 * Uses the rear camera, the browser's built-in barcode reader when it has one, and works on phones only over
 * https:// (see POSCameraHelp in js/mobile-layout.js). The scanning library is loaded on first use.
 */
(function () {
    const LIB_URL = 'https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js';
    let libPromise = null;
    let modalEl = null, modal = null, camera = null, options = null, paused = false, lastCode = '', lastAt = 0;

    function loadLibrary() {
        if (window.Html5Qrcode) return Promise.resolve();
        if (!libPromise) {
            libPromise = new Promise((resolve, reject) => {
                const s = document.createElement('script');
                s.src = LIB_URL;
                s.onload = () => (window.Html5Qrcode ? resolve() : reject(new Error('missing')));
                s.onerror = () => { libPromise = null; reject(new Error('load')); };
                document.head.appendChild(s);
            });
        }
        return libPromise;
    }

    function el(tag, cls, text) {
        const e = document.createElement(tag);
        if (cls) e.className = cls;
        if (text !== undefined) e.textContent = text;
        return e;
    }

    function build() {
        modalEl = el('div', 'modal fade');
        modalEl.id = 'posScannerModal';
        modalEl.tabIndex = -1;
        modalEl.setAttribute('aria-labelledby', 'posScannerTitle');
        modalEl.innerHTML =
            '<div class="modal-dialog modal-dialog-centered modal-fullscreen-sm-down"><div class="modal-content">' +
            '<div class="modal-header"><h5 class="modal-title" id="posScannerTitle"></h5>' +
            '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>' +
            '<div class="modal-body text-center">' +
            '<div id="posScannerView" class="rounded overflow-hidden bg-dark mx-auto" style="width:100%;max-width:480px;min-height:260px"></div>' +
            '<p class="small text-muted mt-2 mb-2" id="posScannerHint"></p>' +
            '<div id="posScannerStatus" class="mb-2" aria-live="polite"></div>' +
            '<form id="posScannerManual" class="input-group mx-auto" style="max-width:480px" hidden>' +
            '<input type="text" class="form-control" id="posScannerManualInput" inputmode="numeric" autocomplete="off" placeholder="…or type the barcode" aria-label="Barcode">' +
            '<button class="btn btn-outline-primary" type="submit" id="posScannerManualBtn"></button></form>' +
            '</div>' +
            '<div class="modal-footer flex-wrap" id="posScannerFooter"></div>' +
            '</div></div>';
        document.body.appendChild(modalEl);
        modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        modalEl.addEventListener('shown.bs.modal', startCamera);
        modalEl.addEventListener('hidden.bs.modal', () => { stopCamera(); const done = options && options.onClose; options = null; if (done) done(); });
        modalEl.querySelector('#posScannerManual').addEventListener('submit', (e) => {
            e.preventDefault();
            const input = modalEl.querySelector('#posScannerManualInput');
            const code = input.value.trim();
            if (code) handle(code);
        });
    }

    const ctrl = {
        status(content, kind) {
            const box = modalEl.querySelector('#posScannerStatus');
            if (content === null || content === undefined || content === '') { box.replaceChildren(); return; }
            const wrap = el('div', 'alert py-2 px-3 mb-0 small text-start alert-' + (kind || 'secondary'));
            if (typeof content === 'string') wrap.textContent = content; else wrap.append(content);
            box.replaceChildren(wrap);
        },
        busy(on) {
            modalEl.querySelector('#posScannerManualBtn').disabled = !!on;
            if (on) ctrl.status('Looking up…', 'secondary');
        },
        resume() {
            paused = false;
            if (camera) { try { camera.resume(); } catch (e) { /* not paused */ } }
        },
        close() { if (modal) modal.hide(); },
    };

    function handle(code) {
        // The camera reports the same code many times a second: ignore repeats while one is being handled.
        const now = Date.now();
        if (paused || (code === lastCode && now - lastAt < 2500)) return;
        paused = true; lastCode = code; lastAt = now;
        if (camera) { try { camera.pause(true); } catch (e) { /* not running */ } }
        if (navigator.vibrate) navigator.vibrate(80);
        modalEl.querySelector('#posScannerManualInput').value = '';
        try { options.onScan(code, ctrl); } catch (e) { console.error(e); ctrl.status('Something went wrong. Try again.', 'danger'); ctrl.resume(); }
    }

    function startCamera() {
        const view = modalEl.querySelector('#posScannerView');
        const help = typeof window.POSCameraHelp === 'function' ? window.POSCameraHelp() : null;
        if (help) { view.hidden = true; ctrl.status(help, 'light'); return; }
        view.hidden = false;
        ctrl.status('Starting the camera…', 'secondary');
        loadLibrary().then(() => {
            if (!options) return; // closed while loading
            const F = window.Html5QrcodeSupportedFormats;
            const formats = F ? ['EAN_13', 'EAN_8', 'UPC_A', 'UPC_E', 'CODE_128', 'CODE_39', 'CODE_93', 'ITF', 'CODABAR', 'QR_CODE']
                .map((n) => F[n]).filter((v) => v !== undefined) : undefined;
            camera = new window.Html5Qrcode('posScannerView', {
                verbose: false,
                formatsToSupport: formats,
                // Use the phone's built-in barcode reader when available (faster and better with 1-D barcodes).
                experimentalFeatures: { useBarCodeDetectorIfSupported: true },
            });
            return camera.start(
                { facingMode: 'environment' },
                {
                    fps: 12,
                    // Wide box for long 1-D barcodes, tall enough for square QR codes.
                    qrbox: (w, h) => { const width = Math.max(120, Math.floor(w * 0.88)); return { width, height: Math.max(80, Math.floor(Math.min(h * 0.7, width * 0.6))) }; },
                    aspectRatio: 1.333,
                },
                (text) => handle(text),
                () => { /* no code in this frame */ }
            ).then(() => { if (!paused) ctrl.status(''); });
        }).catch((err) => {
            const msg = String((err && (err.name || err.message)) || err || '');
            let text = 'The camera could not start. ';
            if (/NotAllowed|Permission/i.test(msg)) text += 'Allow camera access for this site in the browser settings, then reopen the scanner.';
            else if (/NotFound|Overconstrained|no camera/i.test(msg)) text += 'No camera was found on this device.';
            else if (/NotReadable|in use/i.test(msg)) text += 'Another app is using the camera. Close it and try again.';
            else if (/load|missing/i.test(msg)) text = 'The scanner could not load. Check the internet connection and reopen the scanner.';
            else text += 'Close the scanner and try again.';
            if (options && options.manualLabel) text += ' You can also type the barcode below.';
            ctrl.status(text, 'warning');
            camera = null;
        });
    }

    function stopCamera() {
        const c = camera;
        camera = null;
        if (!c) return;
        const clear = () => { try { c.clear(); } catch (e) { /* already cleared */ } };
        try {
            const p = c.isScanning ? c.stop() : null;
            if (p && p.then) p.then(clear, clear); else clear();
        } catch (e) { clear(); }
    }

    window.POSScanner = {
        open(opts) {
            if (typeof bootstrap === 'undefined') { alert('The page has not finished loading. Try again.'); return; }
            if (!modalEl) build();
            options = opts || {};
            paused = false; lastCode = ''; lastAt = 0;
            modalEl.querySelector('#posScannerTitle').innerHTML = '<i class="bi bi-upc-scan me-2"></i>';
            modalEl.querySelector('#posScannerTitle').append(document.createTextNode(options.title || 'Scan barcode'));
            modalEl.querySelector('#posScannerHint').textContent = options.hint || 'Point the back camera at the barcode and hold steady.';
            const manual = modalEl.querySelector('#posScannerManual');
            manual.hidden = !options.manualLabel;
            modalEl.querySelector('#posScannerManualBtn').textContent = options.manualLabel || 'Look up';
            modalEl.querySelector('#posScannerManualBtn').disabled = false;
            const footer = modalEl.querySelector('#posScannerFooter');
            footer.replaceChildren();
            (options.buttons || []).forEach((b) => {
                const btn = el('button', 'btn ' + (b.className || 'btn-outline-secondary'), b.label);
                btn.type = 'button';
                btn.addEventListener('click', () => b.onClick(ctrl));
                footer.append(btn);
            });
            const cancel = el('button', 'btn btn-outline-secondary ms-auto', 'Close');
            cancel.type = 'button';
            cancel.setAttribute('data-bs-dismiss', 'modal');
            footer.append(cancel);
            ctrl.status('');
            if (modalEl.classList.contains('show')) { stopCamera(); startCamera(); } else modal.show();
            return ctrl;
        },
        close() { if (modal) modal.hide(); },
    };
})();
