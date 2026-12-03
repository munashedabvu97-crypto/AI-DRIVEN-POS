<?php
/**
 * Search Brave and turn Zimbabwe-specific results into a practical research brief.
 * Configure BRAVE_SEARCH_API_KEY in the server environment.
 */
/**
 * Brave Search API key / country: server environment first, then config/communication.local.php
 * (or the encrypted Communication Settings store). The key never reaches the browser.
 */
function braveSearchSetting(string $name): ?string
{
    $env = getenv($name);
    if ($env !== false && trim($env) !== '') {
        return trim($env);
    }
    try {
        if (!function_exists('commConfig')) {
            $bootstrap = __DIR__ . '/../includes/communication/bootstrap.php';
            if (!is_file($bootstrap)) {
                return null;
            }
            require_once $bootstrap;
        }
        $value = commConfig($name);
        return ($value !== null && trim($value) !== '') ? trim($value) : null;
    } catch (Throwable $e) {
        error_log('Brave Search setting ' . $name . ' could not be read: ' . $e->getMessage());
        return null;
    }
}

function braveSearchApiKey(): ?string
{
    return braveSearchSetting('BRAVE_SEARCH_API_KEY');
}

/**
 * Brave only accepts certain country codes (Zimbabwe is not one of them). For anything else search
 * worldwide; the research queries already include the country name, so results stay local.
 */
function braveApiCountry(string $country): string
{
    $supported = ['AR','AU','AT','BE','BR','CA','CL','DK','FI','FR','DE','GR','HK','IN','ID','IT','JP','KR','MY','MX','NL','NZ','NO','CN','PL','PT','PH','RU','SA','ZA','ES','SE','CH','TW','TR','GB','US'];
    $country = strtoupper($country);
    return in_array($country, $supported, true) ? $country : 'ALL';
}

function braveSearchCountry(): string
{
    $country = strtoupper((string)(braveSearchSetting('BRAVE_SEARCH_COUNTRY') ?: 'ZW'));
    return preg_match('/^[A-Z]{2}$/', $country) ? $country : 'ZW';
}

function classifyZimbabweBusinessIndustry($question)
{
    $industries = [
        'agriculture and food' => ['agriculture', 'farming', 'farm', 'crop', 'livestock', 'poultry', 'maize', 'tobacco', 'horticulture', 'food', 'grocery', 'grocery store', 'bakery', 'restaurant', 'catering'],
        'footwear and apparel retail' => ['clothing', 'apparel', 'fashion', 'shoes', 'shoe', 'footwear', 'sneaker'],
        'retail and consumer goods' => ['retail', 'shop', 'store', 'wholesale', 'cosmetics', 'beauty', 'electronics', 'phone', 'furniture'],
        'manufacturing' => ['manufacturing', 'factory', 'production', 'industrial', 'packaging', 'textile'],
        'transport and logistics' => ['transport', 'logistics', 'delivery', 'freight', 'courier', 'vehicle', 'taxi'],
        'tourism and hospitality' => ['tourism', 'tourist', 'hotel', 'lodge', 'hospitality', 'travel', 'safari'],
        'construction and property' => ['construction', 'building', 'property', 'real estate', 'housing', 'plumbing', 'electrical'],
        'health and wellness' => ['health', 'clinic', 'medical', 'pharmacy', 'wellness', 'fitness', 'gym'],
        'education and training' => ['education', 'school', 'training', 'tutoring', 'course'],
        'technology and digital services' => ['technology', 'software', 'app', 'digital', 'it services', 'internet', 'telecom', 'online'],
        'mining and energy' => ['mining', 'mine', 'minerals', 'gold', 'lithium', 'energy', 'solar', 'electricity', 'fuel'],
        'professional and personal services' => ['service', 'services', 'consulting', 'accounting', 'legal', 'cleaning', 'salon', 'barber', 'repair', 'maintenance'],
        'financial services' => ['finance', 'financial', 'banking', 'insurance', 'microfinance', 'payments', 'money transfer']
    ];

    $normalizedQuestion = function_exists('mb_strtolower') ? mb_strtolower($question, 'UTF-8') : strtolower($question);
    foreach ($industries as $industry => $keywords) {
        foreach ($keywords as $keyword) {
            if (preg_match('/\b' . preg_quote($keyword, '/') . '\b/u', $normalizedQuestion)) {
                return $industry;
            }
        }
    }

    return 'general business';
}

function getZimbabweResearchFocus($question)
{
    $focuses = [
        'regulation and compliance' => '/\b(regulation|regulations|law|legal|licen[cs]e|permit|tax|compliance|duty|customs|import)\b/i',
        'suppliers and sourcing' => '/\b(supplier|suppliers|wholesale|wholesaler|source|sourcing|where to buy|distributor)\b/i',
        'competitors and positioning' => '/\b(competitor|competitors|competition|compare|market share|differentiate)\b/i',
        'pricing and costs' => '/\b(price|pricing|cost|costs|margin|profit|affordable|charge)\b/i',
        'market demand and opportunity' => '/\b(demand|market|opportunit\w*|trend|popular|profitable|start|launch|open|invest|business idea|should i)\b/i'
    ];

    foreach ($focuses as $focus => $pattern) {
        if (preg_match($pattern, $question)) {
            return $focus;
        }
    }

    return 'market overview';
}

if (!function_exists('isZimbabweBusinessResearchQuery')) {
    function isZimbabweBusinessResearchQuery($query)
    {
        $researchIntent = preg_match(
            '/\b(research|deep dive|deep search|market|business(?:es)?|company|companies|industry|industries|supplier|suppliers|competitor|competitors|regulation|regulations|demand|opportunit|trend|invest|recommend|recommendation|decision|decide|start a business|launch a business|should i (?:open|start|sell|stock)|business to (?:start|open)|good business|search (?:the )?(?:web|market|industry|suppliers?|competitors?))\b/i',
            $query
        );
        $mentionsZimbabwe = preg_match('/\b(zimbabwe|zimbabwean|harare|bulawayo|mutare|gweru|masvingo|victoria falls)\b/i', $query);

        return (bool)($researchIntent || ($mentionsZimbabwe && preg_match('/\b(business|market|industry|supplier|competitor|price|trend|economy|economic|product|service|sell|buy|agriculture|farming|retail|footwear|clothing|tourism|construction|health|education|technology|mining|finance)\b/i', $query)));
    }
}

function getZimbabweDecisionSignals($db, $industry)
{
    if (!($db instanceof PDO)) {
        return '';
    }

    try {
        $stmt = $db->query(
            "SELECT p.product_name, c.name AS category_name, SUM(ii.quantity) AS units_sold,
                    SUM(ii.subtotal) AS revenue, p.stock_quantity
             FROM invoice_items ii
             JOIN invoices i ON i.id = ii.invoice_id
             JOIN products p ON p.id = ii.product_id
             LEFT JOIN categories c ON c.id = p.category_id
             WHERE i.payment_status = 'paid'
               AND i.created_at >= DATE_SUB(NOW(), INTERVAL 90 DAY)
             GROUP BY p.id, p.product_name, c.name, p.stock_quantity
             ORDER BY units_sold DESC
             LIMIT 5"
        );
        $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $exception) {
        error_log('Unable to load POS decision signals: ' . $exception->getMessage());
        return '';
    }

    if (!$products) {
        return "\n**POS decision signal (last 90 days):** No paid-sale history is available yet. Use a small pilot to collect demand data before committing to a large purchase.\n";
    }

    $signal = "\n**POS decision signal (last 90 days):** These are your store's paid sales, not a measure of the Zimbabwe-wide market";
    if ($industry !== 'general business') {
        $signal .= " or proof of demand in " . $industry;
    }
    $signal .= ":\n";

    foreach ($products as $product) {
        $signal .= "• " . $product['product_name'];
        if (!empty($product['category_name'])) {
            $signal .= " (" . $product['category_name'] . ")";
        }
        $signal .= " — " . (int)$product['units_sold'] . " units sold; " . (int)$product['stock_quantity'] . " currently in stock\n";
    }

    return $signal;
}

function buildZimbabweDecisionGuide($focus)
{
    $guides = [
        'regulation and compliance' => 'Before acting, verify requirements with the responsible Zimbabwe authority or a qualified local adviser; confirm the date and scope of any rule.',
        'suppliers and sourcing' => 'Compare at least three suppliers on delivered cost, minimum order, lead time, payment terms, returns, and references. Verify the supplier before sending money.',
        'competitors and positioning' => 'Compare the same product or service, customer segment, location, and quality. Look for an unmet customer need rather than relying on advertised prices alone.',
        'pricing and costs' => 'Build a landed-cost calculation that includes purchase cost, transport, duties/taxes where applicable, payment fees, and currency changes; test a margin that still covers overhead.',
        'market demand and opportunity' => 'Validate demand with local customer interviews or a small paid pilot. Estimate startup and operating costs, competition, supply reliability, and break-even sales before investing.',
        'market overview' => 'Use the sources to validate customer demand, competing offers, supplier reliability, regulatory requirements, and total operating costs before making a commitment.'
    ];

    return $guides[$focus] ?? $guides['market overview'];
}

function buildZimbabweResearchQueries($question, $industry)
{
    $topic = $industry === 'general business' ? $question : $industry;

    return array_values(array_unique([
        trim($question . ' Zimbabwe'),
        trim($topic . ' Zimbabwe market demand competitors trends'),
        trim($topic . ' Zimbabwe suppliers costs regulations')
    ]));
}

function fetchZimbabweBusinessResults($queries, $apiKey, $country = 'ZW')
{
    if (!function_exists('curl_multi_init')) {
        return ['results' => [], 'errors' => ["PHP's cURL multi extension is unavailable."]];
    }
    if (!preg_match('/^[A-Z]{2}$/', strtoupper((string)$country))) {
        return ['results' => [], 'errors' => ['The Brave Search country code is invalid.']];
    }

    $multiHandle = curl_multi_init();
    if ($multiHandle === false) {
        return ['results' => [], 'errors' => ['PHP could not initialize concurrent Brave Search requests.']];
    }
    $handles = [];

    foreach ($queries as $query) {
        $url = 'https://api.search.brave.com/res/v1/web/search?' . http_build_query([
            'q' => $query,
            'country' => braveApiCountry($country),
            'search_lang' => 'en',
            'count' => 5,
            'safesearch' => 'moderate',
            'result_filter' => 'web',
        ]);

        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'X-Subscription-Token: ' . $apiKey,
            ],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4, // avoids slow fallback on networks with a broken IPv6 route
            CURLOPT_TIMEOUT => 7,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        curl_multi_add_handle($multiHandle, $handle);
        $handles[] = $handle;
    }

    $running = null;
    do {
        $multiStatus = curl_multi_exec($multiHandle, $running);
        if ($running > 0 && $multiStatus === CURLM_OK) {
            $selected = curl_multi_select($multiHandle, 1.0);
            if ($selected === -1) {
                usleep(100000);
            }
        }
    } while ($running > 0 && $multiStatus === CURLM_OK);

    $results = [];
    $errors = [];
    if ($multiStatus !== CURLM_OK) {
        $errors[] = 'Brave Search request group failed with cURL multi status ' . $multiStatus . '.';
    }
    foreach ($handles as $handle) {
        $body = curl_multi_getcontent($handle);
        $curlError = curl_error($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);

        if ($body === false || $status < 200 || $status >= 300) {
            $errors[] = 'Brave Search request failed (HTTP ' . $status . '): ' . $curlError;
        } else {
            $payload = json_decode($body, true);
            if (!is_array($payload)) {
                $errors[] = 'Brave Search returned invalid JSON.';
            } else {
                foreach (($payload['web']['results'] ?? []) as $result) {
                    $resultUrl = (string)($result['url'] ?? '');
                    if (preg_match('#^https?://#i', $resultUrl)) {
                        $results[$resultUrl] = $result;
                    }
                }
            }
        }

        curl_multi_remove_handle($multiHandle, $handle);
        curl_close($handle);
    }
    curl_multi_close($multiHandle);

    foreach ($errors as $error) {
        error_log($error);
    }

    return ['results' => array_values($results), 'errors' => $errors];
}

/**
 * Answer a general question with live web results when no AI key is configured.
 * Returns ['response' => text, 'sources' => [[id,title,url,date]]] or null (no key, no results, trivial question).
 */
function braveWebSearchAnswer(string $question): ?array
{
    $apiKey = braveSearchApiKey();
    $query = trim(preg_replace('/\s+/', ' ', $question));
    if (!$apiKey || str_word_count($query) < 2) {
        return null;
    }
    $query = function_exists('mb_substr') ? mb_substr($query, 0, 300) : substr($query, 0, 300);
    $search = fetchZimbabweBusinessResults([$query], $apiKey, braveSearchCountry());
    if (!$search['results']) {
        return null;
    }
    $clean = static fn($text) => trim(html_entity_decode(strip_tags((string)$text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $lines = [];
    $sources = [];
    foreach (array_slice($search['results'], 0, 5) as $result) {
        $url = (string)($result['url'] ?? '');
        if (!preg_match('#^https?://#i', $url)) {
            continue;
        }
        $title = $clean($result['title'] ?? 'Untitled');
        $snippet = $clean($result['description'] ?? '');
        if (function_exists('mb_strlen') && mb_strlen($snippet) > 220) {
            $snippet = mb_substr($snippet, 0, 217) . '…';
        }
        $n = count($sources) + 1;
        $lines[] = "$n. **$title** [S$n] — $snippet (" . parse_url($url, PHP_URL_HOST) . ")";
        $sources[] = ['id' => 'S' . $n, 'title' => $title, 'url' => $url, 'date' => $result['age'] ?? ($result['page_age'] ?? '')];
    }
    if (!$sources) {
        return null;
    }
    return [
        'response' => "🌐 **Here's what I found on the web:**\n\n" . implode("\n\n", $lines)
            . "\n\n_These are live web search results, not checked facts — tap a [S1]-style link to open the source and confirm details._",
        'sources' => $sources,
    ];
}
