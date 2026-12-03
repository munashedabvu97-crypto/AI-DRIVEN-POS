<?php
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/config/database.php';
requireRole(['admin', 'manager']);

$page_title = 'Business Adviser — Classic POS';
$extra_head = '<style>
    .adviser-section { background:var(--bg-card); border:1px solid var(--border-subtle); border-radius:var(--border-radius-lg); padding:1.25rem; height:100%; }
    .adviser-section h2 { font-size:1.05rem; color:var(--text-primary); margin-bottom:.45rem; }
    .adviser-subtitle,.adviser-note { color:var(--text-muted); font-size:.85rem; }
    .adviser-metric { font-size:1.55rem; font-weight:700; color:var(--text-primary); }
    .adviser-list { padding-left:1.15rem; margin:0; color:var(--text-secondary); }
    .adviser-list li { margin:.45rem 0; }
    .adviser-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(190px,1fr)); gap:1rem; }
    .adviser-answer { min-height:120px; white-space:pre-wrap; line-height:1.65; color:var(--text-primary); }
    .adviser-sources a { display:block; overflow-wrap:anywhere; margin-top:.5rem; }
    .adviser-form label { color:var(--text-secondary); font-size:.85rem; font-weight:600; }
    .adviser-form textarea,.adviser-form input,.adviser-form select { width:100%; }
    .adviser-quick-questions { display:flex; flex-wrap:wrap; gap:.5rem; }
    @media (max-width:576px) { .adviser-section { padding:1rem; } .adviser-metric { font-size:1.3rem; } }
</style>';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/includes/head.php'; ?>
</head>
<body>
    <?php include __DIR__ . '/includes/navbar.php'; ?>
    <div class="container-fluid">
        <?php include __DIR__ . '/includes/sidebar.php'; ?>
        <main id="mainContent">
            <div class="welcome-banner">
                <div>
                    <div class="welcome-time"><?php echo date('l, F j, Y'); ?></div>
                    <div class="welcome-title">Business Adviser</div>
                    <div class="welcome-sub">Understand your POS records and get practical, cautious next steps.</div>
                </div>
                <button class="btn btn-outline-primary btn-sm" type="button" id="refreshAdviser">
                    <i class="bi bi-arrow-clockwise"></i> Refresh figures
                </button>
            </div>

            <div class="alert alert-info" role="status">
                Advice is for decision support only. Review the records and verify costs, demand, and official requirements before acting.
                The POS does not record expenses or transaction currencies, so net profit and verified cash flow are not available.
            </div>
            <div id="adviserStatus" class="alert alert-warning" role="status" hidden></div>

            <div class="adviser-grid mb-3" id="businessHealth">
                <section class="adviser-section">
                    <h2>Business Health Check</h2>
                    <div class="adviser-subtitle">Current inventory position</div>
                    <div class="adviser-metric mt-2" id="healthProducts">Loading…</div>
                    <div class="adviser-note">Active products</div>
                    <div class="adviser-note mt-2" id="healthStock"></div>
                </section>
                <section class="adviser-section">
                    <h2>Sales and Profit Analysis</h2>
                    <div class="adviser-subtitle">Recorded last 30 days</div>
                    <div class="adviser-metric mt-2" id="salesRevenue">—</div>
                    <div class="adviser-note" id="salesChange"></div>
                    <div class="adviser-note mt-2" id="grossProfit"></div>
                </section>
                <section class="adviser-section">
                    <h2>Smart Stock Adviser</h2>
                    <div class="adviser-metric mt-2" id="lowStockCount">—</div>
                    <div class="adviser-note">Active products at or below reorder level</div>
                    <ul class="adviser-list mt-2" id="lowStockProducts"></ul>
                </section>
                <section class="adviser-section">
                    <h2>Business Opportunities</h2>
                    <div class="adviser-subtitle">Start with evidence already in your POS.</div>
                    <ul class="adviser-list mt-2">
                        <li>Review the listed low-stock items against recent demand and supplier lead times.</li>
                        <li>Compare the current and previous 30-day sales periods before changing your range.</li>
                        <li>Use the adviser below to research a small, reversible market test.</li>
                    </ul>
                </section>
            </div>

            <section class="adviser-section mb-3">
                <h2>Sales and stock detail</h2>
                <div class="row g-3">
                    <div class="col-lg-6">
                        <h3 class="h6">Top recorded sellers — last 30 days</h3>
                        <ul class="adviser-list" id="topProducts"><li>Loading…</li></ul>
                    </div>
                    <div class="col-lg-6">
                        <h3 class="h6">Important data limits</h3>
                        <p class="adviser-note mb-1" id="currencyNote"></p>
                        <p class="adviser-note mb-1">Gross-profit estimate uses today's saved product cost, not necessarily the cost at sale time, and excludes overhead.</p>
                        <p class="adviser-note mb-0">No expenses ledger or cash-flow/payment history was found; net profit, cash flow, and exact unpaid invoice balances cannot be calculated.</p>
                    </div>
                </div>
            </section>

            <section class="adviser-section mb-3">
                <h2>Zimbabwe Market Intelligence</h2>
                <p class="adviser-subtitle mb-2">Ask about current prices, suppliers, regulations, trends, or local opportunities. For these topics the AI will use web search and show its clickable sources when available.</p>
                <p class="adviser-note mb-0">Current web research requires a server-side OpenAI API key. Search results can be incomplete; verify important information with the original source, especially for tax and licensing.</p>
            </section>

            <section class="adviser-section mb-3">
                <h2>Personalise your advice</h2>
                <p class="adviser-subtitle">Optional details help tailor suggestions. This profile is shared by the users of this single-store POS database.</p>
                <form id="businessProfileForm" class="adviser-form">
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label for="business_type">Business type</label>
                            <input class="form-control" id="business_type" name="business_type" maxlength="100" placeholder="e.g. grocery, clothing, salon">
                        </div>
                        <div class="col-md-4">
                            <label for="location">Town or area</label>
                            <input class="form-control" id="location" name="location" maxlength="120" placeholder="e.g. Gweru">
                        </div>
                        <div class="col-md-4">
                            <label for="currency">Display currency</label>
                            <select class="form-select" id="currency" name="currency">
                                <option>USD</option><option>ZWL</option><option>ZAR</option><option>BWP</option><option>GBP</option><option>EUR</option><option>OTHER</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="offerings">Products or services</label>
                            <textarea class="form-control" id="offerings" name="offerings" rows="2" maxlength="1000"></textarea>
                        </div>
                        <div class="col-md-6">
                            <label for="target_customers">Target customers</label>
                            <textarea class="form-control" id="target_customers" name="target_customers" rows="2" maxlength="800"></textarea>
                        </div>
                        <div class="col-md-4">
                            <label for="investment_budget">Available investment budget (optional)</label>
                            <input class="form-control" id="investment_budget" name="investment_budget" type="number" min="0" step="0.01">
                        </div>
                        <div class="col-md-8">
                            <label for="challenges">Main business challenges</label>
                            <textarea class="form-control" id="challenges" name="challenges" rows="2" maxlength="1200"></textarea>
                        </div>
                        <div class="col-md-6">
                            <label for="short_term_goals">Short-term goals</label>
                            <textarea class="form-control" id="short_term_goals" name="short_term_goals" rows="2" maxlength="800"></textarea>
                        </div>
                        <div class="col-md-6">
                            <label for="long_term_goals">Long-term goals</label>
                            <textarea class="form-control" id="long_term_goals" name="long_term_goals" rows="2" maxlength="800"></textarea>
                        </div>
                    </div>
                    <button class="btn btn-primary mt-3" type="submit" id="saveProfileButton">Save business profile</button>
                    <span class="ms-2 adviser-note" id="profileStatus" aria-live="polite"></span>
                </form>
            </section>

            <section class="adviser-section mb-4" id="askAdviser">
                <h2>Ask the Business Adviser</h2>
                <div class="adviser-quick-questions mb-3">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-adviser-question="What are the most important business risks and low-cost actions based on my POS records?">Business health check</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-adviser-question="How are my sales and estimated gross profit trending? What should I check?">Sales trends</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-adviser-question="What local market opportunities should a small Zimbabwean business in my sector investigate?">Zimbabwe opportunities</button>
                </div>
                <form id="askAdviserForm">
                    <label class="form-label" for="adviserQuestion">Your question (up to 1,000 characters)</label>
                    <textarea class="form-control" id="adviserQuestion" rows="3" maxlength="1000" required placeholder="For example: What should I investigate before ordering more stock?"></textarea>
                    <button class="btn btn-primary mt-2" type="submit" id="askAdviserButton">Ask adviser</button>
                </form>
                <div class="mt-3" id="adviserAnswerArea" hidden>
                    <h3 class="h6">Advice and action plan</h3>
                    <div class="adviser-answer" id="adviserAnswer"></div>
                    <div class="adviser-sources mt-3" id="adviserSources" hidden>
                        <h3 class="h6">Clickable web sources</h3>
                        <div id="adviserSourceLinks"></div>
                    </div>
                </div>
            </section>
        </main>
    </div>

    <?php include __DIR__ . '/includes/chatbot.php'; ?>
    <script src="js/chatbot.js"></script>
    <script src="js/business_adviser.js"></script>
</body>
</html>
