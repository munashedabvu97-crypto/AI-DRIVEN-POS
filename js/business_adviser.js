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

    function displayMetrics(metrics) {
        const currency = metrics.currency || 'USD';
        const inventory = metrics.inventory;
        const sales = metrics.sales;
        const profit = metrics.gross_profit;

        document.getElementById('healthProducts').textContent = inventory.active_products.toLocaleString();
        document.getElementById('healthStock').textContent = inventory.active_products === 0
            ? 'No active products are currently available for sale. Historical sales do not describe current sellable inventory.'
            : `${inventory.units_in_stock.toLocaleString()} units in stock · ${inventory.low_stock_products} low stock · ${inventory.out_of_stock_products} out of stock`;
        document.getElementById('salesRevenue').textContent = formatAmount(sales.revenue_last_30_days, currency);
        document.getElementById('salesChange').textContent = sales.revenue_change_percent === null
            ? `No previous 30-day revenue baseline is available. Latest recorded sale: ${sales.latest_sale || 'not available'}.`
            : `${sales.revenue_change_percent >= 0 ? 'Up' : 'Down'} ${Math.abs(sales.revenue_change_percent).toFixed(1)}% compared with the previous 30 days. Latest sale: ${sales.latest_sale || 'not available'}.`;
        if (profit.estimated_last_30_days === null) {
            document.getElementById('grossProfit').textContent = profit.estimated_all_time === null
                ? 'Estimated gross profit unavailable: no sold units have a recorded cost.'
                : `No recent sold units have cost data. Estimated all-time gross profit: ${formatAmount(profit.estimated_all_time, currency)} across ${profit.units_with_cost_data.toLocaleString()} units with current cost data.`;
        } else {
            const comparison = profit.change_percent === null
                ? 'No positive previous-period gross-profit baseline is available.'
                : `${profit.change_percent >= 0 ? 'Up' : 'Down'} ${Math.abs(profit.change_percent).toFixed(1)}% from the previous 30 days.`;
            document.getElementById('grossProfit').textContent =
                `Estimated gross profit last 30 days: ${formatAmount(profit.estimated_last_30_days, currency)} (${comparison}) Estimated all-time: ${formatAmount(profit.estimated_all_time, currency)}.`;
        }
        document.getElementById('lowStockCount').textContent = inventory.low_stock_products.toLocaleString();
        document.getElementById('currencyNote').textContent = metrics.currency_note;

        const lowStockList = document.getElementById('lowStockProducts');
        lowStockList.replaceChildren();
        if (metrics.low_stock_products.length === 0) {
            appendListItem(lowStockList, 'No active products are currently at or below their reorder level.');
        } else {
            metrics.low_stock_products.forEach(product => {
                appendListItem(lowStockList, `${product.product_name}: ${product.stock_quantity} in stock (reorder at ${product.reorder_level})`);
            });
        }

        const topProducts = document.getElementById('topProducts');
        topProducts.replaceChildren();
        if (metrics.top_products_last_30_days.length === 0) {
            appendListItem(topProducts, 'No product sales were recorded in the last 30 days.');
        } else {
            metrics.top_products_last_30_days.forEach(product => {
                appendListItem(
                    topProducts,
                    `${product.product_name}: ${Number(product.units_sold).toLocaleString()} units; ${formatAmount(product.recorded_revenue, currency)} recorded revenue; ${product.stock_quantity} in stock`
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
            answer.textContent = formatAnswerText(payload.answer);
            const sources = Array.isArray(payload.sources) ? payload.sources : [];
            displaySources(sources);
            if (payload.web_search_used && sources.length === 0) {
                showStatus('Web search was enabled, but no source citations were returned. Treat current market or regulatory claims as unverified.', true);
            } else if (!payload.web_search_used) {
                showStatus('This answer uses POS aggregates and general guidance; no live web search was needed.', false);
            }
        } catch (error) {
            answer.textContent = '';
            showStatus(error.message || 'The adviser could not answer this question.', true);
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

    loadDashboard();
})();
