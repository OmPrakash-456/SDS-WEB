<?php
include 'db.php';
$sql = "SELECT * FROM menu_items";
$result = $conn->query($sql);

$items = [];
while ($row = $result->fetch_assoc()) {
    $row['cooking_methods'] = json_decode($row['cooking_methods']);
    $row['special_instr'] = json_decode($row['special_instr']);
    $items[] = $row;
}
echo json_encode($items);
?>
