<?php
/**
 * Minimal Meta Graph API client (Messenger Platform, Pages API, WhatsApp Cloud API).
 * Official HTTPS endpoints only. The transport is injectable for automated tests.
 */

require_once __DIR__ . '/bootstrap.php';

/**
 * Graph API base URL. Only the server environment (COMM_GRAPH_BASE_URL) can change it — automated tests point
 * it at a local mock so Meta is never contacted. It must be https, or plain http on this machine; it can never be
 * changed from the browser, the database or the settings page.
 */
function commGraphBaseUrl(): string
{
    $env = getenv('COMM_GRAPH_BASE_URL');
    if ($env !== false && trim($env) !== '') {
        $parts = parse_url(trim($env));
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        if ($scheme === 'https' || ($scheme === 'http' && in_array($host, ['127.0.0.1', 'localhost'], true))) {
            return rtrim(trim($env), '/');
        }
        // Fail closed: a mistyped override must never silently fall back to the real Meta API.
        error_log('COMM_GRAPH_BASE_URL is invalid (must be https, or http on localhost); Graph requests are blocked.');
        return 'https://graph-base-url-invalid.invalid';
    }
    return 'https://graph.facebook.com';
}

class MetaGraphClient
{
    private string $version;
    /** @var callable|null fn(string $method, string $url, array $headers, $body): array{status:int, body:string, error:?string} */
    private $transport;

    public function __construct(?string $version = null, ?callable $transport = null)
    {
        $this->version = $version ?? commGraphVersion();
        $this->transport = $transport;
    }

    public function url(string $path): string
    {
        return commGraphBaseUrl() . '/' . $this->version . '/' . ltrim($path, '/');
    }

    /**
     * @param array $params query parameters (GET/DELETE) or JSON body (POST)
     * @param array|null $multipart form fields incl. CURLFile values (forces multipart POST)
     * @return array{ok:bool,status:int,data:array,error:?array}
     */
    public function request(string $method, string $path, array $params = [], ?string $token = null, ?array $multipart = null): array
    {
        $method = strtoupper($method);
        $url = $this->url($path);
        $headers = ['Accept: application/json'];
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
            if (commConfig('COMM_USE_APPSECRET_PROOF') === '1' && ($secret = commConfig('META_APP_SECRET'))) {
                $params['appsecret_proof'] = hash_hmac('sha256', $token, $secret);
            }
        }
        $body = null;
        if ($multipart !== null) {
            $body = $multipart + $params;
        } elseif ($method === 'GET' || $method === 'DELETE') {
            if ($params) {
                $url .= '?' . http_build_query($params);
            }
        } else {
            $headers[] = 'Content-Type: application/json';
            $body = json_encode($params, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
        }

        $response = $this->send($method, $url, $headers, $body);
        return self::interpret($response);
    }

    /** Download binary content (media). Bearer token only for WhatsApp media URLs. */
    public function download(string $url, ?string $token = null, int $maxBytes = COMM_MAX_MEDIA_BYTES): array
    {
        if (!preg_match('#^https://#i', $url)) {
            return ['ok' => false, 'error' => 'Only HTTPS media URLs are downloaded.'];
        }
        $headers = $token ? ['Authorization: Bearer ' . $token] : [];
        $response = $this->send('GET', $url, $headers, null, $maxBytes);
        if ($response['error'] !== null || $response['status'] < 200 || $response['status'] >= 300) {
            return ['ok' => false, 'error' => $response['error'] ?: ('HTTP ' . $response['status'])];
        }
        return ['ok' => true, 'body' => $response['body'], 'content_type' => $response['content_type'] ?? null];
    }

    private function send(string $method, string $url, array $headers, $body, int $maxBytes = 5242880): array
    {
        if ($this->transport) {
            return ($this->transport)($method, $url, $headers, $body) + ['error' => null, 'content_type' => null];
        }
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'error' => 'PHP cURL extension is not enabled.', 'content_type' => null];
        }
        // Retry once only when the connection itself failed (nothing was sent), so a retry can never duplicate a message.
        $result = $this->curlOnce($method, $url, $headers, $body, $maxBytes);
        if ($result['connect_failed']) {
            $result = $this->curlOnce($method, $url, $headers, $body, $maxBytes);
        }
        unset($result['connect_failed']);
        return $result;
    }

    private function curlOnce(string $method, string $url, array $headers, $body, int $maxBytes): array
    {
        $buffer = '';
        $tooLarge = false;
        // Plain http is allowed only for the local test mock configured through the server environment.
        $allowHttp = strpos($url, 'http://') === 0 && strpos($url, commGraphBaseUrl() . '/') === 0;
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 10,
            // IPv4 by default: on networks with a broken IPv6 route, cURL otherwise stalls for seconds before falling back.
            CURLOPT_IPRESOLVE => strtolower((string)commConfig('COMM_CURL_IPRESOLVE', 'v4')) === 'any' ? CURL_IPRESOLVE_WHATEVER : CURL_IPRESOLVE_V4,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_PROTOCOLS => $allowHttp ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'ClassicPOS-CommunicationCentre/1.0',
            CURLOPT_WRITEFUNCTION => static function ($ch, $chunk) use (&$buffer, &$tooLarge, $maxBytes) {
                if (strlen($buffer) + strlen($chunk) > $maxBytes) {
                    $tooLarge = true;
                    return 0;
                }
                $buffer .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }
        curl_exec($handle);
        $errno = curl_errno($handle);
        $error = $errno ? curl_error($handle) : null;
        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $contentType = curl_getinfo($handle, CURLINFO_CONTENT_TYPE) ?: null;
        $neverConnected = (float)curl_getinfo($handle, CURLINFO_CONNECT_TIME) === 0.0;
        curl_close($handle);
        if ($tooLarge) {
            $error = 'Response exceeded the ' . round($maxBytes / 1048576) . ' MB limit.';
        }
        $connectFailed = in_array($errno, [6, 7], true) || ($errno === 28 && $neverConnected); // resolve / connect / connect-timeout
        return ['status' => $status, 'body' => $buffer, 'error' => $error, 'content_type' => $contentType, 'connect_failed' => $connectFailed];
    }

    public static function interpret(array $response): array
    {
        if (($response['error'] ?? null) !== null && (int)($response['status'] ?? 0) === 0) {
            return [
                'ok' => false,
                'status' => 0,
                'data' => [],
                'error' => ['kind' => 'network', 'code' => null, 'subcode' => null, 'message' => 'Could not reach Meta: ' . $response['error']],
            ];
        }
        $status = (int)$response['status'];
        $data = json_decode((string)$response['body'], true);
        if (!is_array($data)) {
            $data = [];
        }
        if ($status >= 200 && $status < 300 && !isset($data['error'])) {
            return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => null];
        }
        $err = $data['error'] ?? [];
        $code = isset($err['code']) ? (int)$err['code'] : null;
        $subcode = isset($err['error_subcode']) ? (int)$err['error_subcode'] : null;
        $message = (string)($err['error_user_msg'] ?? $err['message'] ?? ('Meta API returned HTTP ' . $status));
        if (!empty($err['error_data']['details'])) {
            $message .= ' — ' . $err['error_data']['details'];
        }
        return [
            'ok' => false,
            'status' => $status,
            'data' => $data,
            'error' => [
                'kind' => self::classify($code, $subcode, $status),
                'code' => $code,
                'subcode' => $subcode,
                'message' => $message,
                'fbtrace_id' => $err['fbtrace_id'] ?? null,
            ],
        ];
    }

    /** Map Graph / WhatsApp error codes to categories the UI can explain. */
    public static function classify(?int $code, ?int $subcode, int $status = 0): string
    {
        if ($code === 190 || $code === 102 || in_array($subcode, [458, 459, 460, 463, 464, 467, 492], true)) {
            return 'token_expired';
        }
        if (($code === 10 && $subcode === 2018278) || $code === 131047 || $code === 551 || $subcode === 2018108) {
            return 'window';
        }
        if (in_array($code, [4, 17, 32, 613, 80007, 130429, 131048, 131056], true)) {
            return 'rate_limit';
        }
        if ($code === 10 || $code === 3 || $code === 200 || ($code !== null && $code > 200 && $code < 300) || $code === 131005 || $code === 131031) {
            return 'permission';
        }
        if (($code === 100 && in_array($subcode, [2018001, 2018109], true)) || in_array($code, [131026, 131051, 131052, 131053, 132000, 132001, 132012], true)) {
            return 'recipient';
        }
        if ($status >= 500 || $code === 1 || $code === 2 || $code === 131000 || $code === 131016) {
            return 'temporary';
        }
        return 'other';
    }
}

/** Human-readable explanation of a classified Meta error. */
function commExplainError(array $error, string $platform): string
{
    $kind = $error['kind'] ?? 'other';
    $detail = trim((string)($error['message'] ?? ''));
    switch ($kind) {
        case 'token_expired':
            return 'The ' . ($platform === 'whatsapp' ? 'WhatsApp' : 'Facebook Page') . ' access token has expired or was revoked. An administrator must reconnect it in Communication Settings.';
        case 'permission':
            return 'Meta refused the request because a required permission is missing or not approved (' . $detail . '). An administrator should check the app permissions in Communication Settings.';
        case 'window':
            return $platform === 'whatsapp'
                ? 'The 24-hour WhatsApp customer service window has closed. Send an approved message template instead.'
                : 'This Messenger conversation is outside the allowed messaging window. Meta does not permit a standard reply now.';
        case 'rate_limit':
            return 'Meta is rate-limiting requests. Wait a few minutes and try again.';
        case 'recipient':
            return 'Meta could not deliver to this customer (' . $detail . ').';
        case 'network':
            return 'The POS could not reach Meta. Check the internet connection and try again.';
        case 'temporary':
            return 'Meta reported a temporary error. Try again shortly.';
        default:
            return 'Meta returned an error: ' . ($detail !== '' ? $detail : 'unknown error');
    }
}
