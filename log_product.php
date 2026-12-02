<?php
require_once __DIR__ . '/init_db.php';
require_once __DIR__ . '/auth_helpers.php';
require_once __DIR__ . '/security_helpers.php';
require_once __DIR__ . '/logspanel_helpers.php';

$currentUser = function_exists('getCurrentUser') ? getCurrentUser() : null;
$businessName = (function_exists('getSetting') && getSetting('business_name')) ? getSetting('business_name') : (defined('BUSINESS_NAME') ? BUSINESS_NAME : (defined('SITE_TITLE') ? SITE_TITLE : 'Store'));
$logoUrl = (function_exists('getSetting') && getSetting('logo_url') !== null) ? trim((string)getSetting('logo_url')) : (defined('LOGO_URL') ? trim(LOGO_URL) : '');
$dbPath = defined('DB_PATH') ? DB_PATH : '';

$productRef = trim((string) ($_GET['ref'] ?? ''));
$product = logspanel_get_product($productRef);
if (!$product) {
    http_response_code(404);
}

$flash = isset($_SESSION['logspanel_flash']) ? $_SESSION['logspanel_flash'] : null;
unset($_SESSION['logspanel_flash']);

$requestToken = app_request_token();
$_SESSION['logspanel_request_tokens'][$requestToken] = time();
// Clean old tokens
if (isset($_SESSION['logspanel_request_tokens']) && count($_SESSION['logspanel_request_tokens']) > 20) {
    asort($_SESSION['logspanel_request_tokens']);
    $_SESSION['logspanel_request_tokens'] = array_slice($_SESSION['logspanel_request_tokens'], -10, null, true);
}

$pageTitle = ($product ? e($product['name']) . ' - ' : '') . 'Log Details';
$layout = 'wide';
require __DIR__ . '/includes/head.php';
require __DIR__ . '/includes/header.php';
?>
    <p class="breadcrumb"><a href="logs.php">Logs Marketplace</a> → Product</p>
    <h1 class="page-title"><?php echo $product ? e($product['name']) : 'Product not found'; ?></h1>

    <?php if ($flash): ?>
        <div class="alert <?php echo ($flash['type'] ?? 'error') === 'success' ? 'alert-success' : 'alert-error'; ?>">
            <p><?php echo e($flash['message']); ?></p>
        </div>
    <?php endif; ?>

    <?php if (!$product): ?>
        <div class="card">
            <p class="text-muted mb-0">This product is no longer available.</p>
            <p class="mt-2"><a href="logs.php" class="btn btn-primary">Back to marketplace</a></p>
        </div>
    <?php else: ?>
        <div class="card">
            <?php if (!empty($product['description'])): ?>
                <p class="lp-product-description"><?php echo nl2br(e($product['description'])); ?></p>
            <?php endif; ?>
            <table class="order-details-table">
                <tr><th>Price (NGN)</th><td class="lp-price-big">₦<?php echo number_format((float) $product['customer_price'], 2); ?></td></tr>
                <tr><th>Availability</th><td>
                    <?php if ($product['in_stock']): ?>
                        <span class="status-badge status-ok"><?php echo (int) $product['available_quantity']; ?> in stock</span>
                    <?php else: ?>
                        <span class="status-badge status-reported">Out of stock</span>
                    <?php endif; ?>
                </td></tr>
                <tr><th>Quantity limits</th><td><?php echo (int) $product['min_quantity']; ?> – <?php echo (int) $product['max_quantity']; ?> per order</td></tr>
            </table>

            <?php if ($product['in_stock']): ?>
                <?php if ($currentUser): ?>
                    <form method="post" action="log_checkout.php" class="lp-checkout-form mt-3">
                        <?php echo app_csrf_field(); ?>
                        <input type="hidden" name="product_ref" value="<?php echo e($product['product_ref']); ?>">
                        <input type="hidden" name="request_token" value="<?php echo e($requestToken); ?>">
                        <div class="form-group">
                            <label for="qty">Quantity</label>
                            <input type="number" id="qty" name="quantity" value="1" min="<?php echo (int) $product['min_quantity']; ?>" max="<?php echo (int) $product['max_quantity']; ?>" required>
                        </div>
                        <button type="submit" class="btn btn-primary">Purchase now</button>
                        <p class="text-muted small mt-2">Your wallet will be charged the total shown. Each purchase is unique and cannot be duplicated.</p>
                    </form>
                <?php else: ?>
                    <p class="mt-3"><a href="login.php?redirect=<?php echo urlencode('log_product.php?ref=' . $product['product_ref']); ?>" class="btn btn-primary">Login to purchase</a></p>
                <?php endif; ?>
            <?php else: ?>
                <p class="text-muted mt-3 mb-0">This product is currently out of stock.</p>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <p class="auth-links mt-3">
        <a href="logs.php">← Back to marketplace</a><span>|</span><a href="my_orders.php">My Orders</a><span>|</span><a href="wallet.php">Wallet</a>
    </p>
<?php require __DIR__ . '/includes/footer.php'; ?>
