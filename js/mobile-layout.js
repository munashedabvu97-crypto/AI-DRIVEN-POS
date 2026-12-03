/**
 * Phone layout helper (works with the "Phone layout" section at the end of css/style.css).
 * Labels every table cell with its column heading so that, on small screens, each table row
 * can be shown as a readable card ("Price: $15.00") instead of a squeezed, cut-off table.
 * Desktop layout is unchanged. Add class "no-stack" to a table to opt out.
 */
(function () {
    'use strict';

    const PRIMARY_HINT = /(name|product|user|customer|invoice|item|title|category)/i;

    function headings(table) {
        const row = table.tHead && table.tHead.rows[table.tHead.rows.length - 1];
        if (!row) return null;
        const labels = [];
        for (const th of row.cells) {
            const text = (th.innerText || th.textContent || '').replace(/\s+/g, ' ').trim();
            const span = th.colSpan || 1;
            for (let i = 0; i < span; i++) labels.push(text);
        }
        return labels;
    }

    function labelRow(tr, labels, primaryIndex) {
        if (tr.dataset.mLabelled === '1') return;
        const cells = Array.from(tr.cells);
        if (cells.length === 1 && (cells[0].colSpan || 1) > 1) {
            cells[0].classList.add('m-full'); // "No records found" style rows
            tr.dataset.mLabelled = '1';
            return;
        }
        let col = 0;
        cells.forEach((td) => {
            const label = labels[col] || '';
            if (!td.hasAttribute('data-label')) td.setAttribute('data-label', label);
            if (!label) td.classList.add('m-nolabel');
            if (col === primaryIndex) td.classList.add('m-primary');
            col += td.colSpan || 1;
        });
        tr.dataset.mLabelled = '1';
    }

    function prepare(table) {
        if (table.classList.contains('no-stack') || table.closest('.no-stack, .print-page, .modal')) return;
        const labels = headings(table);
        if (!labels || labels.length < 4) return; // small tables already fit on a phone
        let primaryIndex = labels.findIndex((l) => PRIMARY_HINT.test(l));
        if (primaryIndex < 0) primaryIndex = labels.findIndex((l) => l !== '');
        table.classList.add('m-stack');
        const run = () => Array.from(table.tBodies).forEach((tb) => Array.from(tb.rows).forEach((tr) => labelRow(tr, labels, primaryIndex)));
        run();
        // Rows added later by page scripts (search, filters, live refresh) get labelled too.
        Array.from(table.tBodies).forEach((tb) => new MutationObserver(run).observe(tb, { childList: true }));
    }

    function init() {
        document.querySelectorAll('main table, #mainContent table').forEach(prepare);
        // Tables inserted after load (e.g. reports generated on demand).
        const main = document.getElementById('mainContent') || document.querySelector('main');
        if (main) {
            new MutationObserver((mutations) => {
                for (const m of mutations) {
                    m.addedNodes.forEach((n) => {
                        if (n.nodeType !== 1) return;
                        if (n.tagName === 'TABLE') prepare(n);
                        else n.querySelectorAll && n.querySelectorAll('table:not(.m-stack)').forEach(prepare);
                    });
                }
            }).observe(main, { childList: true, subtree: true });
        }
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();

// Fade the floating chatbot button while the page scrolls (phones only; see css/style.css).
(function () {
    let timer;
    window.addEventListener('scroll', () => {
        if (window.innerWidth > 768) return;
        document.body.classList.add('is-scrolling');
        clearTimeout(timer);
        timer = setTimeout(() => document.body.classList.remove('is-scrolling'), 700);
    }, { passive: true });
})();

/**
 * Camera help: browsers only allow the camera on secure (https://) pages, except on localhost.
 * Returns null when the camera can be used, otherwise a ready-made help box (DOM element) with the
 * exact secure link for this page and what to expect the first time.
 */
window.POSCameraHelp = function () {
    if (window.isSecureContext && navigator.mediaDevices && navigator.mediaDevices.getUserMedia) {
        return null;
    }
    const holder = document.getElementById('posSecureUrl');
    const url = (holder && holder.dataset.url) || ('https://' + location.hostname + location.pathname + location.search);
    const box = document.createElement('div');
    box.className = 'alert alert-warning mt-2 mb-0';
    box.setAttribute('role', 'alert');
    const title = document.createElement('div');
    title.className = 'fw-semibold mb-1';
    title.textContent = '📷 The camera needs the secure version of the POS';
    const text = document.createElement('div');
    text.className = 'small mb-2';
    text.textContent = 'Phone browsers only allow the camera on pages that start with https://. Open this page securely:';
    const link = document.createElement('a');
    link.className = 'btn btn-primary btn-sm mb-2';
    link.href = url;
    link.textContent = 'Open secure version';
    const address = document.createElement('div');
    address.className = 'small mb-2';
    address.style.overflowWrap = 'anywhere';
    address.textContent = url;
    const note = document.createElement('div');
    note.className = 'small text-muted';
    note.textContent = 'The first time, Chrome may say "Your connection is not private" because the security certificate was made by this POS computer. '
        + 'Tap "Advanced", then "Proceed", sign in, and allow the camera. You only need to do this once on each phone.';
    box.append(title, text, link, address, note);
    return box;
};
