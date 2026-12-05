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
 * The camera itself is POSCamera (js/pos-scanner.js): back camera on phones, webcam on PCs, "Switch camera"
 * when there are several, full-resolution reading for small barcodes, and the browser's built-in barcode
 * reader when it has one. Phones allow the camera only over https:// (see POSCameraHelp in js/mobile-layout.js).
 * The scanning files are served by this app and loaded on first use.
 */
(function () {
    const LIB_URLS = ['js/vendor/html5-qrcode.min.js', 'js/pos-scanner.js?v=5'];
    let libPromise = null;
    let modalEl = null, modal = null, camera = null, options = null, paused = false, lastCode = '', lastAt = 0;

    function loadScript(src) {
        return new Promise((resolve, reject) => {
            const s = document.createElement('script');
            s.src = src;
            s.onload = resolve;
            s.onerror = () => reject(new Error('load'));
            document.head.appendChild(s);
        });
    }

    function loadLibrary() {
        if (window.Html5Qrcode && window.POSCamera) return Promise.resolve();
        if (!libPromise) {
            libPromise = (window.Html5Qrcode ? Promise.resolve() : loadScript(LIB_URLS[0]))
                .then(() => (window.POSCamera ? null : loadScript(LIB_URLS[1])))
                .then(() => { if (!window.Html5Qrcode || !window.POSCamera) throw new Error('missing'); })
                .catch((e) => { libPromise = null; throw e; });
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
            '<div class="d-flex flex-wrap justify-content-center gap-2 mb-2">' +
            '<button type="button" class="btn btn-sm btn-outline-secondary" id="posScannerSwitch" hidden><i class="bi bi-arrow-repeat me-1"></i>Switch camera</button>' +
            '<label class="btn btn-sm btn-outline-secondary mb-0"><i class="bi bi-image me-1"></i>Scan from a photo' +
            '<input type="file" id="posScannerPhoto" accept="image/*" capture="environment" hidden></label></div>' +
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
        modalEl.querySelector('#posScannerSwitch').addEventListener('click', () => { if (camera) camera.switchCamera(); });
        modalEl.querySelector('#posScannerPhoto').addEventListener('change', function () {
            const file = this.files && this.files[0];
            this.value = '';
            if (!file) return;
            ctrl.status('Reading the photo…', 'secondary');
            loadLibrary()
                .then(() => window.POSCamera.scanFile(file))
                .then((text) => { ctrl.status(''); handle(String(text).trim()); })
                .catch(() => ctrl.status('No barcode or QR code was found in that photo. Try a sharper, closer photo.', 'warning'));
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
        if (paused || (code === lastCode && now - lastAt < 2500)) { if (!paused && camera) camera.resume(); return; }
        paused = true; lastCode = code; lastAt = now;
        if (navigator.vibrate) navigator.vibrate(80);
        modalEl.querySelector('#posScannerManualInput').value = '';
        try { options.onScan(code, ctrl); } catch (e) { console.error(e); ctrl.status('Something went wrong. Try again.', 'danger'); ctrl.resume(); }
    }

    function startCamera() {
        const view = modalEl.querySelector('#posScannerView');
        const switchBtn = modalEl.querySelector('#posScannerSwitch');
        switchBtn.hidden = true;
        const help = typeof window.POSCameraHelp === 'function' ? window.POSCameraHelp() : null;
        if (help) { view.hidden = true; ctrl.status(help, 'light'); return; }
        view.hidden = false;
        ctrl.status('Starting the camera…', 'secondary');
        const manualHint = () => (options && options.manualLabel ? ' You can also type the barcode below.' : '');
        loadLibrary().then(() => {
            if (!options) return; // closed while loading
            const engine = new window.POSCamera('posScannerView', {
                onDecode: (text) => handle(String(text).trim()),
                onStatus: (message, type) => {
                    if (camera !== engine) return;
                    if (type === 'danger' || type === 'warning') ctrl.status(message.replace(/ You can also upload a photo of the code\.$/, '') + manualHint(), 'warning');
                    else if (type === 'success') { if (!paused) ctrl.status(''); }
                    else if (!paused) ctrl.status(message, 'secondary');
                },
            });
            camera = engine;
            return engine.start().then((ok) => {
                if (camera !== engine) { engine.stop(); return; } // closed while starting
                if (ok) switchBtn.hidden = !engine.canSwitch();
            });
        }).catch(() => {
            ctrl.status('The scanner could not load. Check the internet connection and reopen the scanner.' + manualHint(), 'warning');
            camera = null;
        });
    }

    function stopCamera() {
        const c = camera;
        camera = null;
        if (c) c.stop();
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
