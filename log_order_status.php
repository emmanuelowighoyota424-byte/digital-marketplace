<?php
require_once __DIR__ . '/init_db.php';
require_once __DIR__ . '/auth_helpers.php';
require_once __DIR__ . '/security_helpers.php';
require_once __DIR__ . '/logspanel_helpers.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['status' => 'unauthenticated', 'message' => 'Please log in.']);
    exit;
}
$userId = (int) $_SESSION['user_id'];
$orderId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$order = logspanel_get_order_for_user($orderId, $userId);
if (!$order) {
    http_response_code(404);
    echo json_encode(['status' => 'not_found', 'message' => 'Order not found.']);
    exit;
}

if ($order['status'] === 'pending') {
    logspanel_poll_order($orderId);
    $order = logspanel_get_order_for_user($orderId, $userId);
}

echo json_encode([
    'status' => $order['status'],
    'terminal' => in_array($order['status'], ['completed', 'rejected', 'failed'], true),
    'message' => $order['status'] === 'completed'
        ? 'Purchase completed.'
        : ($order['error_message'] ?: 'Order pending.'),
]);
exit;
