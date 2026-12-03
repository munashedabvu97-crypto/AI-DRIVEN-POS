<?php

function getPosBusinessSnapshot(PDO $db)
{
    $inventory = $db->query(
        "SELECT COUNT(*) AS product_count,
                COALESCE(SUM(stock_quantity), 0) AS units_in_stock,
                COALESCE(SUM(CASE WHEN stock_quantity = 0 THEN 1 ELSE 0 END), 0) AS out_of_stock,
                COALESCE(SUM(CASE WHEN stock_quantity > 0 AND stock_quantity <= reorder_level THEN 1 ELSE 0 END), 0) AS low_stock,
                COALESCE(SUM(price * stock_quantity), 0) AS retail_stock_value,
                COALESCE(AVG(price), 0) AS average_selling_price,
                COALESCE(MIN(price), 0) AS minimum_selling_price,
                COALESCE(MAX(price), 0) AS maximum_selling_price,
                COALESCE(SUM(CASE WHEN cost_price > 0 THEN cost_price * stock_quantity ELSE 0 END), 0) AS recorded_cost_value,
                COALESCE(SUM(CASE WHEN cost_price > 0 THEN 1 ELSE 0 END), 0) AS products_with_cost
         FROM products"
    )->fetch(PDO::FETCH_ASSOC);

    $sales = $db->query(
        "SELECT COUNT(*) AS line_count,
                COALESCE(SUM(quantity), 0) AS units_sold,
                COALESCE(SUM(total_price), 0) AS revenue,
                MAX(created_at) AS latest_sale
         FROM sale_items"
    )->fetch(PDO::FETCH_ASSOC);

    $profit = $db->query(
        "SELECT COALESCE(SUM(CASE WHEN p.cost_price > 0
                                 THEN (si.unit_price - p.cost_price) * si.quantity
                                 ELSE 0 END), 0) AS estimated_gross_profit,
                COALESCE(SUM(CASE WHEN p.cost_price > 0 THEN si.quantity ELSE 0 END), 0) AS units_with_cost
         FROM sale_items si
         JOIN products p ON p.id = si.product_id"
    )->fetch(PDO::FETCH_ASSOC);

    $customerSummary = $db->query(
        "SELECT COUNT(*) AS identifiable_customers,
                COALESCE(SUM(CASE WHEN purchase_count > 1 THEN 1 ELSE 0 END), 0) AS repeat_customers
         FROM (
             SELECT COALESCE(
                        NULLIF(LOWER(TRIM(customer_email)), ''),
                        NULLIF(TRIM(customer_phone), ''),
                        NULLIF(LOWER(TRIM(customer_name)), '')
                    ) AS customer_key,
                    COUNT(DISTINCT id) AS purchase_count
             FROM sales
             GROUP BY customer_key
         ) customer_purchases
         WHERE customer_key IS NOT NULL"
    )->fetch(PDO::FETCH_ASSOC);

    $recentSales = $db->query(
        "SELECT COALESCE(SUM(CASE WHEN created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) THEN quantity ELSE 0 END), 0) AS units_last_30_days,
                COALESCE(SUM(CASE WHEN created_at >= DATE_SUB(NOW(), INTERVAL 60 DAY)
                                  AND created_at < DATE_SUB(NOW(), INTERVAL 30 DAY) THEN quantity ELSE 0 END), 0) AS units_previous_30_days,
                COALESCE(SUM(CASE WHEN created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) THEN total_price ELSE 0 END), 0) AS revenue_last_30_days,
                COALESCE(SUM(CASE WHEN created_at >= DATE_SUB(NOW(), INTERVAL 60 DAY)
                                  AND created_at < DATE_SUB(NOW(), INTERVAL 30 DAY) THEN total_price ELSE 0 END), 0) AS revenue_previous_30_days
         FROM sale_items"
    )->fetch(PDO::FETCH_ASSOC);

    $categories = $db->query(
        "SELECT COALESCE(c.name, 'Uncategorized') AS category,
                COUNT(DISTINCT p.id) AS product_count,
                COALESCE(SUM(p.stock_quantity), 0) AS units_in_stock,
                COALESCE(SUM(si.units_sold), 0) AS units_sold,
                COALESCE(SUM(si.revenue), 0) AS revenue
         FROM products p
         LEFT JOIN categories c ON c.id = p.category_id
         LEFT JOIN (
             SELECT product_id, SUM(quantity) AS units_sold, SUM(total_price) AS revenue
             FROM sale_items
             GROUP BY product_id
         ) si ON si.product_id = p.id
         GROUP BY p.category_id, c.name
         ORDER BY units_sold DESC, product_count DESC
         LIMIT 12"
    )->fetchAll(PDO::FETCH_ASSOC);

    return [
        'as_of' => date('Y-m-d'),
        'inventory' => $inventory,
        'sales_all_time' => $sales,
        'estimated_profit' => $profit,
        'sales_recent' => $recentSales,
        'customer_summary' => $customerSummary,
        'category_summary' => $categories,
        'notes' => [
            'Sales come from sale_items; customer names, contact details, and transaction-level records are excluded.',
            'Cost-based values use the current product cost_price and are estimates, not historical margins.',
            'A zero recent-sales count is not evidence of zero customer demand if the POS data is old or incomplete.'
        ]
    ];
}

function answerPosBusinessQuestion(PDO $db, $question)
{
    $query = function_exists('mb_strtolower') ? mb_strtolower($question, 'UTF-8') : strtolower($question);

    if (preg_match('/\b(top[- ]sell(?:er|ers|ing)|best[- ]sell(?:er|ers|ing)|fast(?:est)?[- ]moving|most popular(?: products?| in my (?:store|shop))?)\b/i', $query)) {
        $stmt = $db->query(
            "SELECT p.product_name, SUM(si.quantity) AS units_sold,
                    SUM(si.total_price) AS revenue, p.stock_quantity
             FROM sale_items si
             JOIN products p ON p.id = si.product_id
             GROUP BY p.id, p.product_name, p.stock_quantity
             ORDER BY units_sold DESC, revenue DESC
             LIMIT 5"
        );
        $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$products) {
            return "There is no sales history in the sale_items table yet, so I can't rank products.";
        }

        $response = "**Top sellers in recorded POS history**\n\n";
        foreach ($products as $index => $product) {
            $response .= ($index + 1) . ". **" . $product['product_name'] . "** — "
                . (int)$product['units_sold'] . " units sold; "
                . number_format((float)$product['revenue'], 2)
                . " recorded revenue; " . (int)$product['stock_quantity'] . " in stock.\n";
        }
        $response .= "\nThis ranks recorded sales; it does not predict future demand.";
        return $response;
    }

    if (preg_match('/\b(slow(?:ly)?[- ]moving|not selling|no sales|unsold|overstock(?:ed|ing)?|dead stock)\b/i', $query)) {
        $stmt = $db->query(
            "SELECT p.product_name, COALESCE(c.name, 'Uncategorized') AS category,
                    p.stock_quantity, COALESCE(SUM(si.quantity), 0) AS units_sold,
                    MAX(si.created_at) AS last_sold
             FROM products p
             LEFT JOIN categories c ON c.id = p.category_id
             LEFT JOIN sale_items si ON si.product_id = p.id
             GROUP BY p.id, p.product_name, c.name, p.stock_quantity
             ORDER BY units_sold ASC, p.stock_quantity DESC, p.product_name
             LIMIT 10"
        );
        $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$products) {
            return "There are no products to analyse.";
        }

        $response = "**Products with the fewest recorded sales**\n\n";
        foreach ($products as $product) {
            $lastSold = $product['last_sold'] ? date('Y-m-d', strtotime($product['last_sold'])) : 'no recorded sale';
            $response .= "• **" . $product['product_name'] . "** ("
                . $product['category'] . ") — " . (int)$product['units_sold']
                . " units sold; " . (int)$product['stock_quantity']
                . " currently in stock; last sold: " . $lastSold . ".\n";
        }
        $response .= "\nThese are all-time POS records, not proof that stock is overvalued. Check data freshness, seasonality, and recent customer feedback before deciding.";
        return $response;
    }

    if (preg_match('/\b(recent sales|latest sales)\b/i', $query)) {
        $stmt = $db->query(
            "SELECT p.product_name, si.quantity, si.total_price, si.created_at
             FROM sale_items si
             JOIN products p ON p.id = si.product_id
             ORDER BY si.created_at DESC
             LIMIT 10"
        );
        $sales = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$sales) {
            return "There are no recorded sales in the sale_items table yet.";
        }

        $response = "**Recent recorded sales**\n\n";
        foreach ($sales as $sale) {
            $response .= "• **" . $sale['product_name'] . "** — "
                . (int)$sale['quantity'] . " units; "
                . number_format((float)$sale['total_price'], 2) . "; "
                . date('Y-m-d H:i', strtotime($sale['created_at'])) . ".\n";
        }
        return $response;
    }

    if (preg_match('/\b(today(?:\'s)? sales|daily sales)\b/i', $query)) {
        $stmt = $db->query(
            "SELECT COALESCE(SUM(total_price), 0) AS revenue,
                    COUNT(DISTINCT sale_id) AS transactions
             FROM sale_items
             WHERE DATE(created_at) = CURDATE()"
        );
        $sales = $stmt->fetch(PDO::FETCH_ASSOC);
        $response = "**Today's recorded sales**\n\n";
        $response .= "• Revenue: " . number_format((float)$sales['revenue'], 2) . "\n";
        $response .= "• Transactions: " . (int)$sales['transactions'];
        if ((int)$sales['transactions'] > 0) {
            $response .= "\n• Average transaction: "
                . number_format((float)$sales['revenue'] / (int)$sales['transactions'], 2);
        }
        return $response;
    }

    if (preg_match('/\b(monthly|seasonal|sales trend|sales trends|sales history)\b/i', $query)) {
        $stmt = $db->query(
            "SELECT DATE_FORMAT(created_at, '%Y-%m') AS sales_month,
                    SUM(quantity) AS units_sold,
                    SUM(total_price) AS revenue
             FROM sale_items
             WHERE created_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
             GROUP BY DATE_FORMAT(created_at, '%Y-%m')
             ORDER BY sales_month"
        );
        $months = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$months) {
            return "No sales were recorded in the last 12 months in sale_items. The database's older all-time records may still be available, but they cannot establish a current seasonal pattern.";
        }

        $response = "**Recorded monthly sales (last 12 months)**\n\n";
        foreach ($months as $month) {
            $response .= "• " . $month['sales_month'] . " — " . (int)$month['units_sold']
                . " units; " . number_format((float)$month['revenue'], 2) . " revenue.\n";
        }
        $response .= "\nA full seasonal pattern normally needs more than one year of comparable data.";
        return $response;
    }

    if (preg_match('/\b(margin|margins|gross profit|profit by product|profitability)\b/i', $query)) {
        $stmt = $db->query(
            "SELECT p.product_name, SUM(si.quantity) AS units_sold,
                    SUM(si.total_price) AS revenue,
                    SUM(CASE WHEN p.cost_price > 0
                             THEN (si.unit_price - p.cost_price) * si.quantity
                             ELSE 0 END) AS estimated_gross_profit,
                    SUM(CASE WHEN p.cost_price > 0 THEN si.quantity ELSE 0 END) AS units_with_cost
             FROM sale_items si
             JOIN products p ON p.id = si.product_id
             GROUP BY p.id, p.product_name
             ORDER BY estimated_gross_profit DESC
             LIMIT 10"
        );
        $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$products) {
            return "There is no recorded sales history to calculate product margins.";
        }

        $response = "**Estimated gross profit from recorded sales**\n\n";
        foreach ($products as $product) {
            $response .= "• **" . $product['product_name'] . "** — "
                . number_format((float)$product['estimated_gross_profit'], 2)
                . " estimated gross profit across " . (int)$product['units_with_cost']
                . " units with a recorded cost.\n";
        }
        $response .= "\nThis estimate uses each product's current cost_price; it may not match the cost at the time of sale and excludes overhead.";
        return $response;
    }

    if (preg_match('/\b(customer patterns?|repeat customers?|returning customers?|customer purchase behavior)\b/i', $query)) {
        $summary = $db->query(
            "SELECT COUNT(*) AS identifiable_customers,
                    COALESCE(SUM(CASE WHEN purchase_count > 1 THEN 1 ELSE 0 END), 0) AS repeat_customers
             FROM (
                 SELECT COALESCE(
                            NULLIF(LOWER(TRIM(customer_email)), ''),
                            NULLIF(TRIM(customer_phone), ''),
                            NULLIF(LOWER(TRIM(customer_name)), '')
                        ) AS customer_key,
                        COUNT(DISTINCT id) AS purchase_count
                 FROM sales
                 GROUP BY customer_key
             ) customer_purchases
             WHERE customer_key IS NOT NULL"
        )->fetch(PDO::FETCH_ASSOC);
        $customerCount = (int)$summary['identifiable_customers'];
        $repeatCount = (int)$summary['repeat_customers'];
        if ($customerCount === 0) {
            return "The sales table does not contain enough customer identifiers to estimate repeat purchasing.";
        }

        return "**Customer purchase pattern (aggregate only)**\n\n"
            . "• " . $customerCount . " distinct contact identities appear in recorded sales.\n"
            . "• " . $repeatCount . " identities are associated with more than one sale record.\n\n"
            . "This is an estimate based on matching email, phone, or name locally; it can merge or split people incorrectly. No customer names or contact details are shown.";
    }

    return null;
}
