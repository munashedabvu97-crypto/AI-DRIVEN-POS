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
    .adviser-stat { border:1px solid var(--border-subtle); border-radius:.75rem; padding:.9rem; }
    .adviser-stat-label { font-size:.8rem; font-weight:600; color:var(--text-muted); }
    .adviser-stat .adviser-metric { font-size:1.3rem; margin:.25rem 0; }
    details.adviser-section > summary { cursor:pointer; list-style:none; }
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

            <div id="adviserStatus" class="alert alert-warning" role="status" hidden></div>

            <section class="adviser-section mb-3" aria-labelledby="overviewTitle">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <h2 id="overviewTitle">Business overview</h2>
                    <span class="badge fs-6 fw-normal" id="healthBadge">Loading…</span>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                    <span class="adviser-note me-auto" id="figuresScope">Counting all recorded sales.</span>
                    <?php if (hasRole(['admin'])): ?>
                        <button type="button" class="btn btn-sm btn-outline-danger" id="resetFigures"><i class="bi bi-arrow-counterclockwise"></i> Reset figures</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="showAllFigures" hidden>Show all records</button>
                        <button type="button" class="btn btn-sm btn-outline-dark" id="manageResetKey"><i class="bi bi-clock-history"></i> Reset history</button>
                    <?php endif; ?>
                </div>
                <?php if (hasRole(['admin'])): ?>
                <div id="keyPanel" class="border rounded p-3 mb-3" hidden>
                    <h3 class="h6"><i class="bi bi-clock-history"></i> Reset history</h3>
                    <div class="table-responsive"><table class="table table-sm mb-0">
                        <thead><tr><th>When</th><th>Event</th><th>User</th><th>Reason</th><th class="text-end">Revenue before</th><th>IP</th></tr></thead>
                        <tbody id="resetHistory"><tr><td colspan="6" class="text-muted">No resets recorded.</td></tr></tbody>
                    </table></div>
                    <button type="button" class="btn btn-secondary btn-sm mt-2" data-close-panel="keyPanel">Close</button>
                </div>
                <?php endif; ?>
                <div class="adviser-grid">
                    <div class="adviser-stat">
                        <div class="adviser-stat-label">Total revenue</div>
                        <div class="adviser-metric" id="ovRevenue">—</div>
                        <div class="adviser-note" id="ovRevenueNote">All recorded sales</div>
                    </div>
                    <div class="adviser-stat">
                        <div class="adviser-stat-label">Sales growth</div>
                        <div class="adviser-metric" id="ovGrowth">—</div>
                        <div class="adviser-note" id="ovGrowthNote">Last 30 days against the 30 before</div>
                    </div>
                    <div class="adviser-stat">
                        <div class="adviser-stat-label">Total expenses</div>
                        <div class="adviser-metric" id="ovExpenses">—</div>
                        <div class="adviser-note">Not recorded in the POS yet</div>
                    </div>
                    <div class="adviser-stat">
                        <div class="adviser-stat-label">Gross profit (est.)</div>
                        <div class="adviser-metric" id="ovGross">—</div>
                        <div class="adviser-note">Last 30 days, at today's saved costs</div>
                    </div>
                    <div class="adviser-stat">
                        <div class="adviser-stat-label">Net profit</div>
                        <div class="adviser-metric" id="ovNet">—</div>
                        <div class="adviser-note">Needs expenses to be recorded</div>
                    </div>
                    <div class="adviser-stat">
                        <div class="adviser-stat-label">Current stock value</div>
                        <div class="adviser-metric" id="ovStock">—</div>
                        <div class="adviser-note" id="ovStockNote">At selling price</div>
                    </div>
                    <div class="adviser-stat">
                        <div class="adviser-stat-label">Outstanding payments</div>
                        <div class="adviser-metric" id="ovOwed">—</div>
                        <div class="adviser-note" id="ovOwedNote">Unpaid invoices</div>
                    </div>
                    <div class="adviser-stat">
                        <div class="adviser-stat-label">Overall health</div>
                        <div class="adviser-metric" id="ovHealth">—</div>
                        <ul class="adviser-list small mt-1" id="ovHealthReasons"></ul>
                    </div>
                </div>
            </section>

            <section class="adviser-section mb-3">
                <h2>Stock and sales detail</h2>
                <div class="row g-3">
                    <div class="col-lg-6">
                        <h3 class="h6">Low or out of stock</h3>
                        <p class="adviser-note mb-1" id="stockSummary"></p>
                        <ul class="adviser-list" id="lowStockProducts"><li>Loading…</li></ul>
                    </div>
                    <div class="col-lg-6">
                        <h3 class="h6">Top sellers, last 30 days</h3>
                        <ul class="adviser-list" id="topProducts"><li>Loading…</li></ul>
                    </div>
                </div>
            </section>

            <details class="adviser-section mb-3">
                <summary class="h6 mb-0">Personalise your advice (optional)</summary>
                <p class="adviser-subtitle mt-2">These details help tailor suggestions. The profile is shared by everyone using this POS.</p>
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
            </details>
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
    <script src="js/business_adviser.js?v=<?php echo filemtime(__DIR__ . '/js/business_adviser.js'); ?>"></script>
</body>
</html>
