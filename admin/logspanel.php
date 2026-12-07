<?php
require_once __DIR__ . '/../admin_helpers.php';
require_once __DIR__ . '/../security_helpers.php';
require_once __DIR__ . '/../logspanel_helpers.php';
requireAdmin();

$isAdmin = isAdminRole();
$message = '';
$messageType = '';
$tab = isset($_GET['tab']) ? (string) $_GET['tab'] : 'api';
if (!in_array($tab, ['api', 'catalog', 'transactions', 'monitoring'], true)) {
    $tab = 'api';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    app_require_csrf();
    $section = (string) ($_POST['section'] ?? '');
    if (isset($_POST['tab']) && in_array($_POST['tab'], ['api', 'catalog', 'transactions', 'monitoring'], true)) {
        $tab = (string) $_POST['tab'];
    }
    if (!$isAdmin) {
        $message = 'Only full administrators can change Logspanel settings.';
        $messageType = 'error';
    } elseif ($section === 'save_key') {
        $newKey = trim((string) ($_POST['logspanel_api_key'] ?? ''));
        $clear = isset($_POST['clear_key']) && $_POST['clear_key'] === '1';
        if ($clear) {
            setSetting('logspanel_api_key', '');
            $message = 'Logspanel API key cleared.';
            $messageType = 'success';
        } elseif ($newKey !== '') {
            if (strlen($newKey) < 10) {
                $message = 'That key looks too short.';
                $messageType = 'error';
            } else {
                setSetting('logspanel_api_key', $newKey);
                $message = 'Logspanel API key saved (server-side only).';
                $messageType = 'success';
            }
        } else {
            $message = 'Enter a key or tick "Clear key".';
            $messageType = 'error';
        }
    } elseif ($section === 'test') {
        $result = logspanel_client()->testConnection();
        if ($result['ok']) {
            setSetting('logspanel_wallet_balance', number_format((float) $result['balance'], 2));
            $message = 'Connection successful. Wallet balance: ' . number_format((float) $result['balance'], 2) . ' ' . ($result['currency'] ?? 'NGN') . '.';
            $messageType = 'success';
        } else {
            $message = 'Connection failed: ' . ($result['error'] ?: 'unknown error') . ' (' . ($result['code'] ?: 'HTTP ' . $result['status']) . ').';
            $messageType = 'error';
        }
    } elseif ($section === 'sync') {
        try {
            $stats = logspanel_sync_catalog('admin');
            $message = 'Sync complete: ' . (int) $stats['parent_categories'] . ' parent categories, '
                . (int) $stats['categories'] . ' categories, ' . (int) $stats['products'] . ' products across '
                . (int) $stats['pages'] . ' page(s).';
            $messageType = 'success';
        } catch (Exception $e) {
            $message = 'Sync failed: ' . $e->getMessage();
            $messageType = 'error';
        }
    } elseif ($section === 'reconcile') {
        $res = logspanel_reconcile_pending(25);
        $message = 'Reconciled ' . (int) $res['checked'] . ' order(s): '
            . (int) $res['completed'] . ' completed, ' . (int) $res['failed'] . ' failed, '
            . (int) $res['still_pending'] . ' still pending.';
        $messageType = 'success';
    } elseif ($section === 'price_override') {
        $ref = trim((string) ($_POST['product_ref'] ?? ''));
        $priceRaw = trim((string) ($_POST['price_override'] ?? ''));
        $pdo = getDb();
        if ($ref !== '' && $pdo) {
            if ($priceRaw === '') {
                $pdo->prepare('UPDATE logspanel_products SET price_override = NULL WHERE product_ref = ?')->execute([$ref]);
                $message = 'Price override cleared for ' . $ref . '.';
            } else {
                $price = (float) $priceRaw;
                if ($price < 0) {
                    $message = 'Price override cannot be negative.';
                    $messageType = 'error';
                } else {
                    $pdo->prepare('UPDATE logspanel_products SET price_override = ? WHERE product_ref = ?')->execute([$price, $ref]);
                    $message = 'Price override saved for ' . $ref . '.';
                    $messageType = 'success';
                }
            }
        }
        if ($messageType === '') {
            $messageType = 'success';
        }
    } elseif ($section === 'refresh_order') {
        $orderId = (int) ($_POST['order_id'] ?? 0);
        if ($orderId > 0) {
            logspanel_poll_order($orderId, true);
            $message = 'Order #' . $orderId . ' refreshed.';
            $messageType = 'success';
        }
    } elseif ($section === 'retry_order') {
        $orderId = (int) ($_POST['order_id'] ?? 0);
        $result = logspanel_admin_retry_order($orderId, adminActorLabel());
        $message = $result['message'];
        $messageType = $result['ok'] ? 'success' : 'error';
    } elseif ($section === 'resolve_order') {
        $orderId = (int) ($_POST['order_id'] ?? 0);
        $result = logspanel_admin_resolve_order(
            $orderId,
            (string) ($_POST['admin_note'] ?? ''),
            (string) ($_POST['delivery'] ?? ''),
            adminActorLabel()
        );
        $message = $result['message'];
        $messageType = $result['ok'] ? 'success' : 'error';
    } elseif ($section === 'refund_order') {
        $orderId = (int) ($_POST['order_id'] ?? 0);
        $result = logspanel_admin_refund_order($orderId, (string) ($_POST['admin_note'] ?? ''), adminActorLabel());
        $message = $result['message'];
        $messageType = $result['ok'] ? 'success' : 'error';
    }
}

/** Who to record against manual order actions in the reconciliation queue. */
function adminActorLabel(): string
{
    $email = isset($_SESSION['admin_email']) ? trim((string) $_SESSION['admin_email']) : '';
    if ($email !== '') {
        return $email;
    }
    return isAdminRole() ? 'admin' : 'reseller';
}

$counts = logspanel_catalog_counts();
$lastSync = logspanel_catalog_last_sync();
$stats = logspanel_admin_stats();
$apiErrors = logspanel_count_api_errors(24);
$maskedKey = logspanel_mask_key(logspanel_api_key());
$base = logspanel_api_base_url();
$storedBalance = function_exists('getSetting') ? getSetting('logspanel_wallet_balance') : null;

$adminPageTitle = 'Logspanel';
$currentAdminPage = 'logspanel';
require __DIR__ . '/includes/head.php';
require __DIR__ . '/includes/header.php';
?>
    <?php if ($message): ?>
        <div class="alert <?php echo $messageType === 'error' ? 'alert-error' : 'alert-success'; ?>"><p><?php echo e($message); ?></p></div>
    <?php endif; ?>

    <div class="admin-card" style="padding:12px 16px;">
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <a href="logspanel.php?tab=api" class="btn <?php echo $tab === 'api' ? 'btn-primary' : 'btn-secondary'; ?>">API &amp; Wallet</a>
            <a href="logspanel.php?tab=catalog" class="btn <?php echo $tab === 'catalog' ? 'btn-primary' : 'btn-secondary'; ?>">Catalog</a>
            <a href="logspanel.php?tab=transactions" class="btn <?php echo $tab === 'transactions' ? 'btn-primary' : 'btn-secondary'; ?>">Transactions</a>
            <a href="logspanel.php?tab=monitoring" class="btn <?php echo $tab === 'monitoring' ? 'btn-primary' : 'btn-secondary'; ?>">Monitoring</a>
        </div>
    </div>

    <?php if ($tab === 'api'): ?>
        <div class="admin-card">
            <h2 style="margin-top:0;">API configuration</h2>
            <p class="text-muted">The key is stored server-side and never displayed in full. Environment variable <code>LOGSPANEL_API_KEY</code> takes precedence.</p>
            <form method="post" class="admin-form">
                <?php echo app_csrf_field(); ?>
                <input type="hidden" name="section" value="save_key">
                <div class="form-group">
                    <label>Configured</label>
                    <p><?php echo logspanel_is_configured() ? 'Yes (' . e($maskedKey) . ')' : 'No'; ?></p>
                </div>
                <div class="form-group">
                    <label for="logspanel_api_key">New API key</label>
                    <input type="password" id="logspanel_api_key" name="logspanel_api_key" autocomplete="new-password" placeholder="Paste new key (leave blank to keep current)">
                </div>
                <div class="form-group">
                    <label><input type="checkbox" name="clear_key" value="1"> Clear saved key</label>
                </div>
                <button type="submit" class="btn btn-primary">Save key</button>
            </form>
            <form method="post" class="admin-form" style="margin-top:12px;">
                <?php echo app_csrf_field(); ?>
                <input type="hidden" name="section" value="test">
                <button type="submit" class="btn btn-secondary">Test connection</button>
            </form>
            <p class="help mt-2">Base URL: <code><?php echo e($base); ?></code> (override via <code>LOGSPANEL_API_BASE_URL</code>).</p>
            <p class="help">Last recorded wallet balance: <?php echo $storedBalance !== null ? '₦' . e($storedBalance) : '—'; ?></p>
        </div>
    <?php elseif ($tab === 'catalog'): ?>
        <div class="admin-card">
            <h2 style="margin-top:0;">Catalog synchronization</h2>
            <p class="text-muted">Last sync: <?php echo $lastSync ? e($lastSync['finished_at'] ?? $lastSync['started_at']) : 'never'; ?>
                <?php if ($lastSync): ?> (status: <?php echo e($lastSync['status']); ?>)<?php endif; ?>
            </p>
            <p>Counts: <?php echo (int) $counts['products']; ?> products (<?php echo (int) $counts['available_products']; ?> available), <?php echo (int) $counts['categories']; ?> categories, <?php echo (int) $counts['parents']; ?> parent categories.</p>
            <form method="post" class="admin-form" style="display:inline;">
                <?php echo app_csrf_field(); ?>
                <input type="hidden" name="section" value="sync">
                <button type="submit" class="btn btn-primary">Sync now</button>
            </form>
            <form method="post" class="admin-form" style="display:inline;">
                <?php echo app_csrf_field(); ?>
                <input type="hidden" name="section" value="reconcile">
                <button type="submit" class="btn btn-secondary">Reconcile pending orders</button>
            </form>
        </div>

        <div class="admin-card">
            <h2 style="margin-top:0;">Pricing overrides</h2>
            <p class="text-muted">Override the customer-facing unit price for a product. Leave blank to use markup + extra amount on top of the provider price.</p>
            <form method="post" class="admin-form">
                <?php echo app_csrf_field(); ?>
                <input type="hidden" name="section" value="price_override">
                <div class="form-group">
                    <label for="product_ref">Product ref</label>
                    <input type="text" id="product_ref" name="product_ref" required>
                </div>
                <div class="form-group">
                    <label for="price_override">Override price (NGN, blank to clear)</label>
                    <input type="number" id="price_override" name="price_override" step="0.01" min="0">
                </div>
                <button type="submit" class="btn btn-primary">Save override</button>
            </form>
        </div>

        <div class="admin-card">
            <h2 style="margin-top:0;">Products (<?php echo (int) $counts['products']; ?>)</h2>
            <div class="admin-table-wrap">
                <table class="admin-table">
                    <thead><tr><th>Ref</th><th>Name</th><th>Provider price</th><th>Customer price</th><th>Override</th><th>Stock</th><th>Available</th></tr></thead>
                    <tbody>
                        <?php
                        $pdo = getDb();
                        $products = [];
                        if ($pdo) {
                            $st = $pdo->query('SELECT * FROM logspanel_products ORDER BY name ASC LIMIT 300');
                            $products = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
                        }
                        foreach ($products as $p):
                        ?>
                        <tr>
                            <td class="small"><code><?php echo e(substr((string) $p['product_ref'], 0, 12)); ?>…</code></td>
                            <td><?php echo e($p['name']); ?></td>
                            <td>₦<?php echo number_format((float) $p['selling_price'], 2); ?></td>
                            <td>₦<?php echo number_format(logspanel_effective_price($p), 2); ?></td>
                            <td><?php echo $p['price_override'] !== null ? '₦' . number_format((float) $p['price_override'], 2) : '—'; ?></td>
                            <td><?php echo (int) $p['available_quantity']; ?></td>
                            <td><?php echo (int) $p['is_available'] === 1 ? 'Yes' : 'No'; ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php elseif ($tab === 'transactions'): ?>
        <?php $pendingOrders = logspanel_pending_orders(50); ?>
        <div class="admin-card">
            <h2 style="margin-top:0;">Pending orders (<?php echo count($pendingOrders); ?>)</h2>
            <p class="admin-card-desc">
                Orders still waiting on the provider, including any that reached the 3-replay cap and need review.
                <strong>Retry poll</strong> re-polls now and replays only the stored idempotency key, so it can never create a second purchase.
                <strong>Mark resolved</strong> closes an order you confirmed with the provider by hand (no API call, no money moves).
                <strong>Refund</strong> returns the customer's charge to their wallet. Every action is recorded in the reconciliation queue below.
            </p>
            <?php if (empty($pendingOrders)): ?>
                <p class="text-muted">Nothing is pending right now.</p>
            <?php else: ?>
            <div class="admin-table-wrap">
                <table class="admin-table">
                    <thead><tr><th>ID</th><th>Customer</th><th>Product</th><th>Provider order</th><th>Last error</th><th>Replays</th><th>Actions</th></tr></thead>
                    <tbody>
                        <?php foreach ($pendingOrders as $o): ?>
                        <tr>
                            <td><?php echo (int) $o['id']; ?></td>
                            <td class="small"><?php echo e($o['user_email'] ?: ('#' . $o['user_id'])); ?></td>
                            <td class="small"><?php echo e($o['product_name']); ?> &times;<?php echo (int) $o['quantity']; ?></td>
                            <td class="small"><?php echo e($o['provider_order_id'] ?? '—'); ?></td>
                            <td class="small">
                                <?php if (!empty($o['error_code'])): ?>
                                    <code><?php echo e($o['error_code']); ?></code>
                                    <?php if (!empty($o['error_message'])): ?><br><span class="text-muted"><?php echo e($o['error_message']); ?></span><?php endif; ?>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                            <td><?php echo (int) $o['replay_count']; ?></td>
                            <td style="min-width:220px;">
                                <form method="post" style="display:inline;" onsubmit="return confirm('Re-poll order #<?php echo (int) $o['id']; ?> now? This only replays the stored idempotency key.');">
                                    <?php echo app_csrf_field(); ?>
                                    <input type="hidden" name="section" value="retry_order">
                                    <input type="hidden" name="tab" value="transactions">
                                    <input type="hidden" name="order_id" value="<?php echo (int) $o['id']; ?>">
                                    <button type="submit" class="btn btn-secondary btn-sm">Retry poll</button>
                                </form>
                                <details style="margin-top:6px;">
                                    <summary class="small">Mark resolved&hellip;</summary>
                                    <form method="post" style="margin-top:6px;" onsubmit="return confirm('Mark order #<?php echo (int) $o['id']; ?> completed by hand? No provider call is made and no money moves.');">
                                        <?php echo app_csrf_field(); ?>
                                        <input type="hidden" name="section" value="resolve_order">
                                        <input type="hidden" name="tab" value="transactions">
                                        <input type="hidden" name="order_id" value="<?php echo (int) $o['id']; ?>">
                                        <div class="form-group">
                                            <input type="text" name="admin_note" class="form-control" maxlength="500" placeholder="Why (optional)">
                                        </div>
                                        <div class="form-group">
                                            <textarea name="delivery" class="form-control" rows="2" maxlength="2000" placeholder="Delivery details / serials for the customer (optional)"></textarea>
                                        </div>
                                        <button type="submit" class="btn btn-primary btn-sm">Mark resolved</button>
                                    </form>
                                </details>
                                <details style="margin-top:6px;">
                                    <summary class="small">Refund&hellip;</summary>
                                    <form method="post" style="margin-top:6px;" onsubmit="return confirm('Refund the customer charge of <?php echo number_format((float) $o['customer_total'], 2); ?> to their wallet?');">
                                        <?php echo app_csrf_field(); ?>
                                        <input type="hidden" name="section" value="refund_order">
                                        <input type="hidden" name="tab" value="transactions">
                                        <input type="hidden" name="order_id" value="<?php echo (int) $o['id']; ?>">
                                        <div class="form-group">
                                            <input type="text" name="admin_note" class="form-control" maxlength="500" placeholder="Reason (optional)">
                                        </div>
                                        <button type="submit" class="btn btn-outline-danger btn-sm">Refund</button>
                                    </form>
                                </details>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <div class="admin-card">
            <h2 style="margin-top:0;">Logspanel orders</h2>
            <p class="admin-card-desc">
                Orders: <?php echo (int) $stats['orders']; ?> · Pending <?php echo (int) $stats['pending']; ?> · Completed <?php echo (int) $stats['completed']; ?> ·
                Failed <?php echo (int) $stats['failed']; ?> · Rejected <?php echo (int) $stats['rejected']; ?> ·
                Revenue ₦<?php echo number_format($stats['revenue'], 2); ?> · Profit ₦<?php echo number_format($stats['profit'], 2); ?> · Refunded ₦<?php echo number_format($stats['refunded'], 2); ?>
            </p>
            <div class="admin-table-wrap">
                <table class="admin-table">
                    <thead><tr><th>ID</th><th>Date</th><th>Customer</th><th>Product</th><th>Qty</th><th>Provider cost</th><th>Selling</th><th>Profit</th><th>Status</th><th>Provider order</th><th></th></tr></thead>
                    <tbody>
                        <?php foreach (logspanel_admin_orders(300) as $o): ?>
                        <tr>
                            <td><?php echo (int) $o['id']; ?></td>
                            <td><?php echo e($o['created_at']); ?></td>
                            <td><?php echo e($o['user_email'] ?: ('#' . $o['user_id'])); ?></td>
                            <td><?php echo e($o['product_name']); ?></td>
                            <td><?php echo (int) $o['quantity']; ?></td>
                            <td>₦<?php echo number_format((float) $o['provider_cost'], 2); ?></td>
                            <td>₦<?php echo number_format((float) $o['customer_total'], 2); ?></td>
                            <td>₦<?php echo number_format((float) $o['profit'], 2); ?></td>
                            <td><?php echo e($o['status']); ?></td>
                            <td class="small"><?php echo e($o['provider_order_id'] ?? '—'); ?></td>
                            <td>
                                <form method="post" style="display:inline;">
                                    <?php echo app_csrf_field(); ?>
                                    <input type="hidden" name="section" value="refresh_order">
                                    <input type="hidden" name="order_id" value="<?php echo (int) $o['id']; ?>">
                                    <button type="submit" class="btn btn-secondary btn-sm">Refresh</button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php else: ?>
        <div class="admin-card">
            <h2 style="margin-top:0;">System monitoring</h2>
            <p>API errors (24h): <?php echo (int) $apiErrors['errors']; ?> · Rate-limited: <?php echo (int) $apiErrors['rate_limited']; ?> · Failed sync runs: <?php echo (int) $apiErrors['failed_requests']; ?></p>
            <p>Pending orders: <?php echo (int) $stats['pending']; ?></p>
        </div>

        <div class="admin-card">
            <h2 style="margin-top:0;">Recent API activity (failures)</h2>
            <div class="admin-table-wrap">
                <table class="admin-table">
                    <thead><tr><th>When</th><th>Action</th><th>Method</th><th>Status</th><th>Code</th><th>Message</th></tr></thead>
                    <tbody>
                        <?php foreach (logspanel_recent_api_logs(40, 1) as $log): ?>
                        <tr>
                            <td><?php echo e($log['created_at']); ?></td>
                            <td><?php echo e($log['action']); ?></td>
                            <td><?php echo e($log['method']); ?></td>
                            <td><?php echo (int) $log['http_status']; ?></td>
                            <td><?php echo e($log['api_code']); ?></td>
                            <td class="small"><?php echo e($log['message']); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="admin-card">
            <h2 style="margin-top:0;">Reconciliation queue</h2>
            <div class="admin-table-wrap">
                <table class="admin-table">
                    <thead><tr><th>When</th><th>Order</th><th>Action</th><th>Status</th><th>Note</th></tr></thead>
                    <tbody>
                        <?php foreach (logspanel_reconciliation_queue(40) as $r): ?>
                        <tr>
                            <td><?php echo e($r['created_at']); ?></td>
                            <td><?php echo $r['order_id'] !== null ? (int) $r['order_id'] : '—'; ?></td>
                            <td><?php echo e($r['action']); ?></td>
                            <td><?php echo e($r['status']); ?></td>
                            <td class="small"><?php echo e($r['note']); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
