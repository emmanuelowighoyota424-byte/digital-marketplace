<?php
/**
 * Logspanel integration service layer.
 *
 * Everything that talks to the Logspanel API, the catalog cache, the wallet and the
 * financial records lives here so the storefront and the admin panel stay thin.
 */

if (!defined('RESELLER_API_KEY') && is_file(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/config.php';
}
require_once __DIR__ . '/init_db.php';
require_once __DIR__ . '/auth_helpers.php';
require_once __DIR__ . '/logspanel_client.php';

/** Test seam: when set, the API client uses this transport instead of cURL. */
$GLOBALS['logspanel_test_transport'] = $GLOBALS['logspanel_test_transport'] ?? null;

function logspanel_set_test_transport(?callable $transport): void
{
    $GLOBALS['logspanel_test_transport'] = $transport;
}

// ---------------------------------------------------------------- configuration

function logspanel_api_key(): string
{
    $env = getenv('LOGSPANEL_API_KEY');
    if (is_string($env) && trim($env) !== '') {
        return trim($env);
    }
    if (defined('LOGSPANEL_API_KEY') && trim((string) LOGSPANEL_API_KEY) !== '') {
        return trim((string) LOGSPANEL_API_KEY);
    }
    if (function_exists('getSetting')) {
        $stored = getSetting('logspanel_api_key');
        if (is_string($stored) && trim($stored) !== '') {
            return trim($stored);
        }
    }
    return '';
}

function logspanel_api_base_url(): string
{
    $env = getenv('LOGSPANEL_API_BASE_URL');
    if (is_string($env) && trim($env) !== '') {
        return rtrim(trim($env), '/');
    }
    if (defined('LOGSPANEL_API_BASE_URL') && trim((string) LOGSPANEL_API_BASE_URL) !== '') {
        return rtrim(trim((string) LOGSPANEL_API_BASE_URL), '/');
    }
    return LogspanelClient::DEFAULT_BASE_URL;
}

function logspanel_is_configured(): bool
{
    return logspanel_api_key() !== '';
}

/** Mask a key for display: never render the stored secret. */
function logspanel_mask_key(string $key): string
{
    if ($key === '') {
        return '';
    }
    $tail = strlen($key) > 4 ? substr($key, -4) : '';
    return '••••••••' . $tail;
}

function logspanel_log_activity(array $entry): void
{
    $pdo = getDb();
    if (!$pdo) {
        return;
    }
    try {
        $st = $pdo->prepare('
            INSERT INTO api_activity_logs (provider, action, method, path, http_status, api_code, message, request_id, duration_ms)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $st->execute([
            $entry['provider'] ?? 'logspanel',
            substr((string) ($entry['action'] ?? ''), 0, 60),
            substr((string) ($entry['method'] ?? ''), 0, 10),
            substr((string) ($entry['path'] ?? ''), 0, 200),
            isset($entry['http_status']) ? (int) $entry['http_status'] : null,
            substr((string) ($entry['api_code'] ?? ''), 0, 60),
            substr((string) ($entry['message'] ?? ''), 0, 500),
            substr((string) ($entry['request_id'] ?? ''), 0, 100),
            isset($entry['duration_ms']) ? (int) $entry['duration_ms'] : null,
        ]);
    } catch (Exception $e) {
        // Logging must never break a purchase.
    }
}

function logspanel_client(): LogspanelClient
{
    return new LogspanelClient(
        logspanel_api_key(),
        logspanel_api_base_url(),
        $GLOBALS['logspanel_test_transport'],
        'logspanel_log_activity'
    );
}

// --------------------------------------------------------------------- pricing

function logspanel_markup_percent(): float
{
    $value = function_exists('getSetting') ? getSetting('markup_percent') : null;
    if ($value !== null && $value !== '') {
        return (float) $value;
    }
    return defined('MARKUP_PERCENT') ? (float) MARKUP_PERCENT : 0.0;
}

function logspanel_extra_amount(): float
{
    $value = function_exists('getSetting') ? getSetting('admin_extra_amount') : null;
    return $value !== null && $value !== '' ? (float) $value : 0.0;
}

/** Customer-facing unit price for a provider unit cost. */
function logspanel_customer_price(float $providerUnitPrice): float
{
    $withMarkup = $providerUnitPrice * (1 + logspanel_markup_percent() / 100);
    return round($withMarkup + logspanel_extra_amount(), 2);
}

/** Effective customer unit price, honouring an admin price override on complete-catalog products. */
function logspanel_effective_price(array $product): float
{
    if (isset($product['price_override']) && $product['price_override'] !== null && $product['price_override'] !== '') {
        return round((float) $product['price_override'], 2);
    }
    return logspanel_customer_price((float) ($product['selling_price'] ?? 0));
}

// --------------------------------------------------------------------- catalog

function logspanel_catalog_last_sync(): ?array
{
    $pdo = getDb();
    if (!$pdo) {
        return null;
    }
    $st = $pdo->query("SELECT * FROM logspanel_sync_runs ORDER BY id DESC LIMIT 1");
    $row = $st ? $st->fetch(PDO::FETCH_ASSOC) : null;
    return $row ?: null;
}

function logspanel_catalog_counts(): array
{
    $pdo = getDb();
    $counts = ['products' => 0, 'available_products' => 0, 'categories' => 0, 'parents' => 0];
    if (!$pdo) {
        return $counts;
    }
    $counts['products'] = (int) $pdo->query('SELECT COUNT(*) FROM logspanel_products')->fetchColumn();
    $counts['available_products'] = (int) $pdo->query('SELECT COUNT(*) FROM logspanel_products WHERE is_available = 1')->fetchColumn();
    $counts['categories'] = (int) $pdo->query('SELECT COUNT(*) FROM logspanel_categories')->fetchColumn();
    $counts['parents'] = (int) $pdo->query('SELECT COUNT(*) FROM logspanel_parent_categories')->fetchColumn();
    return $counts;
}

/**
 * Synchronize the full Logspanel catalog (parent categories, categories, products).
 * Follows pagination until links.next is null.
 *
 * @return array Statistics for the sync run.
 */
function logspanel_sync_catalog(string $trigger = 'manual'): array
{
    $pdo = getDb();
    if (!$pdo) {
        throw new RuntimeException('Database is not configured.');
    }
    $client = logspanel_client();
    if (!$client->isConfigured()) {
        throw new RuntimeException('Logspanel API key is not configured.');
    }

    $startedAt = microtime(true);
    $pdo->prepare("INSERT INTO logspanel_sync_runs (status, trigger_source) VALUES ('running', ?)")
        ->execute([$trigger]);
    $runId = (int) $pdo->lastInsertId();
    $marker = date('Y-m-d H:i:s');

    $stats = ['run_id' => $runId, 'parent_categories' => 0, 'categories' => 0, 'products' => 0, 'pages' => 0];
    $errors = [];

    try {
        // 1. Parent categories
        try {
            $parents = $client->getParentCategories();
            $upsert = $pdo->prepare('
                INSERT INTO logspanel_parent_categories (id, name, description, image, available_categories_count, synced_at)
                VALUES (?, ?, ?, ?, ?, ?)
                ON CONFLICT(id) DO UPDATE SET
                    name = excluded.name,
                    description = excluded.description,
                    image = excluded.image,
                    available_categories_count = excluded.available_categories_count,
                    synced_at = excluded.synced_at
            ');
            foreach ($parents as $parent) {
                if (!isset($parent['id'], $parent['name'])) {
                    continue;
                }
                $upsert->execute([
                    (int) $parent['id'],
                    (string) $parent['name'],
                    isset($parent['description']) ? (string) $parent['description'] : null,
                    isset($parent['image']) ? (string) $parent['image'] : null,
                    isset($parent['available_categories_count']) ? (int) $parent['available_categories_count'] : 0,
                    $marker,
                ]);
                $stats['parent_categories']++;
            }
        } catch (LogspanelApiException $e) {
            $errors[] = 'Parent categories: ' . $e->getMessage();
        }

        // 2. Categories across every page
        try {
            $all = $client->getAll('/logs/categories', ['per_page' => 100]);
            $stats['pages'] += $all['pages'];
            $upsert = $pdo->prepare('
                INSERT INTO logspanel_categories
                    (id, parent_category_id, parent_category_name, name, description, image, price, selling_price, currency, available_quantity, is_available, synced_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)
                ON CONFLICT(id) DO UPDATE SET
                    parent_category_id = excluded.parent_category_id,
                    parent_category_name = excluded.parent_category_name,
                    name = excluded.name,
                    description = excluded.description,
                    image = excluded.image,
                    price = excluded.price,
                    selling_price = excluded.selling_price,
                    currency = excluded.currency,
                    available_quantity = excluded.available_quantity,
                    is_available = 1,
                    synced_at = excluded.synced_at
            ');
            foreach ($all['items'] as $cat) {
                if (!isset($cat['id']) || !isset($cat['name'])) {
                    continue;
                }
                $parent = isset($cat['parent_category']) && is_array($cat['parent_category']) ? $cat['parent_category'] : [];
                $upsert->execute([
                    (int) $cat['id'],
                    isset($parent['id']) ? (int) $parent['id'] : null,
                    isset($parent['name']) ? (string) $parent['name'] : null,
                    (string) $cat['name'],
                    isset($cat['description']) ? (string) $cat['description'] : null,
                    isset($cat['image']) ? (string) $cat['image'] : null,
                    isset($cat['price']) ? (float) $cat['price'] : 0.0,
                    isset($cat['selling_price']) ? (float) $cat['selling_price'] : null,
                    isset($cat['currency']) ? (string) $cat['currency'] : 'NGN',
                    isset($cat['available_quantity']) ? (int) $cat['available_quantity'] : 0,
                    $marker,
                ]);
                $stats['categories']++;
            }
            $pdo->prepare('UPDATE logspanel_categories SET is_available = 0 WHERE synced_at < ?')->execute([$marker]);
        } catch (LogspanelApiException $e) {
            $errors[] = 'Categories: ' . $e->getMessage();
        }

        // 3. Complete product catalog across every page
        try {
            $all = $client->getAll('/logs/products', ['per_page' => 100]);
            $stats['pages'] += $all['pages'];
            $exists = $pdo->prepare('SELECT product_ref FROM logspanel_products WHERE product_ref = ?');
            $update = $pdo->prepare('
                UPDATE logspanel_products SET
                    category_id = ?, name = ?, description = ?, selling_price = ?, currency = ?,
                    available_quantity = ?, min_quantity = ?, max_quantity = ?, purchasable = ?,
                    is_available = 1, synced_at = ?, last_sync_id = ?
                WHERE product_ref = ?
            ');
            $insert = $pdo->prepare('
                INSERT INTO logspanel_products
                    (product_ref, category_id, name, description, selling_price, currency, available_quantity,
                     min_quantity, max_quantity, purchasable, is_available, first_seen_at, synced_at, last_sync_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)
            ');
            $pdo->beginTransaction();
            try {
                foreach ($all['items'] as $product) {
                    if (!isset($product['product_ref'], $product['name'])) {
                        continue;
                    }
                    $ref = (string) $product['product_ref'];
                    $row = [
                        'category_id' => isset($product['category_id']) ? (int) $product['category_id'] : null,
                        'name' => (string) $product['name'],
                        'description' => isset($product['description']) ? (string) $product['description'] : null,
                        'selling_price' => isset($product['selling_price']) ? (float) $product['selling_price'] : 0.0,
                        'currency' => isset($product['currency']) ? (string) $product['currency'] : 'NGN',
                        'available_quantity' => isset($product['available_quantity']) ? (int) $product['available_quantity'] : 0,
                        'min_quantity' => isset($product['min_quantity']) ? max(1, (int) $product['min_quantity']) : 1,
                        'max_quantity' => isset($product['max_quantity']) ? min(100, max(1, (int) $product['max_quantity'])) : 100,
                        'purchasable' => !empty($product['purchasable']) ? 1 : 0,
                    ];
                    $exists->execute([$ref]);
                    if ($exists->fetchColumn() !== false) {
                        $update->execute([
                            $row['category_id'], $row['name'], $row['description'], $row['selling_price'], $row['currency'],
                            $row['available_quantity'], $row['min_quantity'], $row['max_quantity'], $row['purchasable'],
                            $marker, $runId, $ref,
                        ]);
                    } else {
                        $insert->execute([
                            $ref, $row['category_id'], $row['name'], $row['description'], $row['selling_price'],
                            $row['currency'], $row['available_quantity'], $row['min_quantity'], $row['max_quantity'],
                            $row['purchasable'], $marker, $marker, $runId,
                        ]);
                    }
                    $stats['products']++;
                }
                $pdo->prepare('UPDATE logspanel_products SET is_available = 0 WHERE last_sync_id IS NOT ? AND synced_at < ?')
                    ->execute([$runId, $marker]);
                $pdo->commit();
            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        } catch (LogspanelApiException $e) {
            $errors[] = 'Products: ' . $e->getMessage();
        }

        $duration = (int) round((microtime(true) - $startedAt) * 1000);
        $status = empty($errors) ? 'completed' : (($stats['products'] + $stats['categories'] > 0) ? 'partial' : 'failed');
        $pdo->prepare('
            UPDATE logspanel_sync_runs SET status = ?, parent_categories = ?, categories = ?, products = ?,
                pages = ?, error_message = ?, finished_at = datetime("now"), duration_ms = ?
            WHERE id = ?
        ')->execute([
            $status,
            $stats['parent_categories'],
            $stats['categories'],
            $stats['products'],
            $stats['pages'],
            empty($errors) ? null : substr(implode(' | ', $errors), 0, 1000),
            $duration,
            $runId,
        ]);

        if ($status === 'failed') {
            throw new RuntimeException(implode(' | ', $errors));
        }

        if (function_exists('setSetting')) {
            setSetting('logspanel_last_sync_at', date('Y-m-d H:i:s'));
        }

        $stats['status'] = $status;
        $stats['errors'] = $errors;
        return $stats;
    } catch (Exception $e) {
        $duration = (int) round((microtime(true) - $startedAt) * 1000);
        try {
            $pdo->prepare('
                UPDATE logspanel_sync_runs SET status = "failed", error_message = ?, finished_at = datetime("now"), duration_ms = ?
                WHERE id = ?
            ')->execute([substr($e->getMessage(), 0, 1000), $duration, $runId]);
        } catch (Exception $ignored) {
        }
        throw $e;
    }
}

/** Sync on first visit when the catalog is empty, without blocking repeat visits on failure. */
function logspanel_maybe_initial_sync(): void
{
    if (!logspanel_is_configured()) {
        return;
    }
    $counts = logspanel_catalog_counts();
    if ($counts['products'] > 0 || $counts['categories'] > 0) {
        return;
    }
    $last = logspanel_catalog_last_sync();
    if ($last !== null && !empty($last['started_at'])) {
        $started = strtotime($last['started_at']);
        if ($started !== false && (time() - $started) < 900) {
            return; // Do not hammer the API after a recent attempt.
        }
    }
    try {
        logspanel_sync_catalog('on-demand');
    } catch (Exception $e) {
        logspanel_log_activity([
            'action' => 'sync-on-demand',
            'method' => 'GET',
            'path' => '/logs/categories',
            'http_status' => 0,
            'api_code' => 'SYNC_FAILED',
            'message' => $e->getMessage(),
        ]);
    }
}

/**
 * Paginated product listing from the local catalog.
 */
function logspanel_list_products(array $opts = []): array
{
    $pdo = getDb();
    $default = ['items' => [], 'total' => 0, 'page' => 1, 'per_page' => 24, 'total_pages' => 1];
    if (!$pdo) {
        return $default;
    }
    $page = max(1, (int) ($opts['page'] ?? 1));
    $perPage = max(1, min(60, (int) ($opts['per_page'] ?? 24)));
    $search = trim((string) ($opts['search'] ?? ''));
    $availability = (string) ($opts['availability'] ?? 'all');
    $categoryId = isset($opts['category_id']) && $opts['category_id'] !== '' ? (int) $opts['category_id'] : null;
    $sort = (string) ($opts['sort'] ?? 'name');

    $where = ['is_available = 1'];
    $params = [];
    if ($search !== '') {
        $where[] = '(name LIKE ? OR description LIKE ?)';
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }
    if ($availability === 'in_stock') {
        $where[] = 'purchasable = 1 AND available_quantity > 0';
    } elseif ($availability === 'out_of_stock') {
        $where[] = '(purchasable = 0 OR available_quantity <= 0)';
    }
    if ($categoryId !== null) {
        $where[] = 'category_id = ?';
        $params[] = $categoryId;
    }
    $whereSql = implode(' AND ', $where);

    $orderBy = 'name ASC';
    if ($sort === 'price_low') {
        $orderBy = 'selling_price ASC, name ASC';
    } elseif ($sort === 'price_high') {
        $orderBy = 'selling_price DESC, name ASC';
    } elseif ($sort === 'stock') {
        $orderBy = 'available_quantity DESC, name ASC';
    }

    try {
        $countSt = $pdo->prepare('SELECT COUNT(*) FROM logspanel_products WHERE ' . $whereSql);
        $countSt->execute($params);
        $total = (int) $countSt->fetchColumn();
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $totalPages);

        $sql = 'SELECT * FROM logspanel_products WHERE ' . $whereSql . ' ORDER BY ' . $orderBy . ' LIMIT ? OFFSET ?';
        $st = $pdo->prepare($sql);
        $i = 1;
        foreach ($params as $value) {
            $st->bindValue($i++, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $st->bindValue($i++, $perPage, PDO::PARAM_INT);
        $st->bindValue($i, ($page - 1) * $perPage, PDO::PARAM_INT);
        $st->execute();
        $items = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return $default;
    }

    foreach ($items as &$item) {
        $item['customer_price'] = logspanel_effective_price($item);
        $item['provider_price'] = (float) $item['selling_price'];
        $item['in_stock'] = ((int) $item['purchasable'] === 1 && (int) $item['available_quantity'] > 0);
    }
    unset($item);

    return [
        'items' => $items,
        'total' => $total,
        'page' => $page,
        'per_page' => $perPage,
        'total_pages' => $totalPages,
    ];
}

function logspanel_get_product(string $productRef): ?array
{
    $pdo = getDb();
    if (!$pdo) {
        return null;
    }
    $st = $pdo->prepare('SELECT * FROM logspanel_products WHERE product_ref = ?');
    $st->execute([$productRef]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }
    $row['customer_price'] = logspanel_effective_price($row);
    $row['provider_price'] = (float) $row['selling_price'];
    $row['in_stock'] = ((int) $row['purchasable'] === 1 && (int) $row['available_quantity'] > 0);
    return $row;
}

/** Categories grouped by parent, for navigation. */
function logspanel_categories_grouped(): array
{
    $pdo = getDb();
    if (!$pdo) {
        return [];
    }
    $st = $pdo->query('
        SELECT c.* FROM logspanel_categories c
        WHERE c.is_available = 1
        ORDER BY c.parent_category_name ASC, c.name ASC
    ');
    $rows = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
    $grouped = [];
    foreach ($rows as $row) {
        $key = isset($row['parent_category_name']) && $row['parent_category_name'] !== null && $row['parent_category_name'] !== ''
            ? $row['parent_category_name']
            : 'Other';
        if (!isset($grouped[$key])) {
            $grouped[$key] = [];
        }
        $row['customer_price'] = logspanel_customer_price((float) (($row['selling_price'] !== null && (float) $row['selling_price'] > 0) ? $row['selling_price'] : $row['price']));
        $grouped[$key][] = $row;
    }
    return $grouped;
}

// -------------------------------------------------------------------- checkout

function logspanel_tx_begin(PDO $pdo): void
{
    $pdo->exec('BEGIN IMMEDIATE');
}

function logspanel_tx_commit(PDO $pdo): void
{
    $pdo->exec('COMMIT');
}

function logspanel_tx_rollback(PDO $pdo): void
{
    try {
        $pdo->exec('ROLLBACK');
    } catch (Exception $e) {
        // Already rolled back.
    }
}

/** Customer-safe message for a documented API error code. */
function logspanel_customer_message(string $code, string $fallback = ''): string
{
    $messages = [
        'UNAUTHENTICATED' => 'Purchases are temporarily unavailable. Please try again later.',
        'USER_DISABLED' => 'Purchases are temporarily unavailable. Please contact support.',
        'USER_BANNED' => 'Purchases are temporarily unavailable. Please contact support.',
        'VALIDATION_FAILED' => 'We could not validate that order. Please check the quantity and try again.',
        'LOG_CATEGORY_NOT_FOUND' => 'This product is no longer available.',
        'LOG_PRODUCT_NOT_FOUND' => 'This product is no longer available.',
        'INSUFFICIENT_BALANCE' => 'This purchase could not be completed right now. You have not been charged.',
        'OUT_OF_STOCK' => 'This product just went out of stock. You have not been charged.',
        'IDEMPOTENCY_KEY_REUSED' => 'This checkout was already submitted. Please open My Orders to check its status.',
        'LOG_QUANTITY_OUT_OF_RANGE' => 'The selected quantity is outside the allowed range for this product.',
        'LOG_SERVICE_UNAVAILABLE' => 'The provider is temporarily unavailable. Your order is pending and will be confirmed automatically.',
        'LOG_PURCHASE_PENDING' => 'Your order is being confirmed by the provider. Please do not submit it again.',
        'LOG_PURCHASE_REJECTED' => 'The provider rejected this purchase and your wallet has been refunded.',
        'LOG_PURCHASE_FAILED' => 'The purchase failed and your wallet has been refunded.',
        'LOG_ORDER_NOT_FOUND' => 'That order could not be found at the provider.',
        'RATE_LIMITED' => 'Too many requests right now. Please wait a moment and try again.',
        'TRANSPORT_ERROR' => 'We could not confirm the purchase because the connection failed. Your order is pending; do not submit it again.',
        'INSUFFICIENT_WALLET_BALANCE' => 'Your wallet balance is not enough for this order.',
        'PRODUCT_UNAVAILABLE' => 'This product is not available for purchase right now.',
        'PRODUCT_NOT_FOUND' => 'This product is no longer available.',
        'QUANTITY_OUT_OF_RANGE' => 'The selected quantity is outside the allowed range for this product.',
        'DUPLICATE_REQUEST' => 'This checkout was already submitted. Please open My Orders to check its status.',
    ];
    if (isset($messages[$code])) {
        return $messages[$code];
    }
    return $fallback !== '' ? $fallback : 'Something went wrong while placing your order. Please try again.';
}

function logspanel_order_result(int $orderId, array $extra = []): array
{
    $order = logspanel_get_order($orderId);
    return array_merge([
        'ok' => true,
        'order_id' => $orderId,
        'status' => $order['status'] ?? 'pending',
        'message' => ($order['status'] ?? 'pending') === 'completed'
            ? 'Purchase completed.'
            : 'Your order is pending and will be confirmed automatically.',
    ], $extra);
}

/**
 * Place a Logspanel order on behalf of a customer.
 *
 * Debits the customer wallet atomically, then submits exactly one provider request using
 * a persisted idempotency key. A repeated submission with the same request token returns
 * the existing order without contacting the provider again.
 *
 * @param array $request product_ref|category_id, quantity, request_token
 */
function logspanel_place_order(int $userId, array $request): array
{
    $pdo = getDb();
    if (!$pdo) {
        return ['ok' => false, 'code' => 'NO_DATABASE', 'message' => 'Store database is not available.'];
    }

    $productRef = isset($request['product_ref']) && trim((string) $request['product_ref']) !== ''
        ? trim((string) $request['product_ref']) : null;
    $rawCategory = $request['category_id'] ?? null;
    $categoryId = ($rawCategory !== null && $rawCategory !== '') ? (int) $rawCategory : null;
    $quantity = isset($request['quantity']) ? (int) $request['quantity'] : 0;
    $requestToken = isset($request['request_token']) ? preg_replace('/[^a-f0-9]/i', '', (string) $request['request_token']) : '';

    if (($productRef === null) === ($categoryId === null)) {
        return ['ok' => false, 'code' => 'INVALID_SELECTION', 'message' => 'Select one product to purchase.'];
    }
    if ($quantity < 1 || $quantity > 100) {
        return ['ok' => false, 'code' => 'QUANTITY_OUT_OF_RANGE', 'message' => logspanel_customer_message('QUANTITY_OUT_OF_RANGE')];
    }
    if (strlen($requestToken) < 8 || strlen($requestToken) > 64) {
        return ['ok' => false, 'code' => 'INVALID_REQUEST_TOKEN', 'message' => 'Your checkout session expired. Please refresh and try again.'];
    }

    // 1. Duplicate submission from the same form token: return the existing order, no API call.
    $existing = $pdo->prepare('SELECT order_id FROM idempotency_records WHERE user_id = ? AND request_token = ?');
    $existing->execute([$userId, $requestToken]);
    $existingOrderId = $existing->fetchColumn();
    if ($existingOrderId !== false && (int) $existingOrderId > 0) {
        return logspanel_order_result((int) $existingOrderId, ['duplicate' => true]);
    }

    $client = logspanel_client();
    if (!$client->isConfigured()) {
        return ['ok' => false, 'code' => 'NOT_CONFIGURED', 'message' => 'Purchases are not configured yet. Please contact support.'];
    }

    // 2. Fetch the latest product information from the provider.
    $providerUnit = 0.0;
    $currency = 'NGN';
    $productName = '';
    $minQty = 1;
    $maxQty = 100;
    $available = 0;
    $purchasable = true;
    $localRow = null;

    try {
        if ($productRef !== null) {
            $fresh = $client->getProduct($productRef);
            $providerUnit = isset($fresh['selling_price']) ? (float) $fresh['selling_price'] : 0.0;
            $currency = isset($fresh['currency']) ? (string) $fresh['currency'] : 'NGN';
            $productName = isset($fresh['name']) ? (string) $fresh['name'] : $productRef;
            $minQty = isset($fresh['min_quantity']) ? max(1, (int) $fresh['min_quantity']) : 1;
            $maxQty = isset($fresh['max_quantity']) ? min(100, max(1, (int) $fresh['max_quantity'])) : 100;
            $available = isset($fresh['available_quantity']) ? (int) $fresh['available_quantity'] : 0;
            $purchasable = array_key_exists('purchasable', $fresh) ? (bool) $fresh['purchasable'] : true;
            $localRow = logspanel_get_product($productRef);
        } else {
            $fresh = $client->getCategory($categoryId);
            $providerUnit = (float) (($fresh['selling_price'] ?? 0) > 0 ? $fresh['selling_price'] : ($fresh['price'] ?? 0));
            $currency = isset($fresh['currency']) ? (string) $fresh['currency'] : 'NGN';
            $productName = isset($fresh['name']) ? (string) $fresh['name'] : ('Logs #' . $categoryId);
            $available = isset($fresh['available_quantity']) ? (int) $fresh['available_quantity'] : 0;
        }
    } catch (LogspanelApiException $e) {
        $code = $e->apiCode;
        if (in_array($code, ['LOG_PRODUCT_NOT_FOUND', 'LOG_CATEGORY_NOT_FOUND'], true)) {
            $code = 'PRODUCT_NOT_FOUND';
        } elseif ($e->httpStatus === 429) {
            $code = 'RATE_LIMITED';
        }
        return ['ok' => false, 'code' => $code, 'message' => logspanel_customer_message($code, $e->getMessage())];
    }

    if ($productName === '') {
        return ['ok' => false, 'code' => 'PRODUCT_NOT_FOUND', 'message' => logspanel_customer_message('PRODUCT_NOT_FOUND')];
    }
    if (!$purchasable || $available < 1) {
        return ['ok' => false, 'code' => 'PRODUCT_UNAVAILABLE', 'message' => logspanel_customer_message('PRODUCT_UNAVAILABLE')];
    }
    if ($quantity < $minQty || $quantity > $maxQty) {
        return ['ok' => false, 'code' => 'QUANTITY_OUT_OF_RANGE', 'message' => 'Choose a quantity between ' . $minQty . ' and ' . $maxQty . '.'];
    }
    if ($available < $quantity) {
        return ['ok' => false, 'code' => 'OUT_OF_STOCK', 'message' => 'Only ' . $available . ' unit(s) available. You have not been charged.'];
    }
    if ($providerUnit <= 0) {
        logspanel_log_activity([
            'action' => 'checkout-price',
            'method' => 'GET',
            'path' => '/logs/products',
            'http_status' => 0,
            'api_code' => 'PRICE_UNAVAILABLE',
            'message' => 'Provider did not return a selling price for ' . ($productRef ?? ('category ' . $categoryId)),
        ]);
        return ['ok' => false, 'code' => 'PRICE_UNAVAILABLE', 'message' => 'This product is not priced for sale right now. Please try another product.'];
    }

    $customerUnit = $localRow !== null && $productRef !== null ? logspanel_effective_price($localRow) : logspanel_customer_price($providerUnit);
    if ($customerUnit <= 0) {
        $customerUnit = logspanel_customer_price($providerUnit);
    }
    $customerTotal = round($customerUnit * $quantity, 2);
    $expectedProviderCost = round($providerUnit * $quantity, 2);
    $profit = round($customerTotal - $expectedProviderCost, 2);

    $idempotencyKey = 'lp-' . $userId . '-' . bin2hex(random_bytes(16));
    if (strlen($idempotencyKey) < 8 || strlen($idempotencyKey) > 120) {
        return ['ok' => false, 'code' => 'INTERNAL', 'message' => 'Could not create a safe order key. Please try again.'];
    }
    $payload = ['quantity' => $quantity, 'idempotency_key' => $idempotencyKey];
    if ($productRef !== null) {
        $payload['product_ref'] = $productRef;
    } else {
        $payload['category_id'] = $categoryId;
    }
    $fingerprint = hash('sha256', json_encode([$productRef, $categoryId, $quantity]));

    // 3. Atomically hold the customer's funds and record the order before contacting the provider.
    $localOrderId = 0;
    try {
        logspanel_tx_begin($pdo);

        $dup = $pdo->prepare('SELECT order_id FROM idempotency_records WHERE user_id = ? AND request_token = ?');
        $dup->execute([$userId, $requestToken]);
        $dupOrderId = $dup->fetchColumn();
        if ($dupOrderId !== false && (int) $dupOrderId > 0) {
            logspanel_tx_rollback($pdo);
            return logspanel_order_result((int) $dupOrderId, ['duplicate' => true]);
        }

        $pdo->prepare('INSERT OR IGNORE INTO wallets (user_id, balance, updated_at) VALUES (?, 0, CURRENT_TIMESTAMP)')
            ->execute([$userId]);
        $debit = $pdo->prepare('UPDATE wallets SET balance = balance - ?, updated_at = CURRENT_TIMESTAMP WHERE user_id = ? AND balance >= ?');
        $debit->execute([$customerTotal, $userId, $customerTotal]);
        if ($debit->rowCount() < 1) {
            logspanel_tx_rollback($pdo);
            $balance = getWalletBalance($userId);
            return [
                'ok' => false,
                'code' => 'INSUFFICIENT_WALLET_BALANCE',
                'message' => 'Insufficient wallet balance. You have ₦' . number_format($balance, 2) . ' but this order costs ₦' . number_format($customerTotal, 2) . '.',
            ];
        }

        $pdo->prepare('
            INSERT INTO logspanel_orders
                (user_id, product_ref, category_id, product_name, quantity, unit_price, provider_cost,
                 customer_unit_price, customer_total, profit, currency, status, provider_status,
                 idempotency_key, request_fingerprint, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "pending", "submitted", ?, ?, datetime("now"), datetime("now"))
        ')->execute([
            $userId, $productRef, $categoryId, $productName, $quantity, $providerUnit, $expectedProviderCost,
            $customerUnit, $customerTotal, $profit, $currency, $idempotencyKey, $fingerprint,
        ]);
        $localOrderId = (int) $pdo->lastInsertId();

        $pdo->prepare('INSERT INTO idempotency_records (user_id, request_token, idempotency_key, order_id) VALUES (?, ?, ?, ?)')
            ->execute([$userId, $requestToken, $idempotencyKey, $localOrderId]);

        logspanel_tx_commit($pdo);
    } catch (PDOException $e) {
        logspanel_tx_rollback($pdo);
        if (strpos($e->getMessage(), 'UNIQUE') !== false) {
            $dup = $pdo->prepare('SELECT order_id FROM idempotency_records WHERE user_id = ? AND request_token = ?');
            $dup->execute([$userId, $requestToken]);
            $dupOrderId = $dup->fetchColumn();
            if ($dupOrderId !== false && (int) $dupOrderId > 0) {
                return logspanel_order_result((int) $dupOrderId, ['duplicate' => true]);
            }
        }
        logspanel_log_activity([
            'action' => 'checkout-db',
            'method' => 'POST',
            'path' => '/logs/orders',
            'http_status' => 0,
            'api_code' => 'DB_ERROR',
            'message' => $e->getMessage(),
        ]);
        return ['ok' => false, 'code' => 'DB_ERROR', 'message' => 'Could not record your order. Please try again.'];
    }

    // 4. Submit the single provider purchase.
    try {
        $response = $client->purchase($payload);
        $status = (int) $response['status'];
        $data = is_array($response['data']) ? $response['data'] : [];
        if ($status === 201 || (isset($data['status']) && $data['status'] === 'completed')) {
            logspanel_complete_order($localOrderId, $data);
            return logspanel_order_result($localOrderId, ['message' => 'Purchase completed.']);
        }
        logspanel_mark_order_pending($localOrderId, $data, 'awaiting-provider');
        return logspanel_order_result($localOrderId, [
            'message' => 'Your order is being confirmed by the provider. Do not submit it again; this page updates automatically.',
        ]);
    } catch (LogspanelApiException $e) {
        return logspanel_handle_purchase_failure($localOrderId, $e);
    }
}

function logspanel_mark_order_pending(int $orderId, array $data, string $note = ''): void
{
    $pdo = getDb();
    if (!$pdo) {
        return;
    }
    $providerOrderId = isset($data['order_id']) ? (string) $data['order_id'] : null;
    $providerStatus = isset($data['status']) ? (string) $data['status'] : 'pending';
    $pdo->prepare('
        UPDATE logspanel_orders SET
            provider_order_id = COALESCE(?, provider_order_id),
            provider_status = ?, status = "pending", balance_after = COALESCE(?, balance_after),
            last_checked_at = datetime("now"), next_check_at = datetime("now", "+10 seconds"),
            error_code = NULL, error_message = ?, updated_at = datetime("now")
        WHERE id = ?
    ')->execute([
        $providerOrderId,
        $providerStatus,
        isset($data['balance_after']) ? (string) $data['balance_after'] : null,
        $note !== '' ? $note : null,
        $orderId,
    ]);
}

/** Store a completed provider result and the delivered items (idempotent). */
function logspanel_complete_order(int $orderId, array $data): void
{
    $pdo = getDb();
    if (!$pdo) {
        return;
    }
    $order = logspanel_get_order($orderId);
    if (!$order) {
        return;
    }

    $providerOrderId = isset($data['order_id']) ? (string) $data['order_id'] : $order['provider_order_id'];
    $providerStatus = isset($data['status']) ? (string) $data['status'] : 'completed';
    $quantity = isset($data['quantity']) ? (int) $data['quantity'] : (int) $order['quantity'];
    $unitPrice = isset($data['unit_price']) ? (float) $data['unit_price'] : (float) $order['unit_price'];
    $providerTotal = isset($data['total']) ? (float) $data['total'] : round($unitPrice * $quantity, 2);
    $customerTotal = (float) $order['customer_total'];
    $profit = round($customerTotal - $providerTotal, 2);
    $items = isset($data['items']) && is_array($data['items']) ? $data['items'] : [];

    $itemsJson = json_encode($items, JSON_UNESCAPED_SLASHES);
    $deliveryText = isset($data['delivery_text']) ? trim((string) $data['delivery_text']) : '';
    if ($deliveryText !== '' && empty($items)) {
        $items = [['serial' => null, 'details' => $deliveryText, 'video' => null]];
        $itemsJson = json_encode($items, JSON_UNESCAPED_SLASHES);
    }

    try {
        logspanel_tx_begin($pdo);
        $pdo->prepare('
            UPDATE logspanel_orders SET
                provider_order_id = ?, provider_status = ?, status = "completed", quantity = ?,
                unit_price = ?, provider_cost = ?, profit = ?, balance_after = COALESCE(?, balance_after),
                items_json = ?, error_code = NULL, error_message = NULL,
                next_check_at = NULL, last_checked_at = datetime("now"), updated_at = datetime("now")
            WHERE id = ?
        ')->execute([
            $providerOrderId,
            $providerStatus,
            $quantity,
            $unitPrice,
            $providerTotal,
            $profit,
            isset($data['balance_after']) ? (string) $data['balance_after'] : null,
            $itemsJson !== false ? $itemsJson : null,
            $orderId,
        ]);

        $pdo->prepare('DELETE FROM logspanel_delivery_items WHERE order_id = ?')->execute([$orderId]);
        $insert = $pdo->prepare('INSERT INTO logspanel_delivery_items (order_id, user_id, serial, details, video) VALUES (?, ?, ?, ?, ?)');
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $insert->execute([
                $orderId,
                (int) $order['user_id'],
                isset($item['serial']) ? (string) $item['serial'] : null,
                isset($item['details']) ? (string) $item['details'] : null,
                isset($item['video']) && $item['video'] !== null && $item['video'] !== '' ? (string) $item['video'] : null,
            ]);
        }

        // Financial reconciliation: flag a provider price that differs from the quoted cost.
        if (abs($providerTotal - (float) $order['provider_cost']) > 0.01) {
            $pdo->prepare('
                INSERT INTO logspanel_reconciliation
                    (order_id, provider_order_id, action, expected_provider_cost, recorded_provider_cost, customer_charge, note, status, resolved_at)
                VALUES (?, ?, "price_adjustment", ?, ?, ?, ?, "resolved", datetime("now"))
            ')->execute([
                $orderId,
                $providerOrderId,
                (float) $order['provider_cost'],
                $providerTotal,
                $customerTotal,
                'Provider charged a different amount than quoted; profit recalculated.',
            ]);
        }
        logspanel_tx_commit($pdo);
    } catch (Exception $e) {
        logspanel_tx_rollback($pdo);
        logspanel_log_activity([
            'action' => 'complete-order',
            'method' => 'POST',
            'path' => '/logs/orders',
            'http_status' => 0,
            'api_code' => 'ORDER_STORE_FAILED',
            'message' => $e->getMessage(),
        ]);
    }
}

/**
 * Refund a held customer charge and close the order.
 * Idempotent: an order is never refunded twice.
 */
function logspanel_refund_order(int $orderId, string $status, string $code, string $message): bool
{
    $pdo = getDb();
    if (!$pdo) {
        return false;
    }
    $status = in_array($status, ['rejected', 'failed'], true) ? $status : 'failed';
    try {
        logspanel_tx_begin($pdo);
        $st = $pdo->prepare('SELECT * FROM logspanel_orders WHERE id = ?');
        $st->execute([$orderId]);
        $order = $st->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            logspanel_tx_rollback($pdo);
            return false;
        }
        if ($order['status'] === 'completed' || !empty($order['refunded_at'])) {
            logspanel_tx_rollback($pdo);
            return false;
        }
        $refund = (float) $order['customer_total'];
        if ($refund > 0) {
            $pdo->prepare('INSERT OR IGNORE INTO wallets (user_id, balance, updated_at) VALUES (?, 0, CURRENT_TIMESTAMP)')
                ->execute([(int) $order['user_id']]);
            $pdo->prepare('UPDATE wallets SET balance = balance + ?, updated_at = CURRENT_TIMESTAMP WHERE user_id = ?')
                ->execute([$refund, (int) $order['user_id']]);
        }
        $pdo->prepare('
            UPDATE logspanel_orders SET status = ?, provider_status = ?, refunded_at = datetime("now"),
                refund_amount = ?, refund_reason = ?, error_code = ?, error_message = ?,
                next_check_at = NULL, updated_at = datetime("now")
            WHERE id = ?
        ')->execute([$status, $status, $refund, $message, $code, $message, $orderId]);

        $pdo->prepare('
            INSERT INTO logspanel_reconciliation
                (order_id, provider_order_id, action, expected_provider_cost, recorded_provider_cost, customer_charge, refund_amount, note, status, resolved_at)
            VALUES (?, ?, "refund", ?, ?, ?, ?, ?, "resolved", datetime("now"))
        ')->execute([
            $orderId,
            $order['provider_order_id'],
            (float) $order['provider_cost'],
            (float) $order['provider_cost'],
            (float) $order['customer_total'],
            $refund,
            $code . ': ' . $message,
        ]);
        logspanel_tx_commit($pdo);
        return true;
    } catch (Exception $e) {
        logspanel_tx_rollback($pdo);
        logspanel_log_activity([
            'action' => 'refund',
            'method' => 'POST',
            'path' => '/logs/orders',
            'http_status' => 0,
            'api_code' => 'REFUND_FAILED',
            'message' => $e->getMessage(),
        ]);
        return false;
    }
}

/**
 * Decide what to do with a failed purchase call.
 * Only terminal, confirmed failures refund immediately. Uncertain outcomes keep the hold
 * and are queued for reconciliation.
 */
function logspanel_handle_purchase_failure(int $orderId, LogspanelApiException $e): array
{
    $pdo = getDb();
    $code = $e->apiCode !== '' ? $e->apiCode : ($e->httpStatus === 429 ? 'RATE_LIMITED' : 'PURCHASE_ERROR');
    $message = $e->getMessage();
    if ($code === 'LOG_PURCHASE_PENDING') {
        if ($pdo) {
            $pdo->prepare('UPDATE logspanel_orders SET provider_status = "pending", status = "pending", error_code = ?, error_message = ?, next_check_at = datetime("now", "+10 seconds"), last_checked_at = datetime("now"), updated_at = datetime("now") WHERE id = ?')
                ->execute([$code, $message, $orderId]);
        }
        return logspanel_order_result($orderId, ['message' => logspanel_customer_message($code)]);
    }

    $refundable = in_array($code, [
        'OUT_OF_STOCK',
        'INSUFFICIENT_BALANCE',
        'LOG_QUANTITY_OUT_OF_RANGE',
        'VALIDATION_FAILED',
        'LOG_CATEGORY_NOT_FOUND',
        'LOG_PRODUCT_NOT_FOUND',
        'LOG_PURCHASE_REJECTED',
        'LOG_PURCHASE_FAILED',
        'UNAUTHENTICATED',
        'USER_DISABLED',
        'USER_BANNED',
    ], true);

    if ($refundable) {
        $status = in_array($code, ['LOG_PURCHASE_REJECTED'], true) ? 'rejected' : 'failed';
        logspanel_refund_order($orderId, $status, $code, $message);
        return [
            'ok' => false,
            'order_id' => $orderId,
            'code' => $code,
            'status' => $status,
            'message' => logspanel_customer_message($code, $message),
        ];
    }

    // Unknown / uncertain outcome: keep the customer's funds held, never double-submit.
    if ($pdo) {
        $pdo->prepare('
            UPDATE logspanel_orders SET provider_status = "unknown", error_code = ?, error_message = ?,
                next_check_at = datetime("now", "+10 seconds"), last_checked_at = datetime("now"), updated_at = datetime("now")
            WHERE id = ? AND status = "pending"
        ')->execute([$code, $message, $orderId]);
        $order = logspanel_get_order($orderId);
        if ($order) {
            try {
                $pdo->prepare('
                    INSERT INTO logspanel_reconciliation
                        (order_id, action, expected_provider_cost, customer_charge, note, status)
                    VALUES (?, "review", ?, ?, ?, "pending")
                ')->execute([
                    $orderId,
                    (float) $order['provider_cost'],
                    (float) $order['customer_total'],
                    $code . ': ' . $message,
                ]);
            } catch (Exception $ignored) {
            }
        }
    }
    return logspanel_order_result($orderId, [
        'message' => logspanel_customer_message($code, 'We could not confirm the purchase. Your order is pending and will be reconciled automatically.'),
    ]);
}

// ------------------------------------------------------------------- lifecycle

function logspanel_get_order(int $orderId): ?array
{
    $pdo = getDb();
    if (!$pdo) {
        return null;
    }
    $st = $pdo->prepare('SELECT * FROM logspanel_orders WHERE id = ?');
    $st->execute([$orderId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** Order lookup scoped to its owner (prevents cross-customer access). */
function logspanel_get_order_for_user(int $orderId, int $userId): ?array
{
    $order = logspanel_get_order($orderId);
    if (!$order || (int) $order['user_id'] !== $userId) {
        return null;
    }
    return $order;
}

function logspanel_delivery_items(int $orderId, int $userId): array
{
    $pdo = getDb();
    if (!$pdo) {
        return [];
    }
    $st = $pdo->prepare('SELECT * FROM logspanel_delivery_items WHERE order_id = ? AND user_id = ? ORDER BY id ASC');
    $st->execute([$orderId, $userId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function logspanel_orders_for_user(int $userId, int $page = 1, int $perPage = 15): array
{
    $pdo = getDb();
    $perPage = max(1, min(50, $perPage));
    $page = max(1, $page);
    if (!$pdo) {
        return ['items' => [], 'total' => 0, 'page' => 1, 'per_page' => $perPage, 'total_pages' => 0];
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM logspanel_orders WHERE user_id = ?');
    $st->execute([$userId]);
    $total = (int) $st->fetchColumn();
    $totalPages = (int) ceil($total / $perPage);
    if ($totalPages < 1) {
        $totalPages = 1;
    }
    $page = min($page, $totalPages);
    $st = $pdo->prepare('SELECT * FROM logspanel_orders WHERE user_id = ? ORDER BY id DESC LIMIT ? OFFSET ?');
    $st->bindValue(1, $userId, PDO::PARAM_INT);
    $st->bindValue(2, $perPage, PDO::PARAM_INT);
    $st->bindValue(3, ($page - 1) * $perPage, PDO::PARAM_INT);
    $st->execute();
    return [
        'items' => $st->fetchAll(PDO::FETCH_ASSOC),
        'total' => $total,
        'page' => $page,
        'per_page' => $perPage,
        'total_pages' => $totalPages,
    ];
}

/**
 * Check one pending order against the provider. Never creates a new purchase unless the
 * original request's outcome is unknown, in which case the same idempotency key is replayed.
 *
 * Failed polls that leave the order pending also report an `error` code so a scheduled
 * worker can exit non-zero instead of silently retrying forever.
 *
 * @param bool $allowExtraReplay Let an administrator retry past the 3-replay cap. Replays still
 *                               reuse the stored idempotency key, so no second purchase is made.
 * @return array{status:string,changed:bool,error?:string}
 */
function logspanel_poll_order(int $orderId, bool $force = false, bool $allowExtraReplay = false): array
{
    $pdo = getDb();
    if (!$pdo) {
        return ['status' => 'pending', 'changed' => false];
    }
    $order = logspanel_get_order($orderId);
    if (!$order) {
        return ['status' => 'missing', 'changed' => false];
    }
    if ($order['status'] !== 'pending') {
        return ['status' => $order['status'], 'changed' => false];
    }
    if (!$force && !empty($order['last_checked_at'])) {
        $last = strtotime($order['last_checked_at']);
        if ($last !== false && (time() - $last) < 8) {
            return ['status' => 'pending', 'changed' => false];
        }
    }
    $client = logspanel_client();
    if (!$client->isConfigured()) {
        return ['status' => 'pending', 'changed' => false, 'error' => 'NOT_CONFIGURED'];
    }

    try {
        if (!empty($order['provider_order_id'])) {
            try {
                $response = $client->getOrder((string) $order['provider_order_id']);
                $data = is_array($response['data']) ? $response['data'] : [];
                $providerStatus = isset($data['status']) ? (string) $data['status'] : '';
                if ($providerStatus === 'pending' || (int) $response['status'] === 202) {
                    logspanel_mark_order_pending($orderId, $data, 'poll-pending');
                    return ['status' => 'pending', 'changed' => false];
                }
                if ($providerStatus === 'completed') {
                    logspanel_complete_order($orderId, $data);
                    return ['status' => 'completed', 'changed' => true];
                }
                if ($providerStatus === '') {
                    // HTTP 200 without a usable status must not be treated as delivered.
                    logspanel_mark_order_pending($orderId, $data, 'poll-missing-status');
                    return ['status' => 'pending', 'changed' => false, 'error' => 'PROVIDER_STATUS_MISSING'];
                }
                if ($providerStatus === 'rejected' || $providerStatus === 'failed') {
                    logspanel_refund_order($orderId, $providerStatus, 'LOG_PURCHASE_' . strtoupper($providerStatus), 'Provider reported order ' . $providerStatus . '.');
                    return ['status' => $providerStatus, 'changed' => true];
                }
                logspanel_mark_order_pending($orderId, $data, 'poll-unknown-status');
                return ['status' => 'pending', 'changed' => false, 'error' => 'PROVIDER_STATUS_UNKNOWN'];
            } catch (LogspanelApiException $e) {
                if ($e->apiCode === 'LOG_ORDER_NOT_FOUND') {
                    // A reserved order that the provider does not know about: queue for review, no refund.
                    $pdo->prepare('UPDATE logspanel_orders SET last_checked_at = datetime("now"), next_check_at = datetime("now", "+5 minutes"), error_code = ?, error_message = ?, updated_at = datetime("now") WHERE id = ?')
                        ->execute(['LOG_ORDER_NOT_FOUND', 'Provider has no record of this order.', $orderId]);
                    return ['status' => 'pending', 'changed' => false, 'error' => 'LOG_ORDER_NOT_FOUND'];
                }
                // 5xx / 429 / transport failures leave the outcome uncertain: keep the hold and retry.
                if ($e->isTransportFailure() || $e->httpStatus >= 500 || $e->httpStatus === 429) {
                    $pdo->prepare('UPDATE logspanel_orders SET last_checked_at = datetime("now"), next_check_at = datetime("now", "+30 seconds"), error_code = ?, error_message = ?, updated_at = datetime("now") WHERE id = ?')
                        ->execute([$e->apiCode, $e->getMessage(), $orderId]);
                    return ['status' => 'pending', 'changed' => false, 'error' => $e->apiCode !== '' ? $e->apiCode : 'TRANSPORT_ERROR'];
                }
                logspanel_refund_order($orderId, 'rejected', $e->apiCode, $e->getMessage());
                return ['status' => 'rejected', 'changed' => true];
            }
        }

        // No provider order id: the original POST outcome is unknown. Replay the same key.
        $retrySt = $pdo->prepare('SELECT COUNT(*) FROM logspanel_reconciliation WHERE order_id = ? AND action = "replay"');
        $retrySt->execute([$orderId]);
        $attempts = (int) $retrySt->fetchColumn();
        // Release the read lock: the completion path opens its own connection and would
        // otherwise block at COMMIT behind this unfinished statement.
        $retrySt->closeCursor();
        if (!$allowExtraReplay && $attempts >= 3) {
            $pdo->prepare('UPDATE logspanel_orders SET last_checked_at = datetime("now"), next_check_at = datetime("now", "+1 hour"), error_code = ?, error_message = ?, updated_at = datetime("now") WHERE id = ?')
                ->execute(['RECONCILE_REVIEW', 'Order still unconfirmed after replays; manual review needed.', $orderId]);
            return ['status' => 'pending', 'changed' => false, 'error' => 'RECONCILE_REVIEW'];
        }
        $pdo->prepare('INSERT INTO logspanel_reconciliation (order_id, action, expected_provider_cost, customer_charge, note, status) VALUES (?, "replay", ?, ?, ?, "pending")')
            ->execute([$orderId, (float) $order['provider_cost'], (float) $order['customer_total'], 'Replaying original idempotency key.']);

        $payload = ['quantity' => (int) $order['quantity'], 'idempotency_key' => (string) $order['idempotency_key']];
        if (!empty($order['product_ref'])) {
            $payload['product_ref'] = $order['product_ref'];
        } else {
            $payload['category_id'] = (int) $order['category_id'];
        }
        $response = $client->purchase($payload);
        $data = is_array($response['data']) ? $response['data'] : [];
        if ((int) $response['status'] === 201 || (isset($data['status']) && $data['status'] === 'completed')) {
            logspanel_complete_order($orderId, $data);
            return ['status' => 'completed', 'changed' => true];
        }
        logspanel_mark_order_pending($orderId, $data, 'replay-pending');
        return ['status' => 'pending', 'changed' => false];
    } catch (LogspanelApiException $e) {
        if ($e->apiCode === 'IDEMPOTENCY_KEY_REUSED') {
            $pdo->prepare('UPDATE logspanel_orders SET last_checked_at = datetime("now"), next_check_at = datetime("now", "+1 hour"), error_code = ?, error_message = ?, updated_at = datetime("now") WHERE id = ?')
                ->execute([$e->apiCode, $e->getMessage(), $orderId]);
            return ['status' => 'pending', 'changed' => false, 'error' => $e->apiCode !== '' ? $e->apiCode : 'IDEMPOTENCY_KEY_REUSED'];
        }
        return logspanel_handle_purchase_failure($orderId, $e)['status'] === 'pending'
            ? ['status' => 'pending', 'changed' => false]
            : ['status' => 'failed', 'changed' => true];
    }
}

/**
 * Reconcile pending orders that are due, bounded per run.
 *
 * @return array{due:int,checked:int,completed:int,failed:int,still_pending:int,errors:array<int,array{order_id:int,code:string,message:string}>}
 */
function logspanel_reconcile_run(int $limit = 25): array
{
    $pdo = getDb();
    $result = ['due' => 0, 'checked' => 0, 'completed' => 0, 'failed' => 0, 'still_pending' => 0, 'errors' => []];
    if (!$pdo) {
        return $result;
    }
    $st = $pdo->prepare('
        SELECT id FROM logspanel_orders
        WHERE status = "pending" AND (next_check_at IS NULL OR next_check_at <= datetime("now"))
        ORDER BY id ASC LIMIT ?
    ');
    $st->bindValue(1, max(1, min(50, $limit)), PDO::PARAM_INT);
    $st->execute();
    $ids = $st->fetchAll(PDO::FETCH_COLUMN);
    $result['due'] = count($ids);
    foreach ($ids as $id) {
        $orderId = (int) $id;
        $poll = logspanel_poll_order($orderId);
        $result['checked']++;
        if ($poll['status'] === 'completed') {
            $result['completed']++;
        } elseif ($poll['status'] === 'pending') {
            $result['still_pending']++;
        } else {
            $result['failed']++;
        }
        if (!empty($poll['error'])) {
            $order = logspanel_get_order($orderId);
            $result['errors'][] = [
                'order_id' => $orderId,
                'code' => (string) $poll['error'],
                'message' => (string) (($order['error_message'] ?? '') !== '' ? $order['error_message'] : ''),
            ];
        }
    }
    return $result;
}

/** Reconcile pending orders that are due, bounded per run. */
function logspanel_reconcile_pending(int $limit = 10): array
{
    $run = logspanel_reconcile_run($limit);
    return [
        'checked' => $run['checked'],
        'completed' => $run['completed'],
        'failed' => $run['failed'],
        'still_pending' => $run['still_pending'],
    ];
}

// ------------------------------------------------------- admin order actions

/**
 * Close the open reconciliation rows of an order after a human decision.
 * Pass $pdo when called inside an open transaction: getDb() opens a new connection,
 * which would block on this one's write lock.
 */
function logspanel_resolve_reconciliation(int $orderId, string $note, ?PDO $pdo = null): void
{
    if ($pdo === null) {
        $pdo = getDb();
    }
    if (!$pdo) {
        return;
    }
    $pdo->prepare('
        UPDATE logspanel_reconciliation
        SET status = "resolved", resolved_at = datetime("now"),
            note = CASE WHEN note IS NULL OR note = "" THEN ? ELSE note || " | " || ? END
        WHERE order_id = ? AND status = "pending"
    ')->execute([$note, $note, $orderId]);
}

/**
 * Admin: re-poll a stuck order now, even after the 3-replay cap.
 * Only the stored idempotency key is replayed, so this can never create a second purchase.
 *
 * @return array{ok:bool,status:string,message:string}
 */
function logspanel_admin_retry_order(int $orderId, string $actor = ''): array
{
    $order = logspanel_get_order($orderId);
    if (!$order) {
        return ['ok' => false, 'status' => 'missing', 'message' => 'Order #' . $orderId . ' does not exist.'];
    }
    if ($order['status'] !== 'pending') {
        return ['ok' => false, 'status' => (string) $order['status'], 'message' => 'Only pending orders can be retried; order #' . $orderId . ' is ' . $order['status'] . '.'];
    }
    if (!logspanel_is_configured()) {
        return ['ok' => false, 'status' => 'pending', 'message' => 'No Logspanel API key is configured, so order #' . $orderId . ' cannot be polled.'];
    }

    $pdo = getDb();
    $note = 'Manual retry from admin' . ($actor !== '' ? ' (' . $actor . ')' : '') . '.';
    if ($pdo) {
        $pdo->prepare('
            INSERT INTO logspanel_reconciliation
                (order_id, provider_order_id, action, expected_provider_cost, customer_charge, note, status, resolved_at)
            VALUES (?, ?, "manual_retry", ?, ?, ?, "resolved", datetime("now"))
        ')->execute([
            $orderId,
            $order['provider_order_id'],
            (float) $order['provider_cost'],
            (float) $order['customer_total'],
            $note,
        ]);
    }

    $poll = logspanel_poll_order($orderId, true, true);
    $status = (string) ($poll['status'] ?? 'pending');
    if ($status === 'completed') {
        return ['ok' => true, 'status' => 'completed', 'message' => 'Order #' . $orderId . ' is now completed and the delivery was stored.'];
    }
    if ($status === 'rejected' || $status === 'failed') {
        return ['ok' => true, 'status' => $status, 'message' => 'The provider reported this order as ' . $status . '; the customer was refunded.'];
    }
    if (!empty($poll['error'])) {
        $fresh = logspanel_get_order($orderId);
        $detail = $fresh && !empty($fresh['error_message']) ? (string) $fresh['error_message'] : '';
        return [
            'ok' => false,
            'status' => 'pending',
            'message' => 'Order #' . $orderId . ' is still unconfirmed: ' . (string) $poll['error'] . ($detail !== '' ? ' — ' . $detail : '') . '.',
        ];
    }
    return ['ok' => true, 'status' => 'pending', 'message' => 'Order #' . $orderId . ' is still pending at the provider; it will be checked again automatically.'];
}

/**
 * Admin: close a stuck pending order by hand as completed, without calling the provider or moving money.
 * Use when the provider dashboard confirms the purchase was settled. Optionally stores delivery details.
 *
 * @return array{ok:bool,status:string,message:string}
 */
function logspanel_admin_resolve_order(int $orderId, string $note = '', string $delivery = '', string $actor = ''): array
{
    $order = logspanel_get_order($orderId);
    if (!$order) {
        return ['ok' => false, 'status' => 'missing', 'message' => 'Order #' . $orderId . ' does not exist.'];
    }
    if ($order['status'] !== 'pending') {
        return ['ok' => false, 'status' => (string) $order['status'], 'message' => 'Only pending orders can be marked resolved; order #' . $orderId . ' is ' . $order['status'] . '.'];
    }
    $pdo = getDb();
    if (!$pdo) {
        return ['ok' => false, 'status' => 'error', 'message' => 'No database connection.'];
    }

    $note = trim($note);
    $delivery = trim($delivery);
    $resolution = 'Resolved manually from admin' . ($actor !== '' ? ' (' . $actor . ')' : '') . ($note !== '' ? ': ' . $note : '.');
    $itemsJson = null;
    if ($delivery !== '') {
        $encoded = json_encode([['serial' => null, 'details' => $delivery, 'video' => null]], JSON_UNESCAPED_SLASHES);
        $itemsJson = $encoded !== false ? $encoded : null;
    }

    try {
        logspanel_tx_begin($pdo);
        $pdo->prepare('
            UPDATE logspanel_orders SET
                status = "completed", provider_status = "manual", next_check_at = NULL,
                last_checked_at = datetime("now"), items_json = COALESCE(?, items_json),
                error_code = "MANUAL_RESOLVE", error_message = ?, updated_at = datetime("now")
            WHERE id = ? AND status = "pending"
        ')->execute([$itemsJson, $resolution, $orderId]);
        if ($delivery !== '') {
            $pdo->prepare('DELETE FROM logspanel_delivery_items WHERE order_id = ?')->execute([$orderId]);
            $pdo->prepare('INSERT INTO logspanel_delivery_items (order_id, user_id, serial, details, video) VALUES (?, ?, NULL, ?, NULL)')
                ->execute([$orderId, (int) $order['user_id'], $delivery]);
        }
        logspanel_resolve_reconciliation($orderId, $resolution, $pdo);
        $pdo->prepare('
            INSERT INTO logspanel_reconciliation
                (order_id, provider_order_id, action, expected_provider_cost, recorded_provider_cost, customer_charge, note, status, resolved_at)
            VALUES (?, ?, "manual_resolve", ?, NULL, ?, ?, "resolved", datetime("now"))
        ')->execute([
            $orderId,
            $order['provider_order_id'],
            (float) $order['provider_cost'],
            (float) $order['customer_total'],
            $resolution,
        ]);
        logspanel_tx_commit($pdo);
    } catch (Exception $e) {
        logspanel_tx_rollback($pdo);
        return ['ok' => false, 'status' => 'error', 'message' => 'Could not mark order #' . $orderId . ' resolved: ' . $e->getMessage()];
    }

    return [
        'ok' => true,
        'status' => 'completed',
        'message' => 'Order #' . $orderId . ' marked resolved.' . ($delivery !== '' ? ' Delivery details saved for the customer.' : ' No delivery details were stored, so the customer sees no items.'),
    ];
}

/**
 * Admin: refund a stuck order's customer charge and close it as failed.
 * idempotent — an order that is already refunded, or completed, is refused by logspanel_refund_order().
 *
 * @return array{ok:bool,status:string,message:string}
 */
function logspanel_admin_refund_order(int $orderId, string $reason = '', string $actor = ''): array
{
    $order = logspanel_get_order($orderId);
    if (!$order) {
        return ['ok' => false, 'status' => 'missing', 'message' => 'Order #' . $orderId . ' does not exist.'];
    }
    if ($order['status'] === 'completed') {
        return ['ok' => false, 'status' => 'completed', 'message' => 'Order #' . $orderId . ' is completed; it cannot be refunded from this screen.'];
    }
    if (!empty($order['refunded_at'])) {
        return ['ok' => false, 'status' => (string) $order['status'], 'message' => 'Order #' . $orderId . ' was already refunded.'];
    }

    $reason = trim($reason);
    $text = 'Refunded manually from admin' . ($actor !== '' ? ' (' . $actor . ')' : '') . ($reason !== '' ? ': ' . $reason : '.');
    if (!logspanel_refund_order($orderId, 'failed', 'ADMIN_REFUND', $text)) {
        return ['ok' => false, 'status' => (string) $order['status'], 'message' => 'Could not refund order #' . $orderId . '. It may have changed since the page loaded.'];
    }
    logspanel_resolve_reconciliation($orderId, $text);

    return [
        'ok' => true,
        'status' => 'failed',
        'message' => 'Order #' . $orderId . ' refunded; the customer charge of ' . number_format((float) $order['customer_total'], 2) . ' was returned to their wallet.',
    ];
}

/** Pending orders with their replay count, newest first, for the admin attention list. */
function logspanel_pending_orders(int $limit = 50): array
{
    $pdo = getDb();
    if (!$pdo) {
        return [];
    }
    $st = $pdo->prepare('
        SELECT o.*, u.email AS user_email, u.name AS user_name,
            (SELECT COUNT(*) FROM logspanel_reconciliation r WHERE r.order_id = o.id AND r.action = "replay") AS replay_count
        FROM logspanel_orders o
        LEFT JOIN users u ON u.id = o.user_id
        WHERE o.status = "pending"
        ORDER BY o.id DESC LIMIT ?
    ');
    $st->bindValue(1, max(1, min(200, $limit)), PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// ----------------------------------------------------------------- admin data

function logspanel_admin_orders(int $limit = 200): array
{
    $pdo = getDb();
    if (!$pdo) {
        return [];
    }
    $st = $pdo->prepare('
        SELECT o.*, u.email AS user_email, u.name AS user_name
        FROM logspanel_orders o
        LEFT JOIN users u ON u.id = o.user_id
        ORDER BY o.id DESC LIMIT ?
    ');
    $st->bindValue(1, max(1, min(1000, $limit)), PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function logspanel_admin_stats(): array
{
    $pdo = getDb();
    $stats = [
        'orders' => 0, 'pending' => 0, 'completed' => 0, 'failed' => 0, 'rejected' => 0,
        'revenue' => 0.0, 'provider_cost' => 0.0, 'profit' => 0.0, 'refunded' => 0.0,
    ];
    if (!$pdo) {
        return $stats;
    }
    $st = $pdo->query('SELECT status, COUNT(*) AS c, COALESCE(SUM(customer_total),0) AS amount, COALESCE(SUM(provider_cost),0) AS cost, COALESCE(SUM(profit),0) AS profit, COALESCE(SUM(refund_amount),0) AS refunded FROM logspanel_orders GROUP BY status');
    foreach ($st ? $st->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
        $stats['orders'] += (int) $row['c'];
        $status = (string) $row['status'];
        if (isset($stats[$status])) {
            $stats[$status] = (int) $row['c'];
        }
        if ($status === 'completed') {
            $stats['revenue'] += (float) $row['amount'];
            $stats['provider_cost'] += (float) $row['cost'];
            $stats['profit'] += (float) $row['profit'];
        }
        $stats['refunded'] += (float) $row['refunded'];
    }
    return $stats;
}

function logspanel_recent_api_logs(int $limit = 50, ?int $onlyFailures = null): array
{
    $pdo = getDb();
    if (!$pdo) {
        return [];
    }
    $sql = 'SELECT * FROM api_activity_logs';
    if ($onlyFailures === 1) {
        $sql .= ' WHERE http_status = 0 OR http_status >= 400';
    }
    $sql .= ' ORDER BY id DESC LIMIT ?';
    $st = $pdo->prepare($sql);
    $st->bindValue(1, max(1, min(200, $limit)), PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function logspanel_reconciliation_queue(int $limit = 50): array
{
    $pdo = getDb();
    if (!$pdo) {
        return [];
    }
    $st = $pdo->prepare('
        SELECT r.*, o.product_name, o.status AS order_status
        FROM logspanel_reconciliation r
        LEFT JOIN logspanel_orders o ON o.id = r.order_id
        ORDER BY r.id DESC LIMIT ?
    ');
    $st->bindValue(1, max(1, min(200, $limit)), PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function logspanel_count_api_errors(int $hours = 24): array
{
    $pdo = getDb();
    $out = ['errors' => 0, 'rate_limited' => 0, 'failed_requests' => 0];
    if (!$pdo) {
        return $out;
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM api_activity_logs WHERE (http_status = 0 OR http_status >= 400) AND created_at >= datetime("now", ?)');
    $st->execute(['-' . max(1, $hours) . ' hours']);
    $out['errors'] = (int) $st->fetchColumn();
    $st = $pdo->prepare('SELECT COUNT(*) FROM api_activity_logs WHERE http_status = 429 AND created_at >= datetime("now", ?)');
    $st->execute(['-' . max(1, $hours) . ' hours']);
    $out['rate_limited'] = (int) $st->fetchColumn();
    $st = $pdo->prepare('SELECT COUNT(*) FROM logspanel_sync_runs WHERE status = "failed"');
    $out['failed_requests'] = (int) $st->fetchColumn();
    return $out;
}
