<?php

function getBusinessAdviserProfile(?array $profile): array
{
    return $profile ?: [
        'id' => 1,
        'business_type' => '',
        'location' => '',
        'offerings' => '',
        'target_customers' => '',
        'investment_budget' => null,
        'challenges' => '',
        'short_term_goals' => '',
        'long_term_goals' => '',
        'currency' => 'USD',
        'updated_by' => null,
        'updated_at' => null
    ];
}

function getBusinessAdviserMetrics(PDO $db, array $profile): array
{
    // Figures count only from the last reset (NULL = all records). Nothing is deleted by a reset.
    $sinceSql = $db->quote($profile['figures_since'] ?? '1970-01-01 00:00:00');
    $inventory = $db->query(
        "SELECT COUNT(*) AS active_products,
                COALESCE(SUM(stock_quantity), 0) AS units_in_stock,
                COALESCE(SUM(CASE WHEN stock_quantity = 0 THEN 1 ELSE 0 END), 0) AS out_of_stock,
                COALESCE(SUM(CASE WHEN stock_quantity > 0 AND stock_quantity <= reorder_level THEN 1 ELSE 0 END), 0) AS low_stock,
                COALESCE(SUM(price * stock_quantity), 0) AS retail_stock_value,
                COALESCE(SUM(CASE WHEN cost_price > 0 THEN cost_price * stock_quantity ELSE 0 END), 0) AS recorded_cost_value,
                COALESCE(SUM(CASE WHEN cost_price > 0 THEN 1 ELSE 0 END), 0) AS products_with_cost
         FROM products
         WHERE is_active = 1"
    )->fetch(PDO::FETCH_ASSOC);

    $sales = $db->query(
        "SELECT COALESCE(SUM(CASE WHEN created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                                  THEN total_price ELSE 0 END), 0) AS revenue_last_30_days,
                COALESCE(SUM(CASE WHEN created_at >= DATE_SUB(NOW(), INTERVAL 60 DAY)
                                   AND created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)
                                  THEN total_price ELSE 0 END), 0) AS revenue_previous_30_days,
                COALESCE(SUM(CASE WHEN created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                                  THEN quantity ELSE 0 END), 0) AS units_last_30_days,
                COALESCE(SUM(CASE WHEN created_at >= DATE_SUB(NOW(), INTERVAL 60 DAY)
                                   AND created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)
                                  THEN quantity ELSE 0 END), 0) AS units_previous_30_days,
                COALESCE(SUM(total_price), 0) AS all_time_recorded_revenue,
                MAX(created_at) AS latest_sale
         FROM pos_sale_lines WHERE created_at >= {$sinceSql}"
    )->fetch(PDO::FETCH_ASSOC);

    $profit = $db->query(
        "SELECT COALESCE(SUM(CASE WHEN p.cost_price > 0
                                  THEN (si.unit_price - p.cost_price) * si.quantity ELSE 0 END), 0) AS estimated_gross_profit,
                COALESCE(SUM(CASE WHEN p.cost_price > 0 THEN si.quantity ELSE 0 END), 0) AS units_with_cost,
                COALESCE(SUM(CASE WHEN p.cost_price > 0
                                   AND si.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                                  THEN (si.unit_price - p.cost_price) * si.quantity ELSE 0 END), 0) AS estimated_gross_profit_last_30_days,
                COALESCE(SUM(CASE WHEN p.cost_price > 0
                                   AND si.created_at >= DATE_SUB(NOW(), INTERVAL 60 DAY)
                                   AND si.created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)
                                  THEN (si.unit_price - p.cost_price) * si.quantity ELSE 0 END), 0) AS estimated_gross_profit_previous_30_days,
                COALESCE(SUM(CASE WHEN p.cost_price > 0
                                   AND si.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                                  THEN si.quantity ELSE 0 END), 0) AS units_with_cost_last_30_days,
                COALESCE(SUM(CASE WHEN p.cost_price > 0
                                   AND si.created_at >= DATE_SUB(NOW(), INTERVAL 60 DAY)
                                   AND si.created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)
                                  THEN si.quantity ELSE 0 END), 0) AS units_with_cost_previous_30_days
         FROM pos_sale_lines si
         JOIN products p ON p.id = si.product_id WHERE si.created_at >= {$sinceSql}"
    )->fetch(PDO::FETCH_ASSOC);

    $lowStockProducts = $db->query(
        "SELECT product_name, stock_quantity, reorder_level
         FROM products
         WHERE is_active = 1 AND stock_quantity <= reorder_level
         ORDER BY stock_quantity ASC, product_name ASC
         LIMIT 8"
    )->fetchAll(PDO::FETCH_ASSOC);

    $topProducts = $db->query(
        "SELECT p.product_name,
                SUM(si.quantity) AS units_sold,
                SUM(si.total_price) AS recorded_revenue,
                p.stock_quantity
         FROM pos_sale_lines si
         JOIN products p ON p.id = si.product_id
         WHERE si.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) AND si.created_at >= {$sinceSql}
         GROUP BY p.id, p.product_name, p.stock_quantity
         ORDER BY units_sold DESC, recorded_revenue DESC
         LIMIT 5"
    )->fetchAll(PDO::FETCH_ASSOC);

    $purchaseOrders = $db->query(
        "SELECT status, COUNT(*) AS order_count
         FROM purchase_orders
         GROUP BY status"
    )->fetchAll(PDO::FETCH_KEY_PAIR);

    $revenueNow = (float)$sales['revenue_last_30_days'];
    $revenuePrevious = (float)$sales['revenue_previous_30_days'];
    $revenueChange = $revenuePrevious > 0
        ? (($revenueNow - $revenuePrevious) / $revenuePrevious) * 100
        : null;
    $unitsWithCost = (int)$profit['units_with_cost'];
    $grossProfitPrevious = (float)$profit['estimated_gross_profit_previous_30_days'];
    $grossProfitNow = (float)$profit['estimated_gross_profit_last_30_days'];
    $grossProfitChange = $grossProfitPrevious > 0
        ? (($grossProfitNow - $grossProfitPrevious) / $grossProfitPrevious) * 100
        : null;

    // Money the shop is owed: invoices not yet paid. A partial invoice's unpaid amount is not recorded.
    $owed = $db->query(
        "SELECT COALESCE(SUM(CASE WHEN payment_status = 'pending' THEN total_amount END), 0) AS pending_amount,
                COALESCE(SUM(CASE WHEN payment_status = 'pending' THEN 1 ELSE 0 END), 0) AS pending_count,
                COALESCE(SUM(CASE WHEN payment_status = 'partial' THEN 1 ELSE 0 END), 0) AS partial_count
         FROM invoices
         WHERE payment_status IN ('pending', 'partial') AND created_at >= {$sinceSql}"
    )->fetch(PDO::FETCH_ASSOC);

    $grossNow = (int)$profit['units_with_cost_last_30_days'] > 0 ? $grossProfitNow : null;
    $outOfStock = (int)$inventory['out_of_stock'];
    $lowStock = (int)$inventory['low_stock'];
    $pendingCount = (int)$owed['pending_count'];
    $pendingAmount = (float)$owed['pending_amount'];
    $allTimeRevenue = (float)$sales['all_time_recorded_revenue'];

    // Overall health: a plain rule set, so the reasons are always visible.
    $risks = [];
    $watch = [];
    if ($revenueChange !== null && $revenueChange <= -20) {
        $risks[] = 'Sales are down ' . number_format(abs($revenueChange), 1) . '% on the previous 30 days.';
    }
    if ($grossProfitChange !== null && $grossProfitChange <= -20) {
        $risks[] = 'Estimated gross profit is down ' . number_format(abs($grossProfitChange), 1) . '% on the previous 30 days.';
    }
    if ($outOfStock + $lowStock > 0) {
        $watch[] = $outOfStock . ' product(s) out of stock and ' . $lowStock . ' low on stock.';
    }
    if ($pendingCount > 0) {
        $watch[] = $pendingCount . ' unpaid invoice(s) worth ' . number_format($pendingAmount, 2) . '.';
    }
    if ((int)$inventory['active_products'] === 0) {
        $rating = 'Setup needed';
        $watch = ['No active products are for sale yet.'];
    } elseif ($allTimeRevenue <= 0 && $revenueNow <= 0) {
        $rating = 'Not enough data';
        $watch = ['No sales have been recorded yet.'];
    } elseif ($risks) {
        $rating = 'At risk';
    } elseif ($watch) {
        $rating = 'Watch';
    } else {
        $rating = 'Healthy';
    }

    return [
        'as_of' => date('Y-m-d'),
        'overview' => [
            'counts_from' => $profile['figures_since'] ?? null,
            'total_revenue' => $allTimeRevenue,
            'sales_growth_percent' => $revenueChange,
            'revenue_last_30_days' => $revenueNow,
            'total_expenses' => null,
            'net_profit' => null,
            'gross_profit_last_30_days' => $grossNow,
            'stock_value_retail' => (float)$inventory['retail_stock_value'],
            'stock_value_cost' => (float)$inventory['recorded_cost_value'],
            'outstanding_payments' => [
                'amount' => $pendingAmount,
                'unpaid_invoices' => $pendingCount,
                'partial_invoices' => (int)$owed['partial_count'],
            ],
            'health' => [
                'rating' => $rating,
                'risks' => $risks,
                'watch' => $watch,
            ],
            'expenses_note' => 'No expenses are recorded in the POS, so total expenses and net profit cannot be calculated yet.',
        ],
        'currency' => $profile['currency'] ?: 'USD',
        'currency_note' => 'The POS does not save a currency per transaction. This setting is a display label, not confirmation of the historical transaction currency.',
        'inventory' => [
            'active_products' => (int)$inventory['active_products'],
            'units_in_stock' => (int)$inventory['units_in_stock'],
            'low_stock_products' => (int)$inventory['low_stock'],
            'out_of_stock_products' => (int)$inventory['out_of_stock'],
            'retail_stock_value' => (float)$inventory['retail_stock_value'],
            'recorded_cost_value' => (float)$inventory['recorded_cost_value'],
            'products_with_cost_data' => (int)$inventory['products_with_cost']
        ],
        'sales' => [
            'revenue_last_30_days' => $revenueNow,
            'revenue_previous_30_days' => $revenuePrevious,
            'revenue_change_percent' => $revenueChange,
            'units_last_30_days' => (int)$sales['units_last_30_days'],
            'units_previous_30_days' => (int)$sales['units_previous_30_days'],
            'all_time_recorded_revenue' => (float)$sales['all_time_recorded_revenue'],
            'latest_sale' => $sales['latest_sale']
        ],
        'gross_profit' => [
            'estimated_all_time' => $unitsWithCost > 0 ? (float)$profit['estimated_gross_profit'] : null,
            'estimated_last_30_days' => (int)$profit['units_with_cost_last_30_days'] > 0 ? $grossProfitNow : null,
            'estimated_previous_30_days' => (int)$profit['units_with_cost_previous_30_days'] > 0 ? $grossProfitPrevious : null,
            'change_percent' => $grossProfitChange,
            'units_with_cost_data' => $unitsWithCost,
            'units_with_cost_last_30_days' => (int)$profit['units_with_cost_last_30_days'],
            'note' => 'Estimate uses current product costs for matched products, not historical purchase costs, and excludes operating expenses. Sales with missing product/cost records are not included.'
        ],
        'finance_limitations' => [
            'expenses_recorded' => false,
            'net_profit_available' => false,
            'cash_flow_available' => false,
            'receivables_balance_available' => false,
            'note' => 'No expenses ledger, cash-flow records, or payment amount history exists in the current POS schema. Net profit, cash flow, and exact unpaid balances cannot be calculated.'
        ],
        'purchases' => [
            'supplier_count' => (int)$db->query('SELECT COUNT(*) FROM suppliers')->fetchColumn(),
            'purchase_orders_by_status' => $purchaseOrders
        ],
        'low_stock_products' => $lowStockProducts,
        'top_products_last_30_days' => $topProducts
    ];
}
