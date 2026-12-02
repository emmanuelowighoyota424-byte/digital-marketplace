<?php
require_once __DIR__ . '/init_db.php';
require_once __DIR__ . '/auth_helpers.php';
require_once __DIR__ . '/security_helpers.php';
require_once __DIR__ . '/logspanel_helpers.php';

requireLogin();
$user = getCurrentUser();
$userId = (int) $user['id'];
$businessName = (function_exists('getSetting') && getSetting('business_name')) ? getSetting('business_name') : (defined('BUSINESS_NAME') ? BUSINESS_NAME : (defined('SITE_TITLE') ? SITE_TITLE : 'Store'));
$dbPath = defined('DB_PATH') ? DB_PATH : '';

$orderId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($orderId < 1) {
    header('Location: my_orders.php');
    exit;
}
$order = logspanel_get_order_for_user($orderId, $userId);
if (!$order) {
    header('Location: my_orders.php');
    exit;
}

// Best-effort, throttled reconciliation when viewing a pending order.
if ($order['status'] === 'pending') {
    logspanel_poll_order($orderId);
    $order = logspanel_get_order_for_user($orderId, $userId);
}

$items = logspanel_delivery_items($orderId, $userId);
if (empty($items) && !empty($order['items_json'])) {
    $decoded = json_decode($order['items_json'], true);
    if (is_array($decoded)) {
        foreach ($decoded as $item) {
            if (is_array($item)) {
                $items[] = [
                    'serial' => $item['serial'] ?? null,
                    'details' => $item['details'] ?? null,
                    'video' => $item['video'] ?? null,
                ];
            }
        }
    }
}

$flash = isset($_SESSION['logspanel_flash']) ? $_SESSION['logspanel_flash'] : null;
unset($_SESSION['logspanel_flash']);

$terminal = in_array($order['status'], ['completed', 'rejected', 'failed'], true);

$pageTitle = 'Order #' . $orderId . ' - ' . htmlspecialchars($businessName);
$layout = 'wide';
require __DIR__ . '/includes/head.php';
require __DIR__ . '/includes/header.php';
?>
    <p class="breadcrumb"><a href="my_orders.php">My Orders</a> → Order #<?php echo (int) $order['id']; ?></p>
    <h1 class="page-title">Order #<?php echo (int) $order['id']; ?></h1>

    <?php if ($flash): ?>
        <div class="alert <?php echo ($flash['type'] ?? 'error') === 'success' ? 'alert-success' : (($flash['type'] ?? '') === 'info' ? 'alert-info' : 'alert-error'); ?>">
            <p><?php echo e($flash['message']); ?></p>
        </div>
    <?php endif; ?>

    <div class="card order-details-card">
        <table class="order-details-table">
            <tr><th>Product</th><td><?php echo e($order['product_name']); ?></td></tr>
            <tr><th>Date</th><td><?php echo e(date('M j, Y g:i A', strtotime($order['created_at']))); ?></td></tr>
            <tr><th>Quantity</th><td><?php echo (int) $order['quantity']; ?></td></tr>
            <tr><th>Total charged</th><td>₦<?php echo number_format((float) $order['customer_total'], 2); ?></td></tr>
            <tr><th>Status</th><td>
                <?php if ($order['status'] === 'completed'): ?>
                    <span class="status-badge status-ok" id="order-status-badge">Completed</span>
                <?php elseif ($order['status'] === 'pending'): ?>
                    <span class="status-badge status-pending" id="order-status-badge">Pending</span>
                <?php elseif ($order['status'] === 'rejected'): ?>
                    <span class="status-badge status-reported" id="order-status-badge">Rejected</span>
                <?php else: ?>
                    <span class="status-badge status-reported" id="order-status-badge">Failed</span>
                <?php endif; ?>
                <span id="order-status-message" class="text-muted small"></span>
            </td></tr>
            <?php if ($order['status'] === 'rejected' || $order['status'] === 'failed'): ?>
                <tr><th>Reason</th><td class="text-muted"><?php echo e($order['error_message'] ?: 'No details available.'); ?></td></tr>
            <?php endif; ?>
            <?php if (!empty($order['refunded_at'])): ?>
                <tr><th>Refunded</th><td>₦<?php echo number_format((float) $order['refund_amount'], 2); ?> on <?php echo e($order['refunded_at']); ?></td></tr>
            <?php endif; ?>
        </table>
    </div>

    <div class="card order-details-card mt-3">
        <h2 class="order-details-section-title">Delivered items</h2>
        <?php if ($order['status'] !== 'completed'): ?>
            <p class="text-muted mb-0" id="delivery-placeholder">
                <?php echo $order['status'] === 'pending' ? 'Waiting for delivery confirmation from the provider...' : 'No delivery available for this order.'; ?>
            </p>
        <?php elseif (empty($items)): ?>
            <p class="text-muted mb-0">No structured items were returned. If this is unexpected, please contact support.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-striped align-middle order-details-copy-table">
                    <thead class="table-light">
                        <tr>
                            <th>Serial</th>
                            <th>Details</th>
                            <th>Video</th>
                            <th class="text-center">Copy</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $idx => $item): ?>
                            <tr>
                                <td><?php echo e($item['serial'] ?? '—'); ?></td>
                                <td>
                                    <input type="text" readonly class="form-control border-0 bg-light small copy-input"
                                           value="<?php echo e($item['details'] ?? ''); ?>"
                                           id="copyInput<?php echo (int) $orderId . '_' . (int) $idx; ?>">
                                </td>
                                <td>
                                    <?php if (!empty($item['video'])): ?>
                                        <a href="<?php echo e($item['video']); ?>" target="_blank" rel="noopener noreferrer">Open</a>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <button type="button" class="btn btn-outline-secondary btn-sm rounded-circle copy-btn"
                                            data-target="copyInput<?php echo (int) $orderId . '_' . (int) $idx; ?>" aria-label="Copy to clipboard">
                                        <i class="fa fa-copy copy-icon-visible"></i>
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <div id="delivery-refresh" data-order-id="<?php echo (int) $orderId; ?>" data-terminal="<?php echo $terminal ? '1' : '0'; ?>"></div>
    </div>

    <p class="auth-links mt-3">
        <a href="my_orders.php">← Back to My Orders</a><span>|</span><a href="logs.php">Marketplace</a><span>|</span><a href="wallet.php">Wallet</a>
    </p>

<script>
(function() {
    var box = document.getElementById('delivery-refresh');
    if (!box) return;
    var orderId = box.getAttribute('data-order-id');
    var terminal = box.getAttribute('data-terminal') === '1';
    if (terminal) return;

    var attempts = 0;
    var maxAttempts = 36; // ~6 minutes at 10s
    function poll() {
        if (attempts++ >= maxAttempts) return;
        fetch('log_order_status.php?id=' + encodeURIComponent(orderId), { credentials: 'same-origin', cache: 'no-store' })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                var badge = document.getElementById('order-status-badge');
                var msg = document.getElementById('order-status-message');
                if (data.status === 'completed') {
                    if (msg) msg.textContent = ' Delivery confirmed. Refreshing...';
                    window.location.reload();
                } else if (data.status === 'rejected' || data.status === 'failed') {
                    if (msg) msg.textContent = ' ' + (data.message || 'Order finished.');
                    window.location.reload();
                } else {
                    if (msg) msg.textContent = ' Checking status...';
                    setTimeout(poll, 10000);
                }
            })
            .catch(function() {
                setTimeout(poll, 15000);
            });
    }
    setTimeout(poll, 10000);

    // Copy buttons
    document.querySelectorAll('.copy-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            var id = btn.getAttribute('data-target');
            var el = id ? document.getElementById(id) : null;
            if (el) {
                el.select(); el.setSelectionRange(0, 99999);
                try {
                    document.execCommand('copy');
                    btn.setAttribute('title', 'Copied!');
                    setTimeout(function(){ btn.setAttribute('title', 'Copy'); }, 2000);
                } catch (e) {
                    btn.setAttribute('title', 'Copy failed');
                    setTimeout(function(){ btn.removeAttribute('title'); }, 2000);
                }
            }
        });
    });
})();
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
