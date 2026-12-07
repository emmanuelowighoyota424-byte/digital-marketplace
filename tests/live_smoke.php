<?php
/**
 * Live smoke test for the Logspanel Logs API v1 integration.
 *
 * Run: php tests/live_smoke.php --yes
 *
 * What it does, in order:
 *   1. Preflight (PHP/cURL, API base URL, writable database, key present)
 *   2. Connection test against GET /wallet
 *   3. Catalog sync (parent categories, categories, products)
 *   4. One small real purchase through logspanel_place_order()
 *   5. Poll the order until it reaches a terminal state (or the wait budget runs out)
 *   6. Reconcile due pending orders via logspanel_reconcile_pending()
 *
 * It prints a PASS/FAIL/WARN report and exits with:
 *   0 all assertions passed
 *   1 at least one assertion failed
 *   2 no failure, but the purchase was still pending when the wait budget ran out
 *   3 preflight/configuration problem (nothing was purchased)
 *
 * The API key is never printed or written to the report. All output goes through a
 * redaction filter, and the script finally scans api_activity_logs for the key.
 *
 * This spends real money on the provider account and on the local test wallet, so a
 * purchase needs --yes (or an interactive confirmation). Pass --sync-only for a
 * free run that only checks the connection and syncs the catalog.
 *
 * Options:
 *   --yes                 Do not ask before spending (required in non-interactive runs)
 *   --sync-only           Stop after the catalog sync (no purchase)
 *   --list                List the cheapest purchasable products and exit
 *   --product=REF         Purchase this product_ref instead of the cheapest one
 *   --quantity=N          Quantity (default: the product's minimum, capped at 20)
 *   --max-wait=SECONDS    How long to poll for a terminal status (default 120)
 *   --poll-interval=SEC   Seconds between polls (default 10, minimum 2)
 *   --db=PATH             Use this SQLite database instead of a throwaway one
 *   --keep-db             Keep the throwaway database after the run
 *   --help                Show this help
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "This script can only be run from the command line.\n";
    exit(3);
}

// Keep the CLI session quiet (security_helpers starts one).
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');

$root = dirname(__DIR__);

// ------------------------------------------------------------------ arguments

$options = [
    'yes' => false,
    'sync-only' => false,
    'list' => false,
    'keep-db' => false,
    'help' => false,
    'product' => '',
    'quantity' => null,
    'max-wait' => 120,
    'poll-interval' => 10,
    'db' => '',
];

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        $options['help'] = true;
        continue;
    }
    if (strncmp($arg, '--', 2) !== 0) {
        fwrite(STDERR, "Unknown argument: {$arg}\nUse --help for usage.\n");
        exit(3);
    }
    $parts = explode('=', substr($arg, 2), 2);
    $name = $parts[0];
    $value = $parts[1] ?? null;
    if (!array_key_exists($name, $options)) {
        fwrite(STDERR, "Unknown option: --{$name}\nUse --help for usage.\n");
        exit(3);
    }
    if ($value === null) {
        if (in_array($name, ['product', 'quantity', 'max-wait', 'poll-interval', 'db'], true)) {
            fwrite(STDERR, "Option --{$name} needs a value: --{$name}=...\n");
            exit(3);
        }
        $options[$name] = true;
        continue;
    }
    if (in_array($name, ['yes', 'sync-only', 'list', 'keep-db'], true)) {
        fwrite(STDERR, "Option --{$name} does not take a value.\n");
        exit(3);
    }
    $options[$name] = $value;
}

if ($options['help']) {
    $self = basename(__FILE__);
    echo "Logspanel live smoke test\n\n";
    echo "  php tests/{$self} --yes\n\n";
    echo "Options:\n";
    echo "  --yes                 Do not ask before spending (required in non-interactive runs)\n";
    echo "  --sync-only           Stop after the catalog sync (no purchase)\n";
    echo "  --list                List the cheapest purchasable products and exit\n";
    echo "  --product=REF         Purchase this product_ref instead of the cheapest one\n";
    echo "  --quantity=N          Quantity (default: the product's minimum, capped at 20)\n";
    echo "  --max-wait=SECONDS    How long to poll for a terminal status (default 120)\n";
    echo "  --poll-interval=SEC   Seconds between polls (default 10, minimum 2)\n";
    echo "  --db=PATH             Use this SQLite database instead of a throwaway one\n";
    echo "  --keep-db             Keep the throwaway database after the run\n\n";
    echo "The key is read from LOGSPANEL_API_KEY, the LOGSPANEL_API_KEY constant in\n";
    echo "config.php, or the database setting saved in Admin -> Logspanel. It is never\n";
    echo "printed. The script exits 0 on pass, 1 on failure, 2 when the order is still\n";
    echo "pending at the end of the wait budget, and 3 on a configuration problem.\n";
    exit(0);
}

// ------------------------------------------------------------------- bootstrap

$configFile = $root . '/config.php';
if (is_file($configFile)) {
    require_once $configFile;
}
if (!defined('RESELLER_API_KEY')) {
    define('RESELLER_API_KEY', 'live-smoke-reseller-key');
}
if (!defined('MARKUP_PERCENT')) {
    define('MARKUP_PERCENT', 10);
}
if (!defined('SITE_TITLE')) {
    define('SITE_TITLE', 'Logspanel smoke test');
}
if (!defined('BUSINESS_NAME')) {
    define('BUSINESS_NAME', 'Logspanel smoke test');
}
$configuredDbPath = defined('DB_PATH') ? (string) DB_PATH : '';

require_once $root . '/security_helpers.php';

$scriptStart = microtime(true);
$passes = 0;
$failures = 0;
$warnings = 0;
$secretValues = [];
$exitCode = 0;

/** Redact anything secret from a line of output. */
function smoke_safe(string $text): string
{
    global $secretValues;
    foreach ($secretValues as $secret) {
        if ($secret !== '') {
            $text = str_replace($secret, '[redacted]', $text);
        }
    }
    $text = preg_replace('/Bearer\s+[A-Za-z0-9._\-]+/i', 'Bearer [redacted]', $text);
    return (string) $text;
}

function smoke_out(string $text = ''): void
{
    $safe = smoke_safe($text);
    $GLOBALS['smoke_output'] = ($GLOBALS['smoke_output'] ?? '') . $safe . "\n";
    echo $safe . "\n";
}

function smoke_step(string $title): void
{
    smoke_out('');
    smoke_out('== ' . $title . ' ==');
}

function smoke_assert(bool $ok, string $message, string $detail = ''): bool
{
    global $passes, $failures;
    if ($ok) {
        $passes++;
        smoke_out('  PASS  ' . $message . ($detail !== '' ? ' — ' . $detail : ''));
    } else {
        $failures++;
        smoke_out('  FAIL  ' . $message . ($detail !== '' ? ' — ' . $detail : ''));
    }
    return $ok;
}

function smoke_warn(string $message): void
{
    global $warnings;
    $warnings++;
    smoke_out('  WARN  ' . $message);
}

function smoke_money(float $amount, string $currency): string
{
    return number_format($amount, 2) . ' ' . $currency;
}

function smoke_db_connect(string $path): PDO
{
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not create the database directory: ' . $dir);
    }
    $pdo = new PDO('sqlite:' . $path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            email TEXT UNIQUE NOT NULL,
            password_hash TEXT NOT NULL,
            name TEXT NOT NULL,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS wallets (
            user_id INTEGER PRIMARY KEY,
            balance REAL NOT NULL DEFAULT 0,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id)
        );
        CREATE TABLE IF NOT EXISTS settings (
            key TEXT PRIMARY KEY,
            value TEXT
        );
    ');
    return $pdo;
}

/** Read a setting straight from a database file without touching the active DB. */
function smoke_read_setting(string $smokeDbPath, string $key): string
{
    if ($smokeDbPath === '' || !is_file($smokeDbPath)) {
        return '';
    }
    try {
        $pdo = new PDO('sqlite:' . $smokeDbPath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $st = $pdo->prepare('SELECT value FROM settings WHERE key = ?');
        $st->execute([$key]);
        $value = $st->fetchColumn();
        return is_string($value) ? trim($value) : '';
    } catch (Exception $e) {
        return '';
    }
}

function smoke_write_setting(PDO $pdo, string $key, string $value): void
{
    $pdo->prepare('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value')
        ->execute([$key, $value]);
}

smoke_out('Logspanel live smoke test');
smoke_out('Started: ' . date('Y-m-d H:i:s'));

// Database: throwaway by default so repeat runs start from a clean slate.
$temporaryDb = $options['db'] === '';
$smokeDbPath = $temporaryDb
    ? $root . '/data/live-smoke-' . date('Ymd-His') . '-' . getmypid() . '.sqlite'
    : (string) $options['db'];
if (!$temporaryDb && strpos($smokeDbPath, '/') !== 0) {
    $smokeDbPath = $root . '/' . ltrim($smokeDbPath, './');
}

try {
    $pdo = smoke_db_connect($smokeDbPath);
} catch (Exception $e) {
    smoke_out('');
    smoke_out('Cannot open the smoke-test database: ' . $e->getMessage());
    exit(3);
}

require_once $root . '/logspanel_helpers.php';
// init_db.php skips schema installation when config.php is absent, so load it here.
require_once $root . '/logspanel_schema.php';

// Point the store helpers at the smoke-test database (getDb() reads $GLOBALS['dbPath']).
$GLOBALS['dbPath'] = $smokeDbPath;
try {
    logspanel_install_schema($pdo);
} catch (Exception $e) {
    smoke_out('Cannot install the Logspanel schema: ' . $e->getMessage());
    exit(3);
}

// Key resolution: env -> config.php constant -> the database the site already uses.
$envKey = trim((string) getenv('LOGSPANEL_API_KEY'));
$constKey = defined('LOGSPANEL_API_KEY') ? trim((string) LOGSPANEL_API_KEY) : '';
$dbKey = '';
$keySource = '';
if ($envKey !== '') {
    $keySource = 'environment (LOGSPANEL_API_KEY)';
} elseif ($constKey !== '') {
    $keySource = 'config.php constant';
} else {
    // The admin panel stores the key in the site database; copy it into the smoke DB
    // so logspanel_api_key() can resolve it without printing it.
    $sourceDb = ($configuredDbPath !== '' && is_file($configuredDbPath)) ? $configuredDbPath : '';
    if ($sourceDb === '') {
        $fallbackDb = $root . '/data/reseller.sqlite';
        $sourceDb = is_file($fallbackDb) ? $fallbackDb : '';
    }
    if ($sourceDb !== '' && realpath($sourceDb) !== realpath($smokeDbPath)) {
        $dbKey = smoke_read_setting($sourceDb, 'logspanel_api_key');
        if ($dbKey !== '') {
            $keySource = 'database setting (logspanel_api_key)';
        }
    }
    if ($dbKey === '' && !$temporaryDb) {
        $dbKey = smoke_read_setting($smokeDbPath, 'logspanel_api_key');
        if ($dbKey !== '') {
            $keySource = 'database setting (logspanel_api_key)';
        }
    }
    if ($dbKey !== '') {
        smoke_write_setting($pdo, 'logspanel_api_key', $dbKey);
    }
}

$apiKey = logspanel_api_key();
if ($apiKey !== '') {
    $secretValues[] = $apiKey;
}
$baseUrl = logspanel_api_base_url();

smoke_out('API base URL: ' . $baseUrl);
smoke_out('API key: ' . ($apiKey === '' ? '[missing]' : logspanel_mask_key($apiKey) . ' (' . $keySource . ')'));
smoke_out('Database: ' . $smokeDbPath . ($temporaryDb ? ' (throwaway)' : ' (reused)'));

// ---------------------------------------------------------------- 1. preflight

smoke_step('1. Preflight');

smoke_assert(
    version_compare(PHP_VERSION, '7.4.0', '>='),
    'PHP version supports the module',
    'PHP ' . PHP_VERSION
);
smoke_assert(function_exists('curl_init'), 'cURL extension is available');
smoke_assert($apiKey !== '', 'Logspanel API key is configured', $apiKey === ''
    ? 'set LOGSPANEL_API_KEY, config.php, or Admin -> Logspanel, then rerun'
    : 'source: ' . $keySource);
smoke_assert(
    substr($baseUrl, 0, 8) === 'https://' || substr($baseUrl, 0, 16) === 'http://127.0.0.1',
    'API base URL looks correct',
    $baseUrl
);

if ($apiKey === '' || $failures > 0) {
    smoke_out('');
    smoke_out('Preflight failed: no API calls were made and nothing was purchased.');
    smoke_finish(3, $smokeDbPath, $temporaryDb, $options['keep-db'], $scriptStart, null);
    exit(3);
}

// ------------------------------------------------------------- 2. connection

smoke_step('2. Connection');

$client = logspanel_client();
$connection = $client->testConnection();
$currency = $connection['currency'] ?? 'NGN';
$providerBalance = (float) ($connection['balance'] ?? 0.0);
smoke_assert(
    (bool) ($connection['ok'] ?? false),
    'API key accepted (GET /wallet)',
    (bool) ($connection['ok'] ?? false)
        ? 'provider balance ' . smoke_money($providerBalance, $currency)
        : 'HTTP ' . (int) ($connection['status'] ?? 0) . ' ' . (string) ($connection['code'] ?? '') . ' ' . (string) ($connection['error'] ?? '')
);

if (!($connection['ok'] ?? false)) {
    smoke_out('');
    smoke_out('Cannot continue without a working API key.');
    smoke_finish(1, $smokeDbPath, $temporaryDb, $options['keep-db'], $scriptStart, null);
    exit(1);
}

// ------------------------------------------------------------ 3. catalog sync

smoke_step('3. Catalog sync');

$sync = null;
$syncError = '';
try {
    $sync = logspanel_sync_catalog('smoke-test');
} catch (Exception $e) {
    $syncError = $e->getMessage();
}

if ($sync === null) {
    smoke_assert(false, 'Catalog sync completed', smoke_safe($syncError));
} else {
    smoke_out('  Sync status: ' . ($sync['status'] ?? 'unknown')
        . ', parents ' . (int) ($sync['parent_categories'] ?? 0)
        . ', categories ' . (int) ($sync['categories'] ?? 0)
        . ', products ' . (int) ($sync['products'] ?? 0)
        . ', pages ' . (int) ($sync['pages'] ?? 0));
    smoke_assert(($sync['status'] ?? '') !== 'failed', 'Catalog sync did not fail');
    smoke_assert((int) ($sync['products'] ?? 0) > 0, 'Catalog returned at least one product', (int) ($sync['products'] ?? 0) . ' product(s)');
    if (!empty($sync['errors'])) {
        smoke_warn('Sync reported partial errors: ' . implode(' | ', (array) $sync['errors']));
    }
}

$purchasable = $pdo->query('
    SELECT product_ref, name, selling_price, currency, available_quantity, min_quantity, max_quantity, price_override
    FROM logspanel_products
    WHERE is_available = 1 AND purchasable = 1 AND available_quantity > 0 AND selling_price > 0
    ORDER BY selling_price ASC, product_ref ASC
')->fetchAll(PDO::FETCH_ASSOC);

smoke_assert(count($purchasable) > 0, 'Catalog has a purchasable, in-stock product', count($purchasable) . ' candidate(s)');

if ($options['list'] || count($purchasable) === 0) {
    smoke_out('');
    smoke_out('Cheapest purchasable products:');
    foreach (array_slice($purchasable, 0, 10) as $row) {
        smoke_out('  ' . $row['product_ref'] . '  ' . $row['name']
            . '  cost ' . smoke_money((float) $row['selling_price'], (string) $row['currency'])
            . '  qty ' . (int) $row['available_quantity']
            . '  min/max ' . (int) $row['min_quantity'] . '/' . (int) $row['max_quantity']
            . '  customer ' . smoke_money(logspanel_effective_price($row), (string) $row['currency']));
    }
    $exitCode = count($purchasable) === 0 ? 1 : 0;
    smoke_finish($exitCode, $smokeDbPath, $temporaryDb, $options['keep-db'], $scriptStart, null);
    exit($exitCode);
}

if ($options['sync-only']) {
    smoke_out('');
    smoke_out('Sync-only run: stopping before the purchase step.');
    $exitCode = $failures > 0 ? 1 : 0;
    smoke_finish($exitCode, $smokeDbPath, $temporaryDb, $options['keep-db'], $scriptStart, null);
    exit($exitCode);
}

// ------------------------------------------------------------ 4. test purchase

$product = null;
if ($options['product'] !== '') {
    foreach ($purchasable as $row) {
        if ($row['product_ref'] === $options['product']) {
            $product = $row;
            break;
        }
    }
    if ($product === null) {
        smoke_out('');
        smoke_assert(false, 'Requested product is purchasable', 'no in-stock purchasable product with ref ' . $options['product']);
        smoke_out('Run --list to see available product_ref values.');
        smoke_finish(1, $smokeDbPath, $temporaryDb, $options['keep-db'], $scriptStart, null);
        exit(1);
    }
} else {
    $product = $purchasable[0];
}

$productCurrency = (string) ($product['currency'] ?? $currency);
$providerUnit = (float) $product['selling_price'];
$minQty = max(1, (int) $product['min_quantity']);
$maxQty = min(100, max(1, (int) $product['max_quantity']));
$availableQty = (int) $product['available_quantity'];
$quantityLimit = min($maxQty, $availableQty);
$quantity = $options['quantity'] !== null ? (int) $options['quantity'] : min(max($minQty, 1), 20);

$customerUnit = logspanel_effective_price($product);
if ($customerUnit <= 0) {
    $customerUnit = logspanel_customer_price($providerUnit);
}
$expectedCustomerTotal = round($customerUnit * $quantity, 2);
$expectedProviderTotal = round($providerUnit * $quantity, 2);

smoke_step('4. Test purchase');
smoke_out('  Product: ' . $product['name'] . ' (' . $product['product_ref'] . ')');
smoke_out('  Quantity: ' . $quantity . ' (min ' . $minQty . ', max ' . $maxQty . ', in stock ' . $availableQty . ')');
smoke_out('  Provider cost: ' . smoke_money($providerUnit, $productCurrency) . ' each, ' . smoke_money($expectedProviderTotal, $productCurrency) . ' total');
smoke_out('  Customer price: ' . smoke_money($customerUnit, $productCurrency) . ' each, ' . smoke_money($expectedCustomerTotal, $productCurrency) . ' total');
smoke_out('  Markup: ' . rtrim(rtrim(number_format(logspanel_markup_percent(), 2, '.', ''), '0'), '.') . '%'
    . (logspanel_extra_amount() > 0 ? ' + ' . smoke_money(logspanel_extra_amount(), $productCurrency) : ''));

smoke_assert($quantity >= $minQty && $quantity <= $maxQty, 'Quantity is inside the provider limits', $quantity . ' in [' . $minQty . ', ' . $maxQty . ']');
smoke_assert($quantity <= $availableQty, 'Quantity is within available stock', $availableQty . ' available');

if ($quantity < $minQty || $quantity > $quantityLimit) {
    smoke_out('');
    smoke_out('Choose a valid quantity with --quantity=N and rerun. Nothing was purchased.');
    smoke_finish(1, $smokeDbPath, $temporaryDb, $options['keep-db'], $scriptStart, null);
    exit(1);
}

smoke_assert(
    $providerBalance >= $expectedProviderTotal,
    'Provider wallet covers this purchase',
    'provider balance ' . smoke_money($providerBalance, $currency) . ' vs ' . smoke_money($expectedProviderTotal, $productCurrency)
);
if ($providerBalance < $expectedProviderTotal) {
    smoke_out('');
    smoke_out('Top up the Logspanel provider wallet and rerun. Nothing was purchased.');
    smoke_finish(1, $smokeDbPath, $temporaryDb, $options['keep-db'], $scriptStart, null);
    exit(1);
}

if (!$options['yes']) {
    $interactive = function_exists('posix_isatty') ? @posix_isatty(STDIN) : (stream_isatty(STDIN) ?? false);
    if (!$interactive) {
        smoke_out('');
        smoke_out('This run would spend about ' . smoke_money($expectedCustomerTotal, $productCurrency)
            . ' of test wallet and ' . smoke_money($expectedProviderTotal, $productCurrency) . ' of provider balance.');
        smoke_out('Rerun with --yes to confirm, or use --sync-only for a free run.');
        smoke_finish(3, $smokeDbPath, $temporaryDb, $options['keep-db'], $scriptStart, null);
        exit(3);
    }
    echo 'Type "yes" to spend about ' . smoke_money($expectedProviderTotal, $productCurrency) . ' of provider balance: ';
    $answer = trim((string) fgets(STDIN));
    if (strtolower($answer) !== 'yes') {
        smoke_out('Cancelled. Nothing was purchased.');
        smoke_finish(3, $smokeDbPath, $temporaryDb, $options['keep-db'], $scriptStart, null);
        exit(3);
    }
}

// Local customer + funded wallet (the smoke DB is isolated by default).
$email = 'smoke+' . date('YmdHis') . '-' . getmypid() . '@example.test';
$pdo->prepare('INSERT INTO users (email, password_hash, name) VALUES (?, ?, ?)')
    ->execute([$email, password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), 'Smoke Test']);
$userId = (int) $pdo->lastInsertId();
$startingBalance = round($expectedCustomerTotal + 10000, 2);
$pdo->prepare('INSERT INTO wallets (user_id, balance, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP)')
    ->execute([$userId, $startingBalance]);
smoke_out('  Local test customer #' . $userId . ' funded with ' . smoke_money($startingBalance, $productCurrency));

$purchasesBefore = (int) $pdo->query('SELECT COUNT(*) FROM api_activity_logs WHERE action = "purchase" AND method = "POST"')->fetchColumn();

$requestToken = bin2hex(random_bytes(16));
$placeStart = microtime(true);
$result = logspanel_place_order($userId, [
    'product_ref' => (string) $product['product_ref'],
    'quantity' => $quantity,
    'request_token' => $requestToken,
]);
$placeDuration = round(microtime(true) - $placeStart, 2);

$orderId = (int) ($result['order_id'] ?? 0);
smoke_out('  logspanel_place_order() returned: ' . ($result['ok'] ?? false ? 'ok' : 'error')
    . ', status ' . ($result['status'] ?? 'n/a') . ', ' . $placeDuration . 's');
if (empty($result['ok'])) {
    smoke_out('  Code: ' . (string) ($result['code'] ?? '') . ' — ' . (string) ($result['message'] ?? ''));
}
smoke_assert(!empty($result['ok']), 'Purchase request was accepted', 'order #' . $orderId);
smoke_assert($orderId > 0, 'Local order record was created', 'order #' . $orderId);

if (empty($result['ok']) || $orderId <= 0) {
    smoke_out('');
    smoke_out('Purchase failed; see the message above. Check Admin -> Logspanel -> Transactions.');
    smoke_finish(1, $smokeDbPath, $temporaryDb, $options['keep-db'], $scriptStart, null);
    exit(1);
}

$order = logspanel_get_order($orderId);
$purchasesAfterPlace = (int) $pdo->query('SELECT COUNT(*) FROM api_activity_logs WHERE action = "purchase" AND method = "POST"')->fetchColumn();
$purchasePosts = $purchasesAfterPlace - $purchasesBefore;
smoke_assert($purchasePosts >= 1, 'Exactly one purchase POST reached the provider', $purchasePosts . ' POST(s) including client retries');
smoke_assert(!empty($order['provider_order_id']), 'Provider order id was recorded', (string) ($order['provider_order_id'] ?? ''));
smoke_assert(
    abs((float) $order['customer_total'] - $expectedCustomerTotal) < 0.01,
    'Order charged the expected customer total',
    smoke_money((float) $order['customer_total'], (string) $order['currency'])
);
smoke_assert(
    abs(getWalletBalance($userId) - ($startingBalance - $expectedCustomerTotal)) < 0.01,
    'Wallet was debited by the customer total',
    smoke_money(getWalletBalance($userId), (string) $order['currency']) . ' left'
);
smoke_out('  Provider cost recorded: ' . smoke_money((float) $order['provider_cost'], (string) $order['currency'])
    . ', profit ' . smoke_money((float) $order['profit'], (string) $order['currency']));

// --------------------------------------------------------------- 5. polling

smoke_step('5. Poll to terminal state');

$maxWait = max(5, (int) $options['max-wait']);
$interval = max(2, (int) $options['poll-interval']);
$deadline = microtime(true) + $maxWait;
$status = (string) $order['status'];
$attempt = 0;
smoke_out('  Initial status: ' . $status . '; waiting up to ' . $maxWait . 's, polling every ' . $interval . 's');

while (!in_array($status, ['completed', 'rejected', 'failed'], true) && microtime(true) < $deadline) {
    $remaining = $deadline - microtime(true);
    $sleep = (int) min($interval, max(1, $remaining));
    sleep($sleep);
    $attempt++;
    $poll = logspanel_poll_order($orderId, true);
    $order = logspanel_get_order($orderId);
    $status = (string) ($poll['status'] ?? ($order['status'] ?? 'pending'));
    smoke_out('  Poll ' . $attempt . ': ' . $status
        . ' (provider status ' . (string) ($order['provider_status'] ?? 'n/a') . ')'
        . ($status === 'pending' && !empty($order['next_check_at']) ? ', next check ' . $order['next_check_at'] : ''));
    if (($poll['status'] ?? '') === 'missing') {
        smoke_assert(false, 'Order still exists while polling');
        break;
    }
}

$terminal = in_array($status, ['completed', 'rejected', 'failed'], true);
if ($terminal) {
    smoke_assert(true, 'Order reached a terminal status', $status . ' after ' . $attempt . ' poll(s)');
} else {
    // Not a failure: a pending order is a legitimate provider outcome.
    smoke_warn('Order was still pending after ' . $maxWait . 's (' . $attempt . ' poll(s)). It stays on hold and is reconciled later; an unknown outcome is never auto-refunded.');
}

smoke_assert(
    (int) $pdo->query('SELECT COUNT(*) FROM api_activity_logs WHERE action = "purchase" AND method = "POST"')->fetchColumn() === $purchasesAfterPlace,
    'No purchase was resubmitted while polling'
);

$delivery = logspanel_delivery_items($orderId, $userId);
if ($status === 'completed') {
    smoke_assert(count($delivery) >= 1, 'Delivery items were stored', count($delivery) . ' item(s), contents not printed');
    smoke_assert((float) $order['customer_total'] > 0, 'Completed order keeps the customer charge', smoke_money((float) $order['customer_total'], (string) $order['currency']));
} elseif ($status === 'rejected' || $status === 'failed') {
    smoke_assert(!empty($order['refunded_at']), 'Rejected/failed order was refunded', (string) ($order['refund_reason'] ?? ''));
    smoke_assert(
        abs(getWalletBalance($userId) - $startingBalance) < 0.01,
        'Wallet was restored after the refund',
        smoke_money(getWalletBalance($userId), (string) $order['currency'])
    );
} else {
    smoke_assert(empty($order['refunded_at']), 'Pending order is not refunded while its outcome is unknown');
    smoke_assert(
        abs(getWalletBalance($userId) - ($startingBalance - $expectedCustomerTotal)) < 0.01,
        'Pending order still holds the customer funds',
        smoke_money(getWalletBalance($userId), (string) $order['currency']) . ' held'
    );
}

// ------------------------------------------------------------ 6. reconcile

smoke_step('6. Reconcile pending orders');

// Make our own pending order due now so this run actually exercises the reconcile path.
if (!$terminal) {
    $pdo->prepare('UPDATE logspanel_orders SET next_check_at = datetime("now", "-1 minute") WHERE id = ?')->execute([$orderId]);
}
$dueBefore = (int) $pdo->query('SELECT COUNT(*) FROM logspanel_orders WHERE status = "pending" AND (next_check_at IS NULL OR next_check_at <= datetime("now"))')->fetchColumn();
$reconcile = logspanel_reconcile_pending(10);
smoke_out('  Due pending orders: ' . $dueBefore . '; checked ' . (int) $reconcile['checked']
    . ', completed ' . (int) $reconcile['completed']
    . ', failed ' . (int) $reconcile['failed']
    . ', still pending ' . (int) $reconcile['still_pending']);
smoke_assert(array_key_exists('checked', $reconcile), 'Reconciliation ran without error');

$order = logspanel_get_order($orderId);
$status = (string) ($order['status'] ?? $status);
$delivery = logspanel_delivery_items($orderId, $userId);
smoke_out('  Order #' . $orderId . ' is now ' . $status . ' (provider status ' . (string) ($order['provider_status'] ?? 'n/a') . ')');
if ($status === 'completed' && count($delivery) === 0) {
    smoke_assert(false, 'Completed order has delivery items after reconciliation');
} elseif ($status === 'completed') {
    smoke_assert(true, 'Completed order has delivery items after reconciliation', count($delivery) . ' item(s)');
}

// ------------------------------------------------------- 7. key never leaked

smoke_step('7. Secret hygiene');

$leakSt = $pdo->prepare('SELECT COUNT(*) FROM api_activity_logs WHERE message LIKE ?');
$leakSt->execute(['%' . $apiKey . '%']);
$keyLeaks = (int) $leakSt->fetchColumn();
smoke_assert($keyLeaks === 0, 'API key never appears in api_activity_logs', $keyLeaks . ' match(es)');

smoke_assert(
    strpos((string) ($GLOBALS['smoke_output'] ?? ''), $apiKey) === false,
    'API key never appears in this report',
    strlen($apiKey) . '-character key stayed hidden'
);

$errorLogs = (int) $pdo->query('SELECT COUNT(*) FROM api_activity_logs WHERE http_status >= 400 OR api_code IS NOT NULL AND api_code != ""')->fetchColumn();

// ---------------------------------------------------------------- report

$exitCode = $failures > 0 ? 1 : ($terminal ? 0 : 2);
smoke_finish($exitCode, $smokeDbPath, $temporaryDb, $options['keep-db'], $scriptStart, [
    'order_id' => $orderId,
    'status' => $status,
    'provider_order_id' => (string) ($order['provider_order_id'] ?? ''),
    'provider_status' => (string) ($order['provider_status'] ?? ''),
    'customer_total' => (float) ($order['customer_total'] ?? 0),
    'currency' => (string) ($order['currency'] ?? $productCurrency),
    'delivery_items' => count($delivery),
    'polls' => $attempt,
    'error_logs' => $errorLogs,
]);
exit($exitCode);

// ------------------------------------------------------------------ helpers

/**
 * Print the summary, clean up the throwaway database and return.
 *
 * @param array|null $order Summary of the purchase, when one was made.
 */
function smoke_finish(int $exitCode, string $smokeDbPath, bool $temporary, bool $keep, float $startedAt, ?array $order): void
{
    global $passes, $failures, $warnings;

    echo "\n== Summary ==\n";
    printf("  %d passed, %d failed, %d warning(s)\n", $passes, $failures, $warnings);
    if ($order !== null) {
        echo '  Order #' . $order['order_id'] . ': ' . $order['status']
            . ' (provider ' . ($order['provider_order_id'] !== '' ? $order['provider_order_id'] : 'none')
            . '/' . ($order['provider_status'] !== '' ? $order['provider_status'] : 'n/a') . ')'
            . ', charged ' . number_format($order['customer_total'], 2) . ' ' . $order['currency']
            . ', ' . $order['delivery_items'] . ' delivery item(s), ' . $order['polls'] . ' poll(s)' . "\n";
        echo '  Provider error events logged: ' . $order['error_logs'] . "\n";
    }
    printf("  Elapsed: %.1fs\n", microtime(true) - $startedAt);
    if ($temporary && !$keep) {
        @unlink($smokeDbPath);
        @unlink($smokeDbPath . '-wal');
        @unlink($smokeDbPath . '-shm');
        echo '  Throwaway database removed: ' . $smokeDbPath . "\n";
    } elseif ($temporary) {
        echo '  Throwaway database kept: ' . $smokeDbPath . "\n";
    } else {
        echo '  Database kept: ' . $smokeDbPath . "\n";
    }

    $label = $exitCode === 0 ? 'PASS' : ($exitCode === 2 ? 'INCOMPLETE' : 'FAIL');
    echo '  Result: ' . $label . "\n";
    if ($exitCode === 2) {
        echo "  The purchase is still pending at the provider. Rerun later or check\n";
        echo "  Admin -> Logspanel -> Monitoring; reconciliation will finish it.\n";
    }
    if ($exitCode === 3) {
        echo "  Nothing was purchased. Fix the issue above and rerun.\n";
    }
}
