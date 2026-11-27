<?php
session_start();
include 'db.php';

// Handle table selection
if (!isset($_SESSION['table_no'])) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'select_table') {
        $tableNumber = intval($_POST['table_no']);
        if ($tableNumber >= 1 && $tableNumber <= 10) {
            $_SESSION['table_no'] = $tableNumber;
            header('Location: index.php');
            exit;
        }
    }
    $tableSelectionPage = true;
} else {
    $tableSelectionPage = false;
    $tableNumber = $_SESSION['table_no'];
}

// Handle cart and order actions
if (!$tableSelectionPage && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'add_to_cart') {
        $itemId = intval($_POST['item_id']);
        $quantity = max(1, intval($_POST['quantity'] ?? 1));

        $stmt = $conn->prepare("SELECT name, quantity, status FROM menu_items WHERE id = ?");
        $stmt->bind_param("i", $itemId);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($item = $result->fetch_assoc()) {
            if ($item['quantity'] >= $quantity && $item['status'] === 'ready') {
                if (!isset($_SESSION['cart'])) $_SESSION['cart'] = [];
                if (!isset($_SESSION['cart'][$itemId])) {
                    $_SESSION['cart'][$itemId] = $quantity;
                } else {
                    $_SESSION['cart'][$itemId] += $quantity;
                }
                echo json_encode(['status' => 'success', 'message' => $item['name'] . ' added to cart']);
            } else {
                $message = $item['status'] !== 'ready' ? $item['name'] . ' is not ready yet' : $item['name'] . ' is out of stock';
                echo json_encode(['status' => 'error', 'message' => $message]);
            }
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Invalid item ID']);
        }
        $stmt->close();
        exit;
    } elseif ($_POST['action'] === 'remove_from_cart') {
        $itemId = intval($_POST['item_id']);
        if (isset($_SESSION['cart'][$itemId])) {
            unset($_SESSION['cart'][$itemId]);
            echo json_encode(['status' => 'success', 'message' => 'Item removed from cart']);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Item not in cart']);
        }
        exit;
    } elseif ($_POST['action'] === 'confirm_order') {
        $cart = $_SESSION['cart'] ?? [];
        $paymentMethod = $_POST['payment_method'] ?? 'UPI';
        if (empty($cart)) {
            echo json_encode(['status' => 'error', 'message' => 'Cart is empty']);
            exit;
        }

        $total = 0;
        foreach ($cart as $id => $qty) {
            $stmt = $conn->prepare("SELECT price, quantity, status FROM menu_items WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($item = $result->fetch_assoc()) {
                if ($item['quantity'] >= $qty && $item['status'] === 'ready') {
                    $total += $item['price'] * $qty;
                } else {
                    $message = $item['status'] !== 'ready' ? 'Item ID ' . $id . ' is not ready' : 'Insufficient stock for item ID ' . $id;
                    echo json_encode(['status' => 'error', 'message' => $message]);
                    $stmt->close();
                    exit;
                }
            }
            $stmt->close();
        }

        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare("INSERT INTO orders (table_no, status, total_price, payment_method) VALUES (?, 'placed', ?, ?)");
            $stmt->bind_param("ids", $tableNumber, $total, $paymentMethod);
            $stmt->execute();
            $orderId = $stmt->insert_id;
            $stmt->close();

            $stmtItem = $conn->prepare("INSERT INTO order_items (order_id, menu_item_id, quantity) VALUES (?, ?, ?)");
            foreach ($cart as $itemId => $qty) {
                $stmtItem->bind_param("iii", $orderId, $itemId, $qty);
                $stmtItem->execute();
                $stmtUpdate = $conn->prepare("UPDATE menu_items SET quantity = quantity - ? WHERE id = ?");
                $stmtUpdate->bind_param("ii", $qty, $itemId);
                $stmtUpdate->execute();
                $stmtUpdate->close();
            }
            $stmtItem->close();

            $conn->commit();
            unset($_SESSION['cart']);
            $_SESSION['active_order_id'] = $orderId;
            $_SESSION['payment_method'] = $paymentMethod;
            $_SESSION['order_placed_at'] = time();
            echo json_encode(['status' => 'success', 'order_id' => $orderId, 'total_price' => $total, 'payment_method' => $paymentMethod]);
        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(['status' => 'error', 'message' => 'Failed to place order: ' . $e->getMessage()]);
        }
        exit;
    } elseif ($_POST['action'] === 'close_order') {
        if (isset($_SESSION['active_order_id'])) {
            $stmt = $conn->prepare("UPDATE orders SET status = 'completed' WHERE id = ?");
            $stmt->bind_param("i", $_SESSION['active_order_id']);
            $stmt->execute();
            $stmt->close();
        }
        unset($_SESSION['table_no'], $_SESSION['cart'], $_SESSION['active_order_id'], $_SESSION['payment_method'], $_SESSION['order_placed_at']);
        header('Location: index.php');
        exit;
    }
}

// Get active order details
$activeOrder = null;
if (isset($_SESSION['active_order_id'])) {
    $orderId = $_SESSION['active_order_id'];
    $stmt = $conn->prepare("SELECT o.id, o.total_price, o.payment_method, oi.quantity, oi.status, mi.name, mi.price
                            FROM orders o
                            JOIN order_items oi ON o.id = oi.order_id
                            JOIN menu_items mi ON oi.menu_item_id = mi.id
                            WHERE o.id = ?");
    $stmt->bind_param("i", $orderId);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows > 0) {
        $activeOrder = ['id' => $orderId, 'items' => [], 'payment_method' => null];
        $totalPrice = 0;
        while ($row = $result->fetch_assoc()) {
            $activeOrder['items'][] = $row;
            $activeOrder['payment_method'] = $row['payment_method'];
            $totalPrice += $row['price'] * $row['quantity'];
        }
        $activeOrder['total_price'] = $totalPrice;
    }
    $stmt->close();
}

// Calculate estimated preparation time for cart
$estimatedTime = 0;
if (!empty($_SESSION['cart'])) {
    foreach ($_SESSION['cart'] as $id => $qty) {
        $stmt = $conn->prepare("SELECT category FROM menu_items WHERE id = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($item = $result->fetch_assoc()) {
            $timePerItem = match ($item['category']) {
                'Starters' => 10,
                'Main Course' => 20,
                'Breads' => 5,
                default => 10
            };
            $estimatedTime += $timePerItem * $qty;
        }
        $stmt->close();
    }
}

// Calculate order progress
$orderProgress = 0;
$orderProgressLabel = 'Placed';
if ($activeOrder) {
    $total = count($activeOrder['items']);
    $readyCount = count(array_filter($activeOrder['items'], fn($i) => $i['status'] === 'ready'));
    if ($total > 0) {
        $orderProgress = $readyCount === $total ? 100 : ($readyCount > 0 ? 50 : 20);
        $orderProgressLabel = $readyCount === $total ? 'All Ready! 🎉' : ($readyCount > 0 ? 'Preparing' : 'Placed');
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>ARISE - Smart Dining System (Desktop Web)</title>
  <meta name="description" content="ARISE Smart Dining System — Desktop restaurant web ordering portal.">
  <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@400;600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <script src="https://cdn.tailwindcss.com"></script>
  <script src="https://unpkg.com/lucide@latest/dist/umd/lucide.min.js"></script>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
  <style>
    :root {
      --brand-from: #b45309;
      --brand-to: #be123c;
      --dark-bg: #0f0e17;
      --card-bg: #1a1825;
    }
    * { box-sizing: border-box; }
    body { font-family: 'Inter', sans-serif; background: #f3f4f6; min-height: 100vh; color: #1f2937; }
    .font-playfair { font-family: 'Playfair Display', serif; }

    /* WIDESCREEN DESKTOP HERO */
    .hero-bg {
      background: linear-gradient(135deg, #120700 0%, #2b0348 45%, #150024 100%);
      position: relative;
      overflow: hidden;
    }
    .hero-bg::before {
      content: '';
      position: absolute;
      inset: 0;
      background: radial-gradient(ellipse at 25% 40%, rgba(249, 115, 22, 0.2) 0%, transparent 60%),
                  radial-gradient(ellipse at 75% 30%, rgba(225, 29, 72, 0.2) 0%, transparent 60%);
    }
    .hero-orb {
      position: absolute;
      border-radius: 50%;
      filter: blur(70px);
      opacity: 0.3;
      animation: float 8s ease-in-out infinite;
    }
    @keyframes float { 0%,100%{transform:translateY(0)} 50%{transform:translateY(-20px)} }

    /* GLASS CARD */
    .glass {
      background: rgba(255,255,255,0.08);
      backdrop-filter: blur(16px);
      border: 1px solid rgba(255,255,255,0.15);
    }

    /* TABLE BUTTONS */
    .table-btn {
      position: relative;
      background: rgba(255,255,255,0.08);
      border: 1.5px solid rgba(255,255,255,0.15);
      color: #fff;
      font-weight: 700;
      border-radius: 18px;
      padding: 1.5rem;
      cursor: pointer;
      transition: all 0.25s cubic-bezier(0.34,1.56,0.64,1);
      overflow: hidden;
    }
    .table-btn::after {
      content: '';
      position: absolute;
      inset: 0;
      border-radius: 18px;
      background: radial-gradient(circle at 50% 50%, rgba(249,115,22,0.4), transparent 70%);
      opacity: 0;
      transition: opacity 0.3s;
    }
    .table-btn:hover { transform: scale(1.06) translateY(-4px); border-color: #f97316; box-shadow: 0 0 30px rgba(249,115,22,0.45); }
    .table-btn:hover::after { opacity: 1; }

    /* TOAST */
    #toast-container { position: fixed; top: 1.5rem; right: 1.5rem; z-index: 9999; display: flex; flex-direction: column; gap: 0.6rem; }
    .toast {
      display: flex; align-items: center; gap: 0.75rem;
      padding: 1rem 1.5rem;
      border-radius: 14px;
      font-size: 0.95rem; font-weight: 500;
      box-shadow: 0 10px 40px rgba(0,0,0,0.2);
      animation: toastIn 0.35s cubic-bezier(0.34,1.56,0.64,1);
      min-width: 280px; max-width: 400px;
    }
    .toast.success { background: #f0fdf4; border: 1.5px solid #86efac; color: #166534; }
    .toast.error   { background: #fff1f2; border: 1.5px solid #fca5a5; color: #991b1b; }
    .toast.info    { background: #eff6ff; border: 1.5px solid #93c5fd; color: #1e3a8a; }

    /* CATEGORY TABS */
    .cat-tab { padding: 0.5rem 1.25rem; border-radius: 9999px; font-size:0.875rem; font-weight:600; cursor:pointer; transition: all 0.2s; border: 1.5px solid #e5e7eb; color: #4b5563; background: #fff; }
    .cat-tab.active, .cat-tab:hover { background: #4f46e5; color: #fff; border-color: #4f46e5; shadow: 0 4px 12px rgba(79,70,229,0.25); }

    /* QTY CONTROL */
    .qty-btn { width:32px; height:32px; border-radius:10px; display:flex; align-items:center; justify-content:center; font-weight:700; transition:all 0.15s; cursor:pointer; }
    .qty-btn:hover { transform:scale(1.1); }

    /* MENU CARD */
    .menu-card { transition: transform 0.25s, box-shadow 0.25s; }
    .menu-card:hover { transform: translateY(-4px); box-shadow: 0 16px 32px rgba(0,0,0,0.08); }

    /* MODAL */
    .modal-overlay { background: rgba(0,0,0,0.65); backdrop-filter: blur(6px); }
    .modal-content { animation: slideUp 0.3s cubic-bezier(0.34,1.56,0.64,1); }
    @keyframes slideUp { from { opacity:0; transform:translateY(30px) scale(0.97); } to { opacity:1; transform:translateY(0) scale(1); } }
  </style>
</head>
<body class="min-h-screen flex flex-col">
<div id="toast-container"></div>

<?php if ($tableSelectionPage): ?>
  <!-- ===== TABLE SELECTION DESKTOP VIEW ===== -->
  <div class="hero-bg w-full min-h-screen flex flex-col items-center justify-center p-6">
    <div class="hero-orb w-[500px] h-[500px] bg-orange-500" style="top:-10%;left:-10%"></div>
    <div class="hero-orb w-[400px] h-[400px] bg-rose-600" style="bottom:-5%;right:-5%;animation-delay:3s"></div>

    <!-- Header Navigation Bar -->
    <div class="w-full max-w-6xl flex items-center justify-between mb-12 z-10">
      <div class="flex items-center gap-3">
        <div class="w-12 h-12 rounded-2xl bg-gradient-to-br from-orange-500 to-rose-600 flex items-center justify-center shadow-lg">
          <i data-lucide="utensils" class="w-6 h-6 text-white"></i>
        </div>
        <div>
          <h1 class="text-2xl font-bold text-white font-playfair tracking-wide">ARISE</h1>
          <p class="text-orange-300 text-xs font-semibold tracking-widest uppercase">Smart Dining System</p>
        </div>
      </div>
      <div class="flex items-center gap-4">
        <a href="chef.php" class="glass px-4 py-2 rounded-xl text-sm text-white flex items-center gap-2 hover:bg-white/10 transition">
          <i data-lucide="chef-hat" class="w-4 h-4 text-amber-300"></i> Chef Dashboard
        </a>
        <a href="log_waste.php" class="glass px-4 py-2 rounded-xl text-sm text-white flex items-center gap-2 hover:bg-white/10 transition">
          <i data-lucide="leaf" class="w-4 h-4 text-emerald-300"></i> Waste Analytics
        </a>
      </div>
    </div>

    <!-- Wide Desktop Table Selector Card -->
    <div class="glass rounded-3xl p-10 w-full max-w-4xl z-10 text-center shadow-2xl">
      <div class="w-20 h-20 rounded-2xl bg-gradient-to-br from-orange-500 to-rose-600 flex items-center justify-center mx-auto mb-6 shadow-xl">
        <i data-lucide="armchair" class="w-10 h-10 text-white"></i>
      </div>
      <h2 class="text-3xl md:text-4xl font-bold text-white font-playfair mb-2">Select Your Table Number</h2>
      <p class="text-slate-300 text-base mb-10 max-w-xl mx-auto">Welcome to ARISE. Please choose your assigned dining table number to start browsing our menu and placing your order.</p>

      <form method="POST" action="index.php" class="grid grid-cols-2 sm:grid-cols-5 gap-4">
        <input type="hidden" name="action" value="select_table">
        <?php for ($i = 1; $i <= 10; $i++): ?>
          <button type="submit" name="table_no" value="<?php echo $i; ?>" class="table-btn flex flex-col items-center justify-center gap-1 group">
            <span class="text-xs text-orange-300 font-medium uppercase tracking-wider group-hover:text-white">Table</span>
            <span class="text-3xl font-extrabold text-white"><?php echo $i; ?></span>
          </button>
        <?php endfor; ?>
      </form>

      <div class="mt-8 pt-6 border-t border-white/10 flex items-center justify-between text-xs text-slate-400">
        <span>● 10 Dining Tables Available</span>
        <span>Tap any table number to proceed to digital menu</span>
      </div>
    </div>

    <footer class="mt-12 text-slate-400 text-xs z-10">© <?php echo date('Y'); ?> ARISE Smart Dining System. All rights reserved.</footer>
  </div>

<?php else: ?>
  <!-- ===== DESKTOP WIDESCREEN WEB APP LAYOUT ===== -->
  <!-- Top Navigation Header Bar -->
  <header class="hero-bg text-white sticky top-0 z-40 border-b border-white/10 shadow-lg">
    <div class="max-w-7xl mx-auto px-6 py-4 flex items-center justify-between">
      <div class="flex items-center gap-4">
        <div class="w-11 h-11 rounded-2xl bg-gradient-to-br from-orange-400 to-rose-600 flex items-center justify-center shadow-md">
          <i data-lucide="utensils" class="w-6 h-6 text-white"></i>
        </div>
        <div>
          <h1 class="text-xl font-bold font-playfair tracking-wide leading-tight">ARISE</h1>
          <p class="text-orange-300 text-xs font-semibold tracking-wider uppercase">Authentic Indian Cuisine</p>
        </div>
      </div>

      <!-- Desktop Status Bar -->
      <div class="flex items-center gap-6">
        <div class="glass px-4 py-2 rounded-2xl flex items-center gap-3">
          <div class="w-8 h-8 rounded-xl bg-orange-500/20 text-orange-300 flex items-center justify-center font-bold">
            <i data-lucide="table-2" class="w-4 h-4"></i>
          </div>
          <div>
            <p class="text-[10px] uppercase tracking-wider text-slate-400 font-bold">Your Location</p>
            <p class="text-sm font-bold text-white">Table Number <?php echo htmlspecialchars($tableNumber); ?></p>
          </div>
        </div>

        <div class="flex items-center gap-3">
          <a href="chef.php" class="glass px-4 py-2.5 rounded-xl text-sm font-medium text-white flex items-center gap-2 hover:bg-white/10 transition">
            <i data-lucide="chef-hat" class="w-4 h-4 text-amber-300"></i> Chef View
          </a>
          <a href="log_waste.php" class="glass px-4 py-2.5 rounded-xl text-sm font-medium text-white flex items-center gap-2 hover:bg-white/10 transition">
            <i data-lucide="leaf" class="w-4 h-4 text-emerald-300"></i> Waste Log
          </a>
          <form method="POST" action="index.php" class="inline">
            <input type="hidden" name="action" value="close_order">
            <button type="submit" onclick="return confirm('Change table? Current session will reset.')" class="px-3 py-2.5 rounded-xl text-xs font-semibold bg-white/10 hover:bg-rose-500/30 text-rose-200 transition">
              Switch Table
            </button>
          </form>
        </div>
      </div>
    </div>
  </header>

  <!-- Widescreen Desktop Portal Main Container -->
  <main class="max-w-7xl mx-auto px-6 py-8 flex-1 w-full">
    <?php if (isset($_SESSION['active_order_id'])): ?>
      <!-- ACTIVE ORDER TRACKING DESKTOP DASHBOARD -->
      <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
        
        <!-- Left 2 Cols: Order Status & Live Timeline -->
        <div class="lg:col-span-2 space-y-6">
          <div class="bg-white rounded-3xl p-8 shadow-sm border border-gray-100">
            <div class="flex items-center justify-between mb-6">
              <div>
                <span class="text-xs font-bold text-indigo-600 uppercase tracking-widest bg-indigo-50 px-3 py-1 rounded-full border border-indigo-100">Live Order Status</span>
                <h2 class="text-3xl font-bold font-playfair text-gray-800 mt-2">Order #<?php echo htmlspecialchars($_SESSION['active_order_id']); ?></h2>
              </div>
              <div class="text-right">
                <span class="text-sm text-gray-400">Placed on Table <?php echo htmlspecialchars($tableNumber); ?></span>
                <p class="text-xl font-bold text-gray-800 mt-1"><?php echo $orderProgressLabel; ?></p>
              </div>
            </div>

            <!-- Progress Timeline Bar -->
            <div class="mb-8 bg-gray-50 p-6 rounded-2xl border border-gray-100">
              <div class="flex items-center justify-between mb-3 text-sm font-bold text-gray-700">
                <span>Preparing Kitchen Order</span>
                <span class="<?php echo $orderProgress === 100 ? 'text-green-600' : 'text-indigo-600'; ?>"><?php echo $orderProgress; ?>% Completed</span>
              </div>
              <div class="h-3 bg-gray-200 rounded-full overflow-hidden mb-4">
                <div class="progress-bar-fill h-full rounded-full <?php echo $orderProgress === 100 ? 'bg-green-500' : 'bg-gradient-to-r from-indigo-500 to-violet-600'; ?>" style="width: <?php echo $orderProgress; ?>%"></div>
              </div>
              <div class="grid grid-cols-3 text-center text-xs font-semibold text-gray-500">
                <div class="flex items-center justify-center gap-1.5 text-indigo-600"><i data-lucide="check-circle-2" class="w-4 h-4"></i> Placed</div>
                <div class="flex items-center justify-center gap-1.5 <?php echo $orderProgress >= 50 ? 'text-indigo-600 font-bold' : 'text-gray-400'; ?>"><i data-lucide="flame" class="w-4 h-4"></i> Preparing</div>
                <div class="flex items-center justify-center gap-1.5 <?php echo $orderProgress === 100 ? 'text-green-600 font-bold' : 'text-gray-400'; ?>"><i data-lucide="utensils-crossed" class="w-4 h-4"></i> Ready to Serve</div>
              </div>
            </div>

            <!-- Order Items Detailed Table -->
            <h3 class="text-lg font-bold text-gray-800 mb-4 flex items-center gap-2">
              <i data-lucide="receipt-text" class="w-5 h-5 text-indigo-600"></i> Items in this Order
            </h3>
            <div class="overflow-x-auto">
              <table class="w-full text-left text-sm border-collapse">
                <thead>
                  <tr class="border-b border-gray-100 text-gray-400 text-xs font-semibold uppercase">
                    <th class="py-3">Dish Name</th>
                    <th class="py-3 text-center">Quantity</th>
                    <th class="py-3 text-right">Price</th>
                    <th class="py-3 text-right">Status</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-gray-100" id="activeOrderList">
                  <?php if (!empty($activeOrder['items'])): ?>
                    <?php foreach ($activeOrder['items'] as $item): ?>
                      <tr class="py-4">
                        <td class="py-3.5 font-bold text-gray-800"><?php echo htmlspecialchars($item['name']); ?></td>
                        <td class="py-3.5 text-center font-semibold text-gray-600"><?php echo htmlspecialchars($item['quantity']); ?></td>
                        <td class="py-3.5 text-right font-bold text-gray-700">₹<?php echo number_format($item['price'] * $item['quantity'], 2); ?></td>
                        <td class="py-3.5 text-right">
                          <?php if ($item['status'] == 'ready'): ?>
                            <span class="inline-flex items-center gap-1 text-xs font-bold text-green-700 bg-green-50 px-3 py-1 rounded-full border border-green-200">
                              <i data-lucide="check-circle" class="w-3.5 h-3.5"></i> Ready
                            </span>
                          <?php else: ?>
                            <span class="inline-flex items-center gap-1 text-xs font-bold text-amber-700 bg-amber-50 px-3 py-1 rounded-full border border-amber-200">
                              <i data-lucide="clock" class="w-3.5 h-3.5"></i> Cooking
                            </span>
                          <?php endif; ?>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>

        <!-- Right 1 Col: Summary & Payment Info Sidebar -->
        <div class="space-y-6">
          <div class="bg-white rounded-3xl p-6 shadow-sm border border-gray-100 space-y-6">
            <h3 class="text-xl font-bold text-gray-800 border-b border-gray-100 pb-4">Order Bill Summary</h3>
            <div class="flex justify-between items-center text-lg">
              <span class="text-gray-600">Total Bill Amount</span>
              <span id="orderTotal" class="text-3xl font-extrabold text-indigo-600">₹<?php echo number_format($activeOrder['total_price'] ?? 0, 2); ?></span>
            </div>

            <div class="p-4 bg-gray-50 rounded-2xl space-y-2 border border-gray-100 text-sm">
              <div class="flex justify-between text-gray-600">
                <span>Payment Method</span>
                <span class="font-bold text-gray-800"><?php echo htmlspecialchars($activeOrder['payment_method'] ?? 'UPI'); ?></span>
              </div>
              <div class="flex justify-between text-gray-600">
                <span>Table Number</span>
                <span class="font-bold text-gray-800">Table <?php echo htmlspecialchars($tableNumber); ?></span>
              </div>
            </div>

            <?php if ($activeOrder['payment_method'] === 'UPI'): ?>
              <div class="text-center p-4 bg-indigo-50/50 rounded-2xl border border-indigo-100">
                <p class="text-xs font-bold text-indigo-600 mb-3 uppercase tracking-wider">Scan & Pay via UPI</p>
                <div id="qrcode" class="p-3 bg-white rounded-2xl shadow-sm inline-block border border-gray-100"></div>
                <p class="text-xs text-gray-400 mt-2">Pay directly using PhonePe, Google Pay, or Paytm</p>
              </div>
            <?php endif; ?>

            <form method="POST" action="index.php" class="pt-2">
              <input type="hidden" name="action" value="close_order">
              <button type="submit" onclick="return confirm('Complete dining and close this active order?')"
                class="w-full flex items-center justify-center gap-2 bg-gradient-to-r from-red-500 to-rose-600 text-white py-4 rounded-2xl font-bold shadow-lg hover:from-red-600 hover:to-rose-700 transition-all">
                <i data-lucide="check-square" class="w-5 h-5"></i> Complete Meal & Close Order
              </button>
            </form>
          </div>
        </div>

      </div>

    <?php else: ?>
      <!-- MAIN DESKTOP ORDERING PORTAL WIDESCREEN GRID -->
      <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
        
        <!-- Left 2 Cols: Menu Search, Categories, and Dishes Grid -->
        <div class="lg:col-span-2 space-y-6">
          
          <!-- Filter & Search Controls Bar -->
          <div class="bg-white rounded-3xl p-6 shadow-sm border border-gray-100 space-y-4">
            <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
              <div>
                <h2 class="text-2xl font-bold font-playfair text-gray-800">Explore Culinary Delights</h2>
                <p class="text-xs text-gray-400 mt-0.5">Select items to add directly to your table cart</p>
              </div>

              <!-- Search Bar -->
              <div class="relative min-w-[280px]">
                <i data-lucide="search" class="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400"></i>
                <input type="text" id="menuSearch" placeholder="Search dishes by name…"
                  class="w-full pl-10 pr-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:border-indigo-500 focus:bg-white transition"
                  oninput="filterMenu()">
              </div>
            </div>

            <!-- Category Filter Tabs -->
            <div class="flex items-center gap-2 flex-wrap pt-2 border-t border-gray-100">
              <button class="cat-tab active" onclick="setCategory('all', this)">All Categories</button>
              <button class="cat-tab" onclick="setCategory('Starters', this)">Starters</button>
              <button class="cat-tab" onclick="setCategory('Main Course', this)">Main Course</button>
              <button class="cat-tab" onclick="setCategory('Breads', this)">Breads</button>
              <button class="cat-tab" onclick="setCategory('Desserts', this)">Desserts</button>
            </div>
          </div>

          <!-- Dishes Grid (Desktop 2-Column or 3-Column Grid) -->
          <div id="menuItems" class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-2 gap-6">
            <?php
            $stmt = $conn->prepare("SELECT id, name, price, image, category, quantity FROM menu_items WHERE quantity > 0 AND status = 'ready' ORDER BY category, name");
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows > 0) {
              while ($row = $result->fetch_assoc()):
            ?>
              <div class="menu-card bg-white rounded-3xl p-5 border border-gray-100 shadow-sm flex flex-col justify-between"
                   data-name="<?php echo strtolower(htmlspecialchars($row['name'])); ?>"
                   data-category="<?php echo htmlspecialchars($row['category']); ?>">
                <div>
                  <div class="relative mb-4">
                    <img src="<?php echo htmlspecialchars($row['image']); ?>" alt="<?php echo htmlspecialchars($row['name']); ?>"
                         class="w-full h-44 object-cover rounded-2xl"
                         onerror="this.src='images/placeholder.jpg'">
                    <span class="absolute top-3 right-3 text-xs font-bold bg-white/90 backdrop-blur-md text-indigo-600 px-3 py-1 rounded-full shadow-sm">
                      <?php echo htmlspecialchars($row['category']); ?>
                    </span>
                  </div>
                  <div class="flex items-start justify-between gap-2 mb-1">
                    <h3 class="font-bold text-gray-800 text-lg leading-snug"><?php echo htmlspecialchars($row['name']); ?></h3>
                    <span class="text-indigo-600 font-extrabold text-xl whitespace-nowrap">₹<?php echo number_format($row['price'], 2); ?></span>
                  </div>
                  <p class="text-xs text-gray-400 mb-4">In Stock: <?php echo htmlspecialchars($row['quantity']); ?> portions</p>
                </div>

                <div class="flex items-center gap-3 pt-3 border-t border-gray-50">
                  <div class="flex items-center gap-1.5 bg-gray-100 rounded-xl px-2 py-1">
                    <button class="qty-btn bg-white text-gray-700 shadow-sm text-base" onclick="adjustQty(this, -1)">−</button>
                    <input type="number" value="1" min="1" max="<?php echo $row['quantity']; ?>"
                           class="w-8 text-center text-sm font-bold bg-transparent border-none outline-none qty-input">
                    <button class="qty-btn bg-white text-gray-700 shadow-sm text-base" onclick="adjustQty(this, 1)">+</button>
                  </div>
                  <button onclick="addToCart(<?php echo $row['id']; ?>, this)"
                    class="flex-1 flex items-center justify-center gap-2 bg-gradient-to-r from-indigo-600 to-violet-600 text-white text-sm font-bold py-3 rounded-xl hover:from-indigo-700 hover:to-violet-700 shadow-md transition-all">
                    <i data-lucide="plus" class="w-4 h-4"></i> Add to Cart
                  </button>
                </div>
              </div>
            <?php endwhile; } else { ?>
              <p class="text-center text-gray-400 italic col-span-full py-12">No menu items available right now.</p>
            <?php } $stmt->close(); ?>
          </div>

          <div id="noMenuResults" class="hidden bg-white rounded-3xl p-12 text-center text-gray-400 italic">
            No dishes match your search criteria.
          </div>
        </div>

        <!-- Right 1 Col: Persistent Desktop Cart Sidebar -->
        <div class="space-y-6">
          <div class="bg-white rounded-3xl p-6 shadow-sm border border-gray-100 sticky top-28 space-y-6">
            <div class="flex items-center justify-between border-b border-gray-100 pb-4">
              <div class="flex items-center gap-2 text-xl font-bold text-gray-800">
                <i data-lucide="shopping-bag" class="text-indigo-600 w-6 h-6"></i>
                Your Table Order
              </div>
              <?php if (!empty($_SESSION['cart'])): ?>
                <span class="text-xs font-semibold text-amber-700 bg-amber-50 px-3 py-1 rounded-full border border-amber-200">
                  ~<?php echo $estimatedTime; ?> min prep
                </span>
              <?php endif; ?>
            </div>

            <!-- Cart Items List -->
            <ul id="cartItemsList" class="divide-y divide-gray-100 max-h-[380px] overflow-y-auto pr-1">
              <?php
              $cartTotal = 0;
              if (!empty($_SESSION['cart'])) {
                foreach ($_SESSION['cart'] as $id => $qty) {
                  $stmt = $conn->prepare("SELECT name, price FROM menu_items WHERE id = ?");
                  $stmt->bind_param("i", $id);
                  $stmt->execute();
                  $result = $stmt->get_result();
                  if ($item = $result->fetch_assoc()) {
                    $itemTotal = $item['price'] * $qty;
                    $cartTotal += $itemTotal;
                    echo "<li class='cart-row flex justify-between items-center py-3.5'>
                            <div>
                              <p class='font-bold text-gray-800 text-sm'>" . htmlspecialchars($item['name']) . "</p>
                              <p class='text-xs text-gray-400 mt-0.5'>Qty: $qty × ₹" . number_format($item['price'],2) . "</p>
                            </div>
                            <div class='flex items-center gap-3'>
                              <span class='font-bold text-gray-800'>₹" . number_format($itemTotal, 2) . "</span>
                              <button onclick=\"removeFromCart($id)\" class='w-7 h-7 rounded-lg bg-red-50 text-red-500 hover:bg-red-100 flex items-center justify-center text-xs font-bold transition'>×</button>
                            </div>
                          </li>";
                  }
                  $stmt->close();
                }
              } else {
                echo "<li class='text-center py-10'>
                        <div class='w-14 h-14 bg-gray-50 rounded-2xl flex items-center justify-center mx-auto mb-3 text-gray-300'>
                          <i data-lucide=\"shopping-cart\" class=\"w-7 h-7\"></i>
                        </div>
                        <p class='text-gray-500 font-semibold text-sm'>Your cart is empty</p>
                        <p class='text-gray-400 text-xs mt-1'>Add items from the menu to build your table order.</p>
                      </li>";
              }
              ?>
            </ul>

            <!-- Total Amount Card -->
            <?php if (!empty($_SESSION['cart'])): ?>
              <div class="pt-4 border-t border-gray-100 space-y-4">
                <div class="flex justify-between items-center">
                  <span class="text-gray-600 font-semibold">Total Payable Amount</span>
                  <span class="text-2xl font-extrabold text-indigo-600">₹<?php echo number_format($cartTotal, 2); ?></span>
                </div>

                <button onclick="openPaymentModal()"
                  class="w-full flex items-center justify-center gap-2 bg-gradient-to-r from-green-500 to-emerald-600 text-white py-4 rounded-2xl font-bold shadow-lg hover:from-green-600 hover:to-emerald-700 transition-all text-base">
                  <i data-lucide="check-circle-2" class="w-5 h-5"></i> Confirm Order & Pay
                </button>
              </div>
            <?php endif; ?>
          </div>
        </div>

      </div>
    <?php endif; ?>
  </main>

  <!-- ===== PAYMENT MODAL ===== -->
  <div id="paymentModal" class="fixed inset-0 hidden items-center justify-center z-50 modal-overlay" onclick="handleBackdropClick(event)">
    <div class="bg-white rounded-3xl p-8 shadow-2xl w-full max-w-md mx-4 relative modal-content" onclick="event.stopPropagation()">
      <div class="flex justify-between items-center mb-6 border-b border-gray-100 pb-4">
        <h3 class="text-2xl font-bold text-gray-800 font-playfair">Select Payment Method</h3>
        <button onclick="closeModal('paymentModal')" class="w-9 h-9 rounded-xl bg-gray-100 hover:bg-red-50 text-gray-500 hover:text-red-500 flex items-center justify-center transition">
          <i data-lucide="x" class="w-5 h-5"></i>
        </button>
      </div>

      <div class="bg-indigo-50 rounded-2xl p-4 mb-6 text-center border border-indigo-100">
        <p class="text-xs text-indigo-500 font-semibold mb-1 uppercase tracking-wider">Total Amount to Pay</p>
        <p class="text-3xl font-extrabold text-indigo-700">₹<?php echo number_format($cartTotal ?? 0, 2); ?></p>
        <p class="text-xs text-indigo-500 mt-1">Table Number <?php echo htmlspecialchars($tableNumber); ?></p>
      </div>

      <div class="space-y-3 mb-6">
        <?php foreach ([['UPI','smartphone','Pay instant via UPI QR Code'],['Cash','banknote','Pay cash to server at table'],['Card','credit-card','Pay via Card swipe terminal']] as [$val,$icon,$desc]): ?>
        <label class="flex items-center gap-4 p-4 rounded-2xl border-2 cursor-pointer transition hover:border-indigo-300 has-[:checked]:border-indigo-600 has-[:checked]:bg-indigo-50/60">
          <input type="radio" name="payment_method" value="<?php echo $val; ?>" <?php echo $val==='UPI'?'checked':''; ?> class="sr-only" onchange="updatePaymentUI()">
          <div class="w-10 h-10 rounded-xl bg-indigo-100 flex items-center justify-center shrink-0">
            <i data-lucide="<?php echo $icon; ?>" class="w-5 h-5 text-indigo-600"></i>
          </div>
          <div>
            <p class="font-bold text-gray-800 text-sm"><?php echo $val; ?></p>
            <p class="text-xs text-gray-400"><?php echo $desc; ?></p>
          </div>
        </label>
        <?php endforeach; ?>
      </div>

      <div id="upiQRContainer" class="hidden text-center mb-6 p-4 bg-gray-50 rounded-2xl border border-gray-100">
        <p class="text-xs font-semibold text-gray-500 mb-2 uppercase tracking-wider">Scan with PhonePe, GPay, or Paytm</p>
        <div id="upiQRCode" class="inline-block p-3 bg-white border border-gray-200 rounded-2xl shadow-sm"></div>
      </div>

      <button onclick="confirmOrder()"
        class="w-full flex items-center justify-center gap-2 bg-gradient-to-r from-green-500 to-emerald-600 text-white py-4 rounded-2xl font-bold shadow-lg hover:from-green-600 hover:to-emerald-700 transition-all text-base">
        <div class="btn-spinner" id="placeSpinner"></div>
        <i data-lucide="check-circle" class="w-5 h-5" id="placeIcon"></i>
        Place Table Order Now
      </button>
    </div>
  </div>
<?php endif; ?>

<footer class="bg-gray-900 text-gray-400 text-xs py-6 mt-12 border-t border-gray-800">
  <div class="max-w-7xl mx-auto px-6 flex flex-col sm:flex-row items-center justify-between gap-4">
    <p>© <?php echo date('Y'); ?> ARISE Smart Dining System. All rights reserved.</p>
    <div class="flex items-center gap-6 text-gray-500">
      <span>Table Ordering Portal</span>
      <span>•</span>
      <span>Authentic Indian Cuisine</span>
    </div>
  </div>
</footer>

<script>
  let currentOrderId = <?php echo isset($_SESSION['active_order_id']) ? $_SESSION['active_order_id'] : 'null'; ?>;
  let orderUpdateInterval;
  let activeCategory = 'all';

  function showToast(message, type = 'info') {
    const container = document.getElementById('toast-container');
    const toast = document.createElement('div');
    toast.className = `toast ${type}`;
    const icons = { success: 'check-circle', error: 'alert-circle', info: 'info' };
    toast.innerHTML = `<i data-lucide="${icons[type] || 'info'}" style="width:20px;height:20px;flex-shrink:0"></i><span>${message}</span>`;
    container.appendChild(toast);
    if (typeof lucide !== 'undefined') lucide.createIcons();
    setTimeout(() => { toast.remove(); }, 3500);
  }

  function adjustQty(btn, delta) {
    const input = btn.closest('.flex').querySelector('.qty-input');
    const val = parseInt(input.value) + delta;
    const max = parseInt(input.max) || 99;
    if (val >= 1 && val <= max) input.value = val;
  }

  function addToCart(itemId, btn) {
    const card = btn.closest('.menu-card');
    const qty = parseInt(card.querySelector('.qty-input')?.value || 1);
    fetch('', {
      method: 'POST',
      headers: {'Content-Type': 'application/x-www-form-urlencoded'},
      body: `action=add_to_cart&item_id=${itemId}&quantity=${qty}`
    })
    .then(r => r.json())
    .then(data => {
      if (data.status === 'success') {
        showToast(data.message, 'success');
        setTimeout(() => location.reload(), 800);
      } else {
        showToast(data.message || 'Failed to add item.', 'error');
      }
    });
  }

  function removeFromCart(itemId) {
    fetch('', {
      method: 'POST',
      headers: {'Content-Type': 'application/x-www-form-urlencoded'},
      body: `action=remove_from_cart&item_id=${itemId}`
    })
    .then(r => r.json())
    .then(data => {
      if (data.status === 'success') { showToast('Item removed', 'info'); setTimeout(() => location.reload(), 600); }
      else showToast(data.message, 'error');
    });
  }

  function filterMenu() {
    const q = document.getElementById('menuSearch')?.value.toLowerCase() || '';
    const cards = document.querySelectorAll('#menuItems .menu-card');
    let visible = 0;
    cards.forEach(card => {
      const name = card.dataset.name || '';
      const cat  = card.dataset.category || '';
      const matchSearch = name.includes(q);
      const matchCat = activeCategory === 'all' || cat === activeCategory;
      if (matchSearch && matchCat) { card.style.display = ''; visible++; }
      else card.style.display = 'none';
    });
    const noRes = document.getElementById('noMenuResults');
    if (noRes) noRes.classList.toggle('hidden', visible > 0);
  }

  function setCategory(cat, btn) {
    activeCategory = cat;
    document.querySelectorAll('.cat-tab').forEach(t => t.classList.remove('active'));
    btn.classList.add('active');
    filterMenu();
  }

  function openPaymentModal() {
    const modal = document.getElementById('paymentModal');
    modal.classList.remove('hidden');
    modal.classList.add('flex');
    updatePaymentUI();
    if (typeof lucide !== 'undefined') lucide.createIcons();
  }

  function updatePaymentUI() {
    const selected = document.querySelector('input[name="payment_method"]:checked')?.value;
    const qrBox = document.getElementById('upiQRContainer');
    if (selected === 'UPI') {
      qrBox.classList.remove('hidden');
      const container = document.getElementById('upiQRCode');
      container.innerHTML = '';
      const total = <?php echo json_encode($cartTotal ?? 0); ?>;
      new QRCode(container, {
        text: `upi://pay?pa=restaurant@upi&pn=ARISE&am=${total}&cu=INR&tn=Table<?php echo $tableNumber; ?>`,
        width: 140, height: 140,
        colorDark: '#1e1b4b', colorLight: '#ffffff',
        correctLevel: QRCode.CorrectLevel.H
      });
    } else {
      qrBox.classList.add('hidden');
    }
  }

  function confirmOrder() {
    const paymentMethod = document.querySelector('input[name="payment_method"]:checked').value;
    fetch('', {
      method: 'POST',
      headers: {'Content-Type': 'application/x-www-form-urlencoded'},
      body: `action=confirm_order&payment_method=${encodeURIComponent(paymentMethod)}`
    })
    .then(r => r.json())
    .then(data => {
      if (data.status === 'success') {
        showToast('Order placed successfully! 🎉', 'success');
        setTimeout(() => location.reload(), 1000);
      } else {
        showToast(data.message || 'Failed to place order.', 'error');
      }
    });
  }

  function closeModal(id) {
    const modal = document.getElementById(id);
    modal.classList.add('hidden');
    modal.classList.remove('flex');
  }

  function handleBackdropClick(e) {
    if (e.target.id === 'paymentModal') closeModal(e.target.id);
  }

  function getOrderStatus() {
    if (!currentOrderId) return;
    fetch('get_order_status.php?order_id=' + currentOrderId)
      .then(r => r.json())
      .then(orderData => {
        if (orderData.status !== 'success') return;
        const list = document.getElementById('activeOrderList');
        if (!list) return;
        let html = '', total = 0, readyCount = 0;
        orderData.items.forEach(item => {
          total += item.price * item.quantity;
          const ready = item.status === 'ready';
          if (ready) readyCount++;
          const badge = ready
            ? `<span class="inline-flex items-center gap-1 text-xs font-bold text-green-700 bg-green-50 px-3 py-1 rounded-full border border-green-200"><i data-lucide="check-circle" class="w-3.5 h-3.5"></i> Ready</span>`
            : `<span class="inline-flex items-center gap-1 text-xs font-bold text-amber-700 bg-amber-50 px-3 py-1 rounded-full border border-amber-200"><i data-lucide="clock" class="w-3.5 h-3.5"></i> Cooking</span>`;
          html += `<tr class="py-4">
            <td class="py-3.5 font-bold text-gray-800">${item.name}</td>
            <td class="py-3.5 text-center font-semibold text-gray-600">${item.quantity}</td>
            <td class="py-3.5 text-right font-bold text-gray-700">₹${(item.price * item.quantity).toFixed(2)}</td>
            <td class="py-3.5 text-right">${badge}</td>
          </tr>`;
        });
        list.innerHTML = html;
        const totalEl = document.getElementById('orderTotal');
        if (totalEl) totalEl.textContent = `₹${total.toFixed(2)}`;
        if (typeof lucide !== 'undefined') lucide.createIcons();
      });
  }

  window.onload = () => {
    if (typeof lucide !== 'undefined') lucide.createIcons();
    if (currentOrderId) {
      orderUpdateInterval = setInterval(getOrderStatus, 5000);
      <?php if (isset($activeOrder) && $activeOrder && $activeOrder['payment_method'] === 'UPI'): ?>
      const qrEl = document.getElementById('qrcode');
      if (qrEl) {
        new QRCode(qrEl, {
          text: `upi://pay?pa=restaurant@upi&pn=ARISE&am=<?php echo $activeOrder['total_price']; ?>&cu=INR&tn=Order${currentOrderId}`,
          width: 150, height: 150,
          colorDark: '#1e1b4b', colorLight: '#ffffff',
          correctLevel: QRCode.CorrectLevel.H
        });
      }
      <?php endif; ?>
    }
  };
</script>
</body>
</html>