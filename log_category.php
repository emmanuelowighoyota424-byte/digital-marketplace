<?php
require_once __DIR__ . '/init_db.php';
require_once __DIR__ . '/auth_helpers.php';
require_once __DIR__ . '/security_helpers.php';
require_once __DIR__ . '/logspanel_helpers.php';

$currentUser = function_exists('getCurrentUser') ? getCurrentUser() : null;
$businessName = (function_exists('getSetting') && getSetting('business_name')) ? getSetting('business_name') : (defined('BUSINESS_NAME') ? BUSINESS_NAME : (defined('SITE_TITLE') ? SITE_TITLE : 'Store'));
$dbPath = defined('DB_PATH') ? DB_PATH : '';

$categoryId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($categoryId === 0) {
    http_response_code(404);
}

$flash = isset($_SESSION['logspanel_flash']) ? $_SESSION['logspanel_flash'] : null;
unset($_SESSION['logspanel_flash']);

$requestToken = app_request_token();
$_SESSION['logspanel_request_tokens'][$requestToken] = time();

// Pull fresh category details from the provider when configured.
$category = null;
if ($categoryId !== 0 && logspanel_is_configured()) {
    try {
        $fresh = logspanel_client()->getCategory($categoryId);
        $category = $fresh;
    } catch (LogspanelApiException $e) {
        // Fall back to cached row if present.
    }
}

// Cached fallback
if ($category === null && $categoryId !== 0) {
    $pdo = getDb();
    if ($pdo) {
        $st = $pdo->prepare('SELECT * FROM logspanel_categories WHERE id = ?');
        $st->execute([$categoryId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $category = $row;
        }
    }
}

$available = isset($category['available_quantity']) ? (int) $category['available_quantity'] : 0;
$unitPrice = 0.0;
if (is_array($category)) {
    if (isset($category['selling_price']) && (float) $category['selling_price'] > 0) {
        $unitPrice = (float) $category['selling_price'];
    } elseif (isset($category['price'])) {
        $unitPrice = (float) $category['price'];
    }
}
$customerUnit = logspanel_customer_price($unitPrice);
$name = is_array($category) && isset($category['name']) ? (string) $category['name'] : ('Logs #' . $categoryId);

$pageTitle = $name . ' - Logs Category';
$layout = 'wide';
require __DIR__ . '/includes/head.php';
require __DIR__ . '/includes/header.php';
?>
    <p class="breadcrumb"><a href="logs.php">Logs Marketplace</a> → Category</p>
    <h1 class="page-title"><?php echo e($name); ?></h1>

    <?php if ($flash): ?>
        <div class="alert <?php echo ($flash['type'] ?? 'error') === 'success' ? 'alert-success' : 'alert-error'; ?>">
            <p><?php echo e($flash['message']); ?></p>
        </div>
    <?php endif; ?>

    <?php if (!is_array($category)): ?>
        <div class="card">
            <p class="text-muted mb-0">This category is no longer available.</p>
            <p class="mt-2"><a href="logs.php" class="btn btn-primary">Back to marketplace</a></p>
        </div>
    <?php else: ?>
        <div class="card">
            <?php if (!empty($category['description'])): ?>
                <p class="lp-product-description"><?php echo nl2br(e((string) $category['description'])); ?></p>
            <?php endif; ?>
            <table class="order-details-table">
                <tr><th>Price (NGN)</th><td class="lp-price-big">₦<?php echo number_format($customerUnit, 2); ?></td></tr>
                <tr><th>Availability</th><td>
                    <?php if ($available > 0): ?>
                        <span class="status-badge status-ok"><?php echo $available; ?> in stock</span>
                    <?php else: ?>
                        <span class="status-badge status-reported">Out of stock</span>
                    <?php endif; ?>
                </td></tr>
            </table>

            <?php if ($available > 0): ?>
                <?php if ($currentUser): ?>
                    <form method="post" action="log_checkout.php" class="lp-checkout-form mt-3">
                        <?php echo app_csrf_field(); ?>
                        <input type="hidden" name="category_id" value="<?php echo (int) $categoryId; ?>">
                        <input type="hidden" name="request_token" value="<?php echo e($requestToken); ?>">
                        <div class="form-group">
                            <label for="qty">Quantity</label>
                            <input type="number" id="qty" name="quantity" value="1" min="1" max="100" required>
                        </div>
                        <button type="submit" class="btn btn-primary">Purchase now</button>
                        <p class="text-muted small mt-2">Your wallet will be charged the total shown. Each purchase is unique and cannot be duplicated.</p>
                    </form>
                <?php else: ?>
                    <p class="mt-3"><a href="login.php?redirect=<?php echo urlencode('log_category.php?id=' . $categoryId); ?>" class="btn btn-primary">Login to purchase</a></p>
                <?php endif; ?>
            <?php else: ?>
                <p class="text-muted mt-3 mb-0">This category is currently out of stock.</p>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <p class="auth-links mt-3">
        <a href="logs.php">← Back to marketplace</a><span>|</span><a href="my_orders.php">My Orders</a><span>|</span><a href="wallet.php">Wallet</a>
    </p>
<?php require __DIR__ . '/includes/footer.php'; ?>
