<?php
/**
 * Logspanel Logs API v1 client.
 *
 * Documentation: https://logspanel.com/api-docs/logs
 * Base URL:      https://logspanel.com/api/v1
 *
 * - Bearer authentication, always server-side.
 * - Connection + request timeouts.
 * - Response shape validation.
 * - Bounded retries with exponential backoff (Retry-After respected).
 * - Structured logging via an injected callable; the API key is never logged.
 */

class LogspanelApiException extends RuntimeException
{
    /** @var int HTTP status (0 when the request never reached the API) */
    public $httpStatus = 0;
    /** @var string Documented API error code, e.g. OUT_OF_STOCK */
    public $apiCode = '';
    /** @var array|null Decoded error payload */
    public $payload = null;
    /** @var string Support request id from the API when present */
    public $requestId = '';
    /** @var bool True when the outcome of the request is unknown (connectivity/timeout) */
    public $uncertain = false;

    public function __construct(string $message, int $httpStatus = 0, string $apiCode = '', $payload = null, string $requestId = '', bool $uncertain = false)
    {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
        $this->apiCode = $apiCode;
        $this->payload = $payload;
        $this->requestId = $requestId;
        $this->uncertain = $uncertain;
    }

    public function isTransportFailure(): bool
    {
        return $this->uncertain;
    }
}

class LogspanelClient
{
    const DEFAULT_BASE_URL = 'https://logspanel.com/api/v1';

    /** @var string */
    private $apiKey;
    /** @var string */
    private $baseUrl;
    /** @var callable|null */
    private $transport;
    /** @var callable|null */
    private $logger;
    /** @var int */
    private $maxAttempts = 3;
    /** @var int */
    private $timeout = 20;
    /** @var int */
    private $connectTimeout = 8;

    public function __construct(string $apiKey, string $baseUrl = self::DEFAULT_BASE_URL, ?callable $transport = null, ?callable $logger = null)
    {
        $this->apiKey = trim($apiKey);
        $this->baseUrl = rtrim($baseUrl !== '' ? $baseUrl : self::DEFAULT_BASE_URL, '/');
        $this->transport = $transport;
        $this->logger = $logger;
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== '';
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    /** @return array{balance:float,currency:string,raw:array} */
    public function getWallet(): array
    {
        $data = $this->request('GET', '/wallet', [], null, 'wallet');
        $balance = isset($data['balance']) ? (float) $data['balance'] : 0.0;
        return [
            'balance' => $balance,
            'currency' => isset($data['currency']) ? (string) $data['currency'] : 'NGN',
            'raw' => is_array($data) ? $data : [],
        ];
    }

    /** @return array<int,array> */
    public function getParentCategories(): array
    {
        $data = $this->request('GET', '/logs/parent-categories', [], null, 'parent-categories');
        if (!is_array($data)) {
            throw new LogspanelApiException('Unexpected parent category response.', 0, 'INVALID_RESPONSE');
        }
        return array_values(array_filter($data, 'is_array'));
    }

    /**
     * One page of categories.
     * @return array{items:array,links:array,meta:array}
     */
    public function getCategories(int $perPage = 100, ?int $parentCategoryId = null, int $page = 1): array
    {
        $query = ['per_page' => max(1, min(100, $perPage)), 'page' => max(1, $page)];
        if ($parentCategoryId !== null) {
            $query['parent_category_id'] = (int) $parentCategoryId;
        }
        return $this->requestPage('GET', '/logs/categories', $query, 'categories');
    }

    /** @return array */
    public function getCategory(int $categoryId): array
    {
        $data = $this->request('GET', '/logs/categories/' . rawurlencode((string) $categoryId), [], null, 'category');
        if (!is_array($data)) {
            throw new LogspanelApiException('Unexpected category response.', 0, 'INVALID_RESPONSE');
        }
        return $data;
    }

    /** @return array{items:array,links:array,meta:array} */
    public function getProducts(int $perPage = 100, int $page = 1): array
    {
        return $this->requestPage('GET', '/logs/products', [
            'per_page' => max(1, min(100, $perPage)),
            'page' => max(1, $page),
        ], 'products');
    }

    /** @return array */
    public function getProduct(string $productRef): array
    {
        $data = $this->request('GET', '/logs/products/' . rawurlencode($productRef), [], null, 'product');
        if (!is_array($data)) {
            throw new LogspanelApiException('Unexpected product response.', 0, 'INVALID_RESPONSE');
        }
        return $data;
    }

    /**
     * Walk every page of a paginated collection by following links.next.
     *
     * @return array{items:array,pages:int}
     */
    public function getAll(string $path, array $query = [], int $maxPages = 200): array
    {
        $items = [];
        $pages = 0;
        $page = 1;
        $query['per_page'] = isset($query['per_page']) ? max(1, min(100, (int) $query['per_page'])) : 100;

        while ($pages < $maxPages) {
            $query['page'] = $page;
            $envelope = $this->requestPage('GET', $path, $query, 'paginate');
            $pages++;
            foreach ($envelope['items'] as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }
            $next = isset($envelope['links']['next']) ? $envelope['links']['next'] : null;
            if ($next === null || $next === '') {
                break;
            }
            $nextQuery = $this->nextPageQuery((string) $next);
            if ($nextQuery === null) {
                // Unknown link shape: fall back to the documented ?page= parameter.
                if (count($envelope['items']) === 0) {
                    break;
                }
                $page++;
                continue;
            }
            $query = array_merge($query, $nextQuery);
            $page = isset($query['page']) ? (int) $query['page'] : $page + 1;
        }

        return ['items' => $items, 'pages' => $pages];
    }

    /**
     * POST /logs/orders. The payload must contain exactly one of product_ref/category_id,
     * a quantity and an idempotency_key. Never send a price.
     *
     * @return array{status:int,data:array,headers:array}
     */
    public function purchase(array $payload): array
    {
        return $this->requestRaw('POST', '/logs/orders', [], $payload, 'purchase', true);
    }

    /** @return array{items:array,links:array,meta:array} */
    public function getOrders(array $query = []): array
    {
        return $this->requestPage('GET', '/logs/orders', $query, 'orders');
    }

    /** @return array{status:int,data:array,headers:array} */
    public function getOrder(string $orderId): array
    {
        return $this->requestRaw('GET', '/logs/orders/' . rawurlencode($orderId), [], null, 'order', false);
    }

    /**
     * Validate the bearer token by hitting GET /wallet.
     * @return array{ok:bool,balance:?float,currency:?string,error:?string,code:?string,status:int}
     */
    public function testConnection(): array
    {
        try {
            $wallet = $this->getWallet();
            return [
                'ok' => true,
                'balance' => $wallet['balance'],
                'currency' => $wallet['currency'],
                'error' => null,
                'code' => null,
                'status' => 200,
            ];
        } catch (LogspanelApiException $e) {
            return [
                'ok' => false,
                'balance' => null,
                'currency' => null,
                'error' => $e->getMessage(),
                'code' => $e->apiCode,
                'status' => $e->httpStatus,
            ];
        }
    }

    // ---------------------------------------------------------------- internals

    /**
     * @return array{items:array,links:array,meta:array}
     */
    private function requestPage(string $method, string $path, array $query, string $action): array
    {
        $raw = $this->requestRaw($method, $path, $query, null, $action, false);
        $payload = $raw['data'];
        $items = [];
        if (isset($payload['data']) && is_array($payload['data'])) {
            $items = array_values($payload['data']);
        } elseif (is_array($payload)) {
            $items = array_values($payload);
        }
        return [
            'items' => $items,
            'links' => isset($payload['links']) && is_array($payload['links']) ? $payload['links'] : [],
            'meta' => isset($payload['meta']) && is_array($payload['meta']) ? $payload['meta'] : [],
        ];
    }

    /**
     * @return array The `data` member of a successful response.
     */
    private function request(string $method, string $path, array $query, ?array $body, string $action)
    {
        $raw = $this->requestRaw($method, $path, $query, $body, $action, $method !== 'GET');
        return $raw['data'];
    }

    /**
     * @return array{status:int,data:mixed,headers:array}
     */
    private function requestRaw(string $method, string $path, array $query, ?array $body, string $action, bool $idempotent): array
    {
        if (!$this->isConfigured()) {
            throw new LogspanelApiException('Logspanel API key is not configured.', 0, 'API_KEY_MISSING');
        }

        $url = $this->baseUrl . $path;
        if (!empty($query)) {
            $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($query);
        }

        $headers = [
            'Accept: application/json',
            'Authorization: Bearer ' . $this->apiKey,
        ];
        $jsonBody = null;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $jsonBody = json_encode($body, JSON_UNESCAPED_SLASHES);
            if ($jsonBody === false) {
                throw new LogspanelApiException('Could not encode request body.', 0, 'REQUEST_ENCODE_FAILED');
            }
        }

        $attempt = 0;
        $lastError = null;
        while ($attempt < $this->maxAttempts) {
            $attempt++;
            $started = microtime(true);
            $response = $this->send($method, $url, $headers, $jsonBody);
            $duration = (int) round((microtime(true) - $started) * 1000);
            $status = (int) ($response['status'] ?? 0);
            $rawBody = (string) ($response['body'] ?? '');
            $curlError = (string) ($response['error'] ?? '');

            if ($curlError !== '' || $status === 0) {
                $this->log($action, $method, $path, 0, 'TRANSPORT_ERROR', $curlError, '', $duration);
                $lastError = new LogspanelApiException(
                    'Could not reach Logspanel: ' . ($curlError !== '' ? $curlError : 'no response'),
                    0,
                    'TRANSPORT_ERROR',
                    null,
                    '',
                    true
                );
                if ($attempt < $this->maxAttempts) {
                    $this->sleepBackoff($attempt);
                    continue;
                }
                throw $lastError;
            }

            $decoded = json_decode($rawBody, true);
            if (!is_array($decoded)) {
                $decoded = [];
            }

            if ($status >= 200 && $status < 300) {
                if (empty($decoded) || !array_key_exists('success', $decoded) || $decoded['success'] !== true) {
                    $this->log($action, $method, $path, $status, 'INVALID_RESPONSE', 'Malformed API response', '', $duration);
                    throw new LogspanelApiException('Unexpected response from Logspanel.', $status, 'INVALID_RESPONSE', $decoded);
                }
                $this->log($action, $method, $path, $status, '', '', (string) ($decoded['request_id'] ?? ''), $duration);
                return [
                    'status' => $status,
                    'data' => isset($decoded['data']) ? $decoded['data'] : null,
                    'headers' => isset($response['headers']) && is_array($response['headers']) ? $response['headers'] : [],
                    'envelope' => $decoded,
                ];
            }

            $apiCode = (string) ($decoded['code'] ?? 'HTTP_' . $status);
            $message = (string) ($decoded['message'] ?? ('Logspanel API error (HTTP ' . $status . ')'));
            $requestId = (string) ($decoded['request_id'] ?? $decoded['requestId'] ?? '');
            $this->log($action, $method, $path, $status, $apiCode, $message, $requestId, $duration);

            $lastError = new LogspanelApiException($message, $status, $apiCode, $decoded, $requestId, false);

            $retryable = in_array($status, [429, 500, 502, 503, 504], true);
            if ($retryable && $attempt < $this->maxAttempts) {
                $retryAfter = $this->retryAfterSeconds($response['headers'] ?? []);
                $this->sleepBackoff($attempt, $retryAfter);
                continue;
            }

            throw $lastError;
        }

        throw $lastError !== null
            ? $lastError
            : new LogspanelApiException('Logspanel request failed.', 0, 'REQUEST_FAILED', null, '', true);
    }

    /**
     * @return array{status:int,body:string,error:string,headers:array}
     */
    private function send(string $method, string $url, array $headers, ?string $body): array
    {
        if ($this->transport !== null) {
            return (array) call_user_func($this->transport, $method, $url, $headers, $body, $this->timeout);
        }

        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'error' => 'cURL extension is not available', 'headers' => []];
        }

        $responseHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => function ($ch, $headerLine) use (&$responseHeaders) {
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($headerLine);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $result = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }

        return [
            'status' => $status,
            'body' => is_string($result) ? $result : '',
            'error' => (string) $error,
            'headers' => $responseHeaders,
        ];
    }

    private function nextPageQuery(string $nextUrl): ?array
    {
        $query = parse_url($nextUrl, PHP_URL_QUERY);
        if (!is_string($query) || $query === '') {
            return null;
        }
        $params = [];
        parse_str($query, $params);
        return empty($params) ? null : $params;
    }

    private function retryAfterSeconds(array $headers): ?int
    {
        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) === 'retry-after') {
                $seconds = (int) trim((string) $value);
                return $seconds > 0 ? min($seconds, 10) : null;
            }
        }
        return null;
    }

    private function sleepBackoff(int $attempt, ?int $retryAfter = null): void
    {
        $seconds = $retryAfter !== null ? (float) $retryAfter : (0.25 * (2 ** ($attempt - 1)));
        $microseconds = (int) round(min($seconds, 10) * 1000000);
        if ($microseconds > 0) {
            usleep($microseconds);
        }
    }

    private function log(string $action, string $method, string $path, int $status, string $code, string $message, string $requestId, int $durationMs): void
    {
        if ($this->logger === null) {
            return;
        }
        $safeMessage = $this->redact($message);
        call_user_func($this->logger, [
            'provider' => 'logspanel',
            'action' => $action,
            'method' => $method,
            'path' => $path,
            'http_status' => $status,
            'api_code' => $code,
            'message' => $safeMessage,
            'request_id' => $requestId,
            'duration_ms' => $durationMs,
        ]);
    }

    private function redact(string $text): string
    {
        if ($this->apiKey !== '') {
            $text = str_replace($this->apiKey, '[redacted]', $text);
        }
        return preg_replace('/Bearer\s+[A-Za-z0-9._\-]+/i', 'Bearer [redacted]', $text);
    }
}
