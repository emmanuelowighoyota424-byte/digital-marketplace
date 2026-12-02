<?php
require_once __DIR__ . '/init_db.php';
require_once __DIR__ . '/auth_helpers.php';
require_once __DIR__ . '/security_helpers.php';
require_once __DIR__ . '/logspanel_helpers.php';

$currentUser = function_exists('getCurrentUser') ? getCurrentUser() : null;
$businessName = (function_exists('getSetting') && getSetting('business_name')) ? getSetting('business_name') : (defined('BUSINESS_NAME') ? BUSINESS_NAME : (defined('SITE_TITLE') ? SITE_TITLE : 'Store'));
$logoUrl = (function_exists('getSetting') && getSetting('logo_url') !== null) ? trim((string)getSetting('logo_url')) : (defined('LOGO_URL') ? trim(LOGO_URL) : '');
$dbPath = defined('DB_PATH') ? DB_PATH : '';

logspanel_maybe_initial_sync();

$search = trim((string) ($_GET['q'] ?? ''));
$availability = (string) ($_GET['availability'] ?? 'all');
$sort = (string) ($_GET['sort'] ?? 'name');
$page = max(1, (int) ($_GET['page'] ?? 1));
$categoryFilter = isset($_GET['category']) && $_GET['category'] !== '' ? (int) $_GET['category'] : null;

$catalog = logspanel_list_products([
    'search' => $search,
    'availability' => $availability,
    'sort' => $sort,
    'page' => $page,
    'per_page' => 24,
    'category_id' => $categoryFilter,
]);
$categories = logspanel_categories_grouped();
$counts = logspanel_catalog_counts();
$lastSync = logspanel_catalog_last_sync();

function lp_url(array $overrides): string
{
    $params = array_merge($_GET, $overrides);
    foreach ($params as $k => $v) {
        if ($v === '' || $v === null) {
            unset($params[$k]);
        }
    }
    return 'logs.php?' . http_build_query($params);
}

$pageTitle = 'Logs Marketplace - ' . htmlspecialchars($businessName);
$bodyClass = 'page-logs-marketplace';
require __DIR__ . '/includes/head.php';
require __DIR__ . '/includes/header.php';
?>
    <h1 class="page-title">Logs Marketplace</h1>
    <p class="text-muted mb-3">Digital log products. Prices in NGN. Complete catalog synced from Logspanel.</p>

    <?php if (!logspanel_is_configured()): ?>
        <div class="card">
            <p class="text-muted mb-0">The logs marketplace is not configured yet. Please contact the store owner.</p>
        </div>
    <?php elseif ($counts['products'] === 0): ?>
        <div class="card">
            <p class="text-muted mb-0">No log products are available right now. Please check back shortly.</p>
        </div>
    <?php else: ?>
        <div class="lp-layout">
            <aside class="lp-sidebar">
                <h3 class="lp-sidebar-title">Categories</h3>
                <ul class="lp-category-list">
                    <li><a href="logs.php" class="<?php echo $categoryFilter === null ? 'active' : ''; ?>">All products</a></li>
                    <?php foreach ($categories as $parent => $cats): ?>
                        <li class="lp-parent-label"><?php echo e($parent); ?></li>
                        <?php foreach ($cats as $cat): ?>
                            <li class="lp-category-item">
                                <a href="log_category.php?id=<?php echo (int) $cat['id']; ?>">
                                    <?php echo e($cat['name']); ?>
                                    <span class="lp-cat-stock"><?php echo (int) $cat['available_quantity']; ?> in stock</span>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </ul>
                <?php if ($lastSync): ?>
                    <p class="lp-sync-note text-muted">Last sync: <?php echo e($lastSync['finished_at'] ?? $lastSync['started_at']); ?></p>
                <?php endif; ?>
            </aside>

            <section class="lp-main">
                <form method="get" class="lp-toolbar" role="search">
                    <input type="search" name="q" value="<?php echo e($search); ?>" placeholder="Search products..." aria-label="Search products" class="lp-search">
                    <select name="availability" aria-label="Availability">
                        <option value="all" <?php echo $availability === 'all' ? 'selected' : ''; ?>>All availability</option>
                        <option value="in_stock" <?php echo $availability === 'in_stock' ? 'selected' : ''; ?>>In stock</option>
                        <option value="out_of_stock" <?php echo $availability === 'out_of_stock' ? 'selected' : ''; ?>>Out of stock</option>
                    </select>
                    <select name="sort" aria-label="Sort">
                        <option value="name" <?php echo $sort === 'name' ? 'selected' : ''; ?>>Name A-Z</option>
                        <option value="price_low" <?php echo $sort === 'price_low' ? 'selected' : ''; ?>>Price low to high</option>
                        <option value="price_high" <?php echo $sort === 'price_high' ? 'selected' : ''; ?>>Price high to low</option>
                        <option value="stock" <?php echo $sort === 'stock' ? 'selected' : ''; ?>>Most in stock</option>
                    </select>
                    <button type="submit" class="btn btn-primary">Filter</button>
                </form>

                <?php if (empty($catalog['items'])): ?>
                    <div class="card"><p class="text-muted mb-0">No products match your filters.</p></div>
                <?php else: ?>
                    <div class="lp-grid">
                        <?php foreach ($catalog['items'] as $product): ?>
                            <article class="lp-card">
                                <div class="lp-card-body">
                                    <h3 class="lp-card-title"><?php echo e($product['name']); ?></h3>
                                    <?php if (!empty($product['description'])): ?>
                                        <p class="lp-card-desc"><?php echo e($product['description']); ?></p>
                                    <?php endif; ?>
                                    <div class="lp-card-meta">
                                        <span class="lp-price">₦<?php echo number_format((float) $product['customer_price'], 2); ?></span>
                                        <span class="lp-stock <?php echo $product['in_stock'] ? 'in' : 'out'; ?>">
                                            <?php echo $product['in_stock'] ? ((int) $product['available_quantity'] . ' in stock') : 'Out of stock'; ?>
                                        </span>
                                    </div>
                                    <div class="lp-card-actions">
                                        <a href="log_product.php?ref=<?php echo urlencode($product['product_ref']); ?>" class="btn btn-primary">View &amp; buy</a>
                                    </div>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>

                    <?php if ($catalog['total_pages'] > 1): ?>
                        <nav class="pagination-wrap" aria-label="Product pages">
                            <p class="pagination-info text-muted"><?php echo (int) $catalog['total']; ?> product(s) · Page <?php echo (int) $catalog['page']; ?> of <?php echo (int) $catalog['total_pages']; ?></p>
                            <ul class="pagination">
                                <?php if ($catalog['page'] > 1): ?>
                                    <li><a class="pagination-link" href="<?php echo e(lp_url(['page' => $catalog['page'] - 1])); ?>">‹ Prev</a></li>
                                <?php endif; ?>
                                <?php
                                $from = max(1, $catalog['page'] - 2);
                                $to = min($catalog['total_pages'], $catalog['page'] + 2);
                                for ($i = $from; $i <= $to; $i++):
                                ?>
                                    <li><a class="pagination-link <?php echo $i === $catalog['page'] ? 'active' : ''; ?>" href="<?php echo e(lp_url(['page' => $i])); ?>"><?php echo $i; ?></a></li>
                                <?php endfor; ?>
                                <?php if ($catalog['page'] < $catalog['total_pages']): ?>
                                    <li><a class="pagination-link" href="<?php echo e(lp_url(['page' => $catalog['page'] + 1])); ?>">Next ›</a></li>
                                <?php endif; ?>
                            </ul>
                        </nav>
                    <?php endif; ?>
                <?php endif; ?>
            </section>
        </div>
    <?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
