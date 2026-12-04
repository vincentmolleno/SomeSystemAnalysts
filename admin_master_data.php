<?php
declare(strict_types=1);

require_once __DIR__ . '/auth_guard.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$userId = (int)($_SESSION['user_id'] ?? 0);
$role   = (string)($_SESSION['role'] ?? '');

if ($userId <= 0 || $role !== 'admin_agriculturist') {
    http_response_code(401);
    echo '<div style="padding:20px;font-family:Inter,sans-serif;color:#991b1b;background:#fef2f2;border:1px solid #fecaca;border-radius:10px;">
            Active <strong>admin_agriculturist</strong> session required. Please <a href="login.php" target="_top" style="font-weight:600;text-decoration:underline;">log in</a>.
          </div>';
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = (string)$_SESSION['csrf_token'];
$actorName = htmlspecialchars((string)($_SESSION['full_name'] ?? 'Fermin V. Loredo'), ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Master Data & Catalog — OMAg Labo</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    body { font-family: 'Inter', system-ui, -apple-system, sans-serif; }
  </style>
</head>
<body class="bg-slate-50 text-slate-800 antialiased">
  <div id="toastContainer" class="fixed top-4 right-4 z-50 space-y-2 max-w-md"></div>

  <div class="max-w-7xl mx-auto p-4 sm:p-6 space-y-6">
    <!-- Header -->
    <div class="bg-white border border-slate-200 rounded-2xl p-5 shadow-sm flex flex-col md:flex-row md:items-center md:justify-between gap-4">
      <div>
        <div class="flex items-center gap-2.5">
          <h1 class="text-xl font-bold text-slate-900">Master Data & Catalog Management</h1>
          <span class="px-2.5 py-0.5 text-xs font-semibold rounded-full bg-emerald-100 text-emerald-800">admin_agriculturist</span>
        </div>
        <p class="text-sm text-slate-500 mt-1">
          Signed in as <span class="font-medium text-slate-700"><?= $actorName ?></span> · Seed batches, varieties, Labo barangays & GIS, and season baselines
        </p>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <button id="btnRefreshAll" type="button" class="px-3.5 py-2 text-sm font-medium rounded-xl border border-slate-300 bg-white hover:bg-slate-50 text-slate-700 transition">
          Refresh Data
        </button>
        <button id="btnPrimaryAdd" type="button" class="px-4 py-2 text-sm font-semibold rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white shadow-sm transition">
          + Add Seed Batch
        </button>
      </div>
    </div>

    <!-- Summary KPI Strip -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
      <div class="bg-white border border-slate-200 rounded-2xl p-4 shadow-sm">
        <div class="text-xs font-medium text-slate-500 uppercase tracking-wider">Seed Batches</div>
        <div id="kpiBatches" class="text-2xl font-bold text-slate-900 mt-1">0</div>
        <div id="kpiBatchesSub" class="text-xs text-slate-500 mt-1">0 bags remaining</div>
      </div>
      <div class="bg-white border border-slate-200 rounded-2xl p-4 shadow-sm">
        <div class="text-xs font-medium text-slate-500 uppercase tracking-wider">Catalog Varieties</div>
        <div id="kpiVarieties" class="text-2xl font-bold text-slate-900 mt-1">0</div>
        <div id="kpiVarietiesSub" class="text-xs text-slate-500 mt-1">Hybrid & Inbred</div>
      </div>
      <div class="bg-white border border-slate-200 rounded-2xl p-4 shadow-sm">
        <div class="text-xs font-medium text-slate-500 uppercase tracking-wider">Barangays & Rice Area</div>
        <div id="kpiBarangays" class="text-2xl font-bold text-slate-900 mt-1">0</div>
        <div id="kpiRiceHa" class="text-xs text-slate-500 mt-1">0.00 ha total</div>
      </div>
      <div class="bg-white border border-slate-200 rounded-2xl p-4 shadow-sm">
        <div class="text-xs font-medium text-slate-500 uppercase tracking-wider">Financial Baselines</div>
        <div id="kpiBudget" class="text-2xl font-bold text-emerald-700 mt-1">₱0.00</div>
        <div id="kpiClustersSub" class="text-xs text-slate-500 mt-1">0 clusters configured</div>
      </div>
    </div>

    <!-- Navigation Tabs -->
    <div class="bg-white border border-slate-200 rounded-2xl shadow-sm overflow-hidden">
      <div class="border-b border-slate-200 px-4 pt-3 flex flex-wrap gap-2 bg-slate-50/70">
        <button data-tab="batches" type="button" class="tab-btn px-4 py-2.5 text-sm font-semibold rounded-t-xl border-b-2 border-emerald-700 text-emerald-800 bg-white">
          Seed Batches
        </button>
        <button data-tab="varieties" type="button" class="tab-btn px-4 py-2.5 text-sm font-medium rounded-t-xl border-b-2 border-transparent text-slate-600 hover:text-slate-900">
          Variety Catalog
        </button>
        <button data-tab="barangays" type="button" class="tab-btn px-4 py-2.5 text-sm font-medium rounded-t-xl border-b-2 border-transparent text-slate-600 hover:text-slate-900">
          Barangays & GIS
        </button>
        <button data-tab="seasons" type="button" class="tab-btn px-4 py-2.5 text-sm font-medium rounded-t-xl border-b-2 border-transparent text-slate-600 hover:text-slate-900">
          Seasons, Clusters & Budgets
        </button>
        <button data-tab="audit" type="button" class="tab-btn px-4 py-2.5 text-sm font-medium rounded-t-xl border-b-2 border-transparent text-slate-600 hover:text-slate-900">
          Audit Trail
        </button>
      </div>

      <!-- TAB 1: SEED BATCHES -->
      <div id="panel-batches" class="tab-panel p-5 space-y-4">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
          <input id="batchSearch" type="text" placeholder="Search lot, BPI tag, QR, supplier..." class="lg:col-span-2 px-3.5 py-2 text-sm border border-slate-300 rounded-xl focus:outline-none focus:ring-2 focus:ring-emerald-600" />
          <select id="batchSeasonFilter" class="px-3 py-2 text-sm border border-slate-300 rounded-xl bg-white">
            <option value="ALL">All Seasons</option>
          </select>
          <select id="batchViabilityFilter" class="px-3 py-2 text-sm border border-slate-300 rounded-xl bg-white">
            <option value="ALL">All Viability Statuses</option>
            <option value="Passed">Passed</option>
            <option value="Due for Retest">Due for Retest</option>
            <option value="Quarantined">Quarantined</option>
            <option value="Exhausted">Exhausted</option>
          </select>
          <select id="batchVarietyFilter" class="px-3 py-2 text-sm border border-slate-300 rounded-xl bg-white">
            <option value="0">All Varieties</option>
          </select>
        </div>

        <div class="overflow-x-auto border border-slate-200 rounded-xl">
          <table class="min-w-full divide-y divide-slate-200 text-sm">
            <thead class="bg-slate-50 text-slate-600 text-xs uppercase">
              <tr>
                <th class="px-4 py-3 text-left font-semibold">Lot & QR</th>
                <th class="px-4 py-3 text-left font-semibold">Variety</th>
                <th class="px-4 py-3 text-left font-semibold">Season</th>
                <th class="px-4 py-3 text-right font-semibold">Bags (Rem / Rec)</th>
                <th class="px-4 py-3 text-right font-semibold">Unit Cost</th>
                <th class="px-4 py-3 text-left font-semibold">Viability</th>
                <th class="px-4 py-3 text-left font-semibold">Warehouse</th>
                <th class="px-4 py-3 text-right font-semibold">Action</th>
              </tr>
            </thead>
            <tbody id="batchesTbody" class="divide-y divide-slate-100 bg-white"></tbody>
          </table>
        </div>
      </div>

      <!-- TAB 2: VARIETY CATALOG -->
      <div id="panel-varieties" class="tab-panel p-5 space-y-4 hidden">
        <div class="flex justify-between items-center gap-3">
          <p class="text-sm text-slate-500">Manage Hybrid and Inbred rice varieties, bag weights, ecosystem suitability, and yield benchmarks.</p>
          <button id="btnOpenVarietyModal" type="button" class="px-3.5 py-2 text-sm font-semibold rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white shrink-0">
            + Add Variety
          </button>
        </div>
        <div class="overflow-x-auto border border-slate-200 rounded-xl">
          <table class="min-w-full divide-y divide-slate-200 text-sm">
            <thead class="bg-slate-50 text-slate-600 text-xs uppercase">
              <tr>
                <th class="px-4 py-3 text-left font-semibold">Variety</th>
                <th class="px-4 py-3 text-left font-semibold">Class</th>
                <th class="px-4 py-3 text-right font-semibold">Bag / Cost</th>
                <th class="px-4 py-3 text-left font-semibold">Ecosystems</th>
                <th class="px-4 py-3 text-right font-semibold">Maturity / Yield</th>
                <th class="px-4 py-3 text-left font-semibold">Status</th>
                <th class="px-4 py-3 text-right font-semibold">Actions</th>
              </tr>
            </thead>
            <tbody id="varietiesTbody" class="divide-y divide-slate-100 bg-white"></tbody>
          </table>
        </div>
      </div>

      <!-- TAB 3: BARANGAYS & GIS -->
      <div id="panel-barangays" class="tab-panel p-5 space-y-4 hidden">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <input id="barangaySearch" type="text" placeholder="Search barangay or dominant ecosystem..." class="w-full sm:w-80 px-3.5 py-2 text-sm border border-slate-300 rounded-xl" />
          <div id="barangayTotalsSummary" class="text-xs font-medium text-slate-600"></div>
        </div>
        <div class="overflow-x-auto border border-slate-200 rounded-xl">
          <table class="min-w-full divide-y divide-slate-200 text-sm">
            <thead class="bg-slate-50 text-slate-600 text-xs uppercase">
              <tr>
                <th class="px-4 py-3 text-left font-semibold">Barangay</th>
                <th class="px-4 py-3 text-right font-semibold">Irrigated</th>
                <th class="px-4 py-3 text-right font-semibold">Rainfed Low</th>
                <th class="px-4 py-3 text-right font-semibold">Rainfed Up</th>
                <th class="px-4 py-3 text-right font-semibold">Total Ha</th>
                <th class="px-4 py-3 text-left font-semibold">Dominant</th>
                <th class="px-4 py-3 text-left font-semibold">GIS</th>
                <th class="px-4 py-3 text-right font-semibold">Edit</th>
              </tr>
            </thead>
            <tbody id="barangaysTbody" class="divide-y divide-slate-100 bg-white"></tbody>
          </table>
        </div>
      </div>

      <!-- TAB 4: SEASONS, CLUSTERS & FINANCIAL ALLOCATIONS -->
      <div id="panel-seasons" class="tab-panel p-5 space-y-6 hidden">
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
          <div class="lg:col-span-2 bg-slate-50/70 border border-slate-200 rounded-2xl p-4 space-y-3">
            <div class="flex items-center justify-between">
              <h2 class="text-sm font-bold text-slate-800 uppercase tracking-wider">Cropping Seasons</h2>
              <button id="btnOpenSeasonModal" type="button" class="px-3 py-1.5 text-xs font-semibold rounded-lg bg-emerald-700 hover:bg-emerald-800 text-white">
                + New Season
              </button>
            </div>
            <div class="overflow-x-auto bg-white border border-slate-200 rounded-xl">
              <table class="min-w-full divide-y divide-slate-200 text-xs">
                <thead class="bg-slate-50 text-slate-600 uppercase">
                  <tr>
                    <th class="px-3 py-2.5 text-left font-semibold">Season</th>
                    <th class="px-3 py-2.5 text-left font-semibold">Status</th>
                    <th class="px-3 py-2.5 text-left font-semibold">Default</th>
                    <th class="px-3 py-2.5 text-right font-semibold">Actions</th>
                  </tr>
                </thead>
                <tbody id="seasonsTbody" class="divide-y divide-slate-100"></tbody>
              </table>
            </div>
          </div>

          <form id="cloneSeasonForm" class="bg-slate-50/70 border border-slate-200 rounded-2xl p-4 space-y-3">
            <h2 class="text-sm font-bold text-slate-800 uppercase tracking-wider">Clone Season Baselines</h2>
            <p class="text-xs text-slate-500">Copy cluster templates and financial allocations into a new season without duplicates.</p>
            <div>
              <label class="block text-xs font-medium text-slate-700 mb-1">Source Season</label>
              <input name="source_season" type="text" placeholder="e.g. Wet Season 2025" required class="w-full px-3 py-2 text-sm bg-white border border-slate-300 rounded-xl" />
            </div>
            <div>
              <label class="block text-xs font-medium text-slate-700 mb-1">Target Season</label>
              <input name="target_season" type="text" placeholder="e.g. Wet Season 2026" required class="w-full px-3 py-2 text-sm bg-white border border-slate-300 rounded-xl" />
            </div>
            <button type="submit" class="w-full py-2 px-3 text-sm font-semibold rounded-xl bg-slate-900 hover:bg-slate-800 text-white transition">
              Clone Clusters & Budgets
            </button>
          </form>
        </div>

        <div class="space-y-3">
          <div class="flex items-center justify-between">
            <h2 class="text-sm font-bold text-slate-800 uppercase tracking-wider">DA RFO 5 Clusters</h2>
            <button id="btnOpenClusterModal" type="button" class="px-3.5 py-2 text-xs font-semibold rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white">
              + Add Cluster
            </button>
          </div>
          <div class="overflow-x-auto border border-slate-200 rounded-xl">
            <table class="min-w-full divide-y divide-slate-200 text-sm">
              <thead class="bg-slate-50 text-slate-600 text-xs uppercase">
                <tr>
                  <th class="px-4 py-3 text-left font-semibold">Cluster</th>
                  <th class="px-4 py-3 text-left font-semibold">Season</th>
                  <th class="px-4 py-3 text-left font-semibold">Endorsement Status</th>
                  <th class="px-4 py-3 text-left font-semibold">Endorsed / Delivery</th>
                  <th class="px-4 py-3 text-right font-semibold">Edit</th>
                </tr>
              </thead>
              <tbody id="clustersTbody" class="divide-y divide-slate-100 bg-white"></tbody>
            </table>
          </div>
        </div>

        <div class="space-y-3">
          <div class="flex items-center justify-between">
            <h2 class="text-sm font-bold text-slate-800 uppercase tracking-wider">Financial Allocation Baselines</h2>
            <button id="btnOpenFinancialModal" type="button" class="px-3.5 py-2 text-xs font-semibold rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white">
              + Add Allocation
            </button>
          </div>
          <div class="overflow-x-auto border border-slate-200 rounded-xl">
            <table class="min-w-full divide-y divide-slate-200 text-sm">
              <thead class="bg-slate-50 text-slate-600 text-xs uppercase">
                <tr>
                  <th class="px-4 py-3 text-left font-semibold">Season</th>
                  <th class="px-4 py-3 text-left font-semibold">Funding Source</th>
                  <th class="px-4 py-3 text-left font-semibold">Seed Class</th>
                  <th class="px-4 py-3 text-right font-semibold">Bags</th>
                  <th class="px-4 py-3 text-right font-semibold">Unit Cost</th>
                  <th class="px-4 py-3 text-right font-semibold">Total Budget</th>
                  <th class="px-4 py-3 text-right font-semibold">Edit</th>
                </tr>
              </thead>
              <tbody id="financialTbody" class="divide-y divide-slate-100 bg-white"></tbody>
            </table>
          </div>
        </div>
      </div>

      <!-- TAB 5: AUDIT LOGS -->
      <div id="panel-audit" class="tab-panel p-5 space-y-3 hidden">
        <p class="text-sm text-slate-500">Immutable record of master data changes by authenticated administrators.</p>
        <div class="overflow-x-auto border border-slate-200 rounded-xl">
          <table class="min-w-full divide-y divide-slate-200 text-xs">
            <thead class="bg-slate-50 text-slate-600 uppercase">
              <tr>
                <th class="px-3 py-2.5 text-left font-semibold">Timestamp</th>
                <th class="px-3 py-2.5 text-left font-semibold">Actor</th>
                <th class="px-3 py-2.5 text-left font-semibold">Action</th>
                <th class="px-3 py-2.5 text-left font-semibold">Table / ID</th>
                <th class="px-3 py-2.5 text-left font-semibold">Reason</th>
              </tr>
            </thead>
            <tbody id="auditTbody" class="divide-y divide-slate-100 bg-white"></tbody>
          </table>
        </div>
      </div>
    </div>
  </div>

  <!-- MODAL: BATCH -->
  <div id="batchModal" class="fixed inset-0 z-40 hidden bg-slate-900/50 p-4 overflow-y-auto">
    <div class="max-w-2xl mx-auto my-8 bg-white rounded-2xl shadow-xl border border-slate-200 overflow-hidden">
      <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between">
        <h3 id="batchModalTitle" class="text-base font-bold text-slate-900">Add Seed Batch</h3>
        <button type="button" data-close="batchModal" class="text-slate-400 hover:text-slate-700 text-xl leading-none">&times;</button>
      </div>
      <form id="batchForm" class="p-5 space-y-4 text-sm">
        <input type="hidden" name="id" />
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Lot Number *</label>
            <input name="lot_number" type="text" required class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">BPI / NSQCS Tag Number</label>
            <input name="bpi_nsqcs_tag_number" type="text" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">QR Code Token</label>
            <div class="flex gap-2">
              <input name="qr_code_token" type="text" placeholder="Auto: QR-<LOT>" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
              <button id="btnGenQr" type="button" class="px-3 py-2 text-xs font-semibold border border-slate-300 rounded-xl hover:bg-slate-50 shrink-0">Gen QR</button>
            </div>
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Variety *</label>
            <select id="batchVarietySelect" name="variety_id" required class="w-full px-3 py-2 border border-slate-300 rounded-xl bg-white"></select>
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Supplier Name *</label>
            <input name="supplier_name" type="text" required class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Season Year *</label>
            <input name="season_year" type="text" value="Wet Season 2026" required class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Bags Received *</label>
            <input name="bags_received" type="number" min="1" required class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Bags Remaining *</label>
            <input name="bags_remaining" type="number" min="0" required class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Unit Cost (PHP) *</label>
            <input name="unit_cost_php" type="number" step="0.01" min="0" required class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Viability Status *</label>
            <select name="viability_status" class="w-full px-3 py-2 border border-slate-300 rounded-xl bg-white">
              <option value="Passed">Passed</option>
              <option value="Due for Retest">Due for Retest</option>
              <option value="Quarantined">Quarantined</option>
              <option value="Exhausted">Exhausted</option>
            </select>
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Date Received *</label>
            <input name="date_received" type="date" required class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Warehouse Location *</label>
            <input name="warehouse_location" type="text" required class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Initial Test Date</label>
            <input name="initial_test_date" type="date" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Next Retest Due Date</label>
            <input name="next_retest_due_date" type="date" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Latest Germination (%)</label>
            <input name="latest_germination_pct" type="number" step="0.01" min="0" max="100" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Latest Moisture (%)</label>
            <input name="latest_moisture_pct" type="number" step="0.01" min="0" max="100" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-700 mb-1">Audit Note / Reason</label>
          <input name="reason" type="text" placeholder="Optional reason for audit log" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <button type="button" data-close="batchModal" class="px-4 py-2 text-sm font-medium border border-slate-300 rounded-xl hover:bg-slate-50">Cancel</button>
          <button type="submit" class="px-4 py-2 text-sm font-semibold rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white">Save Batch</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: VARIETY -->
  <div id="varietyModal" class="fixed inset-0 z-40 hidden bg-slate-900/50 p-4 overflow-y-auto">
    <div class="max-w-xl mx-auto my-8 bg-white rounded-2xl shadow-xl border border-slate-200 overflow-hidden">
      <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between">
        <h3 id="varietyModalTitle" class="text-base font-bold text-slate-900">Add Variety</h3>
        <button type="button" data-close="varietyModal" class="text-slate-400 hover:text-slate-700 text-xl leading-none">&times;</button>
      </div>
      <form id="varietyForm" class="p-5 space-y-4 text-sm">
        <input type="hidden" name="id" />
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Variety Code *</label>
            <input name="variety_code" type="text" required class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Seed Class *</label>
            <select id="varietySeedClass" name="seed_class" class="w-full px-3 py-2 border border-slate-300 rounded-xl bg-white">
              <option value="Hybrid">Hybrid</option>
              <option value="Inbred">Inbred</option>
            </select>
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Standard Bag Weight (kg) *</label>
            <input id="varietyBagWeight" name="standard_bag_weight_kg" type="number" step="0.01" min="0.1" required class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Standard Unit Cost (PHP) *</label>
            <input name="standard_unit_cost_php" type="number" step="0.01" min="0" required class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Maturity (days)</label>
            <input name="maturity_days" type="number" min="30" max="300" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Avg Yield (t/ha)</label>
            <input name="avg_yield_t_ha" type="number" step="0.01" min="0" max="30" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-700 mb-1.5">Suitable Rice Ecosystems *</label>
          <div class="flex flex-wrap gap-4">
            <label class="inline-flex items-center gap-2"><input type="checkbox" name="suitable_irrigated" value="1" class="rounded text-emerald-700" /> Irrigated</label>
            <label class="inline-flex items-center gap-2"><input type="checkbox" name="suitable_rainfed_lowland" value="1" class="rounded text-emerald-700" /> Rainfed-Lowland</label>
            <label class="inline-flex items-center gap-2"><input type="checkbox" name="suitable_rainfed_upland" value="1" class="rounded text-emerald-700" /> Rainfed-Upland</label>
          </div>
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-700 mb-1">Agronomic Traits</label>
          <input name="agronomic_traits" type="text" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
        </div>
        <div class="flex items-center justify-between gap-2">
          <label class="inline-flex items-center gap-2"><input type="checkbox" name="is_active" value="1" checked class="rounded text-emerald-700" /> Active in catalog</label>
          <input name="reason" type="text" placeholder="Audit reason (optional)" class="w-64 px-3 py-1.5 text-xs border border-slate-300 rounded-xl" />
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <button type="button" data-close="varietyModal" class="px-4 py-2 text-sm font-medium border border-slate-300 rounded-xl hover:bg-slate-50">Cancel</button>
          <button type="submit" class="px-4 py-2 text-sm font-semibold rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white">Save Variety</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: BARANGAY -->
  <div id="barangayModal" class="fixed inset-0 z-40 hidden bg-slate-900/50 p-4 overflow-y-auto">
    <div class="max-w-xl mx-auto my-8 bg-white rounded-2xl shadow-xl border border-slate-200 overflow-hidden">
      <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between">
        <h3 id="barangayModalTitle" class="text-base font-bold text-slate-900">Edit Barangay</h3>
        <button type="button" data-close="barangayModal" class="text-slate-400 hover:text-slate-700 text-xl leading-none">&times;</button>
      </div>
      <form id="barangayForm" class="p-5 space-y-4 text-sm">
        <input type="hidden" name="id" />
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Irrigated (ha) *</label>
            <input id="brgyIrrHa" name="irrigated_ha" type="number" step="0.0001" min="0" required class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Rainfed Low (ha) *</label>
            <input id="brgyRainLowHa" name="rainfed_lowland_ha" type="number" step="0.0001" min="0" required class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Rainfed Up (ha) *</label>
            <input id="brgyRainUpHa" name="rainfed_upland_ha" type="number" step="0.0001" min="0" required class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
        </div>
        <div class="flex items-center justify-between bg-slate-50 px-3.5 py-2.5 rounded-xl border border-slate-200">
          <span class="text-xs text-slate-600">Preview Total Rice Area: <strong id="brgyTotalPreview" class="text-slate-900">0.0000 ha</strong></span>
          <button id="btnAutoEco" type="button" class="text-xs font-semibold text-emerald-700 hover:underline">Auto-suggest Dominant</button>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Dominant Ecosystem *</label>
            <select id="brgyDominantEco" name="dominant_ecosystem" class="w-full px-3 py-2 border border-slate-300 rounded-xl bg-white">
              <option value="Irrigated">Irrigated</option>
              <option value="Rainfed-Lowland">Rainfed-Lowland</option>
              <option value="Rainfed-Upland">Rainfed-Upland</option>
              <option value="None">None</option>
            </select>
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Center Lat (13.8–14.5)</label>
            <input name="center_lat" type="number" step="0.000001" min="13.8" max="14.5" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Center Lng (122.5–123.2)</label>
            <input name="center_lng" type="number" step="0.000001" min="122.5" max="123.2" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-700 mb-1">GeoJSON Boundary (JSON or blank)</label>
          <textarea name="geojson_boundary" rows="3" class="w-full px-3 py-2 font-mono text-xs border border-slate-300 rounded-xl"></textarea>
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-700 mb-1">Reason</label>
          <input name="reason" type="text" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <button type="button" data-close="barangayModal" class="px-4 py-2 text-sm font-medium border border-slate-300 rounded-xl hover:bg-slate-50">Cancel</button>
          <button type="submit" class="px-4 py-2 text-sm font-semibold rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white">Save Barangay</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: SEASON -->
  <div id="seasonModal" class="fixed inset-0 z-40 hidden bg-slate-900/50 p-4 overflow-y-auto">
    <div class="max-w-lg mx-auto my-8 bg-white rounded-2xl shadow-xl border border-slate-200 overflow-hidden">
      <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between">
        <h3 id="seasonModalTitle" class="text-base font-bold text-slate-900">Cropping Season</h3>
        <button type="button" data-close="seasonModal" class="text-slate-400 hover:text-slate-700 text-xl leading-none">&times;</button>
      </div>
      <form id="seasonForm" class="p-5 space-y-4 text-sm">
        <input type="hidden" name="id" />
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Season Year / Key *</label>
            <input name="season_year" type="text" placeholder="Wet Season 2026" required class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Display Label</label>
            <input name="season_label" type="text" placeholder="Wet Season 2026" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Start Date</label>
            <input name="start_date" type="date" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">End Date</label>
            <input name="end_date" type="date" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div class="sm:col-span-2">
            <label class="block text-xs font-medium text-slate-700 mb-1">Status *</label>
            <select name="status" class="w-full px-3 py-2 border border-slate-300 rounded-xl bg-white">
              <option value="Draft">Draft</option>
              <option value="Active" selected>Active</option>
              <option value="Closed">Closed</option>
              <option value="Archived">Archived</option>
            </select>
          </div>
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-700 mb-1">Notes</label>
          <input name="notes" type="text" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
        </div>
        <label class="inline-flex items-center gap-2"><input type="checkbox" name="is_default" value="1" class="rounded text-emerald-700" /> Set as default active season</label>
        <div class="flex justify-end gap-2 pt-2">
          <button type="button" data-close="seasonModal" class="px-4 py-2 text-sm font-medium border border-slate-300 rounded-xl hover:bg-slate-50">Cancel</button>
          <button type="submit" class="px-4 py-2 text-sm font-semibold rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white">Save Season</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: CLUSTER -->
  <div id="clusterModal" class="fixed inset-0 z-40 hidden bg-slate-900/50 p-4 overflow-y-auto">
    <div class="max-w-lg mx-auto my-8 bg-white rounded-2xl shadow-xl border border-slate-200 overflow-hidden">
      <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between">
        <h3 id="clusterModalTitle" class="text-base font-bold text-slate-900">Cluster Configuration</h3>
        <button type="button" data-close="clusterModal" class="text-slate-400 hover:text-slate-700 text-xl leading-none">&times;</button>
      </div>
      <form id="clusterForm" class="p-5 space-y-4 text-sm">
        <input type="hidden" name="id" />
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Cluster Number *</label>
            <input name="cluster_number" type="number" min="1" max="999" required class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Season Year *</label>
            <input name="season_year" type="text" required class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Endorsement Date</label>
            <input name="endorsement_date" type="date" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Target Delivery Date</label>
            <input name="target_delivery_schedule" type="date" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div class="sm:col-span-2">
            <label class="block text-xs font-medium text-slate-700 mb-1">Endorsement Status *</label>
            <select name="endorsement_status" class="w-full px-3 py-2 border border-slate-300 rounded-xl bg-white">
              <option value="Draft">Draft</option>
              <option value="Endorsed to DA RFO 5">Endorsed to DA RFO 5</option>
              <option value="Approved">Approved</option>
              <option value="Delivered">Delivered</option>
              <option value="Completed">Completed</option>
            </select>
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Endorsed By</label>
            <input name="endorsed_by" type="text" placeholder="Fermin V. Loredo" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Recipient Director</label>
            <input name="recipient_director" type="text" placeholder="DA RFO 5 Regional Director" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <button type="button" data-close="clusterModal" class="px-4 py-2 text-sm font-medium border border-slate-300 rounded-xl hover:bg-slate-50">Cancel</button>
          <button type="submit" class="px-4 py-2 text-sm font-semibold rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white">Save Cluster</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: FINANCIAL ALLOCATION -->
  <div id="financialModal" class="fixed inset-0 z-40 hidden bg-slate-900/50 p-4 overflow-y-auto">
    <div class="max-w-lg mx-auto my-8 bg-white rounded-2xl shadow-xl border border-slate-200 overflow-hidden">
      <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between">
        <h3 id="financialModalTitle" class="text-base font-bold text-slate-900">Financial Allocation Baseline</h3>
        <button type="button" data-close="financialModal" class="text-slate-400 hover:text-slate-700 text-xl leading-none">&times;</button>
      </div>
      <form id="financialForm" class="p-5 space-y-4 text-sm">
        <input type="hidden" name="id" />
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Season Year *</label>
            <input name="season_year" type="text" required class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Seed Class *</label>
            <select name="seed_class" class="w-full px-3 py-2 border border-slate-300 rounded-xl bg-white">
              <option value="Hybrid">Hybrid</option>
              <option value="Inbred">Inbred</option>
            </select>
          </div>
          <div class="sm:col-span-2">
            <label class="block text-xs font-medium text-slate-700 mb-1">Funding Source *</label>
            <input name="funding_source" type="text" required class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Allocated Bags *</label>
            <input name="allocated_bags" type="number" min="0" required class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Unit Cost (PHP) *</label>
            <input name="unit_cost_php" type="number" step="0.01" min="0" required class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
          </div>
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-700 mb-1">Remarks</label>
          <input name="remarks" type="text" class="w-full px-3 py-2 border border-slate-300 rounded-xl" />
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <button type="button" data-close="financialModal" class="px-4 py-2 text-sm font-medium border border-slate-300 rounded-xl hover:bg-slate-50">Cancel</button>
          <button type="submit" class="px-4 py-2 text-sm font-semibold rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white">Save Allocation</button>
        </div>
      </form>
    </div>
  </div>

  <script>
    const API_URL = new URL('./api_master_data.php', window.location.href).href;
    let CSRF_TOKEN = <?= json_encode($csrfToken, JSON_UNESCAPED_SLASHES) ?>;

    const state = {
      activeTab: 'batches',
      batches: [],
      varieties: [],
      barangays: [],
      seasons: [],
      clusters: [],
      financial_allocations: [],
      audit_logs: []
    };

    const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (m) => ({
      '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[m]));

    const fmtPhp = (n) => '₱' + Number(n || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const fmtNum = (n, d = 0) => Number(n || 0).toLocaleString('en-PH', { minimumFractionDigits: d, maximumFractionDigits: d });

    function showToast(message, type = 'success') {
      const box = document.getElementById('toastContainer');
      const el = document.createElement('div');
      const palette = type === 'error'
        ? 'bg-rose-950 text-rose-100 border-rose-700'
        : 'bg-slate-900 text-white border-slate-700';
      el.className = `px-4 py-3 rounded-xl border text-xs font-medium shadow-lg ${palette}`;
      el.textContent = message;
      box.appendChild(el);
      setTimeout(() => el.remove(), 5000);
    }

    function openModal(id) {
      document.getElementById(id).classList.remove('hidden');
    }

    function closeModal(id) {
      document.getElementById(id).classList.add('hidden');
    }

    document.querySelectorAll('[data-close]').forEach((btn) => {
      btn.addEventListener('click', () => closeModal(btn.dataset.close));
    });

    function switchTab(tabName) {
      state.activeTab = tabName;
      document.querySelectorAll('.tab-btn').forEach((btn) => {
        const active = btn.dataset.tab === tabName;
        btn.className = active
          ? 'tab-btn px-4 py-2.5 text-sm font-semibold rounded-t-xl border-b-2 border-emerald-700 text-emerald-800 bg-white'
          : 'tab-btn px-4 py-2.5 text-sm font-medium rounded-t-xl border-b-2 border-transparent text-slate-600 hover:text-slate-900';
      });
      document.querySelectorAll('.tab-panel').forEach((panel) => {
        panel.classList.toggle('hidden', panel.id !== `panel-${tabName}`);
      });

      const primaryBtn = document.getElementById('btnPrimaryAdd');
      if (tabName === 'varieties') {
        primaryBtn.textContent = '+ Add Variety';
        primaryBtn.onclick = () => openVarietyModal();
      } else if (tabName === 'seasons') {
        primaryBtn.textContent = '+ New Season';
        primaryBtn.onclick = () => openSeasonModal();
      } else {
        primaryBtn.textContent = '+ Add Seed Batch';
        primaryBtn.onclick = () => openBatchModal();
      }
    }

    document.querySelectorAll('.tab-btn').forEach((btn) => {
      btn.addEventListener('click', () => switchTab(btn.dataset.tab));
    });

    async function parseJsonSafe(res) {
      const raw = await res.text();
      try {
        return JSON.parse(raw);
      } catch {
        const snippet = raw.replace(/\s+/g, ' ').trim().slice(0, 140);
        throw new Error(`HTTP ${res.status}: Expected JSON from api_master_data.php, got "${snippet || 'empty response'}"`);
      }
    }

    async function apiGet(params = {}) {
      const url = new URL(API_URL);
      Object.entries(params).forEach(([k, v]) => {
        if (v !== undefined && v !== null) url.searchParams.set(k, String(v));
      });
      const res = await fetch(url.toString(), {
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' }
      });
      const json = await parseJsonSafe(res);
      if (!res.ok || !json.success) {
        throw new Error(json.message || 'Request failed.');
      }
      return json;
    }

    async function apiPost(payload) {
      const res = await fetch(API_URL, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-CSRF-Token': CSRF_TOKEN
        },
        body: JSON.stringify({ ...payload, csrf_token: CSRF_TOKEN })
      });
      const json = await parseJsonSafe(res);
      if (!res.ok || !json.success) {
        const errMsg = json.message || 'Save failed.';
        const errDetail = json.errors ? ' ' + Object.values(json.errors).join(' · ') : '';
        throw new Error(errMsg + errDetail);
      }
      return json;
    }

    async function loadBootstrap() {
      try {
        const res = await apiGet({ action: 'bootstrap' });
        if (res.data?.csrf_token) CSRF_TOKEN = res.data.csrf_token;
        state.batches = res.data?.batches || [];
        state.varieties = res.data?.varieties || [];
        state.barangays = res.data?.barangays || [];
        state.seasons = res.data?.seasons || [];
        state.clusters = res.data?.clusters || [];
        state.financial_allocations = res.data?.financial_allocations || [];
        state.audit_logs = res.data?.audit_logs || [];

        renderAll();
      } catch (err) {
        showToast(err.message, 'error');
      }
    }

    function renderAll() {
      renderKpis();
      populateFiltersAndSelects();
      renderBatches();
      renderVarieties();
      renderBarangays();
      renderSeasonsClustersFinancial();
      renderAuditLogs();
    }

    function renderKpis() {
      const totalRem = state.batches.reduce((s, b) => s + Number(b.bags_remaining || 0), 0);
      const totalHa = state.barangays.reduce((s, b) => s + Number(b.total_rice_ha || 0), 0);
      const totalBudget = state.financial_allocations.reduce((s, f) => s + Number(f.total_budget_php || 0), 0);

      document.getElementById('kpiBatches').textContent = fmtNum(state.batches.length);
      document.getElementById('kpiBatchesSub').textContent = `${fmtNum(totalRem)} bags remaining`;
      document.getElementById('kpiVarieties').textContent = fmtNum(state.varieties.length);
      document.getElementById('kpiBarangays').textContent = fmtNum(state.barangays.length);
      document.getElementById('kpiRiceHa').textContent = `${fmtNum(totalHa, 2)} ha total`;
      document.getElementById('kpiBudget').textContent = fmtPhp(totalBudget);
      document.getElementById('kpiClustersSub').textContent = `${fmtNum(state.clusters.length)} clusters configured`;
    }

    function populateFiltersAndSelects() {
      const seasonSet = new Set([
        ...state.seasons.map((s) => s.season_year),
        ...state.batches.map((b) => b.season_year),
        ...state.clusters.map((c) => c.season_year),
        ...state.financial_allocations.map((f) => f.season_year)
      ].filter(Boolean));

      const seasonFilter = document.getElementById('batchSeasonFilter');
      const prevSeason = seasonFilter.value;
      seasonFilter.innerHTML = '<option value="ALL">All Seasons</option>' +
        [...seasonSet].map((sy) => `<option value="${esc(sy)}">${esc(sy)}</option>`).join('');
      if ([...seasonSet].includes(prevSeason)) seasonFilter.value = prevSeason;

      const varFilter = document.getElementById('batchVarietyFilter');
      const prevVar = varFilter.value;
      varFilter.innerHTML = '<option value="0">All Varieties</option>' +
        state.varieties.map((v) => `<option value="${v.id}">${esc(v.variety_code)}</option>`).join('');
      varFilter.value = prevVar || '0';

      const varSelect = document.getElementById('batchVarietySelect');
      varSelect.innerHTML = '<option value="">Select variety...</option>' +
        state.varieties.filter((v) => Number(v.is_active) === 1).map((v) =>
          `<option value="${v.id}" data-cost="${v.standard_unit_cost_php}">${esc(v.variety_code)} (${esc(v.seed_class)})</option>`
        ).join('');
    }

    function renderBatches() {
      const q = document.getElementById('batchSearch').value.trim().toLowerCase();
      const sFilter = document.getElementById('batchSeasonFilter').value;
      const vStatusFilter = document.getElementById('batchViabilityFilter').value;
      const vIdFilter = Number(document.getElementById('batchVarietyFilter').value || 0);

      const rows = state.batches.filter((b) => {
        if (sFilter !== 'ALL' && b.season_year !== sFilter) return false;
        if (vStatusFilter !== 'ALL' && b.viability_status !== vStatusFilter) return false;
        if (vIdFilter > 0 && Number(b.variety_id) !== vIdFilter) return false;
        if (q) {
          const hay = `${b.lot_number} ${b.bpi_nsqcs_tag_number || ''} ${b.qr_code_token || ''} ${b.supplier_name || ''} ${b.variety_code || ''}`.toLowerCase();
          if (!hay.includes(q)) return false;
        }
        return true;
      });

      const tbody = document.getElementById('batchesTbody');
      if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="8" class="px-4 py-6 text-center text-slate-500">No matching seed batches found.</td></tr>';
        return;
      }

      const badgeMap = {
        Passed: 'bg-emerald-100 text-emerald-800',
        'Due for Retest': 'bg-amber-100 text-amber-800',
        Quarantined: 'bg-rose-100 text-rose-800',
        Exhausted: 'bg-slate-200 text-slate-700'
      };

      tbody.innerHTML = rows.map((b) => `
        <tr class="hover:bg-slate-50/70">
          <td class="px-4 py-3">
            <div class="font-semibold text-slate-900">${esc(b.lot_number)}</div>
            <div class="text-xs text-slate-500 font-mono">${esc(b.qr_code_token || '')}</div>
          </td>
          <td class="px-4 py-3">
            <div class="font-medium text-slate-800">${esc(b.variety_code)}</div>
            <div class="text-xs text-slate-500">${esc(b.seed_class)}</div>
          </td>
          <td class="px-4 py-3 text-slate-700">${esc(b.season_year)}</td>
          <td class="px-4 py-3 text-right font-medium">${fmtNum(b.bags_remaining)} / ${fmtNum(b.bags_received)}</td>
          <td class="px-4 py-3 text-right">${fmtPhp(b.unit_cost_php)}</td>
          <td class="px-4 py-3">
            <span class="px-2.5 py-0.5 text-xs font-semibold rounded-full ${badgeMap[b.viability_status] || 'bg-slate-100 text-slate-700'}">${esc(b.viability_status)}</span>
          </td>
          <td class="px-4 py-3 text-slate-600">${esc(b.warehouse_location || '—')}</td>
          <td class="px-4 py-3 text-right">
            <button type="button" onclick="openBatchModal(${b.id})" class="px-3 py-1 text-xs font-semibold rounded-lg border border-slate-300 hover:bg-slate-100">Edit</button>
          </td>
        </tr>
      `).join('');
    }

    function renderVarieties() {
      const tbody = document.getElementById('varietiesTbody');
      tbody.innerHTML = state.varieties.map((v) => {
        const ecos = [
          Number(v.suitable_irrigated) ? 'Irrigated' : null,
          Number(v.suitable_rainfed_lowland) ? 'Rainfed-Low' : null,
          Number(v.suitable_rainfed_upland) ? 'Rainfed-Up' : null
        ].filter(Boolean).map((e) => `<span class="px-2 py-0.5 text-[11px] rounded-md bg-slate-100 text-slate-700">${esc(e)}</span>`).join(' ');

        const active = Number(v.is_active) === 1;
        return `
          <tr class="hover:bg-slate-50/70">
            <td class="px-4 py-3 font-semibold text-slate-900">${esc(v.variety_code)}</td>
            <td class="px-4 py-3">${esc(v.seed_class)}</td>
            <td class="px-4 py-3 text-right">${fmtNum(v.standard_bag_weight_kg, 1)} kg · ${fmtPhp(v.standard_unit_cost_php)}</td>
            <td class="px-4 py-3 space-x-1">${ecos || '—'}</td>
            <td class="px-4 py-3 text-right text-slate-700">${v.maturity_days ? v.maturity_days + 'd' : '—'} · ${v.avg_yield_t_ha ? fmtNum(v.avg_yield_t_ha, 2) + ' t/ha' : '—'}</td>
            <td class="px-4 py-3">
              <span class="px-2.5 py-0.5 text-xs font-semibold rounded-full ${active ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-600'}">${active ? 'Active' : 'Inactive'}</span>
            </td>
            <td class="px-4 py-3 text-right space-x-1.5">
              <button type="button" onclick="openVarietyModal(${v.id})" class="px-2.5 py-1 text-xs font-semibold rounded-lg border border-slate-300 hover:bg-slate-100">Edit</button>
              <button type="button" onclick="toggleVariety(${v.id}, ${active ? 0 : 1})" class="px-2.5 py-1 text-xs font-semibold rounded-lg ${active ? 'border border-rose-200 text-rose-700 hover:bg-rose-50' : 'border border-emerald-200 text-emerald-700 hover:bg-emerald-50'}">${active ? 'Deactivate' : 'Activate'}</button>
            </td>
          </tr>
        `;
      }).join('');
    }

    function renderBarangays() {
      const q = document.getElementById('barangaySearch').value.trim().toLowerCase();
      const rows = state.barangays.filter((b) => {
        if (!q) return true;
        return `${b.barangay_name} ${b.dominant_ecosystem || ''}`.toLowerCase().includes(q);
      });

      const totals = rows.reduce((acc, b) => {
        acc.irr += Number(b.irrigated_ha || 0);
        acc.rl += Number(b.rainfed_lowland_ha || 0);
        acc.ru += Number(b.rainfed_upland_ha || 0);
        acc.tot += Number(b.total_rice_ha || 0);
        return acc;
      }, { irr: 0, rl: 0, ru: 0, tot: 0 });

      document.getElementById('barangayTotalsSummary').textContent =
        `Showing ${rows.length} barangays · Total: ${fmtNum(totals.tot, 2)} ha (Irr: ${fmtNum(totals.irr, 2)}, RL: ${fmtNum(totals.rl, 2)}, RU: ${fmtNum(totals.ru, 2)})`;

      document.getElementById('barangaysTbody').innerHTML = rows.map((b) => {
        const hasCoords = b.center_lat !== null && b.center_lng !== null && b.center_lat !== '' && b.center_lng !== '';
        return `
          <tr class="hover:bg-slate-50/70">
            <td class="px-4 py-3 font-semibold text-slate-900">${esc(b.barangay_name)}</td>
            <td class="px-4 py-3 text-right">${fmtNum(b.irrigated_ha, 2)}</td>
            <td class="px-4 py-3 text-right">${fmtNum(b.rainfed_lowland_ha, 2)}</td>
            <td class="px-4 py-3 text-right">${fmtNum(b.rainfed_upland_ha, 2)}</td>
            <td class="px-4 py-3 text-right font-semibold">${fmtNum(b.total_rice_ha, 2)}</td>
            <td class="px-4 py-3">${esc(b.dominant_ecosystem || 'None')}</td>
            <td class="px-4 py-3">
              <span class="px-2 py-0.5 text-xs font-medium rounded-full ${hasCoords ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'}">${hasCoords ? 'Mapped' : 'No Coords'}</span>
            </td>
            <td class="px-4 py-3 text-right">
              <button type="button" onclick="openBarangayModal(${b.id})" class="px-2.5 py-1 text-xs font-semibold rounded-lg border border-slate-300 hover:bg-slate-100">Edit</button>
            </td>
          </tr>
        `;
      }).join('');
    }

    function renderSeasonsClustersFinancial() {
      document.getElementById('seasonsTbody').innerHTML = state.seasons.length
        ? state.seasons.map((s) => `
            <tr>
              <td class="px-3 py-2.5 font-semibold text-slate-900">${esc(s.season_label || s.season_year)}</td>
              <td class="px-3 py-2.5">${esc(s.status || (Number(s.is_active) ? 'Active' : 'Inactive'))}</td>
              <td class="px-3 py-2.5">${Number(s.is_default) === 1 ? '<span class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800 font-semibold">Default</span>' : '—'}</td>
              <td class="px-3 py-2.5 text-right space-x-1">
                ${Number(s.is_default) !== 1 ? `<button type="button" onclick="setDefaultSeason(${s.id})" class="px-2 py-1 rounded border border-slate-300 hover:bg-slate-50">Set Default</button>` : ''}
                <button type="button" onclick="openSeasonModal(${s.id})" class="px-2 py-1 rounded border border-slate-300 hover:bg-slate-50">Edit</button>
              </td>
            </tr>
          `).join('')
        : '<tr><td colspan="4" class="px-3 py-4 text-center text-slate-500">No cropping_seasons table rows yet.</td></tr>';

      document.getElementById('clustersTbody').innerHTML = state.clusters.map((c) => `
        <tr class="hover:bg-slate-50/70">
          <td class="px-4 py-3 font-semibold text-slate-900">Cluster ${esc(c.cluster_number)}</td>
          <td class="px-4 py-3">${esc(c.season_year)}</td>
          <td class="px-4 py-3"><span class="px-2.5 py-0.5 text-xs font-semibold rounded-full bg-sky-100 text-sky-800">${esc(c.endorsement_status)}</span></td>
          <td class="px-4 py-3 text-xs text-slate-600">Endorsed: ${esc(c.endorsement_date || '—')} · Delivery: ${esc(c.target_delivery_schedule || '—')}</td>
          <td class="px-4 py-3 text-right">
            <button type="button" onclick="openClusterModal(${c.id})" class="px-2.5 py-1 text-xs font-semibold rounded-lg border border-slate-300 hover:bg-slate-100">Edit</button>
          </td>
        </tr>
      `).join('');

      document.getElementById('financialTbody').innerHTML = state.financial_allocations.map((f) => `
        <tr class="hover:bg-slate-50/70">
          <td class="px-4 py-3">${esc(f.season_year)}</td>
          <td class="px-4 py-3 font-medium text-slate-900">${esc(f.funding_source)}</td>
          <td class="px-4 py-3">${esc(f.seed_class)}</td>
          <td class="px-4 py-3 text-right">${fmtNum(f.allocated_bags)}</td>
          <td class="px-4 py-3 text-right">${fmtPhp(f.unit_cost_php)}</td>
          <td class="px-4 py-3 text-right font-semibold text-emerald-800">${fmtPhp(f.total_budget_php)}</td>
          <td class="px-4 py-3 text-right">
            <button type="button" onclick="openFinancialModal(${f.id})" class="px-2.5 py-1 text-xs font-semibold rounded-lg border border-slate-300 hover:bg-slate-100">Edit</button>
          </td>
        </tr>
      `).join('');
    }

    function renderAuditLogs() {
      document.getElementById('auditTbody').innerHTML = state.audit_logs.map((a) => `
        <tr>
          <td class="px-3 py-2.5 text-slate-500 whitespace-nowrap">${esc(a.created_at)}</td>
          <td class="px-3 py-2.5 font-medium text-slate-800">${esc(a.actor_name || ('User #' + a.user_id))} <span class="text-slate-400">(${esc(a.actor_role || '')})</span></td>
          <td class="px-3 py-2.5 font-mono text-emerald-800">${esc(a.action_type)}</td>
          <td class="px-3 py-2.5">${esc(a.table_name)} #${esc(a.record_id)}</td>
          <td class="px-3 py-2.5 text-slate-600">${esc(a.reason || '')}</td>
        </tr>
      `).join('');
    }

    window.openBatchModal = function(id = null) {
      const form = document.getElementById('batchForm');
      form.reset();
      form.elements.id.value = '';
      document.getElementById('batchModalTitle').textContent = id ? 'Edit Seed Batch' : 'Add Seed Batch';
      if (id) {
        const b = state.batches.find((x) => Number(x.id) === Number(id));
        if (!b) return;
        for (const [k, v] of Object.entries(b)) {
          if (form.elements[k]) form.elements[k].value = v ?? '';
        }
      }
      openModal('batchModal');
    };

    document.getElementById('btnGenQr').addEventListener('click', () => {
      const form = document.getElementById('batchForm');
      const lot = (form.elements.lot_number.value || '').trim().toUpperCase();
      if (!lot) return showToast('Enter a Lot Number first.', 'error');
      form.elements.qr_code_token.value = `QR-${lot}`;
    });

    document.getElementById('batchVarietySelect').addEventListener('change', (e) => {
      const opt = e.target.selectedOptions[0];
      const costInput = document.getElementById('batchForm').elements.unit_cost_php;
      if (opt && opt.dataset.cost && !costInput.value) {
        costInput.value = opt.dataset.cost;
      }
    });

    document.getElementById('batchForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      const data = Object.fromEntries(new FormData(e.target).entries());
      try {
        const res = await apiPost({ action: 'save_batch', ...data });
        showToast(res.message);
        closeModal('batchModal');
        await loadBootstrap();
      } catch (err) {
        showToast(err.message, 'error');
      }
    });

    window.openVarietyModal = function(id = null) {
      const form = document.getElementById('varietyForm');
      form.reset();
      form.elements.id.value = '';
      form.elements.is_active.checked = true;
      document.getElementById('varietyModalTitle').textContent = id ? 'Edit Variety' : 'Add Variety';
      if (id) {
        const v = state.varieties.find((x) => Number(x.id) === Number(id));
        if (!v) return;
        for (const [k, val] of Object.entries(v)) {
          if (form.elements[k] && form.elements[k].type !== 'checkbox') {
            form.elements[k].value = val ?? '';
          }
        }
        form.elements.suitable_irrigated.checked = Number(v.suitable_irrigated) === 1;
        form.elements.suitable_rainfed_lowland.checked = Number(v.suitable_rainfed_lowland) === 1;
        form.elements.suitable_rainfed_upland.checked = Number(v.suitable_rainfed_upland) === 1;
        form.elements.is_active.checked = Number(v.is_active) === 1;
      }
      openModal('varietyModal');
    };

    document.getElementById('varietySeedClass').addEventListener('change', (e) => {
      const bagEl = document.getElementById('varietyBagWeight');
      if (!bagEl.value) bagEl.value = e.target.value === 'Hybrid' ? '15.00' : '20.00';
    });

    document.getElementById('varietyForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      const f = e.target;
      const payload = {
        action: 'save_variety',
        id: f.elements.id.value,
        variety_code: f.elements.variety_code.value,
        seed_class: f.elements.seed_class.value,
        standard_bag_weight_kg: f.elements.standard_bag_weight_kg.value,
        standard_unit_cost_php: f.elements.standard_unit_cost_php.value,
        maturity_days: f.elements.maturity_days.value,
        avg_yield_t_ha: f.elements.avg_yield_t_ha.value,
        agronomic_traits: f.elements.agronomic_traits.value,
        suitable_irrigated: f.elements.suitable_irrigated.checked ? 1 : 0,
        suitable_rainfed_lowland: f.elements.suitable_rainfed_lowland.checked ? 1 : 0,
        suitable_rainfed_upland: f.elements.suitable_rainfed_upland.checked ? 1 : 0,
        is_active: f.elements.is_active.checked ? 1 : 0,
        reason: f.elements.reason.value
      };
      try {
        const res = await apiPost(payload);
        showToast(res.message);
        closeModal('varietyModal');
        await loadBootstrap();
      } catch (err) {
        showToast(err.message, 'error');
      }
    });

    window.toggleVariety = async function(id, nextActive) {
      try {
        const res = await apiPost({ action: 'toggle_variety_active', id, is_active: nextActive });
        showToast(res.message);
        await loadBootstrap();
      } catch (err) {
        showToast(err.message, 'error');
      }
    };

    function updateBarangayPreview() {
      const irr = Number(document.getElementById('brgyIrrHa').value || 0);
      const rl = Number(document.getElementById('brgyRainLowHa').value || 0);
      const ru = Number(document.getElementById('brgyRainUpHa').value || 0);
      document.getElementById('brgyTotalPreview').textContent = `${(irr + rl + ru).toFixed(4)} ha`;
    }

    ['brgyIrrHa', 'brgyRainLowHa', 'brgyRainUpHa'].forEach((id) => {
      document.getElementById(id).addEventListener('input', updateBarangayPreview);
    });

    document.getElementById('btnAutoEco').addEventListener('click', () => {
      const irr = Number(document.getElementById('brgyIrrHa').value || 0);
      const rl = Number(document.getElementById('brgyRainLowHa').value || 0);
      const ru = Number(document.getElementById('brgyRainUpHa').value || 0);
      const ecoEl = document.getElementById('brgyDominantEco');
      if (irr + rl + ru <= 0) return (ecoEl.value = 'None');
      if (irr >= rl && irr >= ru) ecoEl.value = 'Irrigated';
      else if (rl >= irr && rl >= ru) ecoEl.value = 'Rainfed-Lowland';
      else ecoEl.value = 'Rainfed-Upland';
    });

    window.openBarangayModal = function(id) {
      const b = state.barangays.find((x) => Number(x.id) === Number(id));
      if (!b) return;
      const form = document.getElementById('barangayForm');
      form.reset();
      document.getElementById('barangayModalTitle').textContent = `Edit Barangay — ${b.barangay_name}`;
      for (const [k, v] of Object.entries(b)) {
        if (form.elements[k]) form.elements[k].value = v ?? '';
      }
      updateBarangayPreview();
      openModal('barangayModal');
    };

    document.getElementById('barangayForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      const data = Object.fromEntries(new FormData(e.target).entries());
      try {
        const res = await apiPost({ action: 'save_barangay', ...data });
        showToast(res.message);
        closeModal('barangayModal');
        await loadBootstrap();
      } catch (err) {
        showToast(err.message, 'error');
      }
    });

    window.openSeasonModal = function(id = null) {
      const form = document.getElementById('seasonForm');
      form.reset();
      form.elements.id.value = '';
      document.getElementById('seasonModalTitle').textContent = id ? 'Edit Cropping Season' : 'New Cropping Season';
      if (id) {
        const s = state.seasons.find((x) => Number(x.id) === Number(id));
        if (!s) return;
        for (const [k, v] of Object.entries(s)) {
          if (form.elements[k] && form.elements[k].type !== 'checkbox') form.elements[k].value = v ?? '';
        }
        form.elements.is_default.checked = Number(s.is_default) === 1;
      }
      openModal('seasonModal');
    };

    document.getElementById('seasonForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      const f = e.target;
      const data = {
        ...Object.fromEntries(new FormData(f).entries()),
        is_default: f.elements.is_default.checked ? 1 : 0,
        is_active: f.elements.status.value === 'Active' ? 1 : 0
      };
      try {
        const res = await apiPost({ action: 'save_season', ...data });
        showToast(res.message);
        closeModal('seasonModal');
        await loadBootstrap();
      } catch (err) {
        showToast(err.message, 'error');
      }
    });

    window.setDefaultSeason = async function(id) {
      try {
        const res = await apiPost({ action: 'set_default_season', id });
        showToast(res.message);
        await loadBootstrap();
      } catch (err) {
        showToast(err.message, 'error');
      }
    };

    document.getElementById('cloneSeasonForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      const data = Object.fromEntries(new FormData(e.target).entries());
      try {
        const res = await apiPost({ action: 'clone_season_baselines', ...data });
        showToast(res.message);
        await loadBootstrap();
      } catch (err) {
        showToast(err.message, 'error');
      }
    });

    window.openClusterModal = function(id = null) {
      const form = document.getElementById('clusterForm');
      form.reset();
      form.elements.id.value = '';
      document.getElementById('clusterModalTitle').textContent = id ? 'Edit Cluster' : 'Add Cluster';
      if (id) {
        const c = state.clusters.find((x) => Number(x.id) === Number(id));
        if (!c) return;
        for (const [k, v] of Object.entries(c)) {
          if (form.elements[k]) form.elements[k].value = v ?? '';
        }
      }
      openModal('clusterModal');
    };

    document.getElementById('clusterForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      const data = Object.fromEntries(new FormData(e.target).entries());
      try {
        const res = await apiPost({ action: 'save_cluster', ...data });
        showToast(res.message);
        closeModal('clusterModal');
        await loadBootstrap();
      } catch (err) {
        showToast(err.message, 'error');
      }
    });

    window.openFinancialModal = function(id = null) {
      const form = document.getElementById('financialForm');
      form.reset();
      form.elements.id.value = '';
      document.getElementById('financialModalTitle').textContent = id ? 'Edit Financial Allocation' : 'Add Financial Allocation';
      if (id) {
        const f = state.financial_allocations.find((x) => Number(x.id) === Number(id));
        if (!f) return;
        for (const [k, v] of Object.entries(f)) {
          if (form.elements[k]) form.elements[k].value = v ?? '';
        }
      }
      openModal('financialModal');
    };

    document.getElementById('financialForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      const data = Object.fromEntries(new FormData(e.target).entries());
      try {
        const res = await apiPost({ action: 'save_financial_allocation', ...data });
        showToast(res.message);
        closeModal('financialModal');
        await loadBootstrap();
      } catch (err) {
        showToast(err.message, 'error');
      }
    });

    document.getElementById('btnOpenVarietyModal').addEventListener('click', () => openVarietyModal());
    document.getElementById('btnOpenSeasonModal').addEventListener('click', () => openSeasonModal());
    document.getElementById('btnOpenClusterModal').addEventListener('click', () => openClusterModal());
    document.getElementById('btnOpenFinancialModal').addEventListener('click', () => openFinancialModal());
    document.getElementById('btnRefreshAll').addEventListener('click', loadBootstrap);

    ['batchSearch', 'batchSeasonFilter', 'batchViabilityFilter', 'batchVarietyFilter'].forEach((id) => {
      document.getElementById(id).addEventListener('input', renderBatches);
      document.getElementById(id).addEventListener('change', renderBatches);
    });
    document.getElementById('barangaySearch').addEventListener('input', renderBarangays);

    switchTab('batches');
    loadBootstrap();
  </script>
</body>
</html>