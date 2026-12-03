/* Communication Settings (administrators). Tokens typed here are sent once over the same-origin session to the
 * server, verified with Meta and stored encrypted; they are never displayed again. */
(function () {
    'use strict';

    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const pageStatus = document.getElementById('csStatus');
    const bs = window.bootstrap;

    // ------------------------------------------------------------------ messages
    /** Show a message next to where the user acted: inside the open window, or at the top of the page. */
    function show(message, type, warnings, origin) {
        const modal = origin ? origin.closest('.modal') : null;
        let box = pageStatus;
        if (modal) {
            box = modal.querySelector('.cs-modal-status');
            if (!box) {
                box = document.createElement('div');
                box.className = 'cs-modal-status';
                box.setAttribute('role', 'status');
                modal.querySelector('.modal-body').prepend(box);
            }
        }
        box.className = (modal ? 'cs-modal-status ' : '') + 'alert alert-' + (type || 'info');
        box.replaceChildren(document.createTextNode(message));
        if (warnings && warnings.length) {
            const ul = document.createElement('ul');
            ul.className = 'mb-0 mt-2 small';
            warnings.forEach((w) => { const li = document.createElement('li'); li.textContent = w; ul.appendChild(li); });
            box.appendChild(ul);
        }
        box.hidden = false;
        box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    function busy(button, on, label) {
        if (!button) return;
        if (on) {
            button.dataset.label = button.innerHTML;
            button.disabled = true;
            button.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>' + (label || 'Working…');
        } else {
            button.disabled = false;
            if (button.dataset.label) button.innerHTML = button.dataset.label;
        }
    }

    async function call(action, payload, button, busyLabel) {
        busy(button, true, busyLabel);
        try {
            const res = await fetch('api/communication_admin.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrf },
                body: JSON.stringify({ action, ...(payload || {}) }),
            });
            let data = {};
            try { data = await res.json(); } catch (e) { data = { error: 'Unexpected server response.' }; }
            if (!res.ok || data.ok === false) {
                show(data.error || data.message || 'The request failed.', 'danger', data.warnings, button);
                if (data.reload) reloadSoon(5000); // the server changed what the page should show (message kept for after reload)
                return null;
            }
            return data;
        } catch (e) {
            show('The server could not be reached.', 'danger', null, button);
            return null;
        } finally {
            busy(button, false);
        }
    }

    function reloadSoon(delay) {
        setTimeout(() => window.location.reload(), delay || 1500);
    }

    // ------------------------------------------------------------------ confirmation window
    const confirmModalEl = document.getElementById('csConfirmModal');
    const confirmModal = confirmModalEl && bs ? bs.Modal.getOrCreateInstance(confirmModalEl) : null;
    let confirmAction = null;
    function confirmThen(button, run) {
        if (!button.dataset.confirm || !confirmModal) { run(); return; }
        document.getElementById('csConfirmTitle').textContent = button.dataset.confirmTitle || 'Are you sure?';
        document.getElementById('csConfirmText').textContent = button.dataset.confirm;
        confirmAction = run;
        // Close any window the button sits in, so the confirmation is not stacked on top of it.
        const parent = button.closest('.modal');
        if (parent && bs) bs.Modal.getOrCreateInstance(parent).hide();
        confirmModal.show();
    }
    if (confirmModalEl) {
        document.getElementById('csConfirmOk').addEventListener('click', () => {
            const run = confirmAction;
            confirmAction = null;
            confirmModal.hide();
            if (run) run();
        });
    }

    // ------------------------------------------------------------------ action buttons
    const busyLabels = {
        check: 'Checking…', disconnect: 'Disconnecting…', fix_delivery: 'Talking to Meta…', sync_templates: 'Syncing…',
        retry_failed: 'Retrying…', fb_select_page: 'Connecting…',
    };
    document.querySelectorAll('[data-action]').forEach((button) => {
        button.addEventListener('click', () => confirmThen(button, async () => {
            const action = button.dataset.action;
            const payload = {};
            if (button.dataset.account) payload.account_id = Number(button.dataset.account);
            if (button.dataset.pageId) payload.page_id = button.dataset.pageId;
            if (button.dataset.platform) payload.platform = button.dataset.platform;
            if (button.dataset.replace === '1') payload.replace_other = true;
            const data = await call(action, payload, button, busyLabels[action]);
            if (!data) return;
            const ok = data.ok !== false;
            show(data.message || 'Done.', ok ? (data.warnings && data.warnings.length ? 'warning' : 'success') : 'warning', data.warnings, button);
            reloadSoon(data.warnings && data.warnings.length ? 4000 : 1500);
        }));
    });

    const human = document.getElementById('humanAgent');
    if (human) {
        human.addEventListener('change', async () => {
            const data = await call('set_human_agent', { account_id: Number(human.dataset.account), enabled: human.checked }, null);
            if (data) show('Human Agent tag ' + (human.checked ? 'turned on.' : 'turned off.'), 'success', null, human);
            else human.checked = !human.checked;
        });
    }

    // ------------------------------------------------------------------ connect forms
    const fbForm = document.getElementById('fbManualForm');
    if (fbForm) {
        fbForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const button = fbForm.querySelector('button[type="submit"]');
            const data = await call('fb_manual_token', { token: fbForm.token.value.trim() }, button, 'Checking with Meta…');
            fbForm.token.value = '';
            if (data) { show(data.message, data.warnings && data.warnings.length ? 'warning' : 'success', data.warnings, button); reloadSoon(3500); }
        });
    }

    const waForm = document.getElementById('waForm');
    if (waForm) {
        waForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const button = waForm.querySelector('button[type="submit"]');
            const data = await call('wa_save', {
                phone_number_id: waForm.phone_number_id.value.trim(),
                waba_id: waForm.waba_id.value.trim(),
                token: waForm.token.value.trim(),
            }, button, 'Checking with Meta…');
            waForm.token.value = '';
            if (data) { show(data.message, data.warnings && data.warnings.length ? 'warning' : 'success', data.warnings, button); reloadSoon(3500); }
        });
    }

    // Meta app setup (App ID / secret and public address)
    const setupForm = document.getElementById('setupForm');
    if (setupForm) {
        setupForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const value = (name) => (setupForm.elements[name] ? setupForm.elements[name].value.trim() : '');
            const button = setupForm.querySelector('button[type="submit"]');
            const payload = { app_id: value('app_id'), app_secret: value('app_secret'), base_url: value('base_url') };
            if (setupForm.elements.login_config_id) payload.login_config_id = value('login_config_id');
            const data = await call('save_meta_app', payload, button, 'Checking with Facebook…');
            if (setupForm.elements.app_secret) setupForm.elements.app_secret.value = '';
            if (data) {
                const warn = data.warnings && data.warnings.length;
                show(data.message, warn ? 'warning' : 'success', data.warnings, button);
                reloadSoon(warn ? 6000 : 2000);
            }
        });
    }
    // A Connect button that needs the setup first explains why the setup window opened
    // (and, for Facebook's Login configuration ID, puts the cursor in that box).
    const setupModalEl = document.getElementById('setupModal');
    const setupNote = document.getElementById('setupNote');
    const setupNoteDefault = setupNote ? setupNote.textContent : '';
    const prepareSetup = (source) => {
        if (setupNote) {
            setupNote.textContent = (source && source.dataset.setupNoteText) || setupNoteDefault;
            setupNote.hidden = false;
        }
        const focusId = source && source.dataset.setupFocus;
        if (focusId && setupModalEl) {
            setupModalEl.addEventListener('shown.bs.modal', () => {
                const field = document.getElementById(focusId);
                if (field) { field.scrollIntoView({ block: 'center' }); field.focus(); }
            }, { once: true });
        }
    };
    document.querySelectorAll('[data-setup-note]').forEach((button) => {
        button.addEventListener('click', () => prepareSetup(button));
    });
    // Sent back from Connect Facebook because a step is missing: open the setup window at that step.
    if (setupModalEl && setupModalEl.dataset.autoOpen && window.bootstrap) {
        prepareSetup(setupModalEl);
        bootstrap.Modal.getOrCreateInstance(setupModalEl).show();
    }

    // ------------------------------------------------------------------ automatic replies, business, staff
    const openaiForm = document.getElementById('openaiForm');
    if (openaiForm) {
        openaiForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const key = openaiForm.elements.openai_key.value.trim();
            const button = openaiForm.querySelector('button[type="submit"]');
            if (!key) { show('Paste your OpenAI key first.', 'warning', null, button); return; }
            const data = await call('save_meta_app', { openai_key: key }, button, 'Saving…');
            openaiForm.elements.openai_key.value = '';
            if (data) { show(data.message, 'success', null, button); reloadSoon(1500); }
        });
        const clear = document.getElementById('openaiClear');
        if (clear) {
            clear.addEventListener('click', () => confirmThen(clear, async () => {
                const data = await call('save_meta_app', { clear_openai_key: true }, clear, 'Removing…');
                if (data) { show(data.message, 'success', null, clear); reloadSoon(1200); }
            }));
        }
    }

    const aiForm = document.getElementById('aiForm');
    if (aiForm) {
        aiForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const fd = new FormData(aiForm);
            const payload = {
                ai_autoreply_enabled: fd.get('ai_autoreply_enabled') === '1',
                ai_webchat_enabled: fd.get('ai_webchat_enabled') === '1',
                ai_autoreply_mode: fd.get('ai_autoreply_mode'),
                ai_hours_start: fd.get('ai_hours_start'),
                ai_hours_end: fd.get('ai_hours_end'),
                ai_hours_days: fd.getAll('ai_hours_days[]').map(Number),
                ai_timezone: fd.get('ai_timezone'),
                ai_assistant_name: fd.get('ai_assistant_name'),
                ai_max_per_hour: Number(fd.get('ai_max_per_hour')),
            };
            const button = aiForm.querySelector('button[type="submit"]');
            const data = await call('save_ai_settings', payload, button, 'Saving…');
            if (data) { show(data.message, 'success', null, button); reloadSoon(1200); }
        });
    }

    const bizForm = document.getElementById('bizForm');
    if (bizForm) {
        bizForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const payload = Object.fromEntries(new FormData(bizForm).entries());
            const button = bizForm.querySelector('button[type="submit"]');
            const data = await call('save_business_info', payload, button, 'Saving…');
            if (data) show(data.message, 'success', null, button);
        });
    }

    document.querySelectorAll('[data-staff]').forEach((select) => {
        let current = select.value;
        select.addEventListener('change', async () => {
            const data = await call('set_staff_access', { user_id: Number(select.dataset.staff), level: select.value }, null);
            if (data) { show(data.message, 'success', null, select); current = select.value; }
            else select.value = current;
        });
    });

    // ------------------------------------------------------------------ small helpers
    document.querySelectorAll('[data-copy]').forEach((button) => {
        button.addEventListener('click', async () => {
            const input = document.getElementById(button.dataset.copy);
            try { await navigator.clipboard.writeText(input.value); button.textContent = 'Copied'; }
            catch (e) { input.select(); button.textContent = 'Press Ctrl+C'; }
            setTimeout(() => { button.textContent = 'Copy'; }, 2000);
        });
    });

    // Stored times are on the server clock; show them in this computer's local time.
    document.querySelectorAll('time.cs-local').forEach((t) => {
        const d = new Date(t.getAttribute('datetime'));
        if (!isNaN(d)) t.textContent = d.toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
    });

    // ------------------------------------------------------------------ tabs ↔ address bar
    const tabFor = { connections: 'tab-connections', setup: 'tab-connections', facebook: 'tab-connections', whatsapp: 'tab-connections',
        replies: 'tab-replies', 'ai-assistant': 'tab-replies', business: 'tab-business', staff: 'tab-staff' };
    function openFromHash() {
        const hash = decodeURIComponent((window.location.hash || '').slice(1));
        const tabId = tabFor[hash];
        if (!tabId || !bs) return;
        bs.Tab.getOrCreateInstance(document.getElementById(tabId)).show();
        const target = document.getElementById(hash);
        if (target && tabId === 'tab-connections' && hash !== 'connections') {
            setTimeout(() => target.scrollIntoView({ behavior: 'smooth', block: 'start' }), 150);
        }
    }
    document.querySelectorAll('.cs-tab').forEach((tab) => {
        tab.addEventListener('shown.bs.tab', () => {
            if (history.replaceState) history.replaceState(null, '', '#' + tab.dataset.hash);
        });
    });
    window.addEventListener('hashchange', openFromHash);
    openFromHash();
})();
