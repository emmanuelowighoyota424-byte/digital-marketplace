<?php
require_once __DIR__ . '/init_db.php';
require_once __DIR__ . '/auth_helpers.php';
require_once __DIR__ . '/security_helpers.php';
require_once __DIR__ . '/logspanel_helpers.php';

requireLogin();
app_require_csrf();
app_rate_limit('checkout', 8, 60);

$user = getCurrentUser();
$userId = (int) $user['id'];

$back = 'logs.php';
if (isset($_POST['product_ref']) && $_POST['product_ref'] !== '') {
    $back = 'log_product.php?ref=' . urlencode((string) $_POST['product_ref']);
} elseif (isset($_POST['category_id']) && $_POST['category_id'] !== '') {
    $back = 'log_category.php?id=' . (int) $_POST['category_id'];
}

$request = [
    'product_ref' => isset($_POST['product_ref']) ? (string) $_POST['product_ref'] : null,
    'category_id' => isset($_POST['category_id']) ? $_POST['category_id'] : null,
    'quantity' => isset($_POST['quantity']) ? (int) $_POST['quantity'] : 1,
    'request_token' => isset($_POST['request_token']) ? (string) $_POST['request_token'] : '',
];

$result = logspanel_place_order($userId, $request);

if (isset($result['order_id']) && (int) $result['order_id'] > 0) {
    $_SESSION['logspanel_flash'] = [
        'type' => ($result['status'] ?? 'pending') === 'completed' ? 'success' : 'info',
        'message' => isset($result['message']) ? (string) $result['message'] : 'Order placed.',
    ];
    header('Location: log_order.php?id=' . (int) $result['order_id']);
    exit;
}

$_SESSION['logspanel_flash'] = [
    'type' => 'error',
    'message' => isset($result['message']) ? (string) $result['message'] : 'Order failed.',
];
header('Location: ' . $back);
exit;
