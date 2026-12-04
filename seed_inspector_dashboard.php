<?php
declare(strict_types=1);

session_start();

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'seed_inspector') {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/db.php';

$currentUserId = (int)$_SESSION['user_id'];
$currentName   = (string)($_SESSION['full_name'] ?? 'Labo Seed & Stock Officer');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$pwMessage = '';
$pwError   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    $submittedToken = (string)($_POST['csrf_token'] ?? '');
    $currentPw      = (string)($_POST['current_password'] ?? '');
    $newPw          = (string)($_POST['new_password'] ?? '');
    $confirmPw      = (string)($_POST['confirm_password'] ?? '');

    if (!hash_equals($_SESSION['csrf_token'], $submittedToken)) {
        $pwError = 'Invalid security token. Please refresh and try again.';
    } elseif ($currentPw === '' || $newPw === '' || $confirmPw === '') {
        $pwError = 'Please complete all password fields.';
    } elseif (strlen($newPw) < 8) {
        $pwError = 'New password must be at least 8 characters long.';
    } elseif ($newPw !== $confirmPw) {
        $pwError = 'New password and confirmation do not match.';
    } elseif ($newPw === $currentPw) {
        $pwError = 'New password must be different from your current password.';
    } else {
        try {
            $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = :id AND is_active = 1 LIMIT 1");
            $stmt->execute(['id' => $currentUserId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row || !password_verify($currentPw, (string)$row['password_hash'])) {
                $pwError = 'Current password is incorrect.';
            } else {
                $newHash = password_hash($newPw, PASSWORD_DEFAULT);
                $upd = $pdo->prepare("UPDATE users SET password_hash = :hash WHERE id = :id");
                $upd->execute(['hash' => $newHash, 'id' => $currentUserId]);
                session_regenerate_id(true);
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                $pwMessage = 'Password updated successfully.';
            }
        } catch (Throwable $e) {
            $pwError = 'Unable to update password right now.';
        }
    }
}

$activeTabAfterPost = isset($_POST['change_password']) ? 'security' : 'overview';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Seed Inspector Quality Command — OMAg Labo</title>
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet" />
  <script src="https://cdn.tailwindcss.com"></script>
  <script>
    tailwind.config = {
      theme: {
        extend: {
          fontFamily: {
            sans: ['Inter', 'system-ui', '-apple-system', 'sans-serif'],
          },
        },
      },
    };
  </script>
  <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
  <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
  <script src="labo_gis_map.js"></script>
  <style>
    .tabular-nums { font-variant-numeric: tabular-nums; }
    .qa-sidebar {
      background-color: #0b192c;
      background-image:
        radial-gradient(circle at 15% 10%, rgba(14, 165, 233, 0.16), transparent 45%),
        linear-gradient(180deg, #0f223b 0%, #081220 100%);
    }
    @media print {
      .no-print { display: none !important; }
      body { background: #ffffff !important; }
      .print-card { box-shadow: none !important; border: 1px solid #cbd5e1 !important; }
      .tab-panel { display: block !important; }
    }
  </style>
</head>
<body class="bg-[#f1f5f9] text-slate-800 antialiased selection:bg-sky-800 selection:text-white">
  <!-- Mobile Sidebar Backdrop -->
  <div id="sidebar-backdrop" onclick="toggleSidebar(false)" class="fixed inset-0 bg-slate-950/55 z-30 hidden lg:hidden no-print"></div>

  <div class="min-h-screen flex">
    <!-- Left Sidebar -->
    <aside id="sidebar" class="fixed lg:static inset-y-0 left-0 z-40 w-64 qa-sidebar text-slate-100 flex flex-col justify-between transform -translate-x-full lg:translate-x-0 transition-transform duration-150 border-r border-slate-900 no-print">
      <div>
        <!-- Brand Header -->
        <div class="px-5 py-4 border-b border-white/10 flex items-center justify-between">
          <div class="flex items-center gap-3 min-w-0">
            <div class="w-10 h-10 rounded-full bg-white p-0.5 shadow-md ring-2 ring-sky-400/30 flex items-center justify-center shrink-0 overflow-hidden">
              <img
                src="omag_logo.jpg"
                alt="OMAg Labo QA"
                class="w-full h-full object-cover rounded-full"
                onerror="this.classList.add('hidden'); this.nextElementSibling.classList.remove('hidden');"
              />
              <span class="hidden text-slate-950 font-extrabold text-xs">QA</span>
            </div>
            <div class="min-w-0">
              <div class="text-sm font-extrabold tracking-tight text-white truncate">OMAg Labo QA</div>
              <div class="text-[11px] text-sky-200/75 truncate">BPI-NSQCS Lab &amp; Stock</div>
            </div>
          </div>
          <button type="button" onclick="toggleSidebar(false)" class="lg:hidden text-slate-300 hover:text-white text-sm px-2 py-1 cursor-pointer">
            &#10005;
          </button>
        </div>

        <!-- Role Pill -->
        <div class="px-5 py-3.5 bg-white/[0.04] border-b border-white/10">
          <div class="text-[10px] font-bold uppercase tracking-[0.14em] text-amber-300/90">Active Workspace</div>
          <div class="text-xs font-bold text-white mt-1 truncate">Seed Inspector &amp; Custodian</div>
          <div class="inline-flex items-center gap-1.5 mt-1.5 text-[10px] font-mono bg-sky-950/90 text-sky-200 border border-sky-700/50 px-2 py-0.5 rounded-md">
            <span class="h-1.5 w-1.5 rounded-full bg-sky-400"></span>
            seed_inspector
          </div>
        </div>

        <!-- In-Place Navigation -->
        <nav class="p-3 space-y-1 text-[13px]" aria-label="Inspector sections">
          <button type="button" data-tab="overview" onclick="switchTab('overview')" class="nav-btn w-full flex items-center justify-start gap-2.5 px-3 py-2.5 rounded-xl text-left transition cursor-pointer">
            <span class="shrink-0">&#128203;</span>
            <span class="flex-1 text-left truncate">Quality Overview</span>
          </button>
          <button type="button" data-tab="testing" onclick="switchTab('testing')" class="nav-btn w-full flex items-center justify-start gap-2.5 px-3 py-2.5 rounded-xl text-left transition cursor-pointer">
            <span class="shrink-0">&#129514;</span>
            <span class="flex-1 text-left truncate">Log Viability Test</span>
          </button>
          <button type="button" data-tab="inventory" onclick="switchTab('inventory')" class="nav-btn w-full flex items-center justify-start gap-2.5 px-3 py-2.5 rounded-xl text-left transition cursor-pointer">
            <span class="shrink-0">&#128230;</span>
            <span class="flex-1 text-left truncate">Warehouse Lot Queue</span>
          </button>
          <button type="button" data-tab="feedback" onclick="switchTab('feedback')" class="nav-btn w-full flex items-center justify-between gap-2 px-3 py-2.5 rounded-xl text-left transition cursor-pointer">
            <span class="flex items-center gap-2.5 min-w-0 flex-1 text-left">
              <span class="shrink-0">&#128226;</span>
              <span class="truncate text-left">Field Feedback</span>
            </span>
            <span id="nav-feedback-badge" class="shrink-0 text-[10px] font-bold px-1.5 py-0.5 rounded-full bg-amber-400/20 text-amber-200 tabular-nums">0</span>
          </button>
          <button type="button" data-tab="gis" onclick="switchTab('gis')" class="nav-btn w-full flex items-center justify-start gap-2.5 px-3 py-2.5 rounded-xl text-left transition cursor-pointer">
            <span class="shrink-0">&#128506;</span>
            <span class="flex-1 text-left truncate">Barangay GIS Map</span>
          </button>
          <button type="button" data-tab="trace" onclick="switchTab('trace')" class="nav-btn w-full flex items-center justify-start gap-2.5 px-3 py-2.5 rounded-xl text-left transition cursor-pointer">
            <span class="shrink-0">&#128269;</span>
            <span class="flex-1 text-left truncate">Lot &amp; QR Verification</span>
          </button>
          <button type="button" data-tab="security" onclick="switchTab('security')" class="nav-btn w-full flex items-center justify-start gap-2.5 px-3 py-2.5 rounded-xl text-left transition cursor-pointer">
            <span class="shrink-0">&#128274;</span>
            <span class="flex-1 text-left truncate">Account Security</span>
          </button>
        </nav>
      </div>

      <!-- Sidebar Footer Standards -->
      <div class="p-4 border-t border-white/10 bg-black/20 text-[11px] text-slate-300 space-y-1 tabular-nums">
        <div class="font-bold text-amber-300/95 tracking-tight">BPI-NSQCS Compliance</div>
        <div>Germination: <span class="text-emerald-400 font-bold">&ge; 85.0%</span></div>
        <div>Moisture Content: <span class="text-sky-400 font-bold">&le; 14.0%</span></div>
      </div>
    </aside>

    <!-- Main Content Column -->
    <div class="flex-1 flex flex-col min-w-0">
      <!-- Top Utility Bar -->
      <header class="sticky top-0 z-20 bg-white/95 backdrop-blur-xs border-b border-slate-200/90 px-4 sm:px-6 py-3 flex flex-wrap items-center justify-between gap-3 no-print">
        <div class="flex items-center gap-3 min-w-0">
          <button type="button" onclick="toggleSidebar(true)" class="lg:hidden p-2 rounded-xl border border-slate-200 text-slate-700 hover:bg-slate-50 text-sm cursor-pointer">
            &#9776;
          </button>
          <div class="min-w-0">
            <h1 id="page-heading" class="text-base sm:text-xl font-extrabold text-slate-900 tracking-tight leading-tight truncate">
              Quality Overview
            </h1>
            <p class="text-xs text-slate-500 truncate">
              Signed in as <span class="font-semibold text-slate-700"><?= htmlspecialchars($currentName) ?></span> &bull; Seed Quality &amp; Warehouse Control
            </p>
          </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <button type="button" onclick="refreshAll(true)" class="h-9 inline-flex items-center gap-1.5 px-3 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 text-xs font-semibold text-slate-700 transition cursor-pointer">
            <span id="refresh-icon">&#8635;</span><span>Sync Lots</span>
          </button>

          <button type="button" id="btn-scan" onclick="runAlertScan()" class="h-9 inline-flex items-center gap-1.5 px-3.5 rounded-xl bg-[#0369a1] hover:bg-[#075985] text-xs font-bold text-white shadow-xs transition cursor-pointer">
            <span>&#9889;</span><span>Run Retest Scan</span>
          </button>

          <button type="button" onclick="toggleAlertsPanel()" id="alert-badge" class="h-9 px-3 rounded-full bg-amber-100/90 hover:bg-amber-200/80 border border-amber-300/80 text-amber-950 text-xs font-bold transition cursor-pointer tabular-nums">
            Alerts: 0
          </button>

          <a href="logout.php" class="h-9 inline-flex items-center px-3.5 rounded-xl bg-slate-900 hover:bg-red-700 text-white text-xs font-bold transition">
            Logout
          </a>
        </div>
      </header>

      <!-- Toast / Status Banner -->
      <div id="status-banner" class="mx-4 sm:mx-6 mt-4 px-4 py-2.5 rounded-xl text-xs font-semibold border hidden no-print"></div>

      <!-- Workspace Container -->
      <main class="p-4 sm:p-6 space-y-5 max-w-[1440px] w-full mx-auto">
        <!-- Always-Visible Top KPI Strip -->
        <section class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 tabular-nums">
          <div class="bg-white rounded-2xl border border-slate-200/90 p-5 shadow-xs hover:border-slate-300 transition print-card">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Total Warehouse Lots</span>
              <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-slate-100 text-slate-700 border border-slate-200">Registry</span>
            </div>
            <div id="kpi-total-lots" class="text-2xl sm:text-[26px] font-extrabold text-slate-900 mt-2.5 tracking-tight">0</div>
            <div id="kpi-bags-total" class="text-xs text-slate-500 mt-2">0 total bags on hand</div>
          </div>

          <div class="bg-white rounded-2xl border border-slate-200/90 p-5 shadow-xs hover:border-slate-300 transition print-card">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Cleared for Release</span>
              <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-800 border border-emerald-200/70">Passed</span>
            </div>
            <div id="kpi-passed" class="text-2xl sm:text-[26px] font-extrabold text-emerald-700 mt-2.5 tracking-tight">0</div>
            <div class="text-xs text-slate-500 mt-2">&ge;85% germ &amp; &le;14% moisture</div>
          </div>

          <div class="bg-white rounded-2xl border border-slate-200/90 p-5 shadow-xs hover:border-slate-300 transition print-card">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Due for Retest (&le;14d)</span>
              <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-amber-50 text-amber-800 border border-amber-200/80">Schedule</span>
            </div>
            <div id="kpi-due" class="text-2xl sm:text-[26px] font-extrabold text-amber-600 mt-2.5 tracking-tight">0</div>
            <div class="text-xs text-slate-500 mt-2">Requires laboratory re-sampling</div>
          </div>

          <div class="bg-white rounded-2xl border border-slate-200/90 p-5 shadow-xs hover:border-slate-300 transition print-card">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Quarantined Lots</span>
              <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-red-50 text-red-700 border border-red-200/80">Blocked</span>
            </div>
            <div id="kpi-quarantined" class="text-2xl sm:text-[26px] font-extrabold text-red-600 mt-2.5 tracking-tight">0</div>
            <div class="text-xs text-slate-500 mt-2">Locked from field distribution</div>
          </div>
        </section>

        <!-- Viability & Quarantine Alerts Panel (Toggled In-Place) -->
        <section id="alerts-panel" class="bg-amber-50/90 border border-amber-300 rounded-2xl p-4 shadow-xs hidden">
          <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
            <h2 class="text-sm font-bold text-amber-950 flex items-center gap-2">
              <span>&#9888;&#65039;</span><span>Testing Reminders &amp; Quarantine Notifications</span>
            </h2>
            <button type="button" onclick="document.getElementById('alerts-panel').classList.add('hidden')" class="text-xs font-semibold text-amber-900 hover:underline no-print cursor-pointer">
              Hide
            </button>
          </div>
          <ul id="alerts-list" class="text-xs text-amber-950 space-y-1.5 list-disc pl-5"></ul>
        </section>

        <!-- TAB 1: QUALITY OVERVIEW -->
        <div id="panel-overview" class="tab-panel space-y-5">
          <section class="grid grid-cols-1 lg:grid-cols-12 gap-5">
            <div class="lg:col-span-8 bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs print-card">
              <div class="flex items-center justify-between gap-2 mb-4">
                <div>
                  <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Priority Retest &amp; Quarantine Watchlist</h2>
                  <p class="text-xs text-slate-500 mt-0.5">Lots closest to retest deadline or currently quarantined</p>
                </div>
                <button type="button" onclick="switchTab('inventory')" class="text-xs font-bold text-sky-700 hover:text-sky-900 hover:underline no-print cursor-pointer">
                  View All Lots &rarr;
                </button>
              </div>
              <div class="overflow-x-auto">
                <table class="w-full text-xs text-left border-collapse tabular-nums">
                  <thead>
                    <tr class="bg-slate-50 border-y border-slate-200 text-[11px] font-bold uppercase tracking-wider text-slate-600">
                      <th class="py-2.5 px-3">Lot #</th>
                      <th class="py-2.5 px-3">Variety</th>
                      <th class="py-2.5 px-3">Germ %</th>
                      <th class="py-2.5 px-3">Moist %</th>
                      <th class="py-2.5 px-3">Due In</th>
                      <th class="py-2.5 px-3">Status</th>
                    </tr>
                  </thead>
                  <tbody id="watchlist-tbody" class="divide-y divide-slate-100"></tbody>
                </table>
              </div>
            </div>

            <div class="lg:col-span-4 bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs flex flex-col justify-between space-y-4 print-card">
              <div class="space-y-1">
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Inspector Quick Actions</h2>
                <p class="text-xs text-slate-500">Jump straight to lab entry, field escalations, or stock audit.</p>
              </div>
              <div class="grid grid-cols-1 gap-2.5 no-print">
                <button type="button" onclick="switchTab('testing')" class="w-full text-left px-4 py-3 rounded-xl border border-slate-200/90 hover:border-sky-600 hover:bg-sky-50/40 transition flex items-center justify-between group cursor-pointer">
                  <span class="text-xs font-bold text-slate-800 group-hover:text-sky-950">&#129514; Record New Germination Test</span>
                  <span class="text-xs text-slate-400 group-hover:text-sky-700 transition">&rarr;</span>
                </button>
                <button type="button" onclick="switchTab('inventory')" class="w-full text-left px-4 py-3 rounded-xl border border-slate-200/90 hover:border-sky-600 hover:bg-sky-50/40 transition flex items-center justify-between group cursor-pointer">
                  <span class="text-xs font-bold text-slate-800 group-hover:text-sky-950">&#128230; Audit Warehouse Seed Lots</span>
                  <span class="text-xs text-slate-400 group-hover:text-sky-700 transition">&rarr;</span>
                </button>
                <button type="button" onclick="switchTab('feedback')" class="w-full text-left px-4 py-3 rounded-xl border border-slate-200/90 hover:border-sky-600 hover:bg-sky-50/40 transition flex items-center justify-between group cursor-pointer">
                  <span class="text-xs font-bold text-slate-800 group-hover:text-sky-950">&#128226; Review Field Germination Escalations</span>
                  <span class="text-xs text-slate-400 group-hover:text-sky-700 transition">&rarr;</span>
                </button>
                <button type="button" onclick="switchTab('gis')" class="w-full text-left px-4 py-3 rounded-xl border border-slate-200/90 hover:border-sky-600 hover:bg-sky-50/40 transition flex items-center justify-between group cursor-pointer">
                  <span class="text-xs font-bold text-slate-800 group-hover:text-sky-950">&#128506; Inspect Barangay GIS Map</span>
                  <span class="text-xs text-slate-400 group-hover:text-sky-700 transition">&rarr;</span>
                </button>
                <button type="button" onclick="switchTab('trace')" class="w-full text-left px-4 py-3 rounded-xl border border-slate-200/90 hover:border-sky-600 hover:bg-sky-50/40 transition flex items-center justify-between group cursor-pointer">
                  <span class="text-xs font-bold text-slate-800 group-hover:text-sky-950">&#128269; Verify Lot &amp; QR Lineage</span>
                  <span class="text-xs text-slate-400 group-hover:text-sky-700 transition">&rarr;</span>
                </button>
                <button type="button" onclick="switchTab('security')" class="w-full text-left px-4 py-3 rounded-xl border border-slate-200/90 hover:border-sky-600 hover:bg-sky-50/40 transition flex items-center justify-between group cursor-pointer">
                  <span class="text-xs font-bold text-slate-800 group-hover:text-sky-950">&#128274; Change Inspector Password</span>
                  <span class="text-xs text-slate-400 group-hover:text-sky-700 transition">&rarr;</span>
                </button>
              </div>
            </div>
          </section>
        </div>

        <!-- TAB 2: LOG VIABILITY TEST -->
        <div id="panel-testing" class="tab-panel hidden space-y-5">
          <section class="grid grid-cols-1 lg:grid-cols-12 gap-5">
            <div class="lg:col-span-8 bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs space-y-4 print-card">
              <div>
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Log BPI-NSQCS Seed Viability Test</h2>
                <p class="text-xs text-slate-500 mt-0.5">Lots scoring below 85.0% germination or above 14.0% moisture are quarantined automatically.</p>
              </div>

              <form onsubmit="submitViability(event)" class="space-y-3.5 text-sm">
                <div>
                  <label for="vtest-batch" class="block text-xs font-semibold text-slate-700 mb-1">Target Warehouse Seed Lot</label>
                  <select id="vtest-batch" required class="w-full h-10 border border-slate-300 rounded-xl px-3 bg-white"></select>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3.5 tabular-nums">
                  <div>
                    <label for="vtest-sample" class="block text-xs font-semibold text-slate-700 mb-1">Sample Size (Seeds)</label>
                    <input id="vtest-sample" type="number" value="400" min="50" oninput="updateLivePreview()" required class="w-full h-10 border border-slate-300 rounded-xl px-3" />
                  </div>
                  <div>
                    <label for="vtest-germ" class="block text-xs font-semibold text-slate-700 mb-1">Germinated Seeds</label>
                    <input id="vtest-germ" type="number" value="356" min="0" oninput="updateLivePreview()" required class="w-full h-10 border border-slate-300 rounded-xl px-3" />
                  </div>
                  <div>
                    <label for="vtest-moisture" class="block text-xs font-semibold text-slate-700 mb-1">Moisture Content (%)</label>
                    <input id="vtest-moisture" type="number" step="0.1" min="0" max="100" value="12.5" oninput="updateLivePreview()" required class="w-full h-10 border border-slate-300 rounded-xl px-3" />
                  </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                  <div>
                    <label for="vtest-next-date" class="block text-xs font-semibold text-slate-700 mb-1">Next Recommended Retest Date</label>
                    <input id="vtest-next-date" type="date" required class="w-full h-10 border border-slate-300 rounded-xl px-3" />
                  </div>
                  <div class="flex items-end">
                    <button type="button" onclick="setRetestDays(90)" class="w-full h-10 border border-slate-300 hover:bg-slate-50 text-xs font-semibold text-slate-700 px-3 rounded-xl transition cursor-pointer">
                      Set Standard +90 Days
                    </button>
                  </div>
                </div>

                <button type="submit" id="btn-submit-vtest" class="w-full h-11 bg-[#0369a1] hover:bg-[#075985] text-white rounded-xl text-xs font-bold transition shadow-xs cursor-pointer">
                  Save Viability Result &amp; Update Lot Status
                </button>
              </form>
              <div id="vtest-feedback" class="text-xs font-semibold min-h-[1.25rem]"></div>
            </div>

            <!-- Live Compliance Calculator Card -->
            <div class="lg:col-span-4 bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs flex flex-col justify-between space-y-4 print-card">
              <div>
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Pre-Submission Standard Check</h2>
                <p class="text-xs text-slate-500 mt-0.5">Live evaluation against BPI-NSQCS rules</p>

                <div class="mt-4 space-y-3 tabular-nums">
                  <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200 flex items-center justify-between">
                    <span class="text-xs font-semibold text-slate-600">Calculated Germination</span>
                    <span id="preview-germ-pct" class="text-base font-extrabold text-emerald-700">89.0%</span>
                  </div>
                  <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200 flex items-center justify-between">
                    <span class="text-xs font-semibold text-slate-600">Moisture Reading</span>
                    <span id="preview-moist-pct" class="text-base font-extrabold text-emerald-700">12.5%</span>
                  </div>
                  <div id="preview-verdict" class="p-3.5 rounded-xl border text-xs font-bold bg-emerald-50 text-emerald-800 border-emerald-200">
                    PASS &mdash; Meets &ge;85% germination and &le;14.0% moisture.
                  </div>
                </div>
              </div>

              <div class="text-[11px] text-slate-500 border-t border-slate-100 pt-3">
                Note: Hybrid bags (15 kg) and Inbred bags (20 kg) failing either threshold are immediately blocked from technician issuance.
              </div>
            </div>
          </section>
        </div>

        <!-- TAB 3: WAREHOUSE LOT QUEUE -->
        <div id="panel-inventory" class="tab-panel hidden space-y-5">
          <section class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs print-card">
            <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
              <div>
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Warehouse Seed Lots &mdash; Viability &amp; Stock Ledger</h2>
                <p class="text-xs text-slate-500 mt-0.5">Complete lot inventory, germination metrics, and retest countdown</p>
              </div>
              <div class="flex flex-wrap items-center gap-2 no-print">
                <input id="lot-filter" type="text" oninput="renderLotsTable()" placeholder="Filter lot #, variety, or status..." class="h-9 border border-slate-300 rounded-xl px-3 text-xs w-48" />
                <button type="button" onclick="exportLotsCsv()" class="h-9 px-3 rounded-xl border border-slate-300 hover:bg-slate-50 text-xs font-semibold text-slate-700 transition cursor-pointer">
                  Export CSV
                </button>
                <button type="button" onclick="window.print()" class="h-9 px-3.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold transition cursor-pointer">
                  Print Ledger
                </button>
              </div>
            </div>

            <div class="overflow-x-auto">
              <table class="w-full text-sm text-left border-collapse tabular-nums">
                <thead>
                  <tr class="bg-slate-50 border-y border-slate-200 text-[11px] font-bold uppercase tracking-wider text-slate-600">
                    <th class="py-2.5 px-3">Lot #</th>
                    <th class="py-2.5 px-3">Variety</th>
                    <th class="py-2.5 px-3">Bags Remaining</th>
                    <th class="py-2.5 px-3">Germination</th>
                    <th class="py-2.5 px-3">Moisture</th>
                    <th class="py-2.5 px-3">Days to Retest</th>
                    <th class="py-2.5 px-3">Status</th>
                  </tr>
                </thead>
                <tbody id="lots-tbody" class="divide-y divide-slate-100 text-xs sm:text-sm"></tbody>
              </table>
            </div>
          </section>
        </div>

        <!-- TAB 4: FIELD FEEDBACK ESCALATIONS -->
        <div id="panel-feedback" class="tab-panel hidden space-y-5">
          <section class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs space-y-4 print-card">
            <div class="flex flex-wrap items-center justify-between gap-3">
              <div>
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Barangay Germination Feedback &amp; Retest Escalations</h2>
                <p class="text-xs text-slate-500 mt-0.5">Investigate poor emergence reports by seed lot, trigger retests, or log lab verification notes.</p>
              </div>
              <div class="flex flex-wrap items-center gap-2 no-print">
                <a href="barangay_feedback.php" target="_blank" rel="noopener noreferrer" class="h-9 inline-flex items-center px-3 rounded-xl border border-sky-700/30 bg-sky-50 hover:bg-sky-100 text-xs font-bold text-sky-900 transition">
                  View Public Portal &nearr;
                </a>
                <button type="button" onclick="loadInspectorFeedback(true)" class="h-9 px-3 rounded-xl border border-slate-300 hover:bg-slate-50 text-xs font-semibold text-slate-700 transition cursor-pointer">
                  Refresh Reports
                </button>
              </div>
            </div>

            <div class="flex flex-wrap items-center gap-2.5 no-print">
              <select id="fb-status-filter" onchange="loadInspectorFeedback(false)" class="h-9 border border-slate-300 rounded-xl px-3 text-xs font-semibold text-slate-700 bg-white">
                <option value="All">All Statuses</option>
                <option value="Open">Open</option>
                <option value="Under Investigation">Under Investigation</option>
                <option value="Retest Triggered">Retest Triggered</option>
                <option value="Resolved">Resolved</option>
                <option value="Closed">Closed</option>
              </select>

              <select id="fb-issue-filter" onchange="renderInspectorFeedback()" class="h-9 border border-slate-300 rounded-xl px-3 text-xs font-semibold text-slate-700 bg-white">
                <option value="All">All Issues</option>
                <option value="No Germination">No Germination</option>
                <option value="Poor Germination">Poor Germination</option>
                <option value="Patchy Emergence">Patchy Emergence</option>
                <option value="Seedling Die-Off">Seedling Die-Off</option>
              </select>

              <input id="fb-search-filter" type="text" oninput="renderInspectorFeedback()" placeholder="Search lot #, report code, barangay..." class="h-9 border border-slate-300 rounded-xl px-3 text-xs w-64 max-w-full" />
            </div>

            <div class="overflow-x-auto">
              <table class="w-full text-xs text-left border-collapse tabular-nums">
                <thead>
                  <tr class="bg-slate-50 border-y border-slate-200 text-[11px] font-bold uppercase tracking-wider text-slate-600">
                    <th class="py-2.5 px-3">Report &amp; Date</th>
                    <th class="py-2.5 px-3">Lot &amp; Lot QA</th>
                    <th class="py-2.5 px-3">Barangay &amp; Impact</th>
                    <th class="py-2.5 px-3">Issue &amp; Field Notes</th>
                    <th class="py-2.5 px-3">Status &amp; Lab Notes</th>
                    <th class="py-2.5 px-3">Inspector Actions</th>
                  </tr>
                </thead>
                <tbody id="fb-tbody" class="divide-y divide-slate-100">
                  <tr><td colspan="6" class="py-6 text-center text-slate-400">Loading field feedback reports...</td></tr>
                </tbody>
              </table>
            </div>
          </section>
        </div>

        <!-- TAB 5: BARANGAY GIS MAP -->
        <div id="panel-gis" class="tab-panel hidden space-y-5">
          <section class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs print-card">
            <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
              <div>
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Labo Municipal GIS &amp; Barangay Reference Map</h2>
                <p class="text-xs text-slate-500 mt-0.5 tabular-nums">14.1560&deg; N, 122.8310&deg; E &bull; All 52 Barangays &bull; Labo, Camarines Norte</p>
              </div>
              <div class="flex flex-wrap items-center gap-2 no-print">
                <select id="gis-eco-filter" onchange="applyGisFilters()" class="h-8 border border-slate-300 rounded-xl px-2.5 text-xs font-semibold text-slate-700 bg-white">
                  <option value="All">All Ecosystems</option>
                  <option value="Irrigated">Irrigated</option>
                  <option value="Rainfed-Lowland">Rainfed-Lowland</option>
                  <option value="Rainfed-Upland">Rainfed-Upland</option>
                </select>
                <input id="gis-brgy-search" type="text" oninput="applyGisFilters()" placeholder="Search barangay..." class="h-8 border border-slate-300 rounded-xl px-2.5 text-xs w-36" />
                <button type="button" onclick="resetMapView()" class="px-3 py-1.5 rounded-xl border border-slate-300 hover:bg-slate-50 text-xs font-semibold text-slate-700 cursor-pointer">
                  Fit All
                </button>
              </div>
            </div>
            <div id="labo-map" class="h-96 rounded-xl border border-slate-200 z-0"></div>
          </section>
        </div>

        <!-- TAB 6: LOT & QR VERIFICATION -->
        <div id="panel-trace" class="tab-panel hidden space-y-5">
          <section class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs space-y-3 print-card">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div>
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Lot &amp; QR Traceability Verification</h2>
                <p class="text-xs text-slate-500 mt-0.5">Verify distributed bags against warehouse lot numbers, QR tokens, or RSBSA IDs</p>
              </div>
              <button type="button" onclick="clearTrace()" class="text-xs font-semibold text-slate-600 hover:text-slate-900 no-print cursor-pointer">
                Clear
              </button>
            </div>

            <form onsubmit="event.preventDefault(); runTrace();" class="flex gap-2">
              <input id="trace-input" type="text" placeholder="Enter Lot #, QR token, Trace Code, or RSBSA ID..." class="flex-1 h-10 border border-slate-300 rounded-xl px-3.5 text-sm" />
              <button type="submit" class="px-4 h-10 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold transition cursor-pointer">
                Verify Lot
              </button>
            </form>

            <div id="trace-results" class="space-y-2 max-h-72 overflow-y-auto pt-1">
              <p class="text-xs text-slate-400 italic">Enter a lot or trace identifier above to audit distribution records.</p>
            </div>
          </section>
        </div>

        <!-- TAB 7: ACCOUNT SECURITY -->
        <div id="panel-security" class="tab-panel hidden space-y-5">
          <section id="change-password-section" class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs max-w-md space-y-3 no-print">
            <div>
              <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Change Inspector Password</h2>
              <p class="text-xs text-slate-500 mt-0.5">Update credentials for <strong><?= htmlspecialchars($currentName) ?></strong></p>
            </div>

            <?php if ($pwMessage !== ''): ?>
              <div class="bg-emerald-50 text-emerald-800 text-xs font-semibold p-3 rounded-xl border border-emerald-200">
                <?= htmlspecialchars($pwMessage) ?>
              </div>
            <?php endif; ?>

            <?php if ($pwError !== ''): ?>
              <div class="bg-red-50 text-red-700 text-xs font-semibold p-3 rounded-xl border border-red-200">
                <?= htmlspecialchars($pwError) ?>
              </div>
            <?php endif; ?>

            <form method="POST" action="seed_inspector_dashboard.php" class="space-y-3 text-sm">
              <input type="hidden" name="change_password" value="1" />
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>" />

              <div>
                <label for="current_password" class="block text-xs font-semibold text-slate-700 mb-1">Current Password</label>
                <input id="current_password" type="password" name="current_password" required autocomplete="current-password" class="w-full h-10 border border-slate-300 rounded-xl px-3" />
              </div>

              <div>
                <label for="new_password" class="block text-xs font-semibold text-slate-700 mb-1">New Password (min. 8 chars)</label>
                <input id="new_password" type="password" name="new_password" minlength="8" required autocomplete="new-password" class="w-full h-10 border border-slate-300 rounded-xl px-3" />
              </div>

              <div>
                <label for="confirm_password" class="block text-xs font-semibold text-slate-700 mb-1">Confirm New Password</label>
                <input id="confirm_password" type="password" name="confirm_password" minlength="8" required autocomplete="new-password" class="w-full h-10 border border-slate-300 rounded-xl px-3" />
              </div>

              <button type="submit" class="w-full h-10 bg-[#0369a1] hover:bg-[#075985] text-white rounded-xl text-xs font-bold transition shadow-xs cursor-pointer">
                Update Password
              </button>
            </form>
          </section>
        </div>
      </main>
    </div>
  </div>

  <script>
    const INITIAL_TAB = <?= json_encode($activeTabAfterPost) ?>;
    const CSRF_TOKEN  = <?= json_encode($_SESSION['csrf_token']) ?>;
    const LABO_CENTER = [14.156, 122.831];
    const TAB_TITLES = {
      overview: 'Quality Overview',
      testing: 'Log Viability Test',
      inventory: 'Warehouse Lot Queue',
      feedback: 'Field Feedback Escalations',
      gis: 'Barangay GIS Map',
      trace: 'Lot & QR Verification',
      security: 'Account Security'
    };

    let cachedBatches = [];
    let cachedBarangays = [];
    let cachedFeedbackReports = [];

    const gisController = new LaboGisMapController({
      mapId: 'labo-map',
      center: LABO_CENTER,
    });

    function escapeHtml(value) {
      return String(value ?? '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#039;');
    }

    function initMapIfNeeded() {
      gisController.init();
      gisController.setBarangays(cachedBarangays);
      setTimeout(() => { if (gisController.map) gisController.map.invalidateSize(); }, 60);
    }

    function applyGisFilters() {
      const eco = document.getElementById('gis-eco-filter')?.value || 'All';
      const search = document.getElementById('gis-brgy-search')?.value || '';
      initMapIfNeeded();
      gisController.setFilter({ ecosystem: eco, search });
    }

    function resetMapView() {
      initMapIfNeeded();
      const ecoFilter = document.getElementById('gis-eco-filter');
      const searchInput = document.getElementById('gis-brgy-search');
      if (ecoFilter) ecoFilter.value = 'All';
      if (searchInput) searchInput.value = '';
      gisController.setFilter({ ecosystem: 'All', search: '' });
      gisController.fitAll();
    }

    function setRetestDays(days) {
      const d = new Date();
      d.setDate(d.getDate() + days);
      document.getElementById('vtest-next-date').value = d.toISOString().split('T')[0];
    }

    function updateLivePreview() {
      const sample = parseFloat(document.getElementById('vtest-sample').value) || 0;
      const germ   = parseFloat(document.getElementById('vtest-germ').value) || 0;
      const moist  = parseFloat(document.getElementById('vtest-moisture').value) || 0;

      const germPct = sample > 0 ? (germ / sample) * 100 : 0;
      const passGerm  = germPct >= 85;
      const passMoist = moist <= 14.0;
      const passed    = passGerm && passMoist && sample >= 50 && germ <= sample;

      const germEl = document.getElementById('preview-germ-pct');
      germEl.textContent = germPct.toFixed(1) + '%';
      germEl.className = 'text-base font-extrabold ' + (passGerm ? 'text-emerald-700' : 'text-red-600');

      const moistEl = document.getElementById('preview-moist-pct');
      moistEl.textContent = moist.toFixed(1) + '%';
      moistEl.className = 'text-base font-extrabold ' + (passMoist ? 'text-emerald-700' : 'text-red-600');

      const verdictEl = document.getElementById('preview-verdict');
      if (germ > sample) {
        verdictEl.className = 'p-3.5 rounded-xl border text-xs font-bold bg-red-50 text-red-700 border-red-200';
        verdictEl.textContent = 'INVALID \u2014 Germinated seeds cannot exceed sample size.';
      } else if (passed) {
        verdictEl.className = 'p-3.5 rounded-xl border text-xs font-bold bg-emerald-50 text-emerald-800 border-emerald-200';
        verdictEl.textContent = 'PASS \u2014 Meets \u226585% germination and \u226414.0% moisture.';
      } else {
        verdictEl.className = 'p-3.5 rounded-xl border text-xs font-bold bg-red-50 text-red-700 border-red-200';
        verdictEl.textContent = 'FAIL (AUTO-QUARANTINE) \u2014 Outside BPI-NSQCS standard.';
      }
    }

    function toggleSidebar(open) {
      const sb = document.getElementById('sidebar');
      const bd = document.getElementById('sidebar-backdrop');
      if (open) {
        sb.classList.remove('-translate-x-full');
        bd.classList.remove('hidden');
      } else {
        sb.classList.add('-translate-x-full');
        bd.classList.add('hidden');
      }
    }

    function switchTab(tabName) {
      if (!TAB_TITLES[tabName]) tabName = 'overview';

      document.querySelectorAll('.tab-panel').forEach(panel => panel.classList.add('hidden'));
      const activePanel = document.getElementById('panel-' + tabName);
      if (activePanel) activePanel.classList.remove('hidden');

      document.querySelectorAll('.nav-btn').forEach(btn => {
        const isCurrent = btn.dataset.tab === tabName;
        const layoutClass = tabName === 'feedback' ? 'justify-between gap-2' : 'justify-start gap-2.5';
        btn.className = `nav-btn w-full flex items-center ${layoutClass} px-3 py-2.5 rounded-xl text-left transition cursor-pointer ` + (
          isCurrent
            ? 'bg-sky-700/90 text-white font-bold shadow-xs ring-1 ring-sky-400/25'
            : 'text-slate-300 hover:bg-white/[0.06] hover:text-white'
        );
      });

      document.getElementById('page-heading').textContent = TAB_TITLES[tabName];
      toggleSidebar(false);

      if (tabName === 'gis') {
        initMapIfNeeded();
      } else if (tabName === 'feedback') {
        loadInspectorFeedback(false);
      }
    }

    function showBanner(msg, type = 'success') {
      const banner = document.getElementById('status-banner');
      banner.className = 'mx-4 sm:mx-6 mt-4 px-4 py-2.5 rounded-xl text-xs font-semibold border no-print ' + (
        type === 'error'
          ? 'bg-red-50 text-red-700 border-red-200'
          : 'bg-emerald-50 text-emerald-900 border-emerald-200'
      );
      banner.textContent = msg;
      banner.classList.remove('hidden');
      setTimeout(() => banner.classList.add('hidden'), 4500);
    }

    function toggleAlertsPanel() {
      document.getElementById('alerts-panel').classList.toggle('hidden');
    }

    function badgeForStatus(status) {
      if (status === 'Quarantined') return 'bg-red-100 text-red-800 border border-red-200';
      if (status === 'Due for Retest') return 'bg-amber-100 text-amber-800 border border-amber-200';
      return 'bg-emerald-100 text-emerald-800 border border-emerald-200';
    }

    function feedbackBadgeClass(status) {
      if (status === 'Resolved' || status === 'Closed') return 'bg-emerald-100 text-emerald-900 border border-emerald-200';
      if (status === 'Retest Triggered') return 'bg-red-100 text-red-800 border border-red-200';
      if (status === 'Under Investigation') return 'bg-amber-100 text-amber-900 border border-amber-200';
      return 'bg-sky-100 text-sky-900 border border-sky-200';
    }

    function renderLotsTable() {
      const q = (document.getElementById('lot-filter')?.value || '').trim().toLowerCase();
      const rows = cachedBatches.filter(b => {
        if (!q) return true;
        return String(b.lot_number || '').toLowerCase().includes(q) ||
               String(b.variety_code || '').toLowerCase().includes(q) ||
               String(b.viability_status || '').toLowerCase().includes(q);
      });

      const tbody = document.getElementById('lots-tbody');
      if (!rows.length) {
        tbody.innerHTML = `<tr><td colspan="7" class="py-6 text-center text-slate-400 text-xs">No matching seed lots found.</td></tr>`;
        return;
      }

      tbody.innerHTML = rows.map(b => `
        <tr class="hover:bg-slate-50/70 transition">
          <td class="py-2.5 px-3 font-mono font-bold text-slate-900">${escapeHtml(b.lot_number)}</td>
          <td class="py-2.5 px-3 font-semibold text-slate-800">${escapeHtml(b.variety_code)}</td>
          <td class="py-2.5 px-3 font-semibold">${Number(b.bags_remaining || 0).toLocaleString()}</td>
          <td class="py-2.5 px-3">${escapeHtml(b.latest_germination_pct)}%</td>
          <td class="py-2.5 px-3">${escapeHtml(b.latest_moisture_pct ?? '-')} %</td>
          <td class="py-2.5 px-3">${escapeHtml(b.days_until_due)}d</td>
          <td class="py-2.5 px-3">
            <span class="px-2.5 py-0.5 rounded-full text-xs font-semibold ${badgeForStatus(b.viability_status)}">
              ${escapeHtml(b.viability_status)}
            </span>
          </td>
        </tr>
      `).join('');
    }

    function exportLotsCsv() {
      if (!cachedBatches.length) {
        showBanner('No seed lots available to export.', 'error');
        return;
      }
      const headers = ['Lot Number', 'Variety Code', 'Bags Remaining', 'Germination (%)', 'Moisture (%)', 'Days Until Due', 'Viability Status'];
      const lines = [headers.join(',')];
      cachedBatches.forEach(b => {
        lines.push([
          `"${String(b.lot_number || '').replace(/"/g, '""')}"`,
          `"${String(b.variety_code || '').replace(/"/g, '""')}"`,
          b.bags_remaining || 0,
          b.latest_germination_pct || 0,
          b.latest_moisture_pct ?? '',
          b.days_until_due ?? '',
          `"${String(b.viability_status || '').replace(/"/g, '""')}"`
        ].join(','));
      });
      const blob = new Blob([lines.join('\n')], { type: 'text/csv;charset=utf-8;' });
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = 'omag_labo_viability_lots.csv';
      a.click();
      URL.revokeObjectURL(url);
      showBanner('Seed lot viability ledger exported.');
    }

    async function loadInspectorData(showToast = false) {
      const icon = document.getElementById('refresh-icon');
      if (icon) icon.classList.add('animate-spin');

      try {
        const res = await fetch('api_dashboard.php');
        const data = await res.json();
        if (data.error) {
          showBanner(data.error, 'error');
          return;
        }

        const prevBatchId = document.getElementById('vtest-batch')?.value || '';
        cachedBatches = data.batches || [];
        cachedBarangays = Array.isArray(data.barangays) ? data.barangays : [];

        if (gisController.map) {
          gisController.setBarangays(cachedBarangays);
        }

        const batchSel = document.getElementById('vtest-batch');
        batchSel.innerHTML = cachedBatches.map(b =>
          `<option value="${escapeHtml(b.id)}">${escapeHtml(b.lot_number)} &mdash; ${escapeHtml(b.variety_code)} (${escapeHtml(b.bags_remaining)} bags left | ${escapeHtml(b.viability_status)} | Germ: ${escapeHtml(b.latest_germination_pct)}%)</option>`
        ).join('');
        if (prevBatchId && Array.from(batchSel.options).some(o => o.value === prevBatchId)) {
          batchSel.value = prevBatchId;
        }

        let totalBags = 0, passedCount = 0, dueCount = 0, quarantinedCount = 0;
        cachedBatches.forEach(b => {
          totalBags += parseInt(b.bags_remaining || 0, 10);
          if (b.viability_status === 'Quarantined') {
            quarantinedCount++;
          } else if (b.viability_status === 'Due for Retest' || parseInt(b.days_until_due ?? 999, 10) <= 14) {
            dueCount++;
          } else {
            passedCount++;
          }
        });

        document.getElementById('kpi-total-lots').textContent = cachedBatches.length;
        document.getElementById('kpi-bags-total').textContent = `${totalBags.toLocaleString()} total bags on hand`;
        document.getElementById('kpi-passed').textContent = passedCount;
        document.getElementById('kpi-due').textContent = dueCount;
        document.getElementById('kpi-quarantined').textContent = quarantinedCount;

        const priorityLots = [...cachedBatches]
          .sort((a, b) => (parseInt(a.days_until_due ?? 999, 10)) - (parseInt(b.days_until_due ?? 999, 10)))
          .slice(0, 6);

        document.getElementById('watchlist-tbody').innerHTML = priorityLots.length ? priorityLots.map(b => `
          <tr class="hover:bg-slate-50/70">
            <td class="py-2.5 px-3 font-mono font-bold text-slate-900">${escapeHtml(b.lot_number)}</td>
            <td class="py-2.5 px-3 font-semibold text-slate-800">${escapeHtml(b.variety_code)}</td>
            <td class="py-2.5 px-3">${escapeHtml(b.latest_germination_pct)}%</td>
            <td class="py-2.5 px-3">${escapeHtml(b.latest_moisture_pct ?? '-')} %</td>
            <td class="py-2.5 px-3">${escapeHtml(b.days_until_due)}d</td>
            <td class="py-2.5 px-3">
              <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold ${badgeForStatus(b.viability_status)}">
                ${escapeHtml(b.viability_status)}
              </span>
            </td>
          </tr>
        `).join('') : `<tr><td colspan="6" class="py-4 text-center text-slate-400">No seed lots in registry.</td></tr>`;

        renderLotsTable();

        const alerts = data.pending_alerts || [];
        document.getElementById('alert-badge').textContent = `Alerts: ${alerts.length + dueCount + quarantinedCount}`;
        const alertsPanel = document.getElementById('alerts-panel');
        if (alerts.length > 0) {
          alertsPanel.classList.remove('hidden');
          document.getElementById('alerts-list').innerHTML = alerts.map(a =>
            `<li><span class="font-bold">[${escapeHtml(a.alert_level)}]</span> ${escapeHtml(a.message_body)}</li>`
          ).join('');
        } else {
          alertsPanel.classList.add('hidden');
        }

        if (showToast) showBanner('Warehouse seed lots synchronized.');
      } catch (err) {
        showBanner('Failed to load inspector data.', 'error');
      } finally {
        if (icon) icon.classList.remove('animate-spin');
      }
    }

    async function submitViability(e) {
      e.preventDefault();
      const fb = document.getElementById('vtest-feedback');
      const btn = document.getElementById('btn-submit-vtest');
      btn.disabled = true;

      try {
        const res = await fetch('api_viability_test.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            batch_id: document.getElementById('vtest-batch').value,
            sample_size: document.getElementById('vtest-sample').value,
            germinated_seeds: document.getElementById('vtest-germ').value,
            moisture_content_pct: document.getElementById('vtest-moisture').value,
            next_recommended_retest_date: document.getElementById('vtest-next-date').value
          })
        });
        const data = await res.json();
        fb.className = (res.ok && data.passed_standard)
          ? 'text-xs font-semibold text-emerald-700'
          : 'text-xs font-semibold text-red-600';
        fb.textContent = data.message || data.error;
        if (res.ok) {
          showBanner(data.message || 'Viability test recorded.', data.passed_standard ? 'success' : 'error');
          loadInspectorData(false);
        }
      } catch (err) {
        fb.className = 'text-xs font-semibold text-red-600';
        fb.textContent = 'Network error while saving viability test.';
      } finally {
        btn.disabled = false;
      }
    }

    function renderInspectorFeedback() {
      const tbody = document.getElementById('fb-tbody');
      if (!tbody) return;

      const issueFilter = document.getElementById('fb-issue-filter')?.value || 'All';
      const q = (document.getElementById('fb-search-filter')?.value || '').trim().toLowerCase();

      const rows = cachedFeedbackReports.filter(r => {
        if (issueFilter !== 'All' && String(r.issue_type || '') !== issueFilter) return false;
        if (!q) return true;
        return [
          r.report_code, r.lot_number, r.variety_code, r.barangay_name,
          r.issue_type, r.reported_by_name, r.details, r.distribution_code
        ].some(v => String(v || '').toLowerCase().includes(q));
      });

      if (!rows.length) {
        tbody.innerHTML = `<tr><td colspan="6" class="py-6 text-center text-slate-400">No field feedback escalations match your filters.</td></tr>`;
        return;
      }

      const statuses = ['Open', 'Under Investigation', 'Retest Triggered', 'Resolved', 'Closed'];
      tbody.innerHTML = rows.map(r => {
        const curStatus = String(r.status || 'Open');
        const opts = statuses.map(st =>
          `<option value="${escapeHtml(st)}" ${st === curStatus ? 'selected' : ''}>${escapeHtml(st)}</option>`
        ).join('');
        const lotQa = String(r.batch_viability_status || '');

        return `
          <tr class="hover:bg-slate-50/70 align-top">
            <td class="py-3 px-3 whitespace-nowrap">
              <div class="font-mono font-bold text-slate-900">${escapeHtml(r.report_code)}</div>
              <div class="text-[11px] text-slate-500">${escapeHtml(r.observation_date || '')}</div>
              <span class="inline-block mt-1 px-2 py-0.5 rounded-full text-[10px] font-bold ${feedbackBadgeClass(curStatus)}">${escapeHtml(curStatus)}</span>
            </td>
            <td class="py-3 px-3">
              <div class="font-mono font-bold text-slate-900">${escapeHtml(r.lot_number)}</div>
              <div class="text-[11px] text-slate-700">${escapeHtml(r.variety_code)} (${escapeHtml(r.seed_class || '')})</div>
              ${lotQa ? `<span class="inline-block mt-1 px-2 py-0.5 rounded-full text-[10px] font-semibold ${badgeForStatus(lotQa)}">Lot: ${escapeHtml(lotQa)}</span>` : ''}
            </td>
            <td class="py-3 px-3">
              <div class="font-bold text-slate-800">${escapeHtml(r.barangay_name)}</div>
              <div class="text-[11px] text-slate-600">${Number(r.affected_bags || 0)} bags &bull; ${Number(r.affected_area_ha || 0).toFixed(2)} ha</div>
              ${r.distribution_code ? `<div class="font-mono text-[10px] text-slate-500">Trace: ${escapeHtml(r.distribution_code)}</div>` : ''}
            </td>
            <td class="py-3 px-3 max-w-xs">
              <div class="font-bold text-slate-900">${escapeHtml(r.issue_type)}${r.estimated_emergence_pct !== null && r.estimated_emergence_pct !== '' ? ` <span class="text-red-700 font-semibold">(~${escapeHtml(r.estimated_emergence_pct)}% sprout)</span>` : ''}</div>
              <p class="text-slate-600 mt-0.5 line-clamp-3">${escapeHtml(r.details || '')}</p>
            </td>
            <td class="py-3 px-3 space-y-1.5 min-w-[190px]">
              <select id="fb-status-${Number(r.id)}" class="w-full h-8 border border-slate-300 rounded-lg px-2 text-xs bg-white font-semibold">
                ${opts}
              </select>
              <input id="fb-notes-${Number(r.id)}" type="text" value="${escapeHtml(r.review_notes || '')}" placeholder="Lab retest / quarantine notes..." class="w-full h-8 border border-slate-300 rounded-lg px-2 text-xs" />
            </td>
            <td class="py-3 px-3 whitespace-nowrap space-y-1.5">
              <button type="button" onclick="saveInspectorFeedback(${Number(r.id)}, null)" class="block w-full h-8 px-2.5 rounded-lg bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold transition cursor-pointer">
                Save Status
              </button>
              <button type="button" onclick="saveInspectorFeedback(${Number(r.id)}, ${Number(r.batch_id || 0)})" class="block w-full h-8 px-2.5 rounded-lg bg-[#0369a1] hover:bg-[#075985] text-white text-xs font-bold transition cursor-pointer">
                Trigger Retest &rarr;
              </button>
            </td>
          </tr>
        `;
      }).join('');
    }

    async function loadInspectorFeedback(showToast = false) {
      const status = document.getElementById('fb-status-filter')?.value || 'All';
      try {
        const res = await fetch(`api_barangay_feedback.php?status=${encodeURIComponent(status)}`);
        const data = await res.json();
        if (!res.ok || data.error) {
          if (showToast) showBanner(data.error || 'Unable to load field feedback.', 'error');
          return;
        }

        cachedFeedbackReports = Array.isArray(data.reports) ? data.reports : [];
        const openCount = Number(data.summary?.open ?? 0);
        const badge = document.getElementById('nav-feedback-badge');
        if (badge) badge.textContent = String(openCount);

        renderInspectorFeedback();
        if (showToast) showBanner('Field feedback reports synced.');
      } catch (err) {
        if (showToast) showBanner('Failed to fetch field feedback.', 'error');
      }
    }

    async function saveInspectorFeedback(id, batchIdToSelect = null) {
      const statusEl = document.getElementById(`fb-status-${id}`);
      const notesEl  = document.getElementById(`fb-notes-${id}`);
      if (!statusEl) return;

      const nextStatus = batchIdToSelect !== null ? 'Retest Triggered' : statusEl.value;
      if (batchIdToSelect !== null) {
        statusEl.value = 'Retest Triggered';
      }

      try {
        const res = await fetch('api_barangay_feedback.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            id,
            status: nextStatus,
            review_notes: notesEl ? notesEl.value.trim() : '',
            csrf_token: CSRF_TOKEN
          })
        });
        const data = await res.json();
        if (!res.ok || data.error) {
          showBanner(data.error || 'Unable to update report.', 'error');
          return;
        }

        showBanner(data.message || 'Feedback report updated.');
        await loadInspectorData(false);
        await loadInspectorFeedback(false);

        if (batchIdToSelect !== null && batchIdToSelect > 0) {
          const batchSel = document.getElementById('vtest-batch');
          if (batchSel && Array.from(batchSel.options).some(o => Number(o.value) === Number(batchIdToSelect))) {
            batchSel.value = String(batchIdToSelect);
          }
          switchTab('testing');
        }
      } catch (err) {
        showBanner('Network error updating feedback report.', 'error');
      }
    }

    async function runTrace() {
      const q = document.getElementById('trace-input').value.trim();
      const box = document.getElementById('trace-results');
      if (!q) {
        showBanner('Enter a lot number, QR token, trace code, or RSBSA ID.', 'error');
        return;
      }

      const res = await fetch('api_trace.php?q=' + encodeURIComponent(q));
      const data = await res.json();
      if (!data.records || data.records.length === 0) {
        box.innerHTML = `<p class="text-slate-500 text-xs py-2">No records found for "<strong>${escapeHtml(q)}</strong>".</p>`;
        return;
      }

      box.innerHTML = data.records.map(r => `
        <div class="p-3 rounded-xl border border-slate-200 bg-slate-50/70 text-xs space-y-1 tabular-nums">
          <div class="font-bold text-slate-900">${escapeHtml(r.distribution_code)} &bull; Lot: <span class="font-mono">${escapeHtml(r.lot_number)}</span> (${escapeHtml(r.variety_code)})</div>
          <div class="text-slate-700">Farmer: <strong>${escapeHtml(r.farmer_name)}</strong> (${escapeHtml(r.rsbsa_number)}) &bull; Barangay: ${escapeHtml(r.barangay_name)}</div>
          <div class="text-slate-600">Quality Status: <strong>${escapeHtml(r.viability_status)}</strong> (Germ: ${escapeHtml(r.latest_germination_pct)}%)</div>
        </div>
      `).join('');
    }

    function clearTrace() {
      document.getElementById('trace-input').value = '';
      document.getElementById('trace-results').innerHTML = `<p class="text-xs text-slate-400 italic">Enter a lot or trace identifier above to audit distribution records.</p>`;
    }

    async function runAlertScan() {
      const btn = document.getElementById('btn-scan');
      btn.disabled = true;
      try {
        await fetch('cron_check_viability_alerts.php');
        await loadInspectorData(false);
        showBanner('Retest & quarantine scan completed.');
      } catch (e) {
        showBanner('Could not complete retest scan.', 'error');
      } finally {
        btn.disabled = false;
      }
    }

    function refreshAll(toast = false) {
      return Promise.all([
        loadInspectorData(toast),
        loadInspectorFeedback(false)
      ]);
    }

    setRetestDays(90);
    updateLivePreview();
    switchTab(INITIAL_TAB);
    refreshAll(false);
  </script>

  <!-- Logout Confirmation Modal -->
  <div id="logout-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-950/60 p-4 no-print" role="dialog" aria-modal="true" aria-labelledby="logout-modal-title">
    <div id="logout-modal-card" class="bg-white rounded-2xl border border-slate-200 shadow-xl max-w-sm w-full p-6 space-y-4">
      <div class="space-y-1">
        <h2 id="logout-modal-title" class="text-base font-extrabold text-slate-900 tracking-tight">Confirm Logout</h2>
        <p class="text-xs text-slate-600">
          Are you sure you want to log out of <strong class="text-slate-800"><?= htmlspecialchars($currentName) ?></strong>'s session? Any unsaved form input on this page will be lost.
        </p>
      </div>

      <div class="flex items-center justify-end gap-2 pt-1">
        <button type="button" onclick="closeLogoutModal()" class="h-9 px-3.5 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 text-xs font-semibold text-slate-700 transition cursor-pointer">
          Cancel
        </button>
        <button type="button" id="logout-confirm-btn" onclick="performLogout()" class="h-9 px-3.5 rounded-xl bg-red-600 hover:bg-red-700 text-xs font-bold text-white transition shadow-xs cursor-pointer">
          Yes, Logout
        </button>
      </div>
    </div>
  </div>

  <script>
    (function initLogoutConfirmation() {
      const modal = document.getElementById('logout-modal');
      const card = document.getElementById('logout-modal-card');
      if (!modal || !card) return;

      let pendingLogoutUrl = 'logout.php';

      window.openLogoutModal = function (targetHref = 'logout.php') {
        pendingLogoutUrl = targetHref || 'logout.php';
        modal.classList.remove('hidden');
        modal.classList.add('flex');
      };

      window.closeLogoutModal = function () {
        modal.classList.add('hidden');
        modal.classList.remove('flex');
      };

      window.performLogout = function () {
        window.location.assign(pendingLogoutUrl);
      };

      card.addEventListener('click', function (e) {
        e.stopPropagation();
      });

      document.querySelectorAll('a[href$="logout.php"]').forEach(link => {
        link.addEventListener('click', function (e) {
          e.preventDefault();
          openLogoutModal(this.getAttribute('href') || 'logout.php');
        });
      });

      modal.addEventListener('click', function () {
        closeLogoutModal();
      });

      document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !modal.classList.contains('hidden')) {
          closeLogoutModal();
        }
      });
    })();
  </script>
</body>
</html>