<?php
include 'db.php';
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['status' => 'error', 'message' => 'Invalid request method.']);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);
$orderItemId = isset($data['order_item_id']) ? intval($data['order_item_id']) : null;
$quantity = isset($data['quantity']) ? intval($data['quantity']) : null;

if (!$orderItemId || $quantity < 1) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid data provided.']);
    exit;
}

$conn->begin_transaction();

try {
    // Update order item quantity
    $stmt = $conn->prepare("UPDATE order_items SET quantity = ? WHERE id = ?");
    $stmt->bind_param("ii", $quantity, $orderItemId);
    $stmt->execute();
    if ($stmt->affected_rows === 0) {
        throw new Exception('Order item not found.');
    }

    // Get order ID and menu item ID
    $stmt = $conn->prepare("SELECT order_id, menu_item_id FROM order_items WHERE id = ?");
    $stmt->bind_param("i", $orderItemId);
    $stmt->execute();
    $result = $stmt->get_result();
    $order = $result->fetch_assoc();
    $orderId = $order['order_id'];
    $menuItemId = $order['menu_item_id'];

    // Update menu item quantity
    $stmt = $conn->prepare("UPDATE menu_items SET quantity = quantity - ? WHERE id = ?");
    $stmt->bind_param("ii", $quantity, $menuItemId);
    $stmt->execute();

    // Update order total
    $stmt = $conn->prepare("SELECT SUM(oi.quantity * mi.price) as total
                            FROM order_items oi
                            JOIN menu_items mi ON oi.menu_item_id = mi.id
                            WHERE oi.order_id = ?");
    $stmt->bind_param("i", $orderId);
    $stmt->execute();
    $result = $stmt->get_result();
    $newTotal = $result->fetch_assoc()['total'];

    $stmt = $conn->prepare("UPDATE orders SET total_price = ? WHERE id = ?");
    $stmt->bind_param("di", $newTotal, $orderId);
    $stmt->execute();

    $conn->commit();
    echo json_encode(['status' => 'success', 'message' => 'Item quantity updated.']);
} catch (Exception $e) {
    $conn->rollback();
    echo json_encode(['status' => 'error', 'message' => 'Failed to update item quantity: ' . $e->getMessage()]);
}
?>