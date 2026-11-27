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

// ── EXPORT CSV ──────────────────────────────────────────────────
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $periodDays = isset($_GET['period']) && in_array($_GET['period'], [1,7,30]) ? intval($_GET['period']) : 7;
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="arise_waste_report_'.date('Y-m-d').'.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Date', 'Food Item', 'Quantity Wasted', 'Reason', 'Estimated Cost (₹)']);
    $stmt = $conn->prepare("SELECT fw.waste_date, mi.name, fw.quantity, fw.reason, (fw.quantity * mi.price) as cost
                             FROM food_waste fw
                             JOIN menu_items mi ON fw.menu_item_id = mi.id
                             WHERE fw.waste_date >= DATE_SUB(NOW(), INTERVAL ? DAY)
                             ORDER BY fw.waste_date DESC");
    $stmt->bind_param("i", $periodDays);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        fputcsv($out, [
            date('d M Y, H:i', strtotime($row['waste_date'])),
            $row['name'],
            $row['quantity'],
            ucfirst(str_replace('_', ' ', $row['reason'])),
            number_format($row['cost'], 2)
        ]);
    }
    fclose($out);
    exit;
}

// ── DELETE WASTE ENTRY ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_waste') {
    $wasteId = intval($_POST['waste_id'] ?? 0);
    if ($wasteId > 0) {
        $stmt = $conn->prepare("DELETE FROM food_waste WHERE id = ?");
        $stmt->bind_param("i", $wasteId);
        echo json_encode($stmt->execute() && $stmt->affected_rows > 0
            ? ['status' => 'success', 'message' => 'Waste entry deleted']
            : ['status' => 'error',   'message' => 'Failed to delete entry']);
        $stmt->close();
    } else {
        echo json_encode(['status' => 'error', 'message' => 'Invalid ID']);
    }
    exit;
}

// ── LOG WASTE (supports AJAX) ───────────────────────────────────
$isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'log_food_waste') {
    $menu_item_id = intval($_POST['menu_item_id'] ?? 0);
    $quantity     = intval($_POST['quantity'] ?? 0);
    $reason       = $_POST['reason'] ?? '';

    $errors = [];
    if ($menu_item_id <= 0) $errors[] = "Invalid menu item";
    if ($quantity <= 0)     $errors[] = "Quantity must be > 0";
    if (!in_array($reason, ['overproduction','spoilage','preparation_error','other'])) $errors[] = "Invalid reason";

    if (empty($errors)) {
        $stmt_insert = $conn->prepare("INSERT INTO food_waste (menu_item_id, quantity, reason, waste_date) VALUES (?, ?, ?, NOW())");
        $stmt_insert->bind_param("iis", $menu_item_id, $quantity, $reason);
        if ($stmt_insert->execute()) {
            $stmt_update = $conn->prepare("UPDATE menu_items SET quantity = GREATEST(quantity - ?, 0) WHERE id = ?");
            $stmt_update->bind_param("ii", $quantity, $menu_item_id);
            $stmt_update->execute();
            $stmt_update->close();
            $message = "Food waste logged successfully ✓";
            $status  = "success";
        } else {
            $message = "Failed to log waste: " . $stmt_insert->error;
            $status  = "error";
        }
        $stmt_insert->close();
    } else {
        $message = implode(', ', $errors);
        $status  = "error";
    }
    if ($isAjax) { echo json_encode(['status' => $status, 'message' => $message]); exit; }
}

// ── TIME PERIOD ─────────────────────────────────────────────────
$validPeriods = [1, 7, 30];
$periodDays   = isset($_GET['period']) && in_array($_GET['period'], $validPeriods) ? intval($_GET['period']) : 7;

// ── ADVANCED CHART DATA ─────────────────────────────────────────
function getAdvancedWasteData($conn, $intervalDays) {
    $sql = "SELECT fw.reason, mi.name as food_name,
                   SUM(fw.quantity) as total_quantity,
                   SUM(fw.quantity * mi.price) as total_cost
            FROM food_waste fw
            JOIN menu_items mi ON fw.menu_item_id = mi.id
            WHERE fw.waste_date >= DATE_SUB(NOW(), INTERVAL ? DAY)
            GROUP BY fw.reason, mi.name
            ORDER BY fw.reason, total_quantity DESC";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $intervalDays);
    $stmt->execute();
    $result = $stmt->get_result();

    $rawData = []; $totalWasteCost = 0;
    while ($row = $result->fetch_assoc()) { $rawData[] = $row; $totalWasteCost += $row['total_cost']; }
    $stmt->close();

    $reasons = []; $foods = []; $processedData = [];
    foreach ($rawData as $row) {
        $reasons[$row['reason']] = true;
        $foods[$row['food_name']] = true;
        $processedData[$row['reason']][$row['food_name']] = $row['total_quantity'];
    }
    $reasonLabels = array_keys($reasons);
    $foodLabels   = array_keys($foods);
    $colorPalette = ['#ef4444','#f97316','#eab308','#22c55e','#3b82f6','#8b5cf6','#ec4899','#78716c'];
    $foodColors = [];
    foreach ($foodLabels as $i => $food) $foodColors[$food] = $colorPalette[$i % count($colorPalette)];

    $datasets = [];
    foreach ($foodLabels as $food) {
        $dataPoints = [];
        foreach ($reasonLabels as $reason) $dataPoints[] = $processedData[$reason][$food] ?? 0;
        $datasets[] = ['label' => $food, 'data' => $dataPoints, 'backgroundColor' => $foodColors[$food]];
    }

    // Donut: waste by reason
    $donut = [];
    foreach ($reasons as $reason => $_) {
        $total = array_sum(array_column(array_filter($rawData, fn($r) => $r['reason'] === $reason), 'total_quantity'));
        $donut['labels'][] = ucfirst(str_replace('_', ' ', $reason));
        $donut['data'][]   = $total;
    }
    $donut['colors'] = ['#ef4444','#f97316','#eab308','#22c55e','#3b82f6','#8b5cf6'];

    return [
        'labels'   => array_map(fn($r) => ucfirst(str_replace('_', ' ', $r)), $reasonLabels),
        'datasets' => $datasets,
        'totalCost'=> $totalWasteCost,
        'donut'    => $donut,
    ];
}

$chartData = getAdvancedWasteData($conn, $periodDays);

// ── KPI STATS ───────────────────────────────────────────────────
$kpi = [];
$kpi['total_cost'] = $chartData['totalCost'];

$r = $conn->prepare("SELECT mi.name, SUM(fw.quantity) as total FROM food_waste fw JOIN menu_items mi ON fw.menu_item_id = mi.id WHERE fw.waste_date >= DATE_SUB(NOW(), INTERVAL ? DAY) GROUP BY mi.name ORDER BY total DESC LIMIT 1");
$r->bind_param("i", $periodDays);
$r->execute();
$row = $r->get_result()->fetch_assoc();
$kpi['most_wasted'] = $row ? $row['name'] : '—';
$r->close();

$r = $conn->prepare("SELECT reason, SUM(quantity) as total FROM food_waste WHERE waste_date >= DATE_SUB(NOW(), INTERVAL ? DAY) GROUP BY reason ORDER BY total DESC LIMIT 1");
$r->bind_param("i", $periodDays);
$r->execute();
$row = $r->get_result()->fetch_assoc();
$kpi['top_reason'] = $row ? ucfirst(str_replace('_', ' ', $row['reason'])) : '—';
$r->close();

$r = $conn->prepare("SELECT COUNT(*) as c FROM food_waste WHERE waste_date >= DATE_SUB(NOW(), INTERVAL ? DAY)");
$r->bind_param("i", $periodDays);
$r->execute();
$kpi['total_entries'] = $r->get_result()->fetch_assoc()['c'] ?? 0;
$r->close();

// ── WASTE HISTORY (last 10) ─────────────────────────────────────
$stmt_hist = $conn->prepare(
    "SELECT fw.id, fw.waste_date, fw.quantity, fw.reason, mi.name, (fw.quantity * mi.price) as cost
     FROM food_waste fw
     JOIN menu_items mi ON fw.menu_item_id = mi.id
     ORDER BY fw.waste_date DESC
     LIMIT 10"
);
$stmt_hist->execute();
$wasteHistory = $stmt_hist->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt_hist->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>ARISE - Waste Analysis Dashboard</title>
  <meta name="description" content="ARISE Waste Dashboard — Log and analyze food waste with advanced analytics.">
  <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@400;600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <script src="https://cdn.tailwindcss.com"></script>
  <script src="https://unpkg.com/lucide@latest/dist/umd/lucide.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
  <style>
    body { font-family: 'Inter', sans-serif; background: #f0fdf4; }
    .font-playfair { font-family: 'Playfair Display', serif; }

    .hero-bg {
      background: linear-gradient(135deg, #052e16 0%, #064e3b 45%, #0a3a2a 100%);
      position: relative; overflow: hidden;
    }
    .hero-bg::before {
      content: '';
      position: absolute; inset: 0;
      background: radial-gradient(ellipse at 25% 60%, rgba(34,197,94,0.15) 0%, transparent 60%),
                  radial-gradient(ellipse at 75% 20%, rgba(20,184,166,0.12) 0%, transparent 55%);
    }
    .hero-orb { position:absolute; border-radius:50%; filter:blur(60px); opacity:0.22; animation:float 9s ease-in-out infinite; }
    @keyframes float { 0%,100%{transform:translateY(0)} 50%{transform:translateY(-16px)} }

    .glass { background:rgba(255,255,255,0.07); backdrop-filter:blur(14px); border:1px solid rgba(255,255,255,0.12); }

    /* Period tabs */
    .period-btn { transition:all 0.2s; }
    .period-btn.active { background:#16a34a; color:#fff; box-shadow:0 4px 12px rgba(22,163,74,0.3); transform:translateY(-1px); }

    /* KPI */
    .kpi-card { transition:transform 0.2s, box-shadow 0.2s; }
    .kpi-card:hover { transform:translateY(-3px); box-shadow:0 12px 28px rgba(0,0,0,0.1); }

    /* Toast */
    #toast-container { position:fixed; top:1.25rem; right:1.25rem; z-index:9999; display:flex; flex-direction:column; gap:0.5rem; }
    .toast {
      display:flex; align-items:center; gap:0.75rem;
      padding:0.875rem 1.25rem; border-radius:12px;
      font-size:0.9rem; font-weight:500;
      box-shadow:0 8px 32px rgba(0,0,0,0.15);
      animation:toastIn 0.35s cubic-bezier(0.34,1.56,0.64,1);
      min-width:260px; max-width:360px;
    }
    .toast.success { background:#f0fdf4; border:1.5px solid #86efac; color:#166534; }
    .toast.error   { background:#fff1f2; border:1.5px solid #fca5a5; color:#991b1b; }
    .toast.info    { background:#eff6ff; border:1.5px solid #93c5fd; color:#1e3a8a; }
    .toast-out { animation:toastOut 0.3s forwards; }
    @keyframes toastIn  { from{opacity:0;transform:translateX(60px)} to{opacity:1;transform:translateX(0)} }
    @keyframes toastOut { from{opacity:1;transform:translateX(0)} to{opacity:0;transform:translateX(60px)} }

    /* Table rows */
    tbody tr:hover { background:#f0fdf4; }
    .reason-badge { font-size:0.7rem; font-weight:600; padding:0.25rem 0.6rem; border-radius:9999px; }
  </style>
</head>
<body class="min-h-screen text-gray-800">
<div id="toast-container"></div>

<!-- ── HERO ────────────────────────────────────────────────── -->
<div class="hero-bg w-full">
  <div class="hero-orb w-80 h-80 bg-green-400" style="top:-10%;left:-5%"></div>
  <div class="hero-orb w-60 h-60 bg-teal-500" style="bottom:-5%;right:5%;animation-delay:4s"></div>

  <div class="w-full max-w-7xl mx-auto px-6 pt-8 pb-14 z-10 relative">
    <div class="flex flex-wrap items-center justify-between gap-4 mb-8">
      <div class="flex items-center gap-3">
        <div class="w-11 h-11 rounded-2xl bg-gradient-to-br from-green-500 to-teal-500 flex items-center justify-center shadow-lg">
          <i data-lucide="leaf" class="w-6 h-6 text-white"></i>
        </div>
        <div>
          <h1 class="text-xl font-bold text-white font-playfair">ARISE</h1>
          <p class="text-green-300 text-xs">Waste Analytics</p>
        </div>
      </div>
      <div class="flex items-center gap-2">
        <a href="chef.php" class="glass px-4 py-2 rounded-xl text-sm text-white flex items-center gap-2 hover:bg-white/10 transition">
          <i data-lucide="chef-hat" class="w-4 h-4 text-orange-300"></i> Chef Dashboard
        </a>
        <a href="index.php" class="glass px-4 py-2 rounded-xl text-sm text-white flex items-center gap-2 hover:bg-white/10 transition">
          <i data-lucide="users" class="w-4 h-4 text-green-300"></i> Customer View
        </a>
      </div>
    </div>
    <h2 class="text-4xl font-bold text-white font-playfair mb-1">Turn Waste Into Insight</h2>
    <p class="text-green-300 text-sm mt-1">Log waste and visualize financial impact with advanced analytics.</p>
  </div>
</div>

<div class="w-full max-w-7xl mx-auto px-6 -mt-8 pb-12 space-y-6">

  <!-- ── KPI STATS ─────────────────────────────────────────── -->
  <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
    <?php
    $kpis = [
      ['label'=>'Total Waste Cost',  'value'=>'₹'.number_format($kpi['total_cost'],2),  'icon'=>'indian-rupee', 'bg'=>'from-red-500 to-rose-600'],
      ['label'=>'Most Wasted Item',  'value'=>$kpi['most_wasted'],                       'icon'=>'trending-up',  'bg'=>'from-orange-400 to-amber-500'],
      ['label'=>'Top Reason',        'value'=>$kpi['top_reason'],                        'icon'=>'alert-triangle','bg'=>'from-yellow-400 to-orange-400'],
      ['label'=>'Total Log Entries', 'value'=>$kpi['total_entries'],                     'icon'=>'clipboard-list','bg'=>'from-teal-500 to-cyan-500'],
    ];
    foreach ($kpis as $k):
    ?>
    <div class="kpi-card bg-white rounded-2xl shadow-md p-5 flex items-start gap-4">
      <div class="w-11 h-11 rounded-2xl bg-gradient-to-br <?php echo $k['bg']; ?> flex items-center justify-center shadow-md shrink-0 mt-0.5">
        <i data-lucide="<?php echo $k['icon']; ?>" class="w-5 h-5 text-white"></i>
      </div>
      <div class="min-w-0">
        <p class="text-lg font-bold text-gray-800 truncate"><?php echo htmlspecialchars($k['value']); ?></p>
        <p class="text-xs text-gray-500"><?php echo $k['label']; ?></p>
        <p class="text-xs text-green-500 mt-0.5">Last <?php echo $periodDays; ?> day(s)</p>
      </div>
    </div>
    <?php endforeach; ?>
  </div>

  <!-- ── LOG WASTE FORM ────────────────────────────────────── -->
  <div class="bg-white rounded-2xl shadow-md p-6">
    <div class="flex items-center gap-2 text-xl font-bold text-gray-800 mb-5">
      <i data-lucide="plus-circle" class="text-green-500 w-6 h-6"></i>
      Log Food Waste
    </div>
    <form id="wasteForm" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 items-end">
      <input type="hidden" name="action" value="log_food_waste">
      <div class="sm:col-span-2">
        <label class="block text-sm font-medium text-gray-600 mb-1">Dish Name</label>
        <select name="menu_item_id" required class="w-full p-2.5 border border-gray-200 rounded-xl text-sm focus:ring-2 focus:ring-green-300 focus:border-green-400 outline-none transition">
          <option value="">Select a Dish…</option>
          <?php
          $stmt_dishes = $conn->prepare("SELECT id, name FROM menu_items ORDER BY name ASC");
          $stmt_dishes->execute();
          $result_dishes = $stmt_dishes->get_result();
          while ($row = $result_dishes->fetch_assoc()):
          ?>
            <option value="<?php echo $row['id']; ?>"><?php echo htmlspecialchars($row['name']); ?></option>
          <?php endwhile; $stmt_dishes->close(); ?>
        </select>
      </div>
      <div>
        <label class="block text-sm font-medium text-gray-600 mb-1">Quantity Wasted</label>
        <input type="number" name="quantity" required min="1" placeholder="e.g. 5"
               class="w-full p-2.5 border border-gray-200 rounded-xl text-sm focus:ring-2 focus:ring-green-300 focus:border-green-400 outline-none transition">
      </div>
      <div>
        <label class="block text-sm font-medium text-gray-600 mb-1">Reason</label>
        <select name="reason" required class="w-full p-2.5 border border-gray-200 rounded-xl text-sm focus:ring-2 focus:ring-green-300 focus:border-green-400 outline-none transition">
          <option value="overproduction">Overproduction</option>
          <option value="spoilage">Spoilage</option>
          <option value="preparation_error">Preparation Error</option>
          <option value="other">Other</option>
        </select>
      </div>
      <div class="sm:col-span-2 lg:col-span-4 flex flex-wrap gap-3 items-center">
        <button type="submit" id="wasteSubmitBtn"
          class="inline-flex items-center gap-2 bg-gradient-to-r from-green-600 to-emerald-600 text-white px-8 py-3 rounded-xl font-semibold shadow-md hover:from-green-700 hover:to-emerald-700 transition">
          <i data-lucide="plus-circle" class="w-4 h-4"></i> Log Waste
        </button>
        <a href="?export=csv&period=<?php echo $periodDays; ?>"
           class="inline-flex items-center gap-2 bg-gradient-to-r from-teal-600 to-cyan-600 text-white px-6 py-3 rounded-xl font-semibold shadow-md hover:from-teal-700 hover:to-cyan-700 transition">
          <i data-lucide="download" class="w-4 h-4"></i> Export CSV
        </a>
      </div>
    </form>
    <div id="wasteFormMsg" class="hidden mt-4 p-3 rounded-xl text-sm font-medium"></div>
  </div>

  <!-- ── CHARTS ROW ─────────────────────────────────────────── -->
  <div class="bg-white rounded-2xl shadow-md p-6">
    <div class="flex flex-wrap justify-between items-center mb-6 gap-4">
      <div class="flex items-center gap-2 text-xl font-bold text-gray-800">
        <i data-lucide="bar-chart-3" class="text-green-500 w-6 h-6"></i>
        Waste Analysis
      </div>
      <div class="flex items-center gap-1 bg-gray-100 p-1 rounded-xl">
        <a href="?period=1"  class="period-btn px-4 py-1.5 rounded-lg text-sm font-semibold text-gray-600 <?php if($periodDays==1)  echo 'active'; ?>">Today</a>
        <a href="?period=7"  class="period-btn px-4 py-1.5 rounded-lg text-sm font-semibold text-gray-600 <?php if($periodDays==7)  echo 'active'; ?>">7 Days</a>
        <a href="?period=30" class="period-btn px-4 py-1.5 rounded-lg text-sm font-semibold text-gray-600 <?php if($periodDays==30) echo 'active'; ?>">30 Days</a>
      </div>
    </div>

    <?php if (!empty($chartData['datasets'])): ?>
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
      <!-- Stacked Bar -->
      <div class="lg:col-span-2 relative h-80">
        <canvas id="advancedWasteChart"></canvas>
      </div>
      <!-- Donut -->
      <div class="relative h-80 flex flex-col items-center justify-center">
        <canvas id="donutChart"></canvas>
      </div>
    </div>
    <?php else: ?>
      <div class="text-center py-16">
        <div class="w-16 h-16 bg-green-100 rounded-2xl flex items-center justify-center mx-auto mb-4">
          <i data-lucide="leaf" class="w-8 h-8 text-green-400"></i>
        </div>
        <p class="text-gray-400 italic">No waste data for the selected period.</p>
        <p class="text-gray-300 text-sm mt-1">Log some waste entries above to see analytics.</p>
      </div>
    <?php endif; ?>
  </div>

  <!-- ── WASTE HISTORY TABLE ────────────────────────────────── -->
  <div class="bg-white rounded-2xl shadow-md p-6">
    <div class="flex items-center gap-2 text-xl font-bold text-gray-800 mb-5">
      <i data-lucide="history" class="text-green-500 w-6 h-6"></i>
      Recent Waste Log
      <span class="text-sm font-normal text-gray-400">(last 10 entries)</span>
    </div>

    <?php if (!empty($wasteHistory)): ?>
    <div class="overflow-x-auto">
      <table class="w-full text-sm">
        <thead>
          <tr class="text-left border-b border-gray-100">
            <th class="pb-3 text-xs font-semibold text-gray-500 uppercase tracking-wider">Date & Time</th>
            <th class="pb-3 text-xs font-semibold text-gray-500 uppercase tracking-wider">Food Item</th>
            <th class="pb-3 text-xs font-semibold text-gray-500 uppercase tracking-wider text-center">Qty</th>
            <th class="pb-3 text-xs font-semibold text-gray-500 uppercase tracking-wider">Reason</th>
            <th class="pb-3 text-xs font-semibold text-gray-500 uppercase tracking-wider text-right">Est. Cost</th>
            <th class="pb-3"></th>
          </tr>
        </thead>
        <tbody class="divide-y divide-gray-50" id="wasteHistoryBody">
          <?php
          $reasonColors = [
            'overproduction'   => 'bg-orange-100 text-orange-700',
            'spoilage'         => 'bg-red-100 text-red-700',
            'preparation_error'=> 'bg-yellow-100 text-yellow-700',
            'other'            => 'bg-gray-100 text-gray-600',
          ];
          foreach ($wasteHistory as $entry):
            $rc = $reasonColors[$entry['reason']] ?? 'bg-gray-100 text-gray-600';
          ?>
          <tr id="waste-row-<?php echo $entry['id']; ?>">
            <td class="py-3 text-gray-600"><?php echo date('d M Y, H:i', strtotime($entry['waste_date'])); ?></td>
            <td class="py-3 font-medium text-gray-800"><?php echo htmlspecialchars($entry['name']); ?></td>
            <td class="py-3 text-center">
              <span class="w-8 h-8 bg-gray-100 text-gray-700 font-bold rounded-lg inline-flex items-center justify-center text-xs">
                <?php echo $entry['quantity']; ?>
              </span>
            </td>
            <td class="py-3">
              <span class="reason-badge <?php echo $rc; ?>">
                <?php echo ucfirst(str_replace('_', ' ', $entry['reason'])); ?>
              </span>
            </td>
            <td class="py-3 text-right font-semibold text-red-600">₹<?php echo number_format($entry['cost'], 2); ?></td>
            <td class="py-3 text-right">
              <button onclick="deleteWaste(<?php echo $entry['id']; ?>)"
                class="w-7 h-7 rounded-lg bg-red-50 hover:bg-red-100 text-red-400 hover:text-red-600 flex items-center justify-center transition ml-auto">
                <i data-lucide="trash-2" class="w-3.5 h-3.5"></i>
              </button>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php else: ?>
      <p class="text-center text-gray-400 italic py-8">No waste entries logged yet.</p>
    <?php endif; ?>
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
    const icons = { success:'check-circle', error:'alert-circle', info:'info' };
    toast.innerHTML = `<i data-lucide="${icons[type]||'info'}" style="width:18px;height:18px;flex-shrink:0"></i><span>${message}</span>`;
    container.appendChild(toast);
    if (typeof lucide !== 'undefined') lucide.createIcons();
    setTimeout(() => { toast.classList.add('toast-out'); setTimeout(() => toast.remove(), 350); }, 3500);
  }

  // ── AJAX WASTE FORM ─────────────────────────────────────────
  document.getElementById('wasteForm').addEventListener('submit', function(e) {
    e.preventDefault();
    const btn = document.getElementById('wasteSubmitBtn');
    btn.disabled = true;
    btn.innerHTML = '<i data-lucide="loader" style="width:16px;height:16px;animation:spin 0.6s linear infinite;display:inline-block"></i> Logging…';
    if (typeof lucide !== 'undefined') lucide.createIcons();

    fetch('', {
      method: 'POST',
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      body: new FormData(this)
    })
    .then(r => r.json())
    .then(data => {
      showToast(data.message, data.status);
      btn.disabled = false;
      btn.innerHTML = '<i data-lucide="plus-circle" class="w-4 h-4"></i> Log Waste';
      if (typeof lucide !== 'undefined') lucide.createIcons();
      if (data.status === 'success') {
        this.reset();
        setTimeout(() => location.reload(), 1500);
      }
    })
    .catch(() => {
      showToast('Network error.', 'error');
      btn.disabled = false;
      btn.innerHTML = '<i data-lucide="plus-circle" class="w-4 h-4"></i> Log Waste';
      if (typeof lucide !== 'undefined') lucide.createIcons();
    });
  });

  // ── DELETE WASTE ENTRY ──────────────────────────────────────
  function deleteWaste(wasteId) {
    if (!confirm('Delete this waste entry?')) return;
    fetch('', { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'},
      body: `action=delete_waste&waste_id=${wasteId}` })
      .then(r => r.json())
      .then(data => {
        showToast(data.message, data.status);
        if (data.status === 'success') {
          const row = document.getElementById(`waste-row-${wasteId}`);
          if (row) { row.style.opacity='0'; row.style.transition='opacity 0.3s'; setTimeout(()=>row.remove(),300); }
        }
      }).catch(() => showToast('Network error.', 'error'));
  }

  // ── CHARTS ─────────────────────────────────────────────────
  <?php if (!empty($chartData['datasets'])): ?>
  const chartData = <?php echo json_encode($chartData); ?>;

  // Stacked Bar
  new Chart(document.getElementById('advancedWasteChart').getContext('2d'), {
    type: 'bar',
    data: { labels: chartData.labels, datasets: chartData.datasets },
    options: {
      responsive: true, maintainAspectRatio: false,
      plugins: {
        legend: { position: 'bottom', labels: { boxWidth: 10, padding: 12, font: { size: 11 } } },
        title: { display: true, text: `Wasted Portions by Reason (Last <?php echo $periodDays; ?> Day(s))`, font: { size: 14, weight: '600' }, color: '#374151' },
        tooltip: { callbacks: { label: ctx => `${ctx.dataset.label}: ${ctx.parsed.y} portions` } }
      },
      scales: {
        x: { stacked: true, grid: { display: false }, ticks: { font: { size: 11 } } },
        y: { stacked: true, beginAtZero: true, grid: { color: '#f3f4f6' }, ticks: { font: { size: 11 } } }
      }
    }
  });

  // Donut
  <?php if (!empty($chartData['donut']['data'])): ?>
  new Chart(document.getElementById('donutChart').getContext('2d'), {
    type: 'doughnut',
    data: {
      labels: chartData.donut.labels,
      datasets: [{ data: chartData.donut.data, backgroundColor: chartData.donut.colors, borderWidth: 2, borderColor: '#fff' }]
    },
    options: {
      responsive: true, maintainAspectRatio: false,
      cutout: '65%',
      plugins: {
        legend: { position: 'bottom', labels: { boxWidth: 10, padding: 10, font: { size: 11 } } },
        title: { display: true, text: 'Waste by Reason', font: { size: 14, weight: '600' }, color: '#374151' }
      }
    }
  });
  <?php endif; ?>
  <?php endif; ?>

  // Spin keyframe
  const s = document.createElement('style');
  s.textContent = '@keyframes spin { to { transform: rotate(360deg); } }';
  document.head.appendChild(s);
</script>
</body>
</html>