<?php
/**
 * API: 查询客户的可用预收款余额
 * GET ?customer_id=X → {"available": 12345.67}
 *
 * 预收款 = 该客户所有未核销（order_id=0）的收款核销明细之和，已作废收款单自动排除。
 * 与 get_orders.php 一样不引入 header.php，避免输出 HTML 破坏 JSON 响应。
 */
require_once __DIR__ . '/../includes/auth.php';
header('Content-Type: application/json; charset=utf-8');

$available = 0.00;
$customerId = intval($_GET['customer_id'] ?? 0);
if ($customerId > 0) {
    if (!check_permission('finance_receive') && !check_permission('sales_receive')) {
        json_response(false, '无权限：需要收款记录或销售收款登记权限');
    }
    $pdo = getDB();
    $st = $pdo->prepare("SELECT owner_id FROM customers WHERE id=?");
    $st->execute([$customerId]);
    $owner = $st->fetchColumn();
    if ($owner === false || !crm_customer_owner_ok($owner)) {
        json_response(false, '无权限：只能查询自己归属客户的预收款');
    }
    $available = get_customer_prepay($customerId);
}

echo json_encode(['available' => round($available, 2)], JSON_UNESCAPED_UNICODE);
