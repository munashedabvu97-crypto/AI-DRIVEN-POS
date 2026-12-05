/**
 * Camera engine (POSCamera) behind the scanner window (js/scanner.js, POSScanner.open) and the QR pages. Reads product barcodes (EAN, UPC,
 * Code 128, ...) and QR codes, on PC webcams and phone cameras alike.
 *
 * - Phones open the back camera first; PCs/laptops (no back camera) fall back to the webcam.
 * - "Switch camera" cycles through every camera when a device has more than one.
 * - Uses the phone's built-in barcode reader when the browser has one, otherwise ZXing.
 * Needs js/vendor/html5-qrcode.min.js and a secure page (https:// or localhost).
 *
 *   const s = new POSCamera('reader', { onDecode: text => ..., onStatus: (msg, type) => ... });
 *   await s.start(); await s.switchCamera(); await s.stop();
 *   const text = await POSCamera.scanFile(file);   // barcode or QR from a photo
 */
(function () {
    'use strict';

    function formats() {
        const F = window.Html5QrcodeSupportedFormats;
        if (!F) return undefined;
        return ['QR_CODE', 'EAN_13', 'EAN_8', 'UPC_A', 'UPC_E', 'CODE_128', 'CODE_39', 'CODE_93',
            'ITF', 'CODABAR', 'DATA_MATRIX'].map(name => F[name]).filter(v => v !== undefined);
    }

    function libraryReady() {
        return typeof window.Html5Qrcode === 'function';
    }

    /** Human message for a camera error (html5-qrcode rejects with strings or DOMExceptions). */
    function explain(error) {
        const text = (typeof error === 'string' || !error)
            ? String(error || 'unknown error')
            : ((error.name || '') + ' ' + (error.message || '')).trim() || String(error);
        if (/NotAllowed|Permission|denied/i.test(text)) {
            return 'Camera permission was denied. Tap the camera or lock icon in the address bar, allow the camera for this site, then try again.';
        }
        if (/NotFound|no camera|Requested device not found|DevicesNotFound/i.test(text)) {
            return 'No camera was found on this device. Connect a webcam, or upload a photo of the code instead.';
        }
        if (/NotReadable|TrackStart|Could not start video source|in use/i.test(text)) {
            return 'The camera is being used by another app or browser tab. Close it and try again.';
        }
        if (/Overconstrained|Constraint/i.test(text)) {
            return 'This camera does not support the requested settings. Try "Switch camera".';
        }
        if (/Security|secure|https/i.test(text)) {
            return 'The camera only works on a secure page (https://).';
        }
        return 'Could not start the camera (' + text.trim() + ').';
    }

    class POSCamera {
        constructor(elementId, options = {}) {
            this.elementId = elementId;
            this.onDecode = options.onDecode || function () {};
            this.onStatus = options.onStatus || function () {};
            this.qr = null;
            this.cameras = [];
            this.cameraIndex = -1;
            this.running = false;
            this.busy = null;
            this.handled = false;
        }

        /** Null when the camera can be used here, otherwise the reason as text. */
        static unsupportedReason() {
            if (!window.isSecureContext) return 'insecure';
            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) return 'nocamera';
            if (!libraryReady()) return 'nolibrary';
            return null;
        }

        config() {
            return {
                fps: 12,
                // Scan box sized from the camera view: wide enough for long barcodes, tall enough for QR codes.
                qrbox: (w, h) => {
                    const width = Math.max(120, Math.floor(w * 0.85));
                    return { width, height: Math.max(80, Math.floor(Math.min(h * 0.7, width))) };
                },
                // Phones report portrait video; letting the library pick keeps the full camera view.
                rememberLastUsedCamera: false
            };
        }

        instance() {
            if (!this.qr) {
                this.qr = new window.Html5Qrcode(this.elementId, {
                    formatsToSupport: formats(),
                    experimentalFeatures: { useBarCodeDetectorIfSupported: true },
                    verbose: false
                });
            }
            return this.qr;
        }

        decoded(text) {
            if (this.handled) return;
            this.handled = true; // one result per start(); the caller decides what happens next
            if (navigator.vibrate) {
                try { navigator.vibrate(80); } catch (e) { /* not allowed: ignore */ }
            }
            this.onDecode(text);
        }

        /** Accept the next code (after the caller rejected the last one, e.g. product not found). */
        resume() {
            this.handled = false;
        }

        async startWith(source) {
            this.handled = false;
            const onCode = text => this.decoded(text);
            // Ask for HD video: the full-resolution pass below reads small or distant barcodes from it.
            const hd = Object.assign(
                typeof source === 'string' ? { deviceId: { exact: source } } : { facingMode: { ideal: 'environment' } },
                { width: { ideal: 1920 }, height: { ideal: 1080 } }
            );
            try {
                await this.instance().start(source, Object.assign(this.config(), { videoConstraints: hd }), onCode, () => {});
            } catch (error) {
                if (/NotAllowed|Permission|denied|Security/i.test(String(error && (error.name || error.message) || error))) {
                    throw error;
                }
                await this.instance().start(source, this.config(), onCode, () => {}); // camera without HD support
            }
            this.running = true;
            this.startFullResolutionPass();
        }

        /**
         * html5-qrcode only decodes the scan box at its on-screen size (about 330px wide on a phone),
         * which is too coarse for a barcode that fills only part of the picture. A few times a second,
         * also read the camera's full-resolution frame: with the phone's built-in barcode detector when
         * the browser has one (Android Chrome), otherwise by decoding a full-size snapshot.
         */
        async startFullResolutionPass() {
            this.stopFullResolutionPass();
            const video = document.querySelector('#' + this.elementId + ' video');
            if (!video) return;

            let detector = null;
            if ('BarcodeDetector' in window) {
                try {
                    const wanted = ['qr_code', 'ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128', 'code_39', 'code_93', 'itf', 'codabar', 'data_matrix'];
                    const supported = await window.BarcodeDetector.getSupportedFormats();
                    const use = wanted.filter(f => supported.includes(f));
                    if (use.length) detector = new window.BarcodeDetector({ formats: use });
                } catch (e) {
                    detector = null;
                }
            }
            const canvas = document.createElement('canvas');
            let busy = false;
            const pass = async () => {
                if (busy || this.handled || !this.running || !video.videoWidth) return;
                busy = true;
                try {
                    let text = null;
                    if (detector) {
                        const codes = await detector.detect(video);
                        text = codes.length ? codes[0].rawValue : null;
                    } else {
                        canvas.width = video.videoWidth;
                        canvas.height = video.videoHeight;
                        canvas.getContext('2d').drawImage(video, 0, 0);
                        const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 0.92));
                        if (blob && this.running && !this.handled) {
                            try {
                                text = await POSCamera.scanFile(new File([blob], 'frame.jpg', { type: 'image/jpeg' }), 'posScannerFrameHolder');
                            } catch (e) {
                                text = null; // no code in this frame
                            }
                        }
                    }
                    if (text && this.running) this.decoded(text);
                } catch (e) {
                    // a frame that cannot be read is skipped
                } finally {
                    busy = false;
                }
            };
            this.fullResTimer = setInterval(pass, detector ? 250 : 900);
        }

        stopFullResolutionPass() {
            if (this.fullResTimer) {
                clearInterval(this.fullResTimer);
                this.fullResTimer = null;
            }
        }

        async start() {
            const reason = POSCamera.unsupportedReason();
            if (reason === 'nolibrary') {
                this.onStatus('The scanner could not load. Check the internet connection and reload the page.', 'danger');
                return false;
            }
            if (reason) {
                this.onStatus('The camera needs a secure page (https://) and a browser that allows camera access.', 'warning');
                return false;
            }
            await this.stop();
            this.onStatus('Starting camera… allow camera access if your browser asks.', 'info');
            try {
                try {
                    // Phones: back camera. PCs: "environment" is only a preference, so the webcam is used.
                    await this.startWith({ facingMode: 'environment' });
                } catch (first) {
                    if (/NotAllowed|Permission|denied|Security/i.test(String(first && (first.name || first.message) || first))) {
                        throw first;
                    }
                    const cameras = await window.Html5Qrcode.getCameras();
                    if (!cameras || !cameras.length) throw first;
                    this.cameras = cameras;
                    this.cameraIndex = 0;
                    await this.startWith(cameras[0].id);
                }
                await this.loadCameras();
                this.onStatus('Camera on — hold the barcode or QR code inside the box.', 'success');
                return true;
            } catch (error) {
                console.error('Camera start failed:', error);
                this.running = false;
                this.onStatus(explain(error) + ' You can also upload a photo of the code.', 'danger');
                return false;
            }
        }

        async loadCameras() {
            if (this.cameras.length) return;
            try {
                this.cameras = await window.Html5Qrcode.getCameras(); // labels are available once permission is granted
                const deviceId = this.qr && this.qr.getRunningTrackSettings ? (this.qr.getRunningTrackSettings().deviceId || '') : '';
                this.cameraIndex = Math.max(0, this.cameras.findIndex(c => c.id === deviceId));
            } catch (e) {
                this.cameras = [];
            }
        }

        /** True when there is another camera to switch to. */
        canSwitch() {
            return this.cameras.length > 1;
        }

        async switchCamera() {
            if (!this.canSwitch()) return false;
            this.cameraIndex = (this.cameraIndex + 1) % this.cameras.length;
            const camera = this.cameras[this.cameraIndex];
            await this.stop();
            try {
                await this.startWith(camera.id);
                this.onStatus('Using ' + (camera.label || ('camera ' + (this.cameraIndex + 1))) + '.', 'success');
                return true;
            } catch (error) {
                this.onStatus(explain(error), 'danger');
                return false;
            }
        }

        async stop() {
            this.stopFullResolutionPass();
            if (this.qr && this.running) {
                this.running = false;
                try { await this.qr.stop(); } catch (e) { /* already stopped */ }
                try { this.qr.clear(); } catch (e) { /* nothing to clear */ }
            }
        }

        /** Decode a barcode or QR code from an image file (photo or screenshot). */
        static async scanFile(file, holderId = 'posScannerFileHolder') {
            if (!libraryReady()) throw new Error('The scanner library did not load.');
            let holder = document.getElementById(holderId);
            if (!holder) {
                holder = document.createElement('div');
                holder.id = holderId;
                holder.style.display = 'none';
                document.body.appendChild(holder);
            }
            const reader = new window.Html5Qrcode(holder.id, { formatsToSupport: formats(), verbose: false });
            try {
                return await reader.scanFile(file, false);
            } finally {
                try { reader.clear(); } catch (e) { /* nothing to clear */ }
            }
        }
    }

    window.POSCamera = POSCamera;
})();
