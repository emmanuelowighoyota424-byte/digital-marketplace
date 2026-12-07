<?php
/**
 * Logspanel pending-order reconciliation worker.
 *
 * Pending purchases are only reconciled when a page happens to load (the customer's order
 * status page or the admin panel), so a quiet store can leave confirmed provider orders
 * unrecorded and held funds un-refunded for hours. This CLI closes due orders on a schedule:
 *
 *   php bin/logspanel_reconcile.php
 *
 * Each run polls at most --limit due orders (default 25, maximum 50). It never creates a new
 * purchase unless the original outcome is unknown, in which case only the stored idempotency
 * key is replayed. It never refunds an order whose provider outcome is uncertain.
 *
 * Exit codes:
 *   0  every due order was checked and is terminal or still legitimately pending at the provider
 *   1  at least one order could not be confirmed (API/transport error, unusable provider status,
 *      provider has no record, or the order needs manual review)
 *   3  preflight problem: not run from the CLI, config.php missing, no database, or no API key
 *
 * The API key is never printed. See README.txt for cron and systemd examples.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "This script can only be run from the command line.\n";
    exit(3);
}

// Keep the CLI session quiet (security/auth helpers start one).
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');

$root = dirname(__DIR__);

// ------------------------------------------------------------------ arguments

$options = ['limit' => 25, 'db' => '', 'help' => false];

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
        if (in_array($name, ['limit', 'db'], true)) {
            fwrite(STDERR, "Option --{$name} needs a value: --{$name}=...\n");
            exit(3);
        }
        $options[$name] = true;
        continue;
    }
    $options[$name] = $value;
}

if ($options['help']) {
    echo "Logspanel reconciliation worker\n\n";
    echo "  php bin/logspanel_reconcile.php [--limit=25] [--db=PATH]\n\n";
    echo "Polls pending orders whose next_check_at is due and exits non-zero when an order\n";
    echo "could not be confirmed.\n\n";
    echo "  --limit=N   Maximum orders checked in this run (default 25, maximum 50)\n";
    echo "  --db=PATH   Use another SQLite database instead of DB_PATH from config.php\n";
    echo "  --help      Show this help\n\n";
    echo "Exit codes: 0 ok, 1 unconfirmed order(s), 3 configuration problem.\n";
    echo "The key is read from LOGSPANEL_API_KEY, config.php, or Admin -> Logspanel,\n";
    echo "and is never printed.\n";
    exit(0);
}

$limit = (int) $options['limit'];
if ($limit < 1 || $limit > 50) {
    fwrite(STDERR, "--limit must be between 1 and 50.\n");
    exit(3);
}

// ------------------------------------------------------------------ bootstrap

$configFile = $root . '/config.php';
if (!is_file($configFile)) {
    fwrite(STDERR, "config.php is missing. Copy config.sample.php to config.php and set DB_PATH first.\n");
    exit(3);
}
require_once $configFile;

require_once $root . '/logspanel_helpers.php';

$dbPath = defined('DB_PATH') ? (string) DB_PATH : '';
if ($options['db'] !== '') {
    $candidate = (string) $options['db'];
    if (strpos($candidate, '/') !== 0) {
        $candidate = $root . '/' . ltrim($candidate, './');
    }
    $dbPath = $candidate;
    $GLOBALS['dbPath'] = $dbPath; // getDb() reads the global set by auth_helpers.php.
}
if ($dbPath === '' || !is_file($dbPath)) {
    fwrite(STDERR, "Database not found: " . ($dbPath !== '' ? $dbPath : '(DB_PATH is not set)') . "\n");
    exit(3);
}

if (!logspanel_is_configured()) {
    fwrite(STDERR, "Logspanel API key is not configured (LOGSPANEL_API_KEY, config.php, or Admin -> Logspanel).\n");
    exit(3);
}

/** Strip anything token-shaped from output. */
function reconcile_safe(string $text): string
{
    $text = preg_replace('/Bearer\s+[A-Za-z0-9._\-]+/i', 'Bearer [redacted]', $text);
    return (string) $text;
}

function reconcile_out(string $text = ''): void
{
    echo reconcile_safe($text) . "\n";
}

// One run at a time: overlapping cron ticks must not double-poll (or double-replay) orders.
$lockPath = rtrim(sys_get_temp_dir(), '/') . '/logspanel-reconcile-' . substr(sha1((string) realpath($dbPath)), 0, 12) . '.lock';
$lock = @fopen($lockPath, 'c');
if ($lock === false) {
    reconcile_out('WARN  Could not open the run lock; continuing without one.');
} elseif (!flock($lock, LOCK_EX | LOCK_NB)) {
    reconcile_out('Another reconciliation run is still in progress; nothing to do.');
    exit(0);
}

$startedAt = microtime(true);

reconcile_out('Logspanel reconciliation — ' . date('Y-m-d H:i:s'));
reconcile_out('Database: ' . $dbPath);

try {
    $result = logspanel_reconcile_run($limit);
} catch (Throwable $e) {
    fwrite(STDERR, reconcile_safe('Reconciliation run failed: ' . $e->getMessage()) . "\n");
    $result = null;
}

if ($lock !== false) {
    flock($lock, LOCK_UN);
    fclose($lock);
}

if ($result === null) {
    exit(1);
}

$duration = round(microtime(true) - $startedAt, 1);
reconcile_out('Due orders: ' . $result['due'] . ' (limit ' . $limit . ')');
reconcile_out(sprintf(
    'Checked: %d  completed: %d  refunded/failed: %d  still pending: %d',
    $result['checked'],
    $result['completed'],
    $result['failed'],
    $result['still_pending']
));

$errors = $result['errors'];
if (empty($errors)) {
    reconcile_out('No unconfirmed orders.');
    reconcile_out('Finished in ' . $duration . 's — OK.');
    exit(0);
}

reconcile_out('Unconfirmed orders: ' . count($errors));
$shown = 0;
foreach ($errors as $error) {
    if ($shown >= 10) {
        reconcile_out('  … and ' . (count($errors) - $shown) . ' more (see Admin -> Logspanel -> Monitoring).');
        break;
    }
    $shown++;
    $line = '  order #' . $error['order_id'] . ': ' . $error['code'];
    if ($error['message'] !== '') {
        $line .= ' — ' . $error['message'];
    }
    reconcile_out($line);
}
reconcile_out('Finished in ' . $duration . 's — FAILED (an order could not be confirmed).');
exit(1);
