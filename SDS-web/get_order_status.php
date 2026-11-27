<?php
include 'db.php';
header('Content-Type: application/json');

$orderId = isset($_GET['order_id']) ? intval($_GET['order_id']) : null;

if (!$orderId) {
    echo json_encode(['status' => 'error', 'message' => 'Order ID is required.']);
    exit;
}

$stmt = $conn->prepare("SELECT oi.quantity, oi.status, mi.name, mi.price
                        FROM order_items oi
                        JOIN menu_items mi ON oi.menu_item_id = mi.id
                        WHERE oi.order_id = ?");
$stmt->bind_param("i", $orderId);
$stmt->execute();
$result = $stmt->get_result();

$items = [];
$totalPrice = 0;
while ($row = $result->fetch_assoc()) {
    $items[] = $row;
    $totalPrice += $row['price'] * $row['quantity'];
}

if (empty($items)) {
    echo json_encode(['status' => 'error', 'message' => 'No items found for this order.']);
    exit;
}

echo json_encode(['status' => 'success', 'items' => $items, 'total_price' => $totalPrice]);
?>