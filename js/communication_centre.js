/* Communication Centre — unified Facebook / WhatsApp inbox.
 * All customer content is rendered with textContent (never innerHTML).
 * Nothing is sent without a user pressing Send; AI drafts additionally need an explicit approval tick. */
(function () {
    'use strict';

    const API = 'api/communication.php';
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const shell = document.getElementById('ccShell');
    if (!shell) return;

    const els = {
        items: document.getElementById('ccItems'),
        thread: document.getElementById('ccThread'),
        side: document.getElementById('ccSide'),
        search: document.getElementById('ccSearch'),
    };
    const canReplyGlobal = shell.dataset.canReply === '1';

    const state = {
        platform: 'all',
        filter: 'all',
        q: '',
        conversations: [],
        offset: 0,
        hasMore: false,
        openId: null,
        data: null,
        signature: null,
        serverTime: null,
        ai: null,          // {id, text, analysis}
        quote: [],         // [{product_id, name, quantity}]
        sending: false,
    };

    // ------------------------------------------------------------------ helpers
    function h(tag, attrs, ...children) {
        const el = document.createElement(tag);
        if (attrs) {
            for (const [k, v] of Object.entries(attrs)) {
                if (v === null || v === undefined || v === false) continue;
                if (k === 'class') el.className = v;
                else if (k === 'text') el.textContent = v;
                else if (k.startsWith('on') && typeof v === 'function') el.addEventListener(k.slice(2), v);
                else if (k === 'dataset') Object.assign(el.dataset, v);
                else el.setAttribute(k, v === true ? '' : v);
            }
        }
        for (const c of children.flat()) {
            if (c === null || c === undefined || c === false) continue;
            el.appendChild(typeof c === 'string' || typeof c === 'number' ? document.createTextNode(String(c)) : c);
        }
        return el;
    }
    const icon = (name) => h('i', { class: 'bi bi-' + name, 'aria-hidden': 'true' });

    function toast(message, type) {
        if (window.POS && typeof window.POS.toast === 'function') {
            window.POS.toast(message, type === 'error' ? 'error' : (type || 'info'));
        } else {
            const t = h('div', { class: 'alert alert-' + (type === 'error' ? 'danger' : 'info') + ' position-fixed', style: 'right:16px;bottom:16px;z-index:2000;max-width:360px', role: 'status', text: message });
            document.body.appendChild(t);
            setTimeout(() => t.remove(), 5000);
        }
    }

    async function api(action, params, method) {
        method = method || 'GET';
        let url = API;
        const opts = { method, headers: { 'Accept': 'application/json' }, credentials: 'same-origin' };
        if (method === 'GET') {
            url += '?' + new URLSearchParams({ action, ...(params || {}) }).toString();
        } else {
            opts.headers['X-CSRF-Token'] = csrf;
            if (params instanceof FormData) {
                params.append('action', action);
                opts.body = params;
            } else {
                opts.headers['Content-Type'] = 'application/json';
                opts.body = JSON.stringify({ action, ...(params || {}) });
            }
        }
        const res = await fetch(url, opts);
        let data = {};
        try { data = await res.json(); } catch (e) { data = { error: 'Unexpected server response.' }; }
        if (res.status === 401) { window.location.href = 'login.php'; }
        return { ok: res.ok, status: res.status, data };
    }

    const fmtTime = (iso) => iso ? new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '';
    const fmtDate = (iso) => iso ? new Date(iso).toLocaleDateString([], { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' }) : '';
    const fmtDateTime = (iso) => iso ? new Date(iso).toLocaleString([], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '';
    function fmtListTime(iso) {
        if (!iso) return '';
        const d = new Date(iso);
        const now = new Date();
        if (d.toDateString() === now.toDateString()) return fmtTime(iso);
        if (now - d < 6 * 86400000) return d.toLocaleDateString([], { weekday: 'short' });
        return d.toLocaleDateString([], { day: 'numeric', month: 'short' });
    }
    const initials = (name) => (name || '?').trim().split(/\s+/).slice(0, 2).map((p) => p[0]).join('').toUpperCase() || '?';
    const platformLabel = (c) => c.platform === 'whatsapp' ? 'WhatsApp' : (c.thread_type === 'comment' ? 'Facebook comment' : 'Messenger');

    function avatar(c) {
        return h('div', { class: 'cc-avatar', 'aria-hidden': 'true' }, initials(c.name),
            h('span', { class: 'cc-platform-dot ' + (c.platform === 'whatsapp' ? 'cc-wa' : 'cc-fb') },
                icon(c.platform === 'whatsapp' ? 'whatsapp' : (c.thread_type === 'comment' ? 'chat-left-text' : 'messenger'))));
    }

    function stockClass(p) {
        if (p.availability === 'in stock') return 'cc-stock-in';
        if (p.availability === 'low stock') return 'cc-stock-low';
        return 'cc-stock-out';
    }

    // ------------------------------------------------------------------ list
    async function loadList(append) {
        if (!append) state.offset = 0;
        const res = await api('list', { platform: state.platform, filter: state.filter, q: state.q, offset: state.offset });
        if (!res.ok) {
            els.items.replaceChildren(h('div', { class: 'cc-empty', text: res.data.error || 'Conversations could not be loaded.' }));
            return;
        }
        state.serverTime = state.serverTime || res.data.server_time;
        state.conversations = append ? state.conversations.concat(res.data.conversations) : res.data.conversations;
        state.hasMore = res.data.has_more;
        updateCounts(res.data.counts);
        renderList();
    }

    function updateCounts(counts) {
        document.querySelectorAll('[data-count]').forEach((el) => {
            const v = counts ? counts[el.dataset.count] : 0;
            el.textContent = v ? '(' + v + ')' : '';
        });
        const badge = document.getElementById('ccSidebarBadge');
        if (badge && counts) {
            badge.textContent = counts.unread > 99 ? '99+' : String(counts.unread || '');
            badge.hidden = !counts.unread;
        }
    }

    function renderList() {
        if (!state.conversations.length) {
            els.items.replaceChildren(h('div', { class: 'cc-empty' },
                state.q || state.filter !== 'all' || state.platform !== 'all'
                    ? 'No conversations match these filters.'
                    : 'No customer messages yet. When customers message your connected Facebook Page or WhatsApp number, they appear here automatically.'));
            return;
        }
        const nodes = state.conversations.map((c) => {
            const tags = [];
            tags.push(h('span', { class: 'cc-tag cc-tag-' + c.status, text: c.status }));
            if (c.ai_handover) tags.push(h('span', { class: 'cc-tag cc-tag-handover', title: c.ai_handover_reason || '', text: 'needs staff' }));
            else if (c.ai_mode === 'paused') tags.push(h('span', { class: 'cc-tag', text: 'AI paused' }));
            if (c.from_ad) tags.push(h('span', { class: 'cc-tag', text: 'ad' }));
            if (c.follow_up_status === 'required' || c.follow_up_status === 'scheduled') tags.push(h('span', { class: 'cc-tag', title: c.follow_up_at ? 'Follow up ' + fmtDateTime(c.follow_up_at) : 'Follow-up', text: 'follow-up' }));
            return h('button', {
                type: 'button',
                class: 'cc-item' + (c.unread ? ' unread' : '') + (c.id === state.openId ? ' active' : ''),
                'aria-label': c.name + ', ' + platformLabel(c) + (c.unread ? ', ' + c.unread + ' unread' : ''),
                onclick: () => openConversation(c.id),
            },
                avatar(c),
                h('div', { style: 'min-width:0' },
                    h('div', { class: 'cc-item-name', text: c.name }),
                    h('div', { class: 'cc-item-preview', text: c.preview || platformLabel(c) }),
                    h('div', { class: 'd-flex gap-1 mt-1 flex-wrap' }, tags, c.assigned_name ? h('span', { class: 'cc-tag', title: 'Assigned to', text: '@' + c.assigned_name }) : null)),
                h('div', { class: 'cc-item-meta' },
                    h('span', { text: fmtListTime(c.last_message_at) }),
                    c.unread ? h('span', { class: 'cc-unread-badge', text: String(c.unread) }) : null));
        });
        if (state.hasMore) {
            nodes.push(h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary m-2', onclick: () => { state.offset += 40; loadList(true); }, text: 'Load more' }));
        }
        els.items.replaceChildren(...nodes);
    }

    // ------------------------------------------------------------------ conversation
    async function openConversation(id, keepComposer) {
        if (state.openId !== id) {
            state.ai = null;
            state.quote = [];
            keepComposer = false;
        }
        state.openId = id;
        shell.classList.add('thread-open');
        const url = new URL(window.location.href);
        url.searchParams.set('conversation', id);
        history.replaceState(null, '', url);

        const res = await api('get', { id });
        if (!res.ok) {
            toast(res.data.error || 'Conversation could not be opened.', 'error');
            return;
        }
        state.data = res.data;
        state.signature = res.data.signature;
        const listItem = state.conversations.find((c) => c.id === id);
        if (listItem) listItem.unread = 0;
        renderList();
        renderThread(keepComposer);
        renderSide();
    }

    function renderThread(keepComposer) {
        const d = state.data;
        const c = d.conversation;
        const existingComposer = keepComposer ? els.thread.querySelector('.cc-composer') : null;

        const head = h('div', { class: 'cc-thread-head' },
            h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary cc-back', 'aria-label': 'Back to conversations', onclick: () => { shell.classList.remove('thread-open'); } }, icon('arrow-left')),
            avatar(c),
            h('div', { style: 'min-width:0;flex:1' },
                h('div', { class: 'cc-title', text: c.name }),
                h('div', { class: 'cc-subtitle' },
                    platformLabel(c),
                    c.phone ? ' · ' + c.phone : '',
                    c.account_name ? ' · via ' + c.account_name : '',
                    c.assigned_name ? ' · assigned to ' + c.assigned_name : '')),
            h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', title: 'Mark as unread', 'aria-label': 'Mark as unread', onclick: markUnread }, icon('envelope')),
            h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary cc-info-toggle', 'aria-label': 'Customer details', onclick: () => els.side.classList.toggle('open') }, icon('person-lines-fill')));

        const nodes = [head];
        if (d.ai_autoreply_on && c.thread_type === 'message') {
            const paused = c.ai_mode === 'paused';
            nodes.push(h('div', { class: 'cc-ai-bar' + (c.ai_handover ? ' handover' : '') },
                icon(c.ai_handover ? 'person-raised-hand' : 'stars'), ' ',
                c.ai_handover
                    ? 'The AI assistant handed this customer to staff: ' + (c.ai_handover_reason || 'needs a person') + '. It will stay quiet while you handle it.'
                    : (paused ? 'AI auto-reply is paused for this customer.' : 'AI auto-reply is active for this customer (it stays quiet while staff are replying).'),
                h('button', { type: 'button', class: 'btn btn-sm btn-link p-0 ms-2', onclick: () => post('set_ai', { mode: paused || c.ai_handover ? 'auto' : 'paused' }) },
                    c.ai_handover ? 'Let the AI answer again' : (paused ? 'Resume AI' : 'Pause AI for this customer'))));
        }
        if (c.account_status !== 'connected') {
            nodes.push(h('div', { class: 'alert alert-warning cc-alert-inline', role: 'alert', text: c.account_error || 'This account is not connected. Replies cannot be sent until an administrator reconnects it.' }));
        }
        const w = d.window;
        nodes.push(h('div', { class: 'cc-window' + (w.can_free_text ? '' : ' closed') },
            icon(w.can_free_text ? 'clock' : 'exclamation-triangle'), ' ', w.explanation,
            w.expires_at && w.can_free_text ? ' (until ' + fmtDateTime(w.expires_at) + ')' : ''));

        const messages = h('div', { class: 'cc-messages', id: 'ccMessages', 'aria-live': 'polite' });
        if (d.has_older) {
            messages.appendChild(h('div', { class: 'cc-day', text: 'Showing the latest 150 messages' }));
        }
        let lastDay = '';
        for (const m of d.messages) {
            const day = fmtDate(m.at);
            if (day !== lastDay) {
                messages.appendChild(h('div', { class: 'cc-day', text: day }));
                lastDay = day;
            }
            messages.appendChild(renderMessage(m, c));
        }
        if (!d.messages.length) {
            messages.appendChild(h('div', { class: 'cc-empty', text: 'No messages yet. This conversation was opened from an ad or link.' }));
        }
        nodes.push(messages);

        if (d.can_reply && canReplyGlobal) {
            nodes.push(existingComposer || buildComposer());
        } else {
            nodes.push(h('div', { class: 'cc-window', text: 'You have read-only access to conversations.' }));
        }
        els.thread.replaceChildren(...nodes);
        if (existingComposer) updateComposerState();
        messages.scrollTop = messages.scrollHeight;
    }

    function renderMessage(m, c) {
        if (m.type === 'reaction' || m.type === 'system') {
            return h('div', { class: 'cc-msg ' + m.type, text: (m.direction === 'inbound' ? '' : 'You: ') + (m.body || '') + ' · ' + fmtTime(m.at) });
        }
        const cls = ['cc-msg', m.direction === 'inbound' ? 'in' : 'out'];
        if (m.source === 'external') cls.push('external');
        if (m.status === 'failed') cls.push('failed');
        const parts = [];
        if (m.type === 'comment' || m.type === 'private_reply' || m.type === 'template') {
            parts.push(h('div', { class: 'cc-label', text: m.type === 'comment' ? (m.direction === 'inbound' ? 'Comment' : 'Public reply') : (m.type === 'template' ? 'Template' : 'Private reply') }));
        }
        if (m.referred_product) {
            parts.push(h('div', { class: 'cc-label', text: 'Asked about catalogue item ' + (m.referred_product.product_retailer_id || '') }));
        }
        for (const a of m.attachments) {
            if (a.available && a.mime && a.mime.startsWith('image/')) {
                parts.push(h('a', { href: a.url, target: '_blank', rel: 'noopener' }, h('img', { class: 'cc-media', src: a.url, alt: 'Image from ' + (m.direction === 'inbound' ? 'customer' : 'business'), loading: 'lazy' })));
            } else if (a.available && a.mime && a.mime.startsWith('video/')) {
                parts.push(h('video', { src: a.url, controls: true, preload: 'metadata' }));
            } else if (a.available && a.mime && a.mime.startsWith('audio/')) {
                parts.push(h('audio', { src: a.url, controls: true, preload: 'none' }));
            } else if (a.available) {
                parts.push(h('a', { class: 'cc-file', href: a.url }, icon('paperclip'), a.name || a.type));
            } else {
                parts.push(h('div', { class: 'cc-file' }, icon('exclamation-circle'), (a.type || 'Attachment') + (a.status === 'failed' ? ' could not be downloaded' : ' not stored')));
            }
        }
        if (m.body) parts.push(h('div', { class: 'cc-msg-body', text: m.body }));
        const meta = [fmtTime(m.at)];
        if (m.direction === 'outbound') {
            if (m.sent_by) meta.push(m.sent_by);
            if (m.source === 'pos_ai_approved') meta.push('AI-assisted, approved');
            if (m.source === 'ai_auto') meta.push('🤖 AI auto-reply');
            if (m.source === 'external') meta.push('sent outside POS');
            meta.push({ sending: 'sending…', sent: '✓ sent', delivered: '✓✓ delivered', read: '✓✓ read', failed: '✗ failed' }[m.status] || m.status);
        }
        if (m.edited) meta.push('edited');
        parts.push(h('div', { class: 'cc-msg-meta' }, meta.map((t) => h('span', { text: t }))));
        if (m.status === 'failed' && m.error) {
            parts.push(h('div', { class: 'cc-msg-error', text: m.error }));
            if (m.body) {
                parts.push(h('button', { type: 'button', class: 'btn btn-sm btn-link p-0', onclick: () => { const ta = document.getElementById('ccText'); if (ta) { ta.value = m.body; ta.focus(); } }, text: 'Copy to reply box' }));
            }
        }
        return h('div', { class: cls.join(' ') }, parts);
    }

    // ------------------------------------------------------------------ composer
    function buildComposer() {
        const c = state.data.conversation;
        const isComment = c.thread_type === 'comment';
        const composer = h('form', { class: 'cc-composer', id: 'ccComposer', onsubmit: (e) => { e.preventDefault(); send(); } });

        composer.appendChild(h('div', { id: 'ccAiBox', hidden: true }));
        composer.appendChild(h('div', { id: 'ccTemplateBox', hidden: true }));

        const textarea = h('textarea', { class: 'form-control', id: 'ccText', rows: '3', maxlength: c.platform === 'whatsapp' ? '4096' : '2000', placeholder: isComment ? 'Write a public reply to the comment…' : 'Type your reply…', 'aria-label': 'Reply message' });
        textarea.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); send(); }
        });
        composer.appendChild(textarea);

        const row = h('div', { class: 'cc-composer-row' });
        if (!isComment) {
            const file = h('input', { type: 'file', id: 'ccFile', accept: 'image/jpeg,image/png,application/pdf', hidden: true, onchange: updateComposerState });
            row.appendChild(file);
            row.appendChild(h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', title: 'Attach JPG, PNG or PDF', 'aria-label': 'Attach a file', onclick: () => file.click() }, icon('paperclip')));
            row.appendChild(h('span', { id: 'ccFileName', class: 'small text-muted' }));
        }
        if (c.platform === 'whatsapp') {
            row.appendChild(h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', id: 'ccTemplateBtn', onclick: toggleTemplates }, icon('card-text'), ' Template'));
        }
        row.appendChild(h('input', { type: 'text', class: 'form-control form-control-sm cc-grow', id: 'ccAiInstruction', maxlength: '500', placeholder: 'Optional note for AI (e.g. "offer 10mm thickness")', 'aria-label': 'Instruction for the AI assistant' }));
        row.appendChild(h('button', { type: 'button', class: 'btn btn-sm btn-outline-primary', id: 'ccAiBtn', onclick: requestAi }, icon('stars'), ' AI suggest'));
        composer.appendChild(row);

        const row2 = h('div', { class: 'cc-composer-row' });
        if (isComment) {
            row2.appendChild(h('div', { class: 'form-check form-check-inline small', id: 'ccPrivateWrap' },
                h('input', { class: 'form-check-input', type: 'checkbox', id: 'ccPrivate' }),
                h('label', { class: 'form-check-label', for: 'ccPrivate', text: 'Send as a private Messenger reply (once per comment)' })));
        }
        row2.appendChild(h('div', { class: 'form-check small cc-approve', id: 'ccApproveWrap', hidden: true },
            h('input', { class: 'form-check-input', type: 'checkbox', id: 'ccApprove' }),
            h('label', { class: 'form-check-label', for: 'ccApprove', text: 'I have reviewed this AI-drafted reply and approve sending it' })));
        row2.appendChild(h('span', { class: 'cc-grow' }));
        row2.appendChild(h('button', { type: 'submit', class: 'btn btn-primary btn-sm', id: 'ccSendBtn' }, icon('send'), ' Send'));
        composer.appendChild(row2);
        setTimeout(updateComposerState, 0);
        return composer;
    }

    function updateComposerState() {
        const d = state.data;
        if (!d) return;
        const w = d.window;
        const c = d.conversation;
        const ta = document.getElementById('ccText');
        const send = document.getElementById('ccSendBtn');
        const file = document.getElementById('ccFile');
        const fileName = document.getElementById('ccFileName');
        const priv = document.getElementById('ccPrivateWrap');
        const disconnected = c.account_status === 'disconnected' || c.account_status === 'token_expired';
        if (fileName && file) fileName.textContent = file.files[0] ? file.files[0].name : '';
        if (priv) priv.hidden = !w.private_reply_available;
        const blocked = !w.can_free_text || disconnected;
        if (ta) {
            ta.disabled = blocked;
            if (blocked) ta.placeholder = disconnected ? 'Account disconnected — replies are unavailable.' : (w.requires_template ? 'Window closed — use a template.' : 'Messaging window closed.');
        }
        if (send) send.disabled = blocked || state.sending;
        const approveWrap = document.getElementById('ccApproveWrap');
        if (approveWrap) approveWrap.hidden = !state.ai;
        const send2 = document.getElementById('ccSendBtn');
        if (send2) send2.replaceChildren(icon('send'), state.ai ? ' Approve & send' : ' Send');
    }

    async function send() {
        if (state.sending) return;
        const c = state.data.conversation;
        const ta = document.getElementById('ccText');
        const file = document.getElementById('ccFile');
        const text = ta.value.trim();
        if (!text && !(file && file.files[0])) { toast('Type a message first.', 'error'); ta.focus(); return; }
        const fd = new FormData();
        fd.append('id', c.id);
        fd.append('text', text);
        if (file && file.files[0]) fd.append('file', file.files[0]);
        if (state.ai) {
            const approve = document.getElementById('ccApprove');
            if (!approve.checked) { toast('Tick the approval box to confirm you reviewed the AI-drafted reply.', 'error'); approve.focus(); return; }
            fd.append('ai_suggestion_id', state.ai.id);
            fd.append('ai_approved', '1');
        }
        const priv = document.getElementById('ccPrivate');
        if (priv && priv.checked) fd.append('private_reply', '1');

        state.sending = true;
        updateComposerState();
        const res = await api('send', fd, 'POST');
        state.sending = false;
        if (res.ok && res.data.ok) {
            ta.value = '';
            if (file) file.value = '';
            if (priv) priv.checked = false;
            state.ai = null;
            const box = document.getElementById('ccAiBox');
            if (box) box.hidden = true;
            toast('Reply sent.', 'success');
        } else {
            toast(res.data.error || 'The message could not be sent.', 'error');
        }
        await openConversation(c.id, true);
        updateComposerState();
        loadList();
    }

    async function markUnread() {
        await api('mark_read', { id: state.openId, unread: true }, 'POST');
        toast('Marked as unread.');
        loadList();
    }

    // ------------------------------------------------------------------ AI
    async function requestAi() {
        const btn = document.getElementById('ccAiBtn');
        const instruction = document.getElementById('ccAiInstruction');
        btn.disabled = true;
        btn.replaceChildren(h('span', { class: 'spinner-border spinner-border-sm' }), ' Drafting…');
        const res = await api('ai_suggest', { id: state.openId, instruction: instruction.value }, 'POST');
        btn.disabled = false;
        btn.replaceChildren(icon('stars'), ' AI suggest');
        if (!res.ok) { toast(res.data.error || 'The AI assistant is unavailable.', 'error'); return; }
        const s = res.data.suggestion;
        if (state.ai && state.ai.id !== s.suggestion_id) {
            api('ai_discard', { suggestion_id: state.ai.id }, 'POST');
        }
        state.ai = { id: s.suggestion_id, text: s.reply, analysis: s };
        const ta = document.getElementById('ccText');
        if (!ta.disabled) ta.value = s.reply;
        renderAiBox(s);
        updateComposerState();
        refreshSideProducts();
    }

    function renderAiBox(s) {
        const box = document.getElementById('ccAiBox');
        const list = (title, items, cls) => items && items.length ? [h('h3', { text: title }), h('ul', { class: cls || '' }, items.map((t) => h('li', { text: t })))] : [];
        box.className = 'cc-ai-box';
        box.replaceChildren(
            h('div', { class: 'd-flex align-items-center gap-2 flex-wrap' },
                icon('stars'), h('strong', { text: 'AI draft placed in the reply box — edit it, then approve and send.' }),
                h('span', { class: 'ms-auto small text-muted', text: 'Intent: ' + (s.intent || 'other') + ' · ' + s.model })),
            ...list('Warnings', s.warnings, 'cc-warn'),
            ...list('Verified from POS', s.verified_facts),
            ...list('Needs confirmation', s.needs_confirmation),
            ...list('Suggested follow-up questions', s.follow_up_questions),
            h('div', { class: 'd-flex gap-2 mt-1' },
                h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', onclick: () => { const ta = document.getElementById('ccText'); ta.value = s.reply; }, text: 'Restore draft' }),
                h('button', { type: 'button', class: 'btn btn-sm btn-outline-danger', onclick: discardAi, text: 'Discard AI draft' })));
        box.hidden = false;
    }

    async function discardAi() {
        if (!state.ai) return;
        await api('ai_discard', { suggestion_id: state.ai.id }, 'POST');
        const ta = document.getElementById('ccText');
        if (ta.value.trim() === state.ai.text.trim()) ta.value = '';
        state.ai = null;
        document.getElementById('ccAiBox').hidden = true;
        updateComposerState();
    }

    // ------------------------------------------------------------------ templates (WhatsApp)
    function toggleTemplates() {
        const box = document.getElementById('ccTemplateBox');
        if (!box.hidden) { box.hidden = true; return; }
        const templates = state.data.templates;
        box.className = 'cc-ai-box';
        if (!templates.length) {
            box.replaceChildren(h('div', { text: 'No approved text templates are available. Create templates in WhatsApp Manager, then use "Sync templates" in Communication Settings.' }));
            box.hidden = false;
            return;
        }
        const select = h('select', { class: 'form-select form-select-sm', 'aria-label': 'Template' },
            h('option', { value: '', text: 'Choose an approved template…' }),
            templates.map((t) => h('option', { value: t.id, text: t.name + ' (' + t.language + ', ' + (t.category || '') + ')' })));
        const preview = h('div', { class: 'small my-2', style: 'white-space:pre-wrap' });
        const params = h('div', { class: 'd-grid gap-1' });
        const sendBtn = h('button', { type: 'button', class: 'btn btn-sm btn-primary mt-2', disabled: true, text: 'Send template' });
        select.addEventListener('change', () => {
            const t = templates.find((x) => String(x.id) === select.value);
            preview.textContent = t ? t.body : '';
            params.replaceChildren();
            if (t) {
                for (let i = 1; i <= t.params; i++) {
                    params.appendChild(h('input', { class: 'form-control form-control-sm', maxlength: '500', placeholder: 'Value for {{' + i + '}}', 'aria-label': 'Template value ' + i, dataset: { param: String(i) } }));
                }
            }
            sendBtn.disabled = !t;
        });
        sendBtn.addEventListener('click', async () => {
            const values = [...params.querySelectorAll('input')].map((i) => i.value);
            sendBtn.disabled = true;
            const res = await api('send_template', { id: state.openId, template_id: Number(select.value), params: values }, 'POST');
            sendBtn.disabled = false;
            if (res.ok && res.data.ok) { toast('Template sent.', 'success'); box.hidden = true; }
            else toast(res.data.error || 'Template could not be sent.', 'error');
            await openConversation(state.openId, true);
        });
        box.replaceChildren(h('strong', { text: 'Send an approved WhatsApp template' }), select, preview, params, sendBtn);
        box.hidden = false;
    }

    // ------------------------------------------------------------------ side panel
    function renderSide() {
        const d = state.data;
        const c = d.conversation;
        const canEdit = d.can_reply && canReplyGlobal;
        els.side.hidden = false;
        const sections = [];

        // Customer
        const contactDl = h('dl', null,
            h('dt', { text: 'Name' }), h('dd', { text: d.contact.name || 'Not provided by platform' }),
            h('dt', { text: 'Platform' }), h('dd', { text: platformLabel(c) }),
            d.contact.phone ? [h('dt', { text: 'Phone' }), h('dd', { text: d.contact.phone })] : null,
            h('dt', { text: 'First contact' }), h('dd', { text: fmtDateTime(d.contact.first_seen) }));
        const customerBox = h('div', { class: 'mt-2' });
        if (d.customer) {
            customerBox.append(...[
                h('div', { class: 'small fw-semibold', text: 'Linked POS customer' }),
                h('dl', null,
                    h('dt', { text: 'Customer' }), h('dd', { text: d.customer.name }),
                    d.customer.phone ? [h('dt', { text: 'Phone' }), h('dd', { text: d.customer.phone })] : null,
                    d.customer.email ? [h('dt', { text: 'Email' }), h('dd', { text: d.customer.email })] : null,
                    h('dt', { text: 'Invoices' }), h('dd', { text: String(d.customer.total_invoices) })),
                d.invoices.length ? h('ul', { class: 'small mb-1 ps-3' }, d.invoices.map((i) => h('li', null, h('a', { href: 'view_invoice.php?id=' + i.id, text: i.invoice_number }), ' · ' + Number(i.total_amount).toFixed(2) + ' · ' + i.payment_status))) : null,
                canEdit ? h('button', { type: 'button', class: 'btn btn-sm btn-link p-0', onclick: () => post('unlink_customer', {}), text: 'Unlink customer' }) : null].filter(Boolean));
        } else if (canEdit) {
            customerBox.append(h('div', { class: 'small text-muted mb-1', text: 'Not linked to a POS customer record.' }), customerLinker(d));
        }
        sections.push(h('section', null, h('h2', { text: 'Customer' }), contactDl, customerBox));

        // Conversation management
        if (canEdit) {
            const sel = (field, options, value) => {
                const s = h('select', { class: 'form-select', id: 'cc_' + field }, options.map(([v, t]) => h('option', { value: v, text: t, selected: String(v) === String(value ?? '') })));
                s.addEventListener('change', () => post('update', { [field]: s.value === '' && field === 'assigned_user_id' ? null : s.value }, true));
                return s;
            };
            const followAt = h('input', { type: 'datetime-local', class: 'form-control', id: 'cc_follow_up_at', value: c.follow_up_at ? toLocalInput(c.follow_up_at) : '' });
            followAt.addEventListener('change', () => post('update', { follow_up_at: followAt.value, follow_up_status: followAt.value ? 'scheduled' : c.follow_up_status }, true));
            const notes = h('textarea', { class: 'form-control', id: 'cc_notes', rows: '3', maxlength: '5000', placeholder: 'Internal notes (not sent to the customer)' });
            notes.value = c.notes || '';
            sections.push(h('section', null, h('h2', { text: 'Enquiry management' }),
                h('div', { class: 'd-grid gap-2' },
                    h('div', null, h('label', { for: 'cc_status', text: 'Conversation status' }), sel('status', [['pending', 'Pending reply'], ['replied', 'Replied'], ['closed', 'Closed']], c.status)),
                    h('div', null, h('label', { for: 'cc_assigned_user_id', text: 'Assigned staff' }), sel('assigned_user_id', [['', 'Unassigned'], ...d.staff.map((s) => [s.id, s.username + (s.full_name ? ' (' + s.full_name + ')' : '')])], c.assigned_user_id)),
                    h('div', null, h('label', { for: 'cc_sales_status', text: 'Sales status' }), sel('sales_status', [['new', 'New enquiry'], ['interested', 'Interested'], ['quoted', 'Quoted'], ['won', 'Won (sale made)'], ['lost', 'Lost']], c.sales_status)),
                    h('div', null, h('label', { for: 'cc_follow_up_status', text: 'Follow-up' }), sel('follow_up_status', [['none', 'None'], ['required', 'Required'], ['scheduled', 'Scheduled'], ['done', 'Done']], c.follow_up_status)),
                    h('div', null, h('label', { for: 'cc_follow_up_at', text: 'Follow-up date' }), followAt),
                    h('div', null, h('label', { for: 'cc_notes', text: 'Notes' }), notes,
                        h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary mt-1', onclick: () => post('update', { notes: notes.value }, true), text: 'Save notes' })))));
        }

        // Enquiry source
        const r = c.referral;
        if (r || c.post_permalink) {
            sections.push(h('section', { class: 'cc-referral' }, h('h2', { text: 'Enquiry source' }),
                h('dl', null,
                    r && r.source ? [h('dt', { text: 'Source' }), h('dd', { text: String(r.source).replace(/_/g, ' ').toLowerCase() })] : null,
                    r && r.ad_title ? [h('dt', { text: 'Ad' }), h('dd', { text: r.ad_title })] : null,
                    r && r.ad_body ? [h('dt', { text: 'Ad text' }), h('dd', { text: r.ad_body })] : null,
                    r && r.ad_id ? [h('dt', { text: 'Ad ID' }), h('dd', { text: r.ad_id })] : null,
                    r && r.ref ? [h('dt', { text: 'Ref' }), h('dd', { text: r.ref })] : null,
                    c.post_excerpt ? [h('dt', { text: 'Post' }), h('dd', { text: c.post_excerpt })] : null),
                safeLink(c.post_permalink || (r && (r.permalink_url || r.source_url)), 'Open post / ad on Facebook'),
                safeLink(r && r.photo_url, 'View ad image')));
        }

        // Products
        const productsBox = h('div', { id: 'ccProducts' });
        sections.push(h('section', null, h('h2', { text: 'Related products (live POS data)' }), productsBox, canEdit ? productSearch() : null,
            canEdit && d.catalogue_url ? h('button', { type: 'button', class: 'btn btn-sm btn-outline-primary mt-2 w-100', onclick: () => insertIntoReply('You can view our products with photos here: ' + d.catalogue_url) }, icon('shop'), ' Insert catalogue link') : null));

        // Quote builder
        if (canEdit) {
            sections.push(h('section', null, h('h2', { text: 'Quotation' }), h('div', { id: 'ccQuote' })));
        }
        els.side.replaceChildren(...sections);
        renderProducts(d.products);
        renderQuote();
    }

    function safeLink(url, label) {
        if (!url || !/^https:\/\//i.test(url)) return null;
        return h('div', null, h('a', { href: url, target: '_blank', rel: 'noopener noreferrer' }, icon('box-arrow-up-right'), ' ' + label));
    }

    function toLocalInput(iso) {
        const d = new Date(iso);
        const pad = (n) => String(n).padStart(2, '0');
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + 'T' + pad(d.getHours()) + ':' + pad(d.getMinutes());
    }

    function productLine(p) {
        const stock = p.availability === 'in stock' || p.availability === 'low stock' ? p.stock_quantity + ' in stock' : p.availability;
        return p.name + ' — ' + p.currency + ' ' + p.unit_price + ' each, ' + stock + '.';
    }

    function insertIntoReply(text) {
        const ta = document.getElementById('ccText');
        if (!ta || ta.disabled) { toast('The reply box is not available for this conversation.', 'error'); return; }
        const start = ta.selectionStart ?? ta.value.length;
        const before = ta.value.slice(0, start);
        const sep = before && !before.endsWith('\n') ? '\n' : '';
        ta.value = before + sep + text + ta.value.slice(ta.selectionEnd ?? start);
        ta.focus();
        els.side.classList.remove('open');
    }

    function renderProducts(products) {
        const box = document.getElementById('ccProducts');
        if (!box) return;
        const canEdit = state.data.can_reply && canReplyGlobal;
        if (!products.length) {
            box.replaceChildren(h('div', { class: 'small text-muted', text: 'No products linked yet. Search the inventory below or use AI suggest.' }));
            return;
        }
        box.replaceChildren(...products.map((p) => h('div', { class: 'cc-product' + (p.has_photo ? ' has-thumb' : '') },
            p.has_photo ? productThumb(p) : null,
            h('div', null,
                h('div', { class: 'cc-product-name', text: p.name }),
                h('div', { class: 'cc-product-meta' },
                    p.currency + ' ' + p.unit_price + ' · ',
                    h('span', { class: stockClass(p), text: p.stock_quantity + ' in stock (' + p.availability + ')' }),
                    p.category ? ' · ' + p.category : '',
                    p.source && p.source !== 'manual' ? ' · via ' + p.source : '')),
            canEdit ? h('div', { class: 'cc-product-actions' },
                h('button', { type: 'button', class: 'btn btn-outline-primary', title: 'Insert price & stock into reply', 'aria-label': 'Insert ' + p.name + ' into reply', onclick: () => insertIntoReply(productLine(p)) }, icon('reply')),
                p.has_photo ? h('button', { type: 'button', class: 'btn btn-outline-success', title: 'Send this product photo to the customer', 'aria-label': 'Send photo of ' + p.name, onclick: (e) => sendProductPhoto(p, e.currentTarget) }, icon('image')) : null,
                h('button', { type: 'button', class: 'btn btn-outline-secondary', title: 'Add to quotation', 'aria-label': 'Add ' + p.name + ' to quotation', onclick: () => addToQuote(p) }, icon('calculator')),
                h('button', { type: 'button', class: 'btn btn-outline-danger', title: 'Remove from conversation', 'aria-label': 'Remove ' + p.name, onclick: () => post('remove_product', { product_id: p.product_id }) }, icon('x'))) : null)));
    }

    function productThumb(p) {
        return h('img', { class: 'cc-thumb', src: 'catalogue_image.php?id=' + p.product_id + '&size=thumb', alt: '', loading: 'lazy' });
    }

    async function sendProductPhoto(p, btn) {
        // Two-click confirmation: the first click arms the button, the second sends.
        if (btn.dataset.armed !== '1') {
            btn.dataset.armed = '1';
            btn.replaceChildren(icon('send'), ' Send?');
            setTimeout(() => { if (btn.isConnected) { btn.dataset.armed = ''; btn.replaceChildren(icon('image')); } }, 4000);
            return;
        }
        btn.disabled = true;
        const res = await api('send_product_photo', { id: state.openId, product_id: p.product_id }, 'POST');
        btn.disabled = false;
        if (res.ok && res.data.ok) toast('Photo of ' + p.name + ' sent.', 'success');
        else toast(res.data.error || 'The photo could not be sent.', 'error');
        await openConversation(state.openId, true);
    }

    async function refreshSideProducts() {
        const res = await api('get', { id: state.openId });
        if (res.ok) {
            state.data.products = res.data.products;
            renderProducts(res.data.products);
        }
    }

    function productSearch() {
        const input = h('input', { type: 'search', class: 'form-control mt-2', placeholder: 'Search inventory (name, barcode, category)', 'aria-label': 'Search inventory' });
        const results = h('div', { class: 'mt-1' });
        let timer;
        input.addEventListener('input', () => {
            clearTimeout(timer);
            timer = setTimeout(async () => {
                const q = input.value.trim();
                if (q.length < 2) { results.replaceChildren(); return; }
                const res = await api('search_products', { q });
                const items = res.ok ? res.data.products : [];
                results.replaceChildren(...(items.length ? items.map((p) => h('div', { class: 'cc-product' + (p.has_photo ? ' has-thumb' : '') },
                    p.has_photo ? productThumb(p) : null,
                    h('div', null, h('div', { class: 'cc-product-name', text: p.name }),
                        h('div', { class: 'cc-product-meta' }, p.currency + ' ' + p.unit_price + ' · ', h('span', { class: stockClass(p), text: p.stock_quantity + ' in stock (' + p.availability + ')' }))),
                    h('div', { class: 'cc-product-actions' },
                        h('button', { type: 'button', class: 'btn btn-outline-primary', title: 'Insert into reply', 'aria-label': 'Insert ' + p.name + ' into reply', onclick: () => insertIntoReply(productLine(p)) }, icon('reply')),
                        p.has_photo ? h('button', { type: 'button', class: 'btn btn-outline-success', title: 'Send this product photo to the customer', 'aria-label': 'Send photo of ' + p.name, onclick: (e) => sendProductPhoto(p, e.currentTarget) }, icon('image')) : null,
                        h('button', { type: 'button', class: 'btn btn-outline-success', title: 'Link to this conversation', 'aria-label': 'Link ' + p.name, onclick: () => { post('add_product', { product_id: p.product_id }); input.value = ''; results.replaceChildren(); } }, icon('plus')))))
                    : [h('div', { class: 'small text-muted', text: 'No products found.' })]));
            }, 250);
        });
        return h('div', null, input, results);
    }

    function addToQuote(p) {
        if (!state.quote.find((q) => q.product_id === p.product_id)) {
            state.quote.push({ product_id: p.product_id, name: p.name, quantity: 1 });
        }
        renderQuote();
    }

    function renderQuote() {
        const box = document.getElementById('ccQuote');
        if (!box) return;
        if (!state.quote.length) {
            box.replaceChildren(h('div', { class: 'small text-muted', text: 'Use the calculator button on a product to build a quotation from POS prices.' }));
            return;
        }
        const rows = state.quote.map((q, i) => {
            const qty = h('input', { type: 'number', class: 'form-control form-control-sm', min: '0.001', step: 'any', value: String(q.quantity), 'aria-label': 'Quantity for ' + q.name });
            qty.addEventListener('input', () => { q.quantity = Number(qty.value); });
            return h('div', { class: 'cc-quote-row' }, h('span', { text: q.name }), qty,
                h('button', { type: 'button', class: 'btn btn-sm btn-outline-danger', 'aria-label': 'Remove ' + q.name, onclick: () => { state.quote.splice(i, 1); renderQuote(); } }, icon('x')));
        });
        const out = h('div', { class: 'small mt-1' });
        box.replaceChildren(...rows, h('button', {
            type: 'button', class: 'btn btn-sm btn-primary', onclick: async () => {
                const res = await api('build_quote', { id: state.openId, items: state.quote.map((q) => ({ product_id: q.product_id, quantity: q.quantity })) }, 'POST');
                if (!res.ok) { toast(res.data.error || 'Quotation could not be prepared.', 'error'); return; }
                const qt = res.data.quote;
                out.replaceChildren(h('div', { class: 'fw-semibold', text: 'Total: ' + qt.currency + ' ' + qt.total.toFixed(2) }),
                    qt.warnings.length ? h('ul', { class: 'cc-warn ps-3 mb-1' }, qt.warnings.map((w) => h('li', { class: 'cc-stock-low', text: w }))) : null);
                insertIntoReply(qt.text);
                refreshSideProducts();
                toast('Quotation inserted into the reply box for review.');
            },
        }, icon('calculator'), ' Insert quotation into reply'), out);
    }

    function customerLinker(d) {
        const wrap = h('div', { class: 'd-grid gap-1' });
        const search = h('input', { type: 'search', class: 'form-control', placeholder: 'Find existing customer', 'aria-label': 'Find existing customer' });
        const results = h('div');
        let timer;
        search.addEventListener('input', () => {
            clearTimeout(timer);
            timer = setTimeout(async () => {
                const q = search.value.trim();
                if (q.length < 2) { results.replaceChildren(); return; }
                const res = await api('search_customers', { q });
                const items = res.ok ? res.data.customers : [];
                results.replaceChildren(...(items.length ? items.map((cu) => h('div', { class: 'd-flex justify-content-between align-items-center small py-1' },
                    h('span', { text: cu.name + (cu.phone ? ' · ' + cu.phone : '') }),
                    h('button', { type: 'button', class: 'btn btn-sm btn-outline-success', onclick: () => post('link_customer', { customer_id: cu.id }), text: 'Link' })))
                    : [h('div', { class: 'small text-muted', text: 'No matching customers.' })]));
            }, 250);
        });
        const form = h('form', { class: 'd-grid gap-1 mt-1 d-none' }); // d-none (not [hidden]): Bootstrap's d-grid would override [hidden]
        const name = h('input', { class: 'form-control', placeholder: 'Name', 'aria-label': 'Customer name', required: true, maxlength: '255', value: d.contact.name || '' });
        const phone = h('input', { class: 'form-control', placeholder: 'Phone', 'aria-label': 'Customer phone', maxlength: '30', value: d.contact.phone || '' });
        const email = h('input', { class: 'form-control', type: 'email', placeholder: 'Email (optional)', 'aria-label': 'Customer email', maxlength: '255' });
        const dup = h('div', { class: 'small' });
        form.append(name, phone, email, dup, h('button', { type: 'submit', class: 'btn btn-sm btn-primary', text: 'Create customer record' }));
        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            const payload = { id: state.openId, name: name.value, phone: phone.value, email: email.value, confirm_new: form.dataset.confirm === '1' };
            const res = await api('create_customer', payload, 'POST');
            if (res.status === 409) {
                form.dataset.confirm = '1';
                dup.replaceChildren(h('div', { class: 'text-warning', text: res.data.error }),
                    ...res.data.matches.map((m) => h('div', { class: 'd-flex justify-content-between align-items-center' },
                        h('span', { text: m.name + (m.phone ? ' · ' + m.phone : '') }),
                        h('button', { type: 'button', class: 'btn btn-sm btn-outline-success', onclick: () => post('link_customer', { customer_id: m.id }), text: 'Link this' }))),
                    h('div', { class: 'text-muted', text: 'Press "Create customer record" again to create a new record anyway.' }));
                return;
            }
            if (!res.ok) { toast(res.data.error || 'Customer could not be created.', 'error'); return; }
            toast('Customer record created and linked.', 'success');
            openConversation(state.openId, true);
        });
        wrap.append(search, results, h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', onclick: () => { form.classList.toggle('d-none'); }, text: 'Create new customer from this contact' }), form);
        return wrap;
    }

    async function post(action, params, quiet) {
        const res = await api(action, { id: state.openId, ...params }, 'POST');
        if (!res.ok) { toast(res.data.error || 'The change could not be saved.', 'error'); return; }
        if (!quiet) toast('Saved.');
        await openConversation(state.openId, true);
        loadList();
    }

    // ------------------------------------------------------------------ polling
    async function poll() {
        if (document.hidden) return;
        const res = await api('poll', { since: state.serverTime || '', open_id: state.openId || '' });
        if (!res.ok) return;
        state.serverTime = res.data.server_time;
        const badge = document.getElementById('ccSidebarBadge');
        if (badge) { badge.textContent = String(res.data.unread_conversations || ''); badge.hidden = !res.data.unread_conversations; }
        if (res.data.changed.length) loadList();
        if (state.openId && res.data.open_signature && res.data.open_signature !== state.signature) {
            const typing = document.activeElement && els.side.contains(document.activeElement);
            const r = await api('get', { id: state.openId });
            if (r.ok) {
                state.data = r.data;
                state.signature = r.data.signature;
                renderThread(true);
                if (!typing) renderSide();
            }
        }
    }

    // ------------------------------------------------------------------ init
    document.querySelectorAll('.cc-tab').forEach((b) => b.addEventListener('click', () => {
        document.querySelectorAll('.cc-tab').forEach((x) => x.classList.toggle('active', x === b));
        state.platform = b.dataset.platform;
        loadList();
    }));
    document.querySelectorAll('.cc-chip').forEach((b) => b.addEventListener('click', () => {
        document.querySelectorAll('.cc-chip').forEach((x) => x.classList.toggle('active', x === b));
        state.filter = b.dataset.filter;
        loadList();
    }));
    let searchTimer;
    els.search.addEventListener('input', () => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => { state.q = els.search.value.trim(); loadList(); }, 300);
    });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') els.side.classList.remove('open'); });

    loadList().then(() => {
        const initial = Number(new URLSearchParams(window.location.search).get('conversation'));
        if (initial) openConversation(initial);
    });
    setInterval(poll, 8000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });
})();
