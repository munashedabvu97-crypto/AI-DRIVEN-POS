// QR codes and camera scanning (products and QR pages). Camera: js/pos-scanner.js (PC webcam + phone camera).
function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
}

class QRCodeManager {
    constructor() {
        this.scanner = null;
        this.init();
    }
    
    init() {
        // make QR codes for products
        this.generateProductQRCodes();
        
        // setup camera
        this.initCameraScanner();
        
        // setup file upload
        this.initFileScanner();
        
        // setup search
        this.initProductSearch();
    }
    
    // Generate QR codes for products
    generateProductQRCodes() {
        if (typeof window.QRCode?.toCanvas !== 'function') {
            console.error('QR generation library did not load; camera scanning will remain available.');
            return;
        }

        document.querySelectorAll('.qr-code-container').forEach(container => {
            const productId = container.dataset.productId;
            const canvas = container.querySelector('canvas');
            
            if (canvas && productId) {
                const qrData = {
                    type: 'product',
                    id: productId,
                    url: new URL(`product_detail.php?id=${productId}`, window.location.href).href,
                    timestamp: Date.now()
                };
                
                QRCode.toCanvas(canvas, JSON.stringify(qrData), {
                    width: 80,
                    height: 80,
                    margin: 1,
                    color: {
                        dark: '#1c1c1e',
                        light: '#ffffff'
                    }
                }, (error) => {
                    if (error) {
                        console.error('QR error:', error);
                        canvas.style.display = 'none';
                    }
                });
            }
        });
    }
    
    // Setup camera scanner
    initCameraScanner() {
        const status = document.getElementById('qrCameraStatus');
        this.setStatus = (message, type = 'info') => {
            if (status) {
                status.className = `alert alert-${type} py-2 mt-2 mb-0`;
                status.textContent = message;
                status.style.display = 'block';
            }
        };

        if (document.getElementById('qrReader') && window.POSCamera) {
            this.scanner = new POSCamera('qrReader', {
                onDecode: text => {
                    this.stopCamera(false);
                    this.setStatus('Code read.', 'success');
                    this.handleQRCodeDetected(text);
                },
                onStatus: (message, type) => this.setStatus(message, type)
            });
        }

        const startBtn = document.getElementById('startScan');
        const stopBtn = document.getElementById('stopScan');
        const switchBtn = document.getElementById('switchCamera');

        if (startBtn) startBtn.addEventListener('click', () => this.startCamera());
        if (stopBtn) stopBtn.addEventListener('click', () => this.stopCamera());
        if (switchBtn) switchBtn.addEventListener('click', () => this.scanner && this.scanner.switchCamera());

        ['scanQRModal', 'qrScannerModal'].forEach((modalId) => {
            const modal = document.getElementById(modalId);
            if (modal) {
                modal.addEventListener('hidden.bs.modal', () => this.stopCamera(false));
            }
        });
    }

    toggleButtons(running) {
        const startBtn = document.getElementById('startScan');
        const stopBtn = document.getElementById('stopScan');
        const switchBtn = document.getElementById('switchCamera');
        if (startBtn) startBtn.style.display = running ? 'none' : '';
        if (stopBtn) stopBtn.style.display = running ? '' : 'none';
        if (switchBtn) switchBtn.style.display = running && this.scanner && this.scanner.canSwitch() ? '' : 'none';
    }

    // Start camera
    async startCamera() {
        // Phones only allow the camera on https:// pages: show the exact secure link (js/mobile-layout.js).
        const help = typeof window.POSCameraHelp === 'function' ? window.POSCameraHelp() : null;
        const status = document.getElementById('qrCameraStatus');
        if (help && status) {
            status.className = 'mt-2 mb-0';
            status.replaceChildren(help);
            status.style.display = 'block';
            return;
        }
        if (!this.scanner) {
            this.setStatus('The scanner could not load. Check your internet connection and reload the page.', 'danger');
            return;
        }
        const started = await this.scanner.start();
        this.toggleButtons(started);
    }

    // Stop camera scanning
    stopCamera(updateStatus = true) {
        if (this.scanner) this.scanner.stop();
        this.toggleButtons(false);
        if (updateStatus) this.setStatus('Camera stopped.', 'secondary');
    }

    // Initialize photo scanner (barcode or QR code in a picture)
    initFileScanner() {
        const fileInput = document.getElementById('qrFileInput');
        if (fileInput) {
            fileInput.addEventListener('change', (event) => {
                const file = event.target.files[0];
                event.target.value = '';
                if (file) {
                    this.scanQRFromFile(file);
                }
            });
        }
    }

    async scanQRFromFile(file) {
        if (!window.POSCamera) {
            this.showAlert('The scanner could not load. Reload the page and try again.', 'danger');
            return;
        }
        try {
            this.handleQRCodeDetected(await POSCamera.scanFile(file));
        } catch (error) {
            this.showAlert('No barcode or QR code was found in that photo. Try a sharper, closer photo.', 'warning');
        }
    }

    // Handle a scanned code: the POS's own product QR (JSON), a product barcode, or other text.
    // Scanned text is untrusted, so everything shown from it is escaped.
    handleQRCodeDetected(qrData) {
        let data;
        try {
            data = JSON.parse(qrData);
        } catch {
            data = null;
        }
        if (!data || typeof data !== 'object') {
            data = { type: 'text', content: qrData };
        }

        const resultDiv = document.getElementById('qrScanResult');
        const contentDiv = document.getElementById('qrResultContent');
        const showGeneric = () => {
            const safeUrl = /^https?:\/\//i.test(data.url || qrData) ? (data.url || qrData) : '';
            contentDiv.innerHTML = `
                <h6>Code Content</h6>
                <p><code>${escapeHtml(qrData)}</code></p>
                <p class="small text-muted mb-2">No product in the POS matches this code.</p>
                ${safeUrl ? `<a href="${escapeHtml(safeUrl)}" target="_blank" rel="noopener" class="btn btn-primary btn-sm">Open Link</a>` : ''}
            `;
            resultDiv.style.display = 'block';
        };

        if (data.type === 'product' && /^\d+$/.test(String(data.id))) {
            this.showProductFound({ id: Number(data.id), product_name: data.name, barcode: data.barcode });
            this.updateScanResult({ type: 'product', id: Number(data.id) });
            return;
        }

        // A product barcode (EAN/UPC/Code 128...) or any other text: ask the POS which product it is.
        fetch('api/get_product_by_barcode.php?barcode=' + encodeURIComponent(qrData))
            .then(response => response.json())
            .then(result => {
                if (result.success && result.product) {
                    this.showProductFound({ id: Number(result.product.id), product_name: result.product.product_name, barcode: qrData });
                    this.updateScanResult({ type: 'product', id: Number(result.product.id) });
                } else {
                    showGeneric();
                }
            })
            .catch(showGeneric);
    }

    showProductFound(product) {
        const resultDiv = document.getElementById('qrScanResult');
        const contentDiv = document.getElementById('qrResultContent');
        const id = Number(product.id);
        contentDiv.innerHTML = `
            <div class="row">
                <div class="col-md-8">
                    <h6>Product Found</h6>
                    <p><strong>Product ID:</strong> ${id}</p>
                    ${product.product_name ? `<p><strong>Name:</strong> ${escapeHtml(product.product_name)}</p>` : ''}
                    ${product.barcode ? `<p><strong>Barcode:</strong> ${escapeHtml(product.barcode)}</p>` : ''}
                </div>
                <div class="col-md-4">
                    <button class="btn btn-primary btn-sm" onclick="viewProduct(${id})">
                        <i class="bi bi-eye"></i> View Product
                    </button>
                    <button class="btn btn-success btn-sm mt-1" onclick="quickStockUpdate(${id})">
                        <i class="bi bi-plus-minus"></i> Update Stock
                    </button>
                </div>
            </div>
        `;
        resultDiv.style.display = 'block';
    }

    // Update main scan result area
    updateScanResult(data) {
        const scanResult = document.getElementById('scanResult');
        const scanResultContent = document.getElementById('scanResultContent');
        if (!scanResult || !scanResultContent || data.type !== 'product' || !data.id) {
            return;
        }
        fetch(`api/get_product.php?id=${Number(data.id)}`)
            .then(response => response.json())
            .then(product => {
                if (!product.success) return;
                const p = product.data;
                const id = Number(p.id);
                scanResultContent.innerHTML = `
                    <div class="row">
                        <div class="col-md-3">
                            ${p.image ? `<img src="uploads/${encodeURIComponent(p.image)}" class="img-fluid rounded" alt="${escapeHtml(p.product_name)}">` : '<div class="bg-light rounded d-flex align-items-center justify-content-center" style="height: 100px;"><i class="bi bi-image text-muted"></i></div>'}
                        </div>
                        <div class="col-md-6">
                            <h5>${escapeHtml(p.product_name)}</h5>
                            <p class="mb-1"><strong>Stock:</strong> <span class="badge ${Number(p.stock_quantity) > 10 ? 'bg-success' : 'bg-danger'}">${Number(p.stock_quantity)} units · ${Number(p.stock_quantity) <= 0 ? 'Out of stock' : (Number(p.stock_quantity) <= 10 ? 'Low stock' : 'In stock')}</span></p>
                            <p class="mb-1"><strong>Price:</strong> $${parseFloat(p.price).toLocaleString()}</p>
                            ${p.barcode ? `<p class="mb-1"><strong>Barcode:</strong> ${escapeHtml(p.barcode)}</p>` : ''}
                            <p class="mb-0"><strong>Category:</strong> ${escapeHtml(p.category_name || 'Uncategorized')}</p>
                        </div>
                        <div class="col-md-3">
                            <div class="d-grid gap-2">
                                <button class="btn btn-primary btn-sm" onclick="viewProduct(${id})">
                                    <i class="bi bi-eye"></i> View Details
                                </button>
                                <button class="btn btn-success btn-sm" onclick="quickStockUpdate(${id})">
                                    <i class="bi bi-plus-minus"></i> Update Stock
                                </button>
                                <button class="btn btn-info btn-sm" onclick="window.location.href='products.php?highlight=${id}'">
                                    <i class="bi bi-list"></i> Go to Products
                                </button>
                            </div>
                        </div>
                    </div>
                `;
                scanResult.style.display = 'block';
            })
            .catch(error => console.error('Error fetching product details:', error));
    }

    // Initialize product search
    initProductSearch() {
        const searchInput = document.getElementById('productSearch');
        const resultsDiv = document.getElementById('searchResults');
        
        if (searchInput) {
            let searchTimeout;
            
            searchInput.addEventListener('input', (e) => {
                clearTimeout(searchTimeout);
                const query = e.target.value.trim();
                
                if (query.length < 2) {
                    resultsDiv.innerHTML = '';
                    return;
                }
                
                searchTimeout = setTimeout(() => {
                    this.searchProducts(query, resultsDiv);
                }, 300);
            });
        }
    }
    
    // Search products
    async searchProducts(query, resultsDiv) {
        try {
            const response = await fetch(`api/search_products.php?q=${encodeURIComponent(query)}`);
            const data = await response.json();
            
            if (data.success && data.products.length > 0) {
                resultsDiv.innerHTML = data.products.map(product => `
                    <div class="border rounded p-2 mb-2 product-search-result" style="cursor: pointer;" onclick="selectProduct(${Number(product.id)})">
                        <div class="d-flex align-items-center">
                            <div class="flex-grow-1">
                                <strong>${escapeHtml(product.product_name)}</strong>
                                ${product.barcode ? `<br><small class="text-muted">Barcode: ${escapeHtml(product.barcode)}</small>` : ''}
                            </div>
                            <span class="badge ${Number(product.stock_quantity) > 10 ? 'bg-success' : 'bg-danger'}">
                                ${Number(product.stock_quantity)} units · ${Number(product.stock_quantity) <= 0 ? 'Out of stock' : (Number(product.stock_quantity) <= 10 ? 'Low stock' : 'In stock')}
                            </span>
                        </div>
                    </div>
                `).join('');
            } else {
                resultsDiv.innerHTML = '<p class="text-muted">No products found.</p>';
            }
        } catch (error) {
            console.error('Search error:', error);
            resultsDiv.innerHTML = '<p class="text-danger">Search error occurred.</p>';
        }
    }
    
    // Show alert message
    showAlert(message, type = 'info') {
        const alertDiv = document.createElement('div');
        alertDiv.className = `alert alert-${type} alert-dismissible fade show`;
        alertDiv.innerHTML = `
            ${message}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        `;
        
        const container = document.querySelector('main');
        if (container) {
            container.insertBefore(alertDiv, container.firstChild);
        }
    }
}

// Global functions
function viewProduct(productId) {
    window.location.href = `product_detail.php?id=${productId}`;
}

function selectProduct(productId) {
    // Simulate QR code detection for selected product
    const qrData = {
        type: 'product',
        id: productId
    };
    
    qrManager.handleQRCodeDetected(JSON.stringify(qrData));
    
    // Close modal
    const modal = bootstrap.Modal.getInstance(document.getElementById('scanQRModal'));
    if (modal) {
        modal.hide();
    }
}

function quickStockUpdate(productId) {
    // Create quick stock update modal
    const modalHtml = `
        <div class="modal fade" id="quickStockModal" tabindex="-1">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-plus-minus"></i> Quick Stock Update</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <form id="quickStockForm">
                            <input type="hidden" name="product_id" value="${productId}">
                            <input type="hidden" name="csrf_token" value="${document.querySelector('meta[name="csrf-token"]')?.content || ''}">
                            <input type="hidden" name="request_token" value="${createQuickStockRequestToken()}">
                            <div class="mb-3">
                                <label class="form-label">Action</label>
                                <select name="action" class="form-select" required>
                                    <option value="">Select action...</option>
                                    <option value="stock_in">Stock In (+)</option>
                                    <option value="stock_out">Stock Out (-)</option>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Quantity</label>
                                <input type="number" name="quantity" class="form-control" min="1" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Notes (Optional)</label>
                                <textarea name="notes" class="form-control" rows="2"></textarea>
                            </div>
                        </form>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-primary" onclick="submitQuickStock()">Update Stock</button>
                    </div>
                </div>
            </div>
        </div>
    `;
    
    // Remove existing modal if any
    const existingModal = document.getElementById('quickStockModal');
    if (existingModal) {
        existingModal.remove();
    }
    
    // Add modal to page
    document.body.insertAdjacentHTML('beforeend', modalHtml);
    
    // Show modal
    const modal = new bootstrap.Modal(document.getElementById('quickStockModal'));
    modal.show();
}

function createQuickStockRequestToken() {
    const bytes = new Uint8Array(32);
    window.crypto.getRandomValues(bytes);
    return Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
}

function submitQuickStock() {
    const form = document.getElementById('quickStockForm');
    const formData = new FormData(form);
    
    fetch('api/quick_stock_update.php', {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            // Close modal
            const modal = bootstrap.Modal.getInstance(document.getElementById('quickStockModal'));
            modal.hide();
            
            // Show success message
            qrManager.showAlert('Stock updated successfully!', 'success');
            
            // Refresh scan result if visible
            const scanResult = document.getElementById('scanResult');
            if (scanResult.style.display !== 'none') {
                // Re-trigger scan result update
                setTimeout(() => {
                    location.reload();
                }, 1000);
            }
        } else {
            qrManager.showAlert(data.message || 'Error updating stock', 'danger');
        }
    })
    .catch(error => {
        console.error('Stock update error:', error);
        qrManager.showAlert('Error updating stock', 'danger');
    });
}

function downloadQR(productId) {
    const canvas = document.getElementById(`qr-${productId}`);
    if (canvas) {
        const link = document.createElement('a');
        link.download = `qr-code-product-${productId}.png`;
        link.href = canvas.toDataURL();
        link.click();
    }
}

function printQR(productId) {
    const canvas = document.getElementById(`qr-${productId}`);
    if (canvas) {
        const printWindow = window.open('', '_blank');
        printWindow.document.write(`
            <html>
                <head>
                    <title>QR Code - Product ${productId}</title>
                    <style>
                        body { text-align: center; font-family: Arial, sans-serif; }
                        .qr-container { margin: 20px; }
                        .qr-code { border: 1px solid #ddd; }
                    </style>
                </head>
                <body>
                    <div class="qr-container">
                        <h3>Product QR Code</h3>
                        <img src="${canvas.toDataURL()}" class="qr-code" alt="QR Code">
                        <p>Product ID: ${productId}</p>
                    </div>
                </body>
            </html>
        `);
        printWindow.document.close();
        printWindow.print();
    }
}

function printAllQRCodes() {
    const qrCodes = document.querySelectorAll('.qr-code-container canvas');
    if (qrCodes.length === 0) {
        alert('No QR codes to print');
        return;
    }
    
    const printWindow = window.open('', '_blank');
    let content = `
        <html>
            <head>
                <title>All QR Codes</title>
                <style>
                    body { font-family: Arial, sans-serif; }
                    .qr-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 20px; padding: 20px; }
                    .qr-item { text-align: center; border: 1px solid #ddd; padding: 10px; }
                    .qr-code { max-width: 100px; }
                    @media print { .qr-grid { grid-template-columns: repeat(3, 1fr); } }
                </style>
            </head>
            <body>
                <h2 style="text-align: center;">Product QR Codes</h2>
                <div class="qr-grid">
    `;
    
    qrCodes.forEach((canvas, index) => {
        const container = canvas.closest('.qr-code-container');
        const productId = container.dataset.productId;
        const row = canvas.closest('tr');
        const productName = row.querySelector('td:nth-child(2) strong').textContent;
        
        content += `
            <div class="qr-item">
                <img src="${canvas.toDataURL()}" class="qr-code" alt="QR Code">
                <p><strong>${productName}</strong></p>
                <p>ID: ${productId}</p>
            </div>
        `;
    });
    
    content += `
                </div>
            </body>
        </html>
    `;
    
    printWindow.document.write(content);
    printWindow.document.close();
    printWindow.print();
}

// Initialize QR Code Manager when page loads
let qrManager;
document.addEventListener('DOMContentLoaded', function() {
    qrManager = new QRCodeManager();
});