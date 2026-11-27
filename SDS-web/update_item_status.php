<?php
include 'db.php';
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['status' => 'error', 'message' => 'Invalid request method.']);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);
$orderItemId = isset($data['order_item_id']) ? intval($data['order_item_id']) : null;
$status = isset($data['status']) ? $data['status'] : null;

if (!$orderItemId || !in_array($status, ['placed', 'ready'])) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid data provided.']);
    exit;
}

$stmt = $conn->prepare("UPDATE order_items SET status = ? WHERE id = ?");
$stmt->bind_param("si", $status, $orderItemId);
if ($stmt->execute() && $stmt->affected_rows > 0) {
    echo json_encode(['status' => 'success', 'message' => 'Item status updated.']);
} else {
    echo json_encode(['status' => 'error', 'message' => 'Failed to update item status or item not found.']);
}
$stmt->close();
?>