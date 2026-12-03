<?php

require_once __DIR__ . '/brave_search.php'; // braveSearchApiKey(), fetchZimbabweBusinessResults()

function isLocalAssistantCommand($question)
{
    if (preg_match(
        '/^\s*(?:check stock|stock (?:for|of)|how many (?:units|do we have)|do we have|reserve\b|book\b|hold\b|cancel\s+RES-|my reservations?\b|check reservation\b|search products?\b|find product\b|show (?:low stock|out of stock|top selling|best sellers?|categories)\b|list (?:products?|categories)\b|today(?:\'s)? sales\b|recent sales\b|latest sales\b|inventory value\b|stock value\b)/i',
        $question
    )) {
        return true;
    }

    if (preg_match('/^\s*(?:show|list|who are|which are)\s+(?:our|my\s+)?suppliers?\s*[?.!]*$/i', $question)) {
        return true;
    }

    if (preg_match('/\b(supplier|suppliers)\b/i', $question)
        && !preg_match('/\b(find|potential|source|sourcing|research|market|for|where to buy|wholesale|competitor)\b/i', $question)) {
        return true;
    }

    return (bool)preg_match(
        '/\b(slow(?:ly)?[- ]moving|not selling|no sales|unsold|overstock|monthly sales|seasonal sales|sales history|sales trends?|gross profit|profitability|profit by product|customer patterns?|repeat customers?)\b/i',
        $question
    );
}

function isBusinessResearchQuestion($question, array $history = [])
{
    if (isLocalAssistantCommand($question)) {
        return false;
    }

    if (preg_match(
        '/\b(research|deep dive|deep search|market|industry|competitors?|consumer demand|consumer preferences|external research|new products?|product ideas|business opportunities|opportunities|trends?|products? gaining popularity|products? becoming popular|trending products?|popular products?|supplier for|find suppliers?|potential suppliers?|sourcing|regulations?|importing|economic developments?|marketing strategies|sales strategies|current market|latest market|this month(?:\'s)? trends?|this year(?:\'s)? trends?|what should i (?:stock|sell|add)|products to add|which products? should i|expand my business|start a business|good business to start|business to open)\b/i',
        $question
    ) || (preg_match('/\b(zimbabwe|zimbabwean|harare|bulawayo|mutare|gweru|masvingo|victoria falls)\b/i', $question)
        && preg_match('/\b(business|market|industry|supplier|competitor|price|trend|economy|product|service|agriculture|retail|footwear|clothing|tourism|construction|health|education|technology|mining|finance)\b/i', $question))) {
        return true;
    }

    return researchFollowUpOf($question, $history) !== null;
}

/**
 * If $question is clearly a follow-up to the research question asked just before it, return that
 * earlier question; otherwise null. Everyday shop questions (stock, sales, products, reservations…)
 * are never treated as research follow-ups, so one research question no longer hijacks the chat.
 */
function researchFollowUpOf($question, array $history)
{
    if (isLocalAssistantCommand($question)
        || preg_match('/\b(stock|inventory|in store|sell(?:ing)?|sold|sales?|invoices?|reserv\w*|price of|how many|do we have|low|out of|products?|items?|customers?|value|profit|categor\w*|barcode)\b/i', $question)
        || !preg_match('/\b(tell me more|more (?:details?|info(?:rmation)?)|elaborate|go deeper|expand on (?:that|this|it)|compare them|what about (?:the )?(?:market|competitors?|competition|suppliers?|prices?|pricing|costs?|trends?|demand|opportunit\w*|risks?|regulations?|rules?)|and (?:the )?(?:risks?|competitors?|suppliers?))\b/i', $question)) {
        return null;
    }
    // Only the most recent user question counts — not anything asked earlier in the chat.
    for ($index = count($history) - 1; $index >= 0; $index--) {
        if (($history[$index]['type'] ?? '') === 'user' && !empty($history[$index]['message'])) {
            $previous = (string)$history[$index]['message'];
            if ($previous === $question) {
                continue; // the current question may already be in the history sent by the browser
            }
            return isBusinessResearchQuestion($previous) ? $previous : null;
        }
    }
    return null;
}

function getBusinessResearchMode($question)
{
    $internalIntent = preg_match(
        '/\b(my (?:business|store|shop|inventory|products?|sales|stock)|our (?:business|store|shop|inventory|products?|sales|stock)|based on (?:my|our)|compare (?:this|these|the findings) with|using my sales|in my inventory)\b/i',
        $question
    );
    $recommendationIntent = preg_match(
        '/\b(what should i (?:stock|sell|add)|products? to add|which products? should i|recommend(?:ation)?|opportunit(?:y|ies) for my business)\b/i',
        $question
    );
    $businessTrendIntent = preg_match(
        '/\b(business trends?|market trends?|industry trends?|products? gaining popularity|products? becoming popular|new products? to sell|expand my business)\b/i',
        $question
    );

    return ($internalIntent || $recommendationIntent || $businessTrendIntent) ? 'combined' : 'external';
}

function resolveResearchQuestion($question, array $history)
{
    $previous = isBusinessResearchQuestion($question) ? null : researchFollowUpOf($question, $history);
    return $previous !== null ? $previous . ' Follow-up: ' . $question : $question;
}

function buildPublicSearchTopic($question)
{
    $topic = preg_replace('/[\r\n\t]+/', ' ', $question);
    $topic = preg_replace('/\b(?:my|our|we|i|me|us|business|store|shop|inventory|stock|sales|revenue|margin|profit|products?|should|could|would|can|please|research|deep dive|deep search|find|search|compare|based on|contact|details|email|phone|number|this month|this year|currently|current|latest|the|a|an|to|for|in|of|with|and|or|is|are|do|does|will|might|consider|add|sell)\b/i', ' ', $topic);
    $topic = preg_replace('/[\w.+-]+@[\w.-]+\.[A-Za-z]{2,}/', ' ', $topic);
    $topic = preg_replace('/(?<![A-Za-z0-9])\+?\d[\d ().-]{7,}\d(?![A-Za-z0-9])/', ' ', $topic);
    $topic = trim(preg_replace('/\s+/', ' ', $topic), " \t\n\r\0\x0B,.;:!?-");

    return function_exists('mb_substr') ? mb_substr($topic, 0, 160, 'UTF-8') : substr($topic, 0, 160);
}

function buildBusinessResearchQueries($question, $country)
{
    $topic = buildPublicSearchTopic($question);
    if ($topic === '') {
        return [];
    }

    $industry = classifyZimbabweBusinessIndustry($topic);
    if ($industry !== 'general business' && strlen($topic) < 70) {
        $topic .= ' ' . $industry;
    }

    $location = strtoupper($country) === 'ZW' ? ' Zimbabwe' : '';
    $queries = [
        $topic . ' market demand trends' . $location,
        $topic . ' competitors prices suppliers' . $location,
        $topic . ' recent industry news consumer preferences' . $location
    ];

    return array_values(array_unique(array_map(function ($query) {
        return trim(preg_replace('/\s+/', ' ', $query));
    }, $queries)));
}

function buildAnonymizedBusinessSummary(array $snapshot)
{
    $categoryGroups = [];
    foreach ($snapshot['category_summary'] as $category) {
        $name = strtolower((string)$category['category']);
        if (preg_match('/\b(shoe|shoes|footwear|clothing|apparel|fashion|garment)\b/', $name)) {
            $group = 'apparel_and_footwear';
        } elseif (preg_match('/\b(electronic|phone|computer|technology|device)\b/', $name)) {
            $group = 'electronics_and_devices';
        } elseif (preg_match('/\b(food|grocery|beverage|bakery|produce)\b/', $name)) {
            $group = 'food_and_grocery';
        } elseif (preg_match('/\b(beauty|health|cosmetic|personal care)\b/', $name)) {
            $group = 'health_and_personal_care';
        } else {
            $group = 'other_goods';
        }

        if (!isset($categoryGroups[$group])) {
            $categoryGroups[$group] = [
                'group' => $group,
                'product_count' => 0,
                'units_in_stock' => 0,
                'recorded_units_sold_all_time' => 0,
                'recorded_revenue_all_time' => 0
            ];
        }
        $categoryGroups[$group]['product_count'] += (int)$category['product_count'];
        $categoryGroups[$group]['units_in_stock'] += (int)$category['units_in_stock'];
        $categoryGroups[$group]['recorded_units_sold_all_time'] += (int)$category['units_sold'];
        $categoryGroups[$group]['recorded_revenue_all_time'] += (float)$category['revenue'];
    }

    return [
        'data_as_of' => $snapshot['as_of'],
        'inventory_totals' => [
            'product_count' => (int)$snapshot['inventory']['product_count'],
            'units_in_stock' => (int)$snapshot['inventory']['units_in_stock'],
            'low_stock_products' => (int)$snapshot['inventory']['low_stock'],
            'out_of_stock_products' => (int)$snapshot['inventory']['out_of_stock'],
            'retail_stock_value' => (float)$snapshot['inventory']['retail_stock_value'],
            'average_selling_price' => (float)$snapshot['inventory']['average_selling_price'],
            'minimum_selling_price' => (float)$snapshot['inventory']['minimum_selling_price'],
            'maximum_selling_price' => (float)$snapshot['inventory']['maximum_selling_price'],
            'recorded_cost_value' => (float)$snapshot['inventory']['recorded_cost_value'],
            'products_with_cost_data' => (int)$snapshot['inventory']['products_with_cost']
        ],
        'sales_totals' => [
            'all_time_units_sold' => (int)$snapshot['sales_all_time']['units_sold'],
            'all_time_recorded_revenue' => (float)$snapshot['sales_all_time']['revenue'],
            'last_sale_date' => $snapshot['sales_all_time']['latest_sale'],
            'units_last_30_days' => (int)$snapshot['sales_recent']['units_last_30_days'],
            'units_previous_30_days' => (int)$snapshot['sales_recent']['units_previous_30_days'],
            'revenue_last_30_days' => (float)$snapshot['sales_recent']['revenue_last_30_days'],
            'revenue_previous_30_days' => (float)$snapshot['sales_recent']['revenue_previous_30_days'],
            'estimated_all_time_gross_profit' => (float)$snapshot['estimated_profit']['estimated_gross_profit'],
            'units_with_recorded_cost' => (int)$snapshot['estimated_profit']['units_with_cost']
        ],
        'broad_category_groups' => array_values($categoryGroups),
        'customer_purchase_aggregates' => [
            'identifiable_customers' => (int)$snapshot['customer_summary']['identifiable_customers'],
            'repeat_customers' => (int)$snapshot['customer_summary']['repeat_customers']
        ],
        'privacy_note' => 'Aggregates only. No product names, customer details, credentials, or individual transaction rows.'
    ];
}

function formatResearchSourceDate($source)
{
    foreach (['page_age', 'published', 'age'] as $field) {
        if (!empty($source[$field]) && is_string($source[$field])) {
            return substr(trim(strip_tags($source[$field])), 0, 80);
        }
    }

    return '';
}

function buildUnassistedResearchReport($question, array $sources, ?array $snapshot = null, $note = '')
{
    $response = "**Research question**\n" . $question . "\n\n";
    $response .= "**Executive summary**\n";
    $response .= count($sources)
        ? "Search returned " . count($sources) . " distinct web sources. The notes below are search-result summaries; verify important details on the original pages.\n\n"
        : "No live web search was completed, so this report does not make current market claims.\n\n";

    $response .= "**Key findings**\n";
    if (!$sources) {
        $response .= "There are no verified external findings to summarize yet.\n\n";
    } else {
        foreach ($sources as $source) {
            $response .= "• **[" . $source['id'] . "] " . $source['title'] . "**";
            if ($source['date'] !== '') {
                $response .= " (" . $source['date'] . ")";
            }
            $response .= "\n" . $source['description'] . "\n";
        }
        $response .= "\n";
    }

    $response .= "**Current market or industry trends**\n";
    $response .= $sources
        ? "The search-result notes above are leads for current trends, not confirmation of demand. Open the sources and check their dates and methods.\n\n"
        : "No current market trends can be stated because live search did not return usable sources.\n\n";

    $response .= "**Relevant internal business data**\n";
    if ($snapshot !== null) {
        $inventory = $snapshot['inventory'];
        $recent = $snapshot['sales_recent'];
        $response .= "Data snapshot: " . $snapshot['as_of'] . ". Inventory has "
            . (int)$inventory['product_count'] . " products and "
            . (int)$inventory['units_in_stock'] . " units; "
            . (int)$inventory['low_stock'] . " products are at/below reorder level and "
            . (int)$inventory['out_of_stock'] . " are out of stock. ";
        $response .= "Recorded sales were " . (int)$recent['units_last_30_days']
            . " units in the last 30 days versus "
            . (int)$recent['units_previous_30_days'] . " in the prior 30 days. ";
        $response .= "The latest sale record is " . ($snapshot['sales_all_time']['latest_sale'] ?: 'not available') . ". ";
        $response .= "Estimated all-time gross profit is "
            . number_format((float)$snapshot['estimated_profit']['estimated_gross_profit'], 2)
            . " across " . (int)$snapshot['estimated_profit']['units_with_cost']
            . " units with recorded costs; this uses current costs. ";
        $response .= "The local-only customer estimate found "
            . (int)$snapshot['customer_summary']['identifiable_customers']
            . " contact identities, of which "
            . (int)$snapshot['customer_summary']['repeat_customers']
            . " have multiple sale records. No identity details are included here.\n\n";
        if ($snapshot['category_summary']) {
            $response .= "All-time sales by category: ";
            $categoryNotes = [];
            foreach (array_slice($snapshot['category_summary'], 0, 5) as $category) {
                $categoryNotes[] = $category['category'] . " ("
                    . (int)$category['units_sold'] . " units)";
            }
            $response .= implode('; ', $categoryNotes) . ".\n\n";
        }
    } else {
        $response .= "No internal POS data was needed for this external-only question.\n\n";
    }

    $response .= "**External findings compared with POS data**\n";
    if ($snapshot !== null && $sources) {
        $response .= "The POS data is aggregated by broad product category for privacy, while the web results are search snippets. They cannot prove that a specific product will sell locally or be matched to an individual product in inventory.\n\n";
    } else {
        $response .= "A direct external-versus-POS comparison was not available for this answer.\n\n";
    }
    $response .= "**Opportunities**\n";
    $response .= $sources
        ? "Treat any opportunity suggested by these snippets as something to validate with local customers and supplier checks first.\n\n"
        : "There is not enough current external evidence to identify a defensible market opportunity.\n\n";
    $response .= "**Risks and limitations**\n";
    $response .= "Search snippets may be incomplete or outdated and do not prove local demand, supplier reliability, or profitability. POS records can be incomplete or old; all-time historical sales should not be treated as current demand. Gross-profit estimates use current cost prices and exclude overhead.\n\n";
    $response .= "**Recommended next steps**\n";
    $response .= "Verify publication dates and original material, compare local customer feedback and delivered costs, then consider a small reversible test. Do not place a purchase or change stock/prices based only on this report.\n";
    if ($note !== '') {
        $response .= "\n**Research setup note**\n" . $note . "\n";
    }

    return $response;
}

function getResearchSetupErrorMessage($error)
{
    $messages = [
        'not_configured' => 'AI synthesis is not configured; the report below is organized directly from the search-result snippets.',
        'curl_unavailable' => 'AI synthesis could not run because PHP cURL is unavailable; the report below uses search-result snippets.',
        'invalid_api_key' => 'OpenAI rejected the configured API key; the report below uses search-result snippets. Check OPENAI_API_KEY.',
        'no_credit' => 'The OpenAI account has no credit left (an administrator can add credit at platform.openai.com > Billing); the report below uses search-result snippets.',
        'rate_limited' => 'OpenAI rate-limited the synthesis request; the report below uses search-result snippets. Try again later.',
        'request_encoding_failed' => 'The AI synthesis request could not be prepared; the report below uses search-result snippets.',
        'curl_initialization_failed' => 'The AI synthesis request could not start; the report below uses search-result snippets.',
        'request_failed' => 'AI synthesis could not reach the provider; the report below uses search-result snippets.',
        'invalid_response' => 'The AI provider returned an unreadable response; the report below uses search-result snippets.'
    ];

    return $messages[$error] ?? 'AI synthesis was unavailable; the report below uses search-result snippets.';
}

/**
 * Research the question on the live web via OpenAI. Returns a chatbot result array,
 * or null when OpenAI is not configured / unavailable (caller falls back to its own message).
 */
function runOpenAiWebResearchReport($researchQuestion, ?array $snapshot)
{
    if (!function_exists('researchWithOpenAiWeb') || !resolveOpenAiApiKey()) {
        return null;
    }
    $summary = $snapshot === null ? null : buildAnonymizedBusinessSummary($snapshot);
    $result = researchWithOpenAiWeb($researchQuestion, $summary);
    if (empty($result['ok'])) {
        error_log('OpenAI web research fallback failed: ' . ($result['error'] ?? 'unknown'));
        return null;
    }

    $sources = [];
    foreach ($result['sources'] as $source) {
        $sources[] = [
            'id' => 'S' . (count($sources) + 1),
            'title' => function_exists('mb_substr') ? mb_substr($source['title'], 0, 240, 'UTF-8') : substr($source['title'], 0, 240),
            'description' => '',
            'date' => $source['date'],
            'url' => $source['url']
        ];
    }
    $report = $result['content'];
    if ($sources) {
        $report .= "\n\n**Sources and publication dates**\n";
        foreach ($sources as $source) {
            $report .= "• **[" . $source['id'] . "] " . $source['title'] . "**";
            if ($source['date'] !== '') {
                $report .= " (" . $source['date'] . ")";
            }
            $report .= "\n" . $source['url'] . "\n";
        }
    } else {
        $report .= "\n\n**Research note**\nThe web search returned no citable sources, so treat external claims above as unverified.\n";
    }

    return [
        'response' => $report,
        'sources' => $sources,
        'query_type' => 'business_research',
        'report' => true,
        'research_performed' => true
    ];
}

function runBusinessResearchAssistant(PDO $db, $question, array $history = [])
{
    $researchQuestion = resolveResearchQuestion($question, $history);
    $mode = getBusinessResearchMode($researchQuestion);
    $country = braveSearchCountry();
    if (!preg_match('/^[A-Z]{2}$/', $country)) {
        error_log('BRAVE_SEARCH_COUNTRY must be a two-letter country code; using ZW.');
        $country = 'ZW';
    }

    $snapshot = $mode === 'combined' ? getPosBusinessSnapshot($db) : null;
    $apiKey = braveSearchApiKey();
    if (!$apiKey) {
        // No Brave key: research the live web through OpenAI instead (same OpenAI key as the rest of the system).
        $openAiResult = runOpenAiWebResearchReport($researchQuestion, $snapshot);
        if ($openAiResult !== null) {
            return $openAiResult;
        }
        // No research service is set up: say so briefly instead of producing an empty multi-section report.
        return [
            'response' => "🌍 **Market research isn't switched on yet**\n\n"
                . "To research current markets, trends and business opportunities, I need internet access, which needs an AI key. "
                . "An administrator can add one under **Communication Settings → AI customer assistant → OpenAI API key**.\n\n"
                . "Meanwhile, I can answer questions about your own shop right away:\n"
                . "• \"show low stock products\"\n"
                . "• \"what is in stock\"\n"
                . "• \"how many Nike Air Max 90 do we have\"\n"
                . "• \"top selling products\"\n"
                . "• \"inventory value\"",
            'sources' => [],
            'query_type' => 'business_research',
            'report' => false,
            'research_performed' => false
        ];
    }
    if (!function_exists('curl_init')) {
        error_log('Brave Search is unavailable because PHP cURL is not enabled.');
        return [
            'response' => buildUnassistedResearchReport(
                $researchQuestion,
                [],
                $snapshot,
                "Live web research was not performed because PHP's cURL extension is unavailable."
            ),
            'sources' => [],
            'query_type' => 'business_research',
            'report' => true,
            'research_performed' => false
        ];
    }

    $queries = buildBusinessResearchQueries($researchQuestion, $country);
    if (!$queries) {
        $note = 'Live web research was not performed because the question contained no searchable topic after contact details and common request words were removed.';
        return [
            'response' => buildUnassistedResearchReport($researchQuestion, [], $snapshot, $note),
            'sources' => [],
            'query_type' => 'business_research',
            'report' => true,
            'research_performed' => false
        ];
    }

    $search = fetchZimbabweBusinessResults($queries, $apiKey, $country);
    $sources = [];
    foreach (array_slice($search['results'], 0, 8) as $result) {
        $url = (string)($result['url'] ?? '');
        $parts = parse_url($url);
        if (!in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])) {
            continue;
        }

        $title = trim(html_entity_decode(strip_tags((string)($result['title'] ?? 'Untitled source')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $description = trim(html_entity_decode(strip_tags((string)($result['description'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $sources[] = [
            'id' => 'S' . (count($sources) + 1),
            'title' => function_exists('mb_substr') ? mb_substr($title, 0, 240, 'UTF-8') : substr($title, 0, 240),
            'description' => function_exists('mb_substr') ? mb_substr($description, 0, 900, 'UTF-8') : substr($description, 0, 900),
            'date' => formatResearchSourceDate($result),
            'url' => $url
        ];
    }

    if (!$sources) {
        $openAiResult = runOpenAiWebResearchReport($researchQuestion, $snapshot);
        if ($openAiResult !== null) {
            return $openAiResult;
        }
        $reason = 'Brave Search returned no usable results';
        foreach ($search['errors'] as $error) {
            if (strpos($error, 'HTTP 401') !== false || strpos($error, 'HTTP 403') !== false) {
                $reason = 'Brave Search rejected the configured API key. Check BRAVE_SEARCH_API_KEY.';
                break;
            }
            if (strpos($error, 'HTTP 429') !== false) {
                $reason = 'Brave Search is rate-limited. Check the API plan or try again later.';
                break;
            }
            if (strpos($error, 'HTTP ') !== false || strpos($error, 'cURL') !== false) {
                $reason = 'Brave Search could not be reached. Check the API key and server internet connection.';
            }
        }
        return [
            'response' => buildUnassistedResearchReport(
                $researchQuestion,
                [],
                $snapshot,
                $reason . ' No current market claims were generated.'
            ),
            'sources' => [],
            'query_type' => 'business_research',
            'report' => true,
            'research_performed' => false
        ];
    }

    $snapshotForSynthesis = $snapshot === null ? null : buildAnonymizedBusinessSummary($snapshot);
    $synthesis = synthesizeResearchAnswer($researchQuestion, $sources, $snapshotForSynthesis);
    $note = $synthesis['ok'] ? '' : getResearchSetupErrorMessage($synthesis['error']);
    $report = $synthesis['ok']
        ? $synthesis['content']
        : buildUnassistedResearchReport($researchQuestion, $sources, $snapshot, $note);

    $report .= "\n\n**Sources and publication dates**\n";
    foreach ($sources as $source) {
        $report .= "• **[" . $source['id'] . "] " . $source['title'] . "**";
        if ($source['date'] !== '') {
            $report .= " (" . $source['date'] . ")";
        }
        $report .= "\n" . $source['url'] . "\n";
    }
    if ($search['errors']) {
        $report .= "\n**Research note**\nSome search angles could not be retrieved, so the findings may be incomplete.\n";
    }

    return [
        'response' => $report,
        'sources' => $sources,
        'query_type' => 'business_research',
        'report' => true,
        'research_performed' => true
    ];
}
