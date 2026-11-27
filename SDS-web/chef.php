<?php
$host = 'localhost';
$user = 'root';
$pass = '';
$dbname = 'arise';

$conn = new mysqli($host, $user, $pass, $dbname);
if ($conn->connect_error) {
    error_log("Database connection failed: " . $conn->connect_error);
    die("Connection failed: " . $conn->connect_error);
}

$uploadDir = 'images/';
if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

$predefinedDishes = [
    'Dosa', 'Idli', 'Butter Chicken', 'Paneer Tikka', 'Garlic Naan',
    'Biryani', 'Dal Tadka', 'Chole Bhature', 'Samosa', 'Gulab Jamun', 'Chicken 65'
];

// ── AJAX HANDLERS ───────────────────────────────────────────────

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_menu_item') {
    $name     = trim($_POST['name'] ?? '');
    $price    = floatval($_POST['price'] ?? 0);
    $image    = trim($_POST['image'] ?? '');
    $category = trim($_POST['category'] ?? '');
    $quantity = intval($_POST['quantity'] ?? 0);
    $status   = $_POST['status'] ?? 'not_ready';

    $errors = [];
    if (!in_array($name, $predefinedDishes)) $errors[] = "Invalid dish name";
    if ($price <= 0)  $errors[] = "Price must be > 0";
    if (!$category)   $errors[] = "Category required";
    if ($quantity < 0) $errors[] = "Quantity cannot be negative";
    if (!in_array($status, ['ready', 'not_ready'])) $errors[] = "Invalid status";
    if (!$image || !preg_match('/^images\/[a-z0-9-]+\.(jpg|png|gif)$/', $image)) $errors[] = "Invalid image path";

    if (empty($errors)) {
        $stmt = $conn->prepare("INSERT INTO menu_items (name, price, image, category, quantity, status) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("sdssis", $name, $price, $image, $category, $quantity, $status);
        echo json_encode($stmt->execute()
            ? ['status' => 'success', 'message' => 'Menu item added successfully']
            : ['status' => 'error',   'message' => 'Failed to add menu item.']);
        $stmt->close();
    } else {
        echo json_encode(['status' => 'error', 'message' => implode(', ', $errors)]);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_menu_quantity') {
    $itemId   = intval($_POST['item_id'] ?? 0);
    $quantity = intval($_POST['quantity'] ?? -1);
    if ($itemId > 0 && $quantity >= 0) {
        $stmt = $conn->prepare("UPDATE menu_items SET quantity = ? WHERE id = ?");
        $stmt->bind_param("ii", $quantity, $itemId);
        echo json_encode($stmt->execute()
            ? ['status' => 'success', 'message' => 'Quantity updated']
            : ['status' => 'error',   'message' => 'Failed to update quantity.']);
        $stmt->close();
    } else {
        echo json_encode(['status' => 'error', 'message' => 'Invalid item ID or quantity.']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_menu_status') {
    $itemId = intval($_POST['item_id'] ?? 0);
    $status = $_POST['status'] ?? 'not_ready';
    if ($itemId && in_array($status, ['ready', 'not_ready'])) {
        $stmt = $conn->prepare("UPDATE menu_items SET status = ? WHERE id = ?");
        $stmt->bind_param("si", $status, $itemId);
        echo json_encode(($stmt->execute() && $stmt->affected_rows > 0)
            ? ['status' => 'success', 'message' => 'Status updated']
            : ['status' => 'error',   'message' => 'Failed to update status.']);
        $stmt->close();
    } else {
        echo json_encode(['status' => 'error', 'message' => 'Invalid data']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_menu_item') {
    $itemId = intval($_POST['item_id'] ?? 0);
    if ($itemId) {
        $stmt_check = $conn->prepare("SELECT COUNT(*) as count FROM order_items oi JOIN orders o ON oi.order_id = o.id WHERE oi.menu_item_id = ? AND o.status IN ('placed', 'paid')");
        $stmt_check->bind_param("i", $itemId);
        $stmt_check->execute();
        $row = $stmt_check->get_result()->fetch_assoc();
        $stmt_check->close();
        if ($row['count'] > 0) {
            echo json_encode(['status' => 'error', 'message' => 'Cannot delete: item is in an active order.']);
            exit;
        }
        $stmt_delete = $conn->prepare("DELETE FROM menu_items WHERE id = ?");
        $stmt_delete->bind_param("i", $itemId);
        echo json_encode(($stmt_delete->execute() && $stmt_delete->affected_rows > 0)
            ? ['status' => 'success', 'message' => 'Menu item deleted']
            : ['status' => 'error',   'message' => 'Failed to delete item.']);
        $stmt_delete->close();
    } else {
        echo json_encode(['status' => 'error', 'message' => 'Invalid ID']);
    }
    exit;
}

// Mark all items in an order ready
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'mark_order_ready') {
    $orderId = intval($_POST['order_id'] ?? 0);
    if ($orderId) {
        $stmt = $conn->prepare("UPDATE order_items SET status = 'ready' WHERE order_id = ?");
        $stmt->bind_param("i", $orderId);
        echo json_encode($stmt->execute()
            ? ['status' => 'success', 'message' => 'All items marked ready']
            : ['status' => 'error',   'message' => 'Failed.']);
        $stmt->close();
    } else {
        echo json_encode(['status' => 'error', 'message' => 'Invalid order ID']);
    }
    exit;
}

// JSON body handler for order item updates
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST['action'])) {
    $data = json_decode(file_get_contents('php://input'), true);
    if (json_last_error() === JSON_ERROR_NONE && isset($data['order_item_id'])) {
        header('Content-Type: application/json');
        $orderItemId = intval($data['order_item_id']);

        if (isset($data['status'])) {
            $status = $data['status'];
            if (!$orderItemId || $status !== 'ready') {
                echo json_encode(['status' => 'error', 'message' => 'Invalid data.']); exit;
            }
            $stmt = $conn->prepare("UPDATE order_items SET status = ? WHERE id = ?");
            $stmt->bind_param("si", $status, $orderItemId);
            echo json_encode(($stmt->execute() && $stmt->affected_rows > 0)
                ? ['status' => 'success', 'message' => 'Item marked ready.']
                : ['status' => 'error',   'message' => 'Failed.']);
            $stmt->close();
            exit;
        }

        if (isset($data['quantity'])) {
            $quantity = intval($data['quantity']);
            if (!$orderItemId || $quantity < 1) {
                echo json_encode(['status' => 'error', 'message' => 'Invalid data.']); exit;
            }
            $stmt = $conn->prepare("UPDATE order_items SET quantity = ? WHERE id = ?");
            $stmt->bind_param("ii", $quantity, $orderItemId);
            echo json_encode(($stmt->execute() && $stmt->affected_rows > 0)
                ? ['status' => 'success', 'message' => 'Quantity updated.']
                : ['status' => 'error',   'message' => 'Failed.']);
            $stmt->close();
            exit;
        }
    }
    echo json_encode(['status' => 'error', 'message' => 'Invalid request.']);
    exit;
}

// ── DATA QUERIES ─────────────────────────────────────────────────

// KPI stats
$kpi = [];
$r = $conn->query("SELECT COUNT(*) as c FROM orders WHERE status IN ('placed','paid')");
$kpi['active_orders'] = $r->fetch_assoc()['c'] ?? 0;

$r = $conn->query("SELECT COUNT(*) as c FROM order_items oi JOIN orders o ON oi.order_id=o.id WHERE o.status IN ('placed','paid') AND oi.status != 'ready'");
$kpi['pending_items'] = $r->fetch_assoc()['c'] ?? 0;

$r = $conn->query("SELECT COUNT(*) as c FROM menu_items");
$kpi['menu_count'] = $r->fetch_assoc()['c'] ?? 0;

$r = $conn->query("SELECT COALESCE(SUM(total_price),0) as rev FROM orders WHERE status='completed' AND DATE(created_at)=CURDATE()");
$row = $r->fetch_assoc();
$kpi['today_revenue'] = $row['rev'] ?? 0;

// Active orders grouped by table
$stmt_orders = $conn->prepare(
    "SELECT o.id AS OrderID, o.table_no AS TableNumber, o.created_at,
            oi.id AS OrderItemID, oi.quantity, oi.status AS ItemStatus,
            mi.name, mi.image
     FROM orders o
     JOIN order_items oi ON o.id = oi.order_id
     JOIN menu_items mi ON oi.menu_item_id = mi.id
     WHERE o.status IN ('placed','paid')
     ORDER BY o.table_no ASC, o.id DESC"
);
$stmt_orders->execute();
$orders_result = $stmt_orders->get_result();
$ordersByTable = [];
while ($row = $orders_result->fetch_assoc()) {
    $ordersByTable[$row['TableNumber']][$row['OrderID']]['items'][]    = $row;
    $ordersByTable[$row['TableNumber']][$row['OrderID']]['created_at'] = $row['created_at'];
}
$stmt_orders->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>ARISE - Chef Dashboard</title>
  <meta name="description" content="ARISE Chef Dashboard — Manage orders, menu, and kitchen operations.">
  <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@400;600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <script src="https://cdn.tailwindcss.com"></script>
  <script src="https://unpkg.com/lucide@latest/dist/umd/lucide.min.js"></script>
  <style>
    :root { --dark-bg: #0f0e17; }
    body { font-family: 'Inter', sans-serif; background: #f1f0f7; }
    .font-playfair { font-family: 'Playfair Display', serif; }

    .hero-bg {
      background: linear-gradient(135deg, #0a0015 0%, #1a0030 40%, #0f1a30 100%);
      position: relative; overflow: hidden;
    }
    .hero-bg::before {
      content: '';
      position: absolute; inset: 0;
      background: radial-gradient(ellipse at 20% 50%, rgba(168,85,247,0.15) 0%, transparent 55%),
                  radial-gradient(ellipse at 80% 30%, rgba(251,146,60,0.12) 0%, transparent 55%);
    }
    .hero-orb {
      position: absolute; border-radius: 50%;
      filter: blur(60px); opacity: 0.2;
      animation: float 9s ease-in-out infinite;
    }
    @keyframes float { 0%,100%{transform:translateY(0)} 50%{transform:translateY(-16px)} }

    .glass {
      background: rgba(255,255,255,0.06);
      backdrop-filter: blur(14px);
      border: 1px solid rgba(255,255,255,0.11);
    }

    /* KPI Cards */
    .kpi-card { transition: transform 0.2s, box-shadow 0.2s; }
    .kpi-card:hover { transform: translateY(-3px); box-shadow: 0 12px 28px rgba(0,0,0,0.1); }

    /* Pulse dot */
    .pulse-dot {
      width: 10px; height: 10px; border-radius: 50%;
      background: #22c55e;
      box-shadow: 0 0 0 0 rgba(34,197,94,0.6);
      animation: pulse 2s infinite;
    }
    @keyframes pulse {
      0%   { box-shadow: 0 0 0 0 rgba(34,197,94,0.6); }
      70%  { box-shadow: 0 0 0 8px rgba(34,197,94,0); }
      100% { box-shadow: 0 0 0 0 rgba(34,197,94,0); }
    }

    /* Toast */
    #toast-container { position:fixed; top:1.25rem; right:1.25rem; z-index:9999; display:flex; flex-direction:column; gap:0.5rem; }
    .toast {
      display:flex; align-items:center; gap:0.75rem;
      padding:0.875rem 1.25rem; border-radius:12px;
      font-size:0.9rem; font-weight:500;
      box-shadow:0 8px 32px rgba(0,0,0,0.18);
      animation:toastIn 0.35s cubic-bezier(0.34,1.56,0.64,1);
      min-width:260px; max-width:360px;
    }
    .toast.success { background:#f0fdf4; border:1.5px solid #86efac; color:#166534; }
    .toast.error   { background:#fff1f2; border:1.5px solid #fca5a5; color:#991b1b; }
    .toast.info    { background:#eff6ff; border:1.5px solid #93c5fd; color:#1e3a8a; }
    .toast-out { animation:toastOut 0.3s forwards; }
    @keyframes toastIn  { from{opacity:0;transform:translateX(60px)} to{opacity:1;transform:translateX(0)} }
    @keyframes toastOut { from{opacity:1;transform:translateX(0)} to{opacity:0;transform:translateX(60px)} }

    /* Table card */
    .table-card { transition: all 0.3s ease; }
    .table-card.has-orders { background-color:#f0fdf4; border-color:#16a34a; }
    .table-card.has-orders:hover { transform:translateY(-4px); box-shadow:0 16px 32px rgba(22,163,74,0.12); }
    .table-card.no-orders { opacity: 0.6; }

    /* Menu card hover */
    .menu-mgmt-card { transition: transform 0.2s, box-shadow 0.2s; }
    .menu-mgmt-card:hover { transform: translateY(-2px); box-shadow: 0 8px 20px rgba(0,0,0,0.08); }

    /* Smooth modal */
    .modal-overlay { background: rgba(0,0,0,0.6); backdrop-filter: blur(4px); }
    .modal-content { animation: slideUp 0.3s cubic-bezier(0.34,1.56,0.64,1); }
    @keyframes slideUp { from{opacity:0;transform:translateY(28px) scale(0.97)} to{opacity:1;transform:translateY(0) scale(1)} }
  </style>
</head>
<body class="min-h-screen text-gray-800">
<div id="toast-container"></div>

<!-- ── HERO ──────────────────────────────────────────────── -->
<div class="hero-bg w-full">
  <div class="hero-orb w-80 h-80 bg-violet-500" style="top:-10%;left:-5%"></div>
  <div class="hero-orb w-60 h-60 bg-orange-500" style="bottom:-5%;right:5%;animation-delay:4s"></div>

  <div class="w-full max-w-7xl mx-auto px-6 pt-8 pb-14 z-10 relative">
    <!-- Top nav row -->
    <div class="flex flex-wrap items-center justify-between gap-4 mb-8">
      <div class="flex items-center gap-3">
        <div class="w-11 h-11 rounded-2xl bg-gradient-to-br from-violet-500 to-orange-500 flex items-center justify-center shadow-lg">
          <i data-lucide="chef-hat" class="w-6 h-6 text-white"></i>
        </div>
        <div>
          <h1 class="text-xl font-bold text-white font-playfair">ARISE</h1>
          <p class="text-violet-300 text-xs">Chef Dashboard</p>
        </div>
      </div>
      <div class="flex items-center gap-2 flex-wrap">
        <a href="index.php" class="glass px-4 py-2 rounded-xl text-sm text-white flex items-center gap-2 hover:bg-white/10 transition">
          <i data-lucide="users" class="w-4 h-4 text-orange-300"></i> Customer View
        </a>
        <a href="log_waste.php" class="glass px-4 py-2 rounded-xl text-sm text-white flex items-center gap-2 hover:bg-white/10 transition">
          <i data-lucide="leaf" class="w-4 h-4 text-green-300"></i> Waste Dashboard
        </a>
        <div class="flex items-center gap-2 glass px-3 py-2 rounded-xl">
          <div class="pulse-dot"></div>
          <span class="text-white text-xs font-medium">Live</span>
        </div>
      </div>
    </div>
    <h2 class="text-4xl font-bold text-white font-playfair mb-1">Manage Orders & Menu</h2>
    <p class="text-slate-400 text-sm">Kitchen dashboard — prepare orders, manage inventory, track waste</p>
  </div>
</div>

<div class="w-full max-w-7xl mx-auto px-6 -mt-8 pb-12 space-y-6">

  <!-- ── KPI STATS BAR ─────────────────────────────────────── -->
  <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
    <?php
    $kpis = [
      ['label'=>'Active Orders',  'value'=>$kpi['active_orders'],  'icon'=>'clipboard-list', 'color'=>'indigo',  'bg'=>'from-indigo-500 to-violet-500'],
      ['label'=>'Pending Items',  'value'=>$kpi['pending_items'],  'icon'=>'clock',          'color'=>'amber',   'bg'=>'from-amber-400 to-orange-500'],
      ['label'=>'Menu Items',     'value'=>$kpi['menu_count'],     'icon'=>'book-open',      'color'=>'teal',    'bg'=>'from-teal-400 to-cyan-500'],
      ['label'=> "Today's Revenue", 'value'=>'₹'.number_format($kpi['today_revenue'],0), 'icon'=>'indian-rupee','color'=>'green','bg'=>'from-green-500 to-emerald-500'],
    ];
    foreach ($kpis as $k):
    ?>
    <div class="kpi-card bg-white rounded-2xl shadow-md p-5 flex items-center gap-4">
      <div class="w-12 h-12 rounded-2xl bg-gradient-to-br <?php echo $k['bg']; ?> flex items-center justify-center shadow-md shrink-0">
        <i data-lucide="<?php echo $k['icon']; ?>" class="w-6 h-6 text-white"></i>
      </div>
      <div>
        <p class="text-2xl font-bold text-gray-800"><?php echo $k['value']; ?></p>
        <p class="text-xs text-gray-500"><?php echo $k['label']; ?></p>
      </div>
    </div>
    <?php endforeach; ?>
  </div>

  <!-- ── ADD MENU ITEM ─────────────────────────────────────── -->
  <div class="bg-white rounded-2xl shadow-md p-6">
    <div class="flex items-center gap-2 text-xl font-bold text-gray-800 mb-5">
      <i data-lucide="plus-circle" class="text-indigo-500 w-6 h-6"></i>
      Add New Menu Item
    </div>
    <form id="addMenuForm" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 items-end">
      <input type="hidden" name="action" value="add_menu_item">
      <input type="hidden" id="image" name="image">
      <div>
        <label class="block text-sm font-medium text-gray-600 mb-1">Dish Name</label>
        <select id="name" name="name" required class="w-full p-2.5 border border-gray-200 rounded-xl text-sm focus:ring-2 focus:ring-indigo-300 focus:border-indigo-400 outline-none transition">
          <option value="">Select Dish…</option>
          <?php foreach ($predefinedDishes as $dish): ?>
            <option value="<?php echo htmlspecialchars($dish); ?>"><?php echo htmlspecialchars($dish); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="block text-sm font-medium text-gray-600 mb-1">Price (₹)</label>
        <input type="number" name="price" required min="0.01" step="0.01" placeholder="e.g. 250.00"
               class="w-full p-2.5 border border-gray-200 rounded-xl text-sm focus:ring-2 focus:ring-indigo-300 focus:border-indigo-400 outline-none transition">
      </div>
      <div>
        <label class="block text-sm font-medium text-gray-600 mb-1">Category</label>
        <select name="category" required class="w-full p-2.5 border border-gray-200 rounded-xl text-sm focus:ring-2 focus:ring-indigo-300 focus:border-indigo-400 outline-none transition">
          <option value="">Select…</option>
          <option>Starters</option><option>Main Course</option><option>Breads</option><option>Desserts</option>
        </select>
      </div>
      <div>
        <label class="block text-sm font-medium text-gray-600 mb-1">Quantity</label>
        <input type="number" name="quantity" required min="0" placeholder="e.g. 20"
               class="w-full p-2.5 border border-gray-200 rounded-xl text-sm focus:ring-2 focus:ring-indigo-300 focus:border-indigo-400 outline-none transition">
      </div>
      <div>
        <label class="block text-sm font-medium text-gray-600 mb-1">Initial Status</label>
        <select name="status" required class="w-full p-2.5 border border-gray-200 rounded-xl text-sm focus:ring-2 focus:ring-indigo-300 focus:border-indigo-400 outline-none transition">
          <option value="not_ready">Not Ready</option>
          <option value="ready">Ready</option>
        </select>
      </div>
      <div>
        <button type="submit" class="w-full bg-gradient-to-r from-indigo-600 to-violet-600 text-white py-2.5 rounded-xl font-semibold shadow-md hover:from-indigo-700 hover:to-violet-700 transition">
          Add Item
        </button>
      </div>
    </form>
  </div>

  <!-- ── MANAGE MENU ITEMS ─────────────────────────────────── -->
  <div class="bg-white rounded-2xl shadow-md p-6">
    <div class="flex items-center gap-2 text-xl font-bold text-gray-800 mb-5">
      <i data-lucide="book-marked" class="text-indigo-500 w-6 h-6"></i>
      Manage Menu Items
    </div>
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-5">
      <?php
      $stmt_menu = $conn->prepare("SELECT id, name, price, image, category, quantity, status FROM menu_items ORDER BY name ASC");
      $stmt_menu->execute();
      $result_menu = $stmt_menu->get_result();
      if ($result_menu->num_rows > 0) {
        while ($row = $result_menu->fetch_assoc()):
          $isReady = $row['status'] === 'ready';
      ?>
      <div class="menu-mgmt-card p-4 rounded-2xl border border-gray-100 shadow-sm flex flex-col bg-gray-50">
        <div class="relative">
          <img src="<?php echo htmlspecialchars($row['image']); ?>" alt="<?php echo htmlspecialchars($row['name']); ?>"
               class="w-full h-36 object-cover rounded-xl mb-3" onerror="this.src='images/placeholder.jpg'">
          <span class="absolute top-2 left-2 text-xs font-semibold px-2.5 py-1 rounded-full
                       <?php echo $isReady ? 'bg-green-500 text-white' : 'bg-red-400 text-white'; ?>">
            <?php echo $isReady ? '● Ready' : '○ Not Ready'; ?>
          </span>
        </div>
        <h4 class="font-bold text-gray-800"><?php echo htmlspecialchars($row['name']); ?></h4>
        <p class="text-indigo-600 font-bold mt-0.5">₹<?php echo number_format($row['price'], 2); ?></p>
        <p class="text-xs text-gray-400 mb-3"><?php echo htmlspecialchars($row['category']); ?></p>

        <div class="flex items-center gap-2 mb-3">
          <label class="text-xs font-semibold text-gray-600">Stock:</label>
          <input type="number" id="quantity-<?php echo $row['id']; ?>" value="<?php echo $row['quantity']; ?>"
                 min="0" class="w-16 text-center border border-gray-200 rounded-lg text-sm p-1.5 focus:outline-none focus:ring-2 focus:ring-indigo-200">
          <button onclick="updateMenuQuantity(<?php echo $row['id']; ?>)"
                  class="text-xs bg-indigo-100 hover:bg-indigo-200 text-indigo-700 px-2.5 py-1.5 rounded-lg font-semibold transition">Save</button>
        </div>

        <div class="flex gap-2 mt-auto">
          <button onclick="toggleMenuStatus(<?php echo $row['id']; ?>, '<?php echo $isReady ? 'not_ready' : 'ready'; ?>')"
            class="flex-1 text-xs text-white px-3 py-2 rounded-xl font-semibold transition
                   <?php echo $isReady ? 'bg-amber-500 hover:bg-amber-600' : 'bg-green-500 hover:bg-green-600'; ?>">
            <?php echo $isReady ? 'Mark Not Ready' : 'Mark Ready'; ?>
          </button>
          <button onclick="deleteMenuItem(<?php echo $row['id']; ?>, '<?php echo htmlspecialchars(addslashes($row['name'])); ?>')"
            class="flex-1 text-xs bg-red-500 hover:bg-red-600 text-white px-3 py-2 rounded-xl font-semibold transition">
            Delete
          </button>
        </div>
      </div>
      <?php endwhile; } else { ?>
        <p class="col-span-full text-center text-gray-400 italic py-10">No menu items yet. Add one above!</p>
      <?php } $stmt_menu->close(); ?>
    </div>
  </div>

  <!-- ── ACTIVE ORDERS BY TABLE ─────────────────────────────── -->
  <div class="bg-white rounded-2xl shadow-md p-6">
    <div class="flex items-center justify-between mb-5">
      <div class="flex items-center gap-2 text-xl font-bold text-gray-800">
        <i data-lucide="cooking-pot" class="text-indigo-500 w-6 h-6"></i>
        Active Orders by Table
        <span class="ml-2 text-sm font-normal text-gray-400">(auto-refreshes every 10s)</span>
      </div>
      <div class="flex items-center gap-2">
        <div class="pulse-dot"></div>
        <span class="text-xs text-green-600 font-semibold">Live</span>
      </div>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-5" id="ordersGrid">
      <?php
      for ($i = 1; $i <= 10; $i++):
        $tableHasOrders = isset($ordersByTable[$i]) && !empty($ordersByTable[$i]);
        $cardClass = $tableHasOrders ? 'border-green-500 has-orders' : 'border-gray-200 no-orders';
      ?>
      <div class="table-card p-5 bg-white rounded-2xl shadow-sm border-2 <?php echo $cardClass; ?>">
        <div class="flex items-center justify-between mb-3">
          <div class="flex items-center gap-2">
            <?php if ($tableHasOrders): ?>
              <div class="pulse-dot"></div>
            <?php endif; ?>
            <i data-lucide="table-2" class="w-5 h-5 text-indigo-500"></i>
            <h3 class="font-bold text-gray-800">Table <?php echo $i; ?></h3>
          </div>
          <?php if ($tableHasOrders): ?>
            <span class="text-xs font-semibold bg-green-100 text-green-700 px-2 py-0.5 rounded-full">Active</span>
          <?php else: ?>
            <span class="text-xs font-semibold bg-gray-100 text-gray-400 px-2 py-0.5 rounded-full">Free</span>
          <?php endif; ?>
        </div>

        <?php if ($tableHasOrders): ?>
          <?php foreach ($ordersByTable[$i] as $orderId => $orderData): ?>
            <?php
            $createdAt = $orderData['created_at'];
            $minutesAgo = max(0, (int)round((time() - strtotime($createdAt)) / 60));
            $items = $orderData['items'];
            $allReady = !in_array('not_ready', array_column($items, 'ItemStatus'));
            ?>
            <div class="mb-3">
              <div class="flex items-center justify-between mb-2 pb-2 border-b border-gray-100">
                <span class="text-xs font-bold text-gray-600">Order #<?php echo $orderId; ?></span>
                <span class="text-xs text-amber-600 flex items-center gap-1">
                  <i data-lucide="clock" class="w-3 h-3"></i>
                  <?php echo $minutesAgo; ?> min ago
                </span>
              </div>
              <ul class="divide-y divide-gray-100 mb-3">
                <?php foreach ($items as $item): ?>
                <li class="py-2.5 flex items-center justify-between">
                  <div class="flex items-center gap-2">
                    <img src="<?php echo htmlspecialchars($item['image']); ?>" alt=""
                         class="w-10 h-10 rounded-lg object-cover" onerror="this.src='images/placeholder.jpg'">
                    <div>
                      <p class="text-sm font-semibold text-gray-800 leading-tight"><?php echo htmlspecialchars($item['name']); ?></p>
                      <p class="text-xs text-gray-400">Qty: <?php echo $item['quantity']; ?></p>
                    </div>
                  </div>
                  <button onclick="markItemReady(<?php echo $item['OrderItemID']; ?>, this)"
                    class="text-xs font-semibold px-2.5 py-1 rounded-full transition
                           <?php echo $item['ItemStatus'] === 'ready'
                             ? 'bg-green-500 text-white cursor-default'
                             : 'bg-indigo-100 text-indigo-700 hover:bg-indigo-200'; ?>"
                    <?php echo $item['ItemStatus'] === 'ready' ? 'disabled' : ''; ?>>
                    <?php echo $item['ItemStatus'] === 'ready' ? '✓ Ready' : 'Mark Ready'; ?>
                  </button>
                </li>
                <?php endforeach; ?>
              </ul>
              <?php if (!$allReady): ?>
              <button onclick="markOrderReady(<?php echo $orderId; ?>, this)"
                class="w-full text-xs font-bold bg-gradient-to-r from-green-500 to-emerald-600 text-white py-2 rounded-xl hover:from-green-600 hover:to-emerald-700 transition flex items-center justify-center gap-1.5">
                <i data-lucide="check-check" class="w-3.5 h-3.5"></i> Mark All Ready
              </button>
              <?php else: ?>
              <div class="text-center text-xs font-semibold text-green-600 bg-green-50 py-2 rounded-xl border border-green-200">
                ✓ All Items Ready
              </div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        <?php else: ?>
          <p class="text-center text-gray-400 italic text-sm py-6">No active orders</p>
        <?php endif; ?>
      </div>
      <?php endfor; ?>
    </div>
  </div>

  <!-- ── WASTE MANAGEMENT LINK ─────────────────────────────── -->
  <div class="bg-gradient-to-r from-green-50 to-emerald-50 rounded-2xl p-6 border border-green-200 flex items-center justify-between flex-wrap gap-4">
    <div>
      <h3 class="flex items-center gap-2 text-lg font-bold text-green-800 mb-1">
        <i data-lucide="leaf" class="w-5 h-5"></i> Waste Management
      </h3>
      <p class="text-sm text-green-600">Track, log, and analyze food waste with advanced analytics.</p>
    </div>
    <a href="log_waste.php" class="inline-flex items-center gap-2 bg-gradient-to-r from-green-600 to-emerald-600 text-white px-6 py-3 rounded-xl font-semibold shadow-md hover:from-green-700 hover:to-emerald-700 transition">
      <i data-lucide="bar-chart-3" class="w-4 h-4"></i> Open Waste Dashboard
    </a>
  </div>

</div>

<footer class="w-full max-w-7xl mx-auto px-6 py-6 text-center text-gray-400 text-xs">
  © <?php echo date("Y"); ?> ARISE Smart Dining System. All rights reserved.
</footer>

<script>
  if (typeof lucide !== 'undefined') lucide.createIcons();

  // ── TOAST ───────────────────────────────────────────────────
  function showToast(message, type = 'info') {
    const container = document.getElementById('toast-container');
    const toast = document.createElement('div');
    toast.className = `toast ${type}`;
    const icons = { success: 'check-circle', error: 'alert-circle', info: 'info' };
    toast.innerHTML = `<i data-lucide="${icons[type]||'info'}" style="width:18px;height:18px;flex-shrink:0"></i><span>${message}</span>`;
    container.appendChild(toast);
    if (typeof lucide !== 'undefined') lucide.createIcons();
    setTimeout(() => { toast.classList.add('toast-out'); setTimeout(() => toast.remove(), 350); }, 3500);
  }

  // ── DISH NAME → IMAGE PATH ──────────────────────────────────
  document.getElementById('name').addEventListener('change', function() {
    const dishName = this.value;
    document.getElementById('image').value = dishName
      ? `images/${dishName.toLowerCase().replace(/\s+/g, '-')}.jpg` : '';
  });

  // ── ADD MENU ITEM ───────────────────────────────────────────
  document.getElementById('addMenuForm').addEventListener('submit', function(e) {
    e.preventDefault();
    fetch('', { method: 'POST', body: new FormData(this) })
      .then(r => r.json())
      .then(data => {
        showToast(data.message, data.status);
        if (data.status === 'success') setTimeout(() => location.reload(), 1500);
      }).catch(() => showToast('Network error.', 'error'));
  });

  function updateMenuQuantity(itemId) {
    const qty = parseInt(document.getElementById(`quantity-${itemId}`).value);
    if (qty < 0) { showToast('Quantity cannot be negative.', 'error'); return; }
    fetch('', { method: 'POST', headers: {'Content-Type':'application/x-www-form-urlencoded'},
      body: `action=update_menu_quantity&item_id=${itemId}&quantity=${qty}` })
      .then(r => r.json())
      .then(data => showToast(data.message, data.status))
      .catch(() => showToast('Network error.', 'error'));
  }

  function toggleMenuStatus(itemId, newStatus) {
    fetch('', { method: 'POST', headers: {'Content-Type':'application/x-www-form-urlencoded'},
      body: `action=update_menu_status&item_id=${itemId}&status=${newStatus}` })
      .then(r => r.json())
      .then(data => {
        showToast(data.message, data.status);
        if (data.status === 'success') setTimeout(() => location.reload(), 1200);
      }).catch(() => showToast('Network error.', 'error'));
  }

  function deleteMenuItem(itemId, itemName) {
    if (!confirm(`Delete "${itemName}"? This cannot be undone.`)) return;
    fetch('', { method: 'POST', headers: {'Content-Type':'application/x-www-form-urlencoded'},
      body: `action=delete_menu_item&item_id=${itemId}` })
      .then(r => r.json())
      .then(data => {
        showToast(data.message, data.status);
        if (data.status === 'success') setTimeout(() => location.reload(), 1200);
      }).catch(() => showToast('Network error.', 'error'));
  }

  function markItemReady(orderItemId, btn) {
    fetch('', { method: 'POST', headers: {'Content-Type':'application/json'},
      body: JSON.stringify({ order_item_id: orderItemId, status: 'ready' }) })
      .then(r => r.json())
      .then(data => {
        if (data.status === 'success') {
          btn.textContent = '✓ Ready';
          btn.disabled = true;
          btn.className = 'text-xs font-semibold px-2.5 py-1 rounded-full bg-green-500 text-white cursor-default';
          showToast('Item marked ready!', 'success');
        } else showToast(data.message, 'error');
      }).catch(() => showToast('Network error.', 'error'));
  }

  function markOrderReady(orderId, btn) {
    btn.disabled = true;
    btn.innerHTML = '<i data-lucide="loader" style="width:14px;height:14px;animation:spin 0.6s linear infinite;display:inline-block"></i> Updating…';
    if (typeof lucide !== 'undefined') lucide.createIcons();
    fetch('', { method: 'POST', headers: {'Content-Type':'application/x-www-form-urlencoded'},
      body: `action=mark_order_ready&order_id=${orderId}` })
      .then(r => r.json())
      .then(data => {
        showToast(data.message, data.status);
        if (data.status === 'success') setTimeout(() => location.reload(), 1000);
        else { btn.disabled = false; btn.textContent = 'Mark All Ready'; }
      }).catch(() => { showToast('Network error.', 'error'); btn.disabled = false; });
  }

  // ── AUTO REFRESH ORDERS (10s) ───────────────────────────────
  let previousOrderCount = <?php echo array_sum(array_map('count', $ordersByTable)); ?>;
  setInterval(() => {
    // Light refresh: reload page silently to get latest orders
    const url = new URL(window.location.href);
    fetch(url.toString())
      .then(r => r.text())
      .then(html => {
        const parser = new DOMParser();
        const doc = parser.parseFromString(html, 'text/html');
        const newGrid = doc.getElementById('ordersGrid');
        const currentGrid = document.getElementById('ordersGrid');
        if (newGrid && currentGrid) {
          currentGrid.innerHTML = newGrid.innerHTML;
          if (typeof lucide !== 'undefined') lucide.createIcons();
        }
        // Also refresh KPI cards
        const newKpis = doc.querySelectorAll('.kpi-card p.text-2xl');
        const curKpis = document.querySelectorAll('.kpi-card p.text-2xl');
        newKpis.forEach((el,i) => { if(curKpis[i]) curKpis[i].textContent = el.textContent; });
      });
  }, 10000);

  // @keyframes spin for loader icon
  const style = document.createElement('style');
  style.textContent = '@keyframes spin { to { transform: rotate(360deg); } }';
  document.head.appendChild(style);
</script>
</body>
</html>