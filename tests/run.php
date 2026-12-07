<?php
/**
 * Integration tests for the Logspanel module.
 *
 * Run: php tests/run.php
 * Uses an in-memory SQLite database and a mocked HTTP transport. No live API calls.
 */

require_once __DIR__ . '/../security_helpers.php';

define('RESELLER_API_KEY', 'test-reseller-key');
define('MARKUP_PERCENT', 10);
define('ADMIN_EXTRA', 0);
define('SITE_TITLE', 'Test Store');
define('BUSINESS_NAME', 'Test Store');
define('DB_PATH', sys_get_temp_dir() . '/logspanel-test-' . getmypid() . '.sqlite');
define('LOGSPANEL_API_KEY', 'test-logspanel-key-1234567890');
define('LOGSPANEL_API_BASE_URL', 'https://logspanel.com/api/v1');

if (file_exists(DB_PATH)) {
    unlink(DB_PATH);
}

// Core tables
$pdo = new PDO('sqlite:' . DB_PATH);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('
    CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT UNIQUE NOT NULL, password_hash TEXT NOT NULL, name TEXT NOT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
    CREATE TABLE wallets (user_id INTEGER PRIMARY KEY, balance REAL NOT NULL DEFAULT 0, updated_at TEXT DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (user_id) REFERENCES users(id));
    CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT);
    CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, product_id INTEGER NOT NULL, product_name TEXT NOT NULL, qty INTEGER NOT NULL, unit_price REAL NOT NULL, total_amount REAL NOT NULL, api_order_id TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
    CREATE TABLE fund_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, amount REAL NOT NULL, reference TEXT UNIQUE NOT NULL, status TEXT DEFAULT "pending", created_at TEXT DEFAULT CURRENT_TIMESTAMP, completed_at TEXT);
    CREATE TABLE markup_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, requested_percent REAL NOT NULL, note TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
');
require_once __DIR__ . '/../logspanel_schema.php';
logspanel_install_schema($pdo);

require_once __DIR__ . '/../auth_helpers.php';
require_once __DIR__ . '/../logspanel_client.php';
require_once __DIR__ . '/../logspanel_helpers.php';

// Mock transport
$GLOBALS['mock_responses'] = [];
$GLOBALS['mock_calls'] = [];
function mock_transport($method, $url, $headers, $body, $timeout)
{
    $GLOBALS['mock_calls'][] = ['method' => $method, 'url' => $url, 'body' => $body];
    if (empty($GLOBALS['mock_responses'])) {
        return ['status' => 500, 'body' => '{"success":false,"code":"NO_MOCK","message":"no mock queued"}', 'error' => '', 'headers' => []];
    }
    $r = array_shift($GLOBALS['mock_responses']);
    return [
        'status' => $r['status'],
        'body' => $r['body'],
        'error' => $r['error'] ?? '',
        'headers' => $r['headers'] ?? [],
    ];
}
logspanel_set_test_transport('mock_transport');

$failures = 0;
function t_assert($cond, $msg)
{
    global $failures;
    if ($cond) {
        echo "  PASS: $msg\n";
    } else {
        echo "  FAIL: $msg\n";
        $failures++;
    }
}

echo "== Logspanel integration tests ==\n";

// 1. Client: connection test success
$GLOBALS['mock_responses'] = [
    ['status' => 200, 'body' => '{"success":true,"data":{"balance":"12500.00","currency":"NGN"}}'],
];
$res = logspanel_client()->testConnection();
t_assert($res['ok'] === true && $res['balance'] === 12500.0, 'client connection test success');
t_assert($res['currency'] === 'NGN', 'wallet currency parsed');

// 2. Client: 401 UNAUTHENTICATED
$GLOBALS['mock_responses'] = [
    ['status' => 401, 'body' => '{"success":false,"status":401,"message":"Unauthenticated.","code":"UNAUTHENTICATED"}'],
];
try {
    logspanel_client()->getWallet();
    t_assert(false, 'client throws on 401');
} catch (LogspanelApiException $e) {
    t_assert($e->apiCode === 'UNAUTHENTICATED' && $e->httpStatus === 401, 'client maps UNAUTHENTICATED');
}

// 3. Sync catalog with pagination + negative category id
$GLOBALS['mock_responses'] = [
    ['status' => 200, 'body' => '{"success":true,"data":[{"id":2,"name":"Accounts","description":"d","image":"/i.png","available_categories_count":1}]}'],
    ['status' => 200, 'body' => '{"success":true,"data":[{"id":-99,"name":"NegCat","description":"nc","image":null,"price":"100.00","currency":"NGN","available_quantity":5,"parent_category":{"id":2,"name":"Accounts"}}],"links":{"next":null},"meta":{"total":1}}'],
    ['status' => 200, 'body' => '{"success":true,"data":[{"product_ref":"ref-1","name":"Prod One","description":"p","selling_price":"2500.00","currency":"NGN","available_quantity":34,"min_quantity":1,"max_quantity":100,"purchasable":true},{"product_ref":"ref-2","name":"Prod Two","selling_price":"1000.00","currency":"NGN","available_quantity":0,"min_quantity":1,"max_quantity":5,"purchasable":false}],"links":{"next":"https://logspanel.com/api/v1/logs/products?per_page=100&page=2"},"meta":{"total":2}}'],
    ['status' => 200, 'body' => '{"success":true,"data":[],"links":{"next":null},"meta":{"total":2}}'],
];
$sync = logspanel_sync_catalog('test');
t_assert($sync['parent_categories'] === 1, 'sync parent count');
t_assert($sync['categories'] === 1, 'sync category count');
t_assert($sync['products'] === 2, 'sync product count');
t_assert($sync['pages'] >= 2, 'sync followed pagination');

$pdo = getDb();
$cat = $pdo->query('SELECT id FROM logspanel_categories')->fetchColumn();
t_assert((int) $cat === -99, 'negative category id preserved');

$product = logspanel_get_product('ref-1');
t_assert($product !== null && $product['name'] === 'Prod One', 'product cached');
t_assert((float) $product['selling_price'] === 2500.0, 'selling price stored');
t_assert($product['in_stock'] === true, 'in stock flag');

// 4. Price calculation
t_assert(logspanel_customer_price(2500.0) === 2750.0, 'customer price applies markup');
t_assert(logspanel_effective_price(['selling_price' => 2500, 'price_override' => 3000]) === 3000.0, 'price override wins');

// 5. User + wallet setup
$pdo->prepare('INSERT INTO users (email, password_hash, name) VALUES (?, ?, ?)')->execute(['u@test.com', password_hash('pw', PASSWORD_DEFAULT), 'Tester']);
$userId = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO wallets (user_id, balance) VALUES (?, ?)')->execute([$userId, 10000.0]);

// 6. Successful purchase
$GLOBALS['mock_responses'] = [
    ['status' => 200, 'body' => '{"success":true,"data":{"product_ref":"ref-1","name":"Prod One","description":"p","selling_price":"2500.00","currency":"NGN","available_quantity":33,"min_quantity":1,"max_quantity":100,"purchasable":true}}'],
    ['status' => 201, 'body' => '{"success":true,"data":{"order_id":"prov-123","status":"completed","product_ref":"ref-1","product_name":"Prod One","quantity":2,"unit_price":"2500.00","total":"5000.00","currency":"NGN","balance_after":"5000.00","items":[{"serial":"S1","details":"log details here","video":null}]}}'],
];
$token = app_request_token();
$result = logspanel_place_order($userId, [
    'product_ref' => 'ref-1',
    'quantity' => 2,
    'request_token' => $token,
]);
t_assert(($result['ok'] ?? false) === true, 'successful purchase returns ok');
t_assert(($result['status'] ?? '') === 'completed', 'successful purchase status completed');
$orderId = (int) ($result['order_id'] ?? 0);
t_assert($orderId > 0, 'order id returned');

$order = logspanel_get_order($orderId);
t_assert($order !== null && $order['status'] === 'completed', 'order stored completed');
t_assert((float) $order['customer_total'] === 5500.0, 'customer total stored');
t_assert((float) $order['provider_cost'] === 5000.0, 'provider cost stored');
t_assert((float) $order['profit'] === 500.0, 'profit computed');
$items = logspanel_delivery_items($orderId, $userId);
t_assert(count($items) === 1 && ($items[0]['details'] ?? '') === 'log details here', 'delivery item stored');
$bal = (float) $pdo->query('SELECT balance FROM wallets WHERE user_id = ' . $userId)->fetchColumn();
t_assert(abs($bal - 4500.0) < 0.001, 'wallet debited by customer total');

// 7. Duplicate request token returns same order without API call
$beforeCalls = count($GLOBALS['mock_calls']);
$result2 = logspanel_place_order($userId, [
    'product_ref' => 'ref-1',
    'quantity' => 2,
    'request_token' => $token,
]);
t_assert(($result2['order_id'] ?? 0) === $orderId, 'duplicate token returns same order');
t_assert(($result2['duplicate'] ?? false) === true, 'duplicate flag set');
t_assert(count($GLOBALS['mock_calls']) === $beforeCalls, 'no API call on duplicate');

// 8. Pending purchase (202) keeps funds held
$GLOBALS['mock_responses'] = [
    ['status' => 200, 'body' => '{"success":true,"data":{"product_ref":"ref-1","name":"Prod One","selling_price":"2500.00","currency":"NGN","available_quantity":33,"min_quantity":1,"max_quantity":100,"purchasable":true}}'],
    ['status' => 202, 'body' => '{"success":true,"data":{"order_id":"prov-pending","status":"pending","quantity":1,"unit_price":"2500.00","total":"2500.00","currency":"NGN","balance_after":"4000.00"}}'],
];
$balBefore = (float) $pdo->query('SELECT balance FROM wallets WHERE user_id = ' . $userId)->fetchColumn();
$token2 = app_request_token();
$resPending = logspanel_place_order($userId, ['product_ref' => 'ref-1', 'quantity' => 1, 'request_token' => $token2]);
t_assert(($resPending['status'] ?? '') === 'pending', 'pending purchase returns pending');
$pendingId = (int) ($resPending['order_id'] ?? 0);
$pendingOrder = logspanel_get_order($pendingId);
t_assert($pendingOrder !== null && $pendingOrder['status'] === 'pending', 'order stored pending');
$balAfter = (float) $pdo->query('SELECT balance FROM wallets WHERE user_id = ' . $userId)->fetchColumn();
t_assert($balAfter < $balBefore, 'wallet debited on pending purchase');

// Poll pending -> completed
$GLOBALS['mock_responses'] = [
    ['status' => 200, 'body' => '{"success":true,"data":{"order_id":"prov-pending","status":"completed","quantity":1,"unit_price":"2500.00","total":"2500.00","currency":"NGN","balance_after":"4000.00","items":[{"serial":"P1","details":"pending delivered","video":null}]}}'],
];
$poll = logspanel_poll_order($pendingId, true);
t_assert($poll['status'] === 'completed', 'poll completes pending order');
$completedOrder = logspanel_get_order($pendingId);
t_assert($completedOrder['status'] === 'completed', 'order now completed');
t_assert(count(logspanel_delivery_items($pendingId, $userId)) === 1, 'delivery stored after poll');

// 9. Rejected purchase refunds
$pdo->prepare('UPDATE wallets SET balance = 5000 WHERE user_id = ?')->execute([$userId]);
$GLOBALS['mock_responses'] = [
    ['status' => 200, 'body' => '{"success":true,"data":{"product_ref":"ref-1","name":"Prod One","selling_price":"2500.00","currency":"NGN","available_quantity":33,"min_quantity":1,"max_quantity":100,"purchasable":true}}'],
    ['status' => 409, 'body' => '{"success":false,"status":409,"message":"Rejected by provider.","code":"LOG_PURCHASE_REJECTED"}'],
];
$balBefore = (float) $pdo->query('SELECT balance FROM wallets WHERE user_id = ' . $userId)->fetchColumn();
$token3 = app_request_token();
$resRejected = logspanel_place_order($userId, ['product_ref' => 'ref-1', 'quantity' => 1, 'request_token' => $token3]);
t_assert(($resRejected['status'] ?? '') === 'rejected', 'rejected purchase returns rejected');
$rejectedId = (int) ($resRejected['order_id'] ?? 0);
$rejectedOrder = logspanel_get_order($rejectedId);
t_assert($rejectedOrder['status'] === 'rejected', 'order stored rejected');
t_assert(!empty($rejectedOrder['refunded_at']), 'refund timestamp set');
$balAfter = (float) $pdo->query('SELECT balance FROM wallets WHERE user_id = ' . $userId)->fetchColumn();
t_assert(abs($balAfter - $balBefore) < 0.001, 'wallet restored on rejection');

// 10. Insufficient local balance blocks purchase (refresh only, no purchase call)
$pdo->prepare('UPDATE wallets SET balance = 0 WHERE user_id = ?')->execute([$userId]);
$GLOBALS['mock_responses'] = [
    ['status' => 200, 'body' => '{"success":true,"data":{"product_ref":"ref-1","name":"Prod One","selling_price":"2500.00","currency":"NGN","available_quantity":33,"min_quantity":1,"max_quantity":100,"purchasable":true}}'],
];
$beforeCalls = count($GLOBALS['mock_calls']);
$token4 = app_request_token();
$resInsuf = logspanel_place_order($userId, ['product_ref' => 'ref-1', 'quantity' => 1, 'request_token' => $token4]);
t_assert(($resInsuf['ok'] ?? true) === false, 'insufficient balance fails');
t_assert(($resInsuf['code'] ?? '') === 'INSUFFICIENT_WALLET_BALANCE', 'insufficient balance code');
t_assert(count($GLOBALS['mock_calls']) === $beforeCalls + 1, 'only product refresh call, no purchase');

// 11. Quantity out of range (provider min/max) blocked
$pdo->prepare('UPDATE wallets SET balance = 5000 WHERE user_id = ?')->execute([$userId]);
$GLOBALS['mock_responses'] = [
    ['status' => 200, 'body' => '{"success":true,"data":{"product_ref":"ref-1","name":"Prod One","selling_price":"2500.00","currency":"NGN","available_quantity":33,"min_quantity":2,"max_quantity":5,"purchasable":true}}'],
];
$token5 = app_request_token();
$resQty = logspanel_place_order($userId, ['product_ref' => 'ref-1', 'quantity' => 10, 'request_token' => $token5]);
t_assert(($resQty['ok'] ?? true) === false, 'qty out of range fails');
t_assert(($resQty['code'] ?? '') === 'QUANTITY_OUT_OF_RANGE', 'qty out of range code');

// 12. Ownership check
$pdo->prepare('INSERT INTO users (email, password_hash, name) VALUES (?, ?, ?)')->execute(['other@test.com', password_hash('pw', PASSWORD_DEFAULT), 'Other']);
$otherId = (int) $pdo->lastInsertId();
t_assert(logspanel_get_order_for_user($orderId, $otherId) === null, 'other user cannot read order');
t_assert(logspanel_get_order_for_user($orderId, $userId) !== null, 'owner can read order');

// 13. Poll response without a usable status stays pending (never auto-completes)
$pdo->prepare('UPDATE wallets SET balance = 10000 WHERE user_id = ?')->execute([$userId]);
$GLOBALS['mock_responses'] = [
    ['status' => 200, 'body' => '{"success":true,"data":{"product_ref":"ref-1","name":"Prod One","selling_price":"2500.00","currency":"NGN","available_quantity":33,"min_quantity":1,"max_quantity":100,"purchasable":true}}'],
    ['status' => 202, 'body' => '{"success":true,"data":{"order_id":"prov-empty","status":"pending","quantity":1,"unit_price":"2500.00","total":"2500.00","currency":"NGN"}}'],
];
$token6 = app_request_token();
$resEmpty = logspanel_place_order($userId, ['product_ref' => 'ref-1', 'quantity' => 1, 'request_token' => $token6]);
$emptyOrderId = (int) ($resEmpty['order_id'] ?? 0);
$GLOBALS['mock_responses'] = [
    ['status' => 200, 'body' => '{"success":true,"data":{"order_id":"prov-empty","quantity":1,"unit_price":"2500.00","total":"2500.00","currency":"NGN"}}'],
];
$pollEmpty = logspanel_poll_order($emptyOrderId, true);
t_assert($pollEmpty['status'] === 'pending', 'empty provider status stays pending');
$emptyOrder = logspanel_get_order($emptyOrderId);
t_assert($emptyOrder['status'] === 'pending', 'order not completed without status');
t_assert(empty($emptyOrder['refunded_at']), 'no refund on empty status');

// 14. Provider 5xx during polling keeps the hold (uncertain, no refund)
$GLOBALS['mock_responses'] = [
    ['status' => 200, 'body' => '{"success":true,"data":{"product_ref":"ref-1","name":"Prod One","selling_price":"2500.00","currency":"NGN","available_quantity":33,"min_quantity":1,"max_quantity":100,"purchasable":true}}'],
    ['status' => 202, 'body' => '{"success":true,"data":{"order_id":"prov-500","status":"pending","quantity":1,"unit_price":"2500.00","total":"2500.00","currency":"NGN"}}'],
];
$token7 = app_request_token();
$res500 = logspanel_place_order($userId, ['product_ref' => 'ref-1', 'quantity' => 1, 'request_token' => $token7]);
$order500Id = (int) ($res500['order_id'] ?? 0);
$GLOBALS['mock_responses'] = [
    ['status' => 500, 'body' => '{"success":false,"status":500,"message":"boom","code":"SERVER_ERROR"}'],
    ['status' => 500, 'body' => '{"success":false,"status":500,"message":"boom","code":"SERVER_ERROR"}'],
    ['status' => 500, 'body' => '{"success":false,"status":500,"message":"boom","code":"SERVER_ERROR"}'],
];
$poll500 = logspanel_poll_order($order500Id, true);
t_assert($poll500['status'] === 'pending', '5xx poll stays pending');
$order500 = logspanel_get_order($order500Id);
t_assert($order500['status'] === 'pending', 'order not refunded on 5xx');
t_assert(empty($order500['refunded_at']), 'no refund on 5xx poll');

// 15. API key not leaked into activity logs
$pdo->exec('DELETE FROM api_activity_logs');
$GLOBALS['mock_responses'] = [
    ['status' => 401, 'body' => '{"success":false,"status":401,"message":"bad key ' . LOGSPANEL_API_KEY . '","code":"UNAUTHENTICATED"}'],
];
try {
    logspanel_client()->getWallet();
} catch (Exception $e) {
}
$logs = $pdo->query('SELECT message FROM api_activity_logs')->fetchAll(PDO::FETCH_COLUMN);
$leaked = false;
foreach ($logs as $m) {
    if (strpos($m, LOGSPANEL_API_KEY) !== false) {
        $leaked = true;
    }
}
t_assert(!$leaked, 'API key redacted from activity logs');

// 16. Admin: mark a stuck pending order resolved by hand
$pdo->prepare('UPDATE wallets SET balance = 1000 WHERE user_id = ?')->execute([$userId]);
$resolveRes = logspanel_admin_resolve_order($emptyOrderId, 'Provider dashboard shows delivered', 'MANUAL-SERIAL-1', 'admin@test.com');
$resolvedOrder = logspanel_get_order($emptyOrderId);
t_assert($resolveRes['ok'] === true, 'admin resolve succeeds');
t_assert($resolvedOrder['status'] === 'completed' && $resolvedOrder['provider_status'] === 'manual', 'admin resolve completes order as manual');
$walletAfterResolve = (float) $pdo->query('SELECT balance FROM wallets WHERE user_id = ' . $userId)->fetchColumn();
t_assert(abs($walletAfterResolve - 1000) < 0.001, 'admin resolve does not move money');
$resolvedItems = logspanel_delivery_items($emptyOrderId, $userId);
t_assert(count($resolvedItems) === 1 && $resolvedItems[0]['details'] === 'MANUAL-SERIAL-1', 'admin resolve stores delivery details');
$openRecon = (int) $pdo->query('SELECT COUNT(*) FROM logspanel_reconciliation WHERE order_id = ' . $emptyOrderId . ' AND status = "pending"')->fetchColumn();
t_assert($openRecon === 0, 'admin resolve closes open reconciliation rows');
t_assert(logspanel_admin_resolve_order($emptyOrderId, '', '', 'admin')['ok'] === false, 'admin resolve refuses non-pending order');

// 17. Admin: refund a stuck order once, crediting the wallet
$pdo->prepare('UPDATE wallets SET balance = 500 WHERE user_id = ?')->execute([$userId]);
$refundRes = logspanel_admin_refund_order($order500Id, 'provider lost it', 'admin@test.com');
$refundedOrder = logspanel_get_order($order500Id);
$walletAfterRefund = (float) $pdo->query('SELECT balance FROM wallets WHERE user_id = ' . $userId)->fetchColumn();
t_assert($refundRes['ok'] === true, 'admin refund succeeds');
t_assert($refundedOrder['status'] === 'failed' && !empty($refundedOrder['refunded_at']), 'admin refund closes order as failed');
t_assert(abs($walletAfterRefund - (500 + (float) $refundedOrder['customer_total'])) < 0.01, 'admin refund credits the customer wallet');
t_assert(logspanel_admin_refund_order($order500Id, '', 'admin')['ok'] === false, 'admin refund is not repeatable');

// 18. Admin: retry past the replay cap still replays the stored idempotency key
$pdo->prepare('UPDATE wallets SET balance = 20000 WHERE user_id = ?')->execute([$userId]);
$GLOBALS['mock_responses'] = [
    ['status' => 200, 'body' => '{"success":true,"data":{"product_ref":"ref-1","name":"Prod One","selling_price":"2500.00","currency":"NGN","available_quantity":33,"min_quantity":1,"max_quantity":100,"purchasable":true}}'],
    ['status' => 202, 'body' => '{"success":true,"data":{"order_id":"prov-retry","status":"pending","quantity":1,"unit_price":"2500.00","total":"2500.00","currency":"NGN"}}'],
];
$token8 = app_request_token();
$resRetryOrder = logspanel_place_order($userId, ['product_ref' => 'ref-1', 'quantity' => 1, 'request_token' => $token8]);
$retryOrderId = (int) ($resRetryOrder['order_id'] ?? 0);
$pdo->prepare('UPDATE logspanel_orders SET provider_order_id = NULL, next_check_at = datetime("now", "+1 hour") WHERE id = ?')->execute([$retryOrderId]);
for ($i = 0; $i < 3; $i++) {
    $pdo->prepare('INSERT INTO logspanel_reconciliation (order_id, action, note, status) VALUES (?, "replay", ?, "pending")')
        ->execute([$retryOrderId, 'seeded replay ' . $i]);
}
$cappedPoll = logspanel_poll_order($retryOrderId, true);
t_assert(($cappedPoll['error'] ?? '') === 'RECONCILE_REVIEW', 'replay cap still blocks automatic polling');
$GLOBALS['mock_responses'] = [
    ['status' => 201, 'body' => '{"success":true,"data":{"order_id":"prov-retry","status":"completed","quantity":1,"unit_price":"2500.00","total":"2500.00","currency":"NGN","items":[{"serial":"R1","details":"retried","video":null}]}}'],
];
$retryRes = logspanel_admin_retry_order($retryOrderId, 'admin@test.com');
$retriedOrder = logspanel_get_order($retryOrderId);
t_assert($retryRes['ok'] === true && $retryRes['status'] === 'completed', 'admin retry completes a capped order');
t_assert($retriedOrder['status'] === 'completed', 'retried order stored completed');
$lastCall = $GLOBALS['mock_calls'][count($GLOBALS['mock_calls']) - 1];
$lastPayload = json_decode((string) $lastCall['body'], true);
t_assert(($lastPayload['idempotency_key'] ?? '') === (string) $retriedOrder['idempotency_key'], 'admin retry replays the stored idempotency key');
$stillListed = false;
foreach (logspanel_pending_orders(200) as $pendingRow) {
    if ((int) $pendingRow['id'] === $retryOrderId) {
        $stillListed = true;
    }
}
t_assert(!$stillListed, 'completed order leaves the pending list');

// 19. Admin stats
$adminStats = logspanel_admin_stats();
t_assert($adminStats['orders'] >= 3, 'admin stats count orders');
t_assert($adminStats['completed'] >= 1, 'admin stats completed');

echo "\nTests finished. Failures: $failures\n";
@unlink(DB_PATH);
exit($failures > 0 ? 1 : 0);
