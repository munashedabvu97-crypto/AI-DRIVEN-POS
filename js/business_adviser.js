(function () {
    'use strict';

    const endpoint = 'ai/business_adviser.php';
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const statusBox = document.getElementById('adviserStatus');
    const profileForm = document.getElementById('businessProfileForm');
    const questionForm = document.getElementById('askAdviserForm');
    let asking = false;

    function showStatus(message, isError) {
        statusBox.textContent = message;
        statusBox.className = isError ? 'alert alert-warning' : 'alert alert-info';
        statusBox.hidden = !message;
    }

    function formatAmount(value, currency) {
        if (value === null || value === undefined || !Number.isFinite(Number(value))) {
            return 'Not available';
        }
        const amount = Number(value);
        try {
            if (currency === 'OTHER') return `OTHER ${amount.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
            return new Intl.NumberFormat(undefined, {
                style: 'currency',
                currency,
                maximumFractionDigits: 2
            }).format(amount);
        } catch {
            return `${currency} ${amount.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
        }
    }

    function appendListItem(list, text) {
        const item = document.createElement('li');
        item.textContent = text;
        list.appendChild(item);
    }

    function setText(id, text) {
        document.getElementById(id).textContent = text;
    }

    function displayMetrics(metrics) {
        const currency = metrics.currency || 'USD';
        const inventory = metrics.inventory;
        const sales = metrics.sales;
        const o = metrics.overview;

        const since = o.counts_from;
        setText('figuresScope', since
            ? `Counting sales from ${new Date(since.replace(' ', 'T')).toLocaleString()}. Earlier records are kept.`
            : 'Counting all recorded sales.');
        const showAll = document.getElementById('showAllFigures');
        if (showAll) showAll.hidden = !since;

        setText('ovRevenue', formatAmount(o.total_revenue, currency));
        if (document.getElementById('ovRevenueNote')) setText('ovRevenueNote', since ? 'Sales since the last reset' : 'All recorded sales');
        setText('ovGrowth', o.sales_growth_percent === null
            ? 'Not available'
            : `${o.sales_growth_percent >= 0 ? '+' : '−'}${Math.abs(o.sales_growth_percent).toFixed(1)}%`);
        setText('ovGrowthNote', o.sales_growth_percent === null
            ? `No sales in the 30 days before. Last 30 days: ${formatAmount(o.revenue_last_30_days, currency)}.`
            : `Last 30 days: ${formatAmount(o.revenue_last_30_days, currency)}, against the 30 before.`);
        setText('ovExpenses', 'Not recorded');
        setText('ovGross', o.gross_profit_last_30_days === null ? 'Not available' : formatAmount(o.gross_profit_last_30_days, currency));
        setText('ovNet', 'Not available');
        setText('ovStock', formatAmount(o.stock_value_retail, currency));
        setText('ovStockNote', `At cost: ${formatAmount(o.stock_value_cost, currency)} · ${inventory.units_in_stock.toLocaleString()} units`);

        const owed = o.outstanding_payments;
        setText('ovOwed', formatAmount(owed.amount, currency));
        let owedNote = `${owed.unpaid_invoices.toLocaleString()} unpaid invoice(s)`;
        if (owed.partial_invoices > 0) owedNote += `, plus ${owed.partial_invoices} part-paid (amount not recorded)`;
        setText('ovOwedNote', owedNote);

        const health = o.health;
        setText('ovHealth', health.rating);
        setText('healthBadge', health.rating);
        const badge = document.getElementById('healthBadge');
        badge.className = 'badge fs-6 fw-normal ' + ({
            'Healthy': 'text-bg-success',
            'Watch': 'text-bg-warning',
            'At risk': 'text-bg-danger'
        }[health.rating] || 'text-bg-secondary');
        const reasons = document.getElementById('ovHealthReasons');
        reasons.replaceChildren();
        [...health.risks, ...health.watch].forEach((text) => appendListItem(reasons, text));
        if (!reasons.children.length) appendListItem(reasons, 'Sales, stock and payments look in order.');

        setText('stockSummary', inventory.active_products === 0
            ? 'No active products are for sale yet.'
            : `${inventory.low_stock_products} low on stock, ${inventory.out_of_stock_products} out of stock.`);
        const lowStockList = document.getElementById('lowStockProducts');
        lowStockList.replaceChildren();
        if (metrics.low_stock_products.length === 0) {
            appendListItem(lowStockList, 'Nothing is at or below its reorder level.');
        } else {
            metrics.low_stock_products.forEach(product => {
                appendListItem(lowStockList, `${product.product_name}: ${product.stock_quantity} in stock (reorder at ${product.reorder_level})`);
            });
        }

        const topProducts = document.getElementById('topProducts');
        topProducts.replaceChildren();
        if (metrics.top_products_last_30_days.length === 0) {
            appendListItem(topProducts, 'No sales were recorded in the last 30 days.');
        } else {
            metrics.top_products_last_30_days.forEach(product => {
                appendListItem(
                    topProducts,
                    `${product.product_name}: ${Number(product.units_sold).toLocaleString()} units, ${formatAmount(product.recorded_revenue, currency)}`
                );
            });
        }
    }

    function fillProfile(profile) {
        for (const field of [
            'business_type', 'location', 'offerings', 'target_customers', 'investment_budget',
            'challenges', 'short_term_goals', 'long_term_goals', 'currency'
        ]) {
            const element = profileForm.elements.namedItem(field);
            if (element) element.value = profile[field] ?? (field === 'currency' ? 'USD' : '');
        }
    }

    async function loadDashboard() {
        const refresh = document.getElementById('refreshAdviser');
        refresh.disabled = true;
        showStatus('Loading the latest POS figures…', false);
        try {
            const response = await fetch(endpoint, { headers: { Accept: 'application/json' } });
            const payload = await response.json();
            if (!response.ok) throw new Error(payload.error || 'Could not load the adviser dashboard.');
            displayMetrics(payload.metrics);
            if (payload.reset_security) renderResetSecurity(payload.reset_security);
            fillProfile(payload.profile);
            const notices = [];
            if (!payload.openai_configured) {
                notices.push('The AI adviser needs a server-side OPENAI_API_KEY before it can answer questions.');
            }
            if (payload.metrics.inventory.active_products === 0) {
                notices.push('There are no active products, so current inventory advice is limited until products are restored or added.');
            }
            showStatus(notices.length ? notices.join(' ') : 'Dashboard figures are ready. The AI adviser is configured.', notices.length > 0);
        } catch (error) {
            showStatus(error.message || 'Could not load the adviser dashboard.', true);
        } finally {
            refresh.disabled = false;
        }
    }

    async function saveProfile(event) {
        event.preventDefault();
        const button = document.getElementById('saveProfileButton');
        const message = document.getElementById('profileStatus');
        const data = Object.fromEntries(new FormData(profileForm).entries());
        data.action = 'save_profile';
        button.disabled = true;
        message.textContent = 'Saving…';
        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                body: JSON.stringify(data)
            });
            const payload = await response.json();
            if (!response.ok) throw new Error(payload.error || 'Could not save the profile.');
            message.textContent = payload.message;
            await loadDashboard();
        } catch (error) {
            message.textContent = error.message || 'Could not save the profile.';
        } finally {
            button.disabled = false;
        }
    }

    function displaySources(sources) {
        const sourceContainer = document.getElementById('adviserSources');
        const linksContainer = document.getElementById('adviserSourceLinks');
        linksContainer.replaceChildren();
        sourceContainer.hidden = !sources.length;
        sources.forEach(source => {
            const link = document.createElement('a');
            link.href = source.url;
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            link.textContent = source.date
                ? `${source.title || source.url} (${source.date})`
                : (source.title || source.url);
            linksContainer.appendChild(link);
        });
    }

    function formatAnswerText(text) {
        return text
            .replace(/^#{1,6}\s*/gm, '')
            .replace(/\*\*(.*?)\*\*/g, '$1')
            .replace(/^\s*[-*]\s/gm, '- ');
    }

    async function askQuestion(question) {
        if (asking) return;
        asking = true;
        const button = document.getElementById('askAdviserButton');
        const answerArea = document.getElementById('adviserAnswerArea');
        const answer = document.getElementById('adviserAnswer');
        const questionInput = document.getElementById('adviserQuestion');
        answerArea.hidden = false;
        answer.classList.remove('text-danger');
        answer.textContent = 'Preparing advice from the authorised POS summary…';
        displaySources([]);
        showStatus('', false);
        button.disabled = true;
        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                body: JSON.stringify({ action: 'ask', question })
            });
            const payload = await response.json();
            if (!response.ok) throw new Error(payload.error || 'The adviser could not answer this question.');
            answer.classList.remove('text-danger');
            answer.textContent = formatAnswerText(payload.answer);
            const sources = Array.isArray(payload.sources) ? payload.sources : [];
            displaySources(sources);
            if (payload.web_search_used && sources.length === 0) {
                showStatus('Web search was enabled, but no source citations were returned. Treat current market or regulatory claims as unverified.', true);
            } else if (!payload.web_search_used) {
                showStatus('This answer uses POS aggregates and general guidance; no live web search was needed.', false);
            }
        } catch (error) {
            // Show the reason right under the question, where the user is looking
            answer.textContent = error.message || 'The adviser could not answer this question.';
            answer.classList.add('text-danger');
        } finally {
            asking = false;
            button.disabled = false;
            questionInput.value = question;
        }
    }

    profileForm.addEventListener('submit', saveProfile);
    questionForm.addEventListener('submit', event => {
        event.preventDefault();
        const question = document.getElementById('adviserQuestion').value.trim();
        if (question) askQuestion(question);
    });
    document.querySelectorAll('[data-adviser-question]').forEach(button => {
        button.addEventListener('click', () => {
            const question = button.dataset.adviserQuestion || '';
            document.getElementById('adviserQuestion').value = question;
            askQuestion(question);
        });
    });
    document.getElementById('refreshAdviser').addEventListener('click', loadDashboard);

    // ---- Reset figures (no secret key) ---------------------------------------------------
    async function postAction(body) {
        const response = await fetch(endpoint, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
            body: JSON.stringify(body)
        });
        const payload = await response.json();
        if (!response.ok) throw new Error(payload.error || 'The request failed.');
        return payload;
    }

    const eventLabels = {
        reset: 'Figures reset', show_all: 'Show all records', sale_deleted: 'Sales deleted',
        reset_failed: 'Wrong key (reset)', key_created: 'Key created', key_changed: 'Key changed',
        key_change_failed: 'Wrong password/key (key change)', locked: 'Locked (too many attempts)',
        sale_delete_failed: 'Wrong key (delete sales)', key_recovered: 'Forgotten key reset', key_recovery_failed: 'Wrong login password (key reset)'
    };

    function renderResetSecurity(sec) {
        const body = document.getElementById('resetHistory');
        if (!body || !sec) return;
        body.textContent = '';
        if (!sec.history.length) {
            const tr = document.createElement('tr');
            const td = document.createElement('td');
            td.colSpan = 6; td.className = 'text-muted'; td.textContent = 'No resets recorded.';
            tr.appendChild(td); body.appendChild(tr);
        }
        sec.history.forEach(h => {
            const tr = document.createElement('tr');
            [new Date(h.created_at.replace(' ', 'T')).toLocaleString(), eventLabels[h.event] || h.event, h.username || '—',
             h.reason || '', h.revenue_before === null ? '' : Number(h.revenue_before).toFixed(2), h.ip_address || '']
                .forEach((text, i) => {
                    const td = document.createElement('td');
                    td.textContent = text;
                    if (i === 4) td.className = 'text-end';
                    tr.appendChild(td);
                });
            body.appendChild(tr);
        });
    }

    const togglePanel = (id, show) => { const el = document.getElementById(id); if (el) el.hidden = !show; };
    document.querySelectorAll('[data-close-panel]').forEach(b => b.addEventListener('click', () => togglePanel(b.dataset.closePanel, false)));

    document.getElementById('manageResetKey')?.addEventListener('click', () => {
        const panel = document.getElementById('keyPanel');
        togglePanel('keyPanel', panel.hidden);
    });

    document.getElementById('resetFigures')?.addEventListener('click', async () => {
        if (!confirm('Reset the figures? The overview will count sales from now on. Past sales are kept, and you can bring them back with "Show all records".')) return;
        showStatus('', false);
        try { showStatus((await postAction({ action: 'reset_figures' })).message, false); }
        catch (error) { showStatus(error.message, true); }
        await loadDashboard();
    });

    document.getElementById('showAllFigures')?.addEventListener('click', async () => {
        if (!confirm('Count all recorded sales again?')) return;
        try { showStatus((await postAction({ action: 'show_all_figures' })).message, false); }
        catch (error) { showStatus(error.message, true); }
        await loadDashboard();
    });

    loadDashboard();
})();
