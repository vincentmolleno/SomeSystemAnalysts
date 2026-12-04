<?php
declare(strict_types=1);

session_start();

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'field_technician') {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/db.php';

$currentUserId = (int)$_SESSION['user_id'];
$currentName   = (string)($_SESSION['full_name'] ?? 'Labo Field Technician');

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
            error_log('Technician password update error: ' . $e->getMessage());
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
  <title>Field Technician Operations — OMAg Labo</title>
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
    .field-sidebar {
      background-color: #042f2e;
      background-image:
        radial-gradient(circle at 15% 10%, rgba(20, 184, 166, 0.16), transparent 45%),
        linear-gradient(180deg, #063d3b 0%, #032322 100%);
    }
    #sidebar {
      position: fixed;
      z-index: 40;
      pointer-events: auto;
    }
    @media (min-width: 1024px) {
      #sidebar {
        position: static;
      }
    }
    .nav-btn {
      pointer-events: auto !important;
      user-select: none;
    }
    .nav-btn.is-active {
      background-color: rgba(17, 94, 89, 0.9);
      color: #ffffff;
      font-weight: 700;
      box-shadow: inset 3px 0 0 #2dd4bf;
    }
    @media print {
      .no-print { display: none !important; }
      body { background: #ffffff !important; }
      .print-card { box-shadow: none !important; border: 1px solid #cbd5e1 !important; }
      .tab-panel { display: block !important; }
    }
  </style>
</head>
<body class="bg-[#f1f5f9] text-slate-800 antialiased selection:bg-teal-800 selection:text-white">
  <!-- Mobile Sidebar Backdrop -->
  <div id="sidebar-backdrop" onclick="toggleSidebar(false)" class="fixed inset-0 bg-slate-950/55 z-30 hidden lg:hidden no-print"></div>

  <div class="min-h-screen flex">
    <!-- Left Sidebar -->
    <aside id="sidebar" class="shrink-0 inset-y-0 left-0 w-64 field-sidebar text-teal-50 flex flex-col justify-between transform -translate-x-full lg:translate-x-0 transition-transform duration-150 border-r border-teal-950/80 no-print">
      <div>
        <!-- Brand Header -->
        <div class="px-5 py-4 border-b border-white/10 flex items-center justify-between">
          <div class="flex items-center gap-3 min-w-0">
            <div class="w-10 h-10 rounded-full bg-white p-0.5 shadow-md ring-2 ring-teal-400/30 flex items-center justify-center shrink-0 overflow-hidden">
              <img
                src="omag_logo.jpg"
                alt="OMAg Labo"
                class="w-full h-full object-cover rounded-full"
                onerror="this.classList.add('hidden'); this.nextElementSibling.classList.remove('hidden');"
              />
              <span class="hidden text-teal-950 font-extrabold text-xs">FT</span>
            </div>
            <div class="min-w-0">
              <div class="text-sm font-extrabold tracking-tight text-white truncate">OMAg Labo Field</div>
              <div class="text-[11px] text-teal-200/75 truncate">Extension &amp; Distribution</div>
            </div>
          </div>
          <button type="button" onclick="toggleSidebar(false)" class="lg:hidden text-teal-200 hover:text-white text-sm px-2 py-1 cursor-pointer">
            &#10005;
          </button>
        </div>

        <!-- Role Pill -->
        <div class="px-5 py-3.5 bg-white/[0.04] border-b border-white/10">
          <div class="text-[10px] font-bold uppercase tracking-[0.14em] text-amber-300/90">Active Workspace</div>
          <div class="text-xs font-bold text-white mt-1 truncate">Agricultural Extension Worker</div>
          <div class="inline-flex items-center gap-1.5 mt-1.5 text-[10px] font-mono bg-teal-950/90 text-teal-200 border border-teal-700/50 px-2 py-0.5 rounded-md">
            <span class="h-1.5 w-1.5 rounded-full bg-teal-400"></span>
            field_technician
          </div>
        </div>

        <!-- In-Place Navigation -->
        <nav id="sidebar-nav" class="p-3 space-y-1 text-[13px]" aria-label="Technician sections">
          <button type="button" data-tab="overview" onclick="switchTab('overview')" class="nav-btn is-active w-full flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-teal-100/80 hover:bg-white/[0.06] hover:text-white text-left transition cursor-pointer">
            <span>&#127793;</span><span>Field Overview</span>
          </button>
          <button type="button" data-tab="distribute" onclick="switchTab('distribute')" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-teal-100/80 hover:bg-white/[0.06] hover:text-white text-left transition cursor-pointer">
            <span>&#128230;</span><span>Issue Seeds to Farmer</span>
          </button>
          <button type="button" data-tab="ecosystem" onclick="switchTab('ecosystem')" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-teal-100/80 hover:bg-white/[0.06] hover:text-white text-left transition cursor-pointer">
            <span>&#127806;</span><span>Ecosystem Variety Match</span>
          </button>
          <button type="button" data-tab="gis" onclick="switchTab('gis')" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-teal-100/80 hover:bg-white/[0.06] hover:text-white text-left transition cursor-pointer">
            <span>&#128506;</span><span>Labo GIS Map</span>
          </button>
          <button type="button" data-tab="trace" onclick="switchTab('trace')" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-teal-100/80 hover:bg-white/[0.06] hover:text-white text-left transition cursor-pointer">
            <span>&#128269;</span><span>RSBSA &amp; Lot Trace</span>
          </button>
          <button type="button" data-tab="monitoring" onclick="switchTab('monitoring')" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-teal-100/80 hover:bg-white/[0.06] hover:text-white text-left transition cursor-pointer">
            <span>&#127806;</span><span>Field &amp; Yield Logs</span>
          </button>
          <button type="button" data-tab="feedback" onclick="switchTab('feedback')" class="nav-btn w-full flex items-center justify-between gap-2 px-3 py-2.5 rounded-xl text-teal-100/80 hover:bg-white/[0.06] hover:text-white text-left transition cursor-pointer">
            <span class="flex items-center gap-2.5"><span>&#128226;</span><span>Barangay Feedback</span></span>
            <span id="nav-feedback-badge" class="text-[10px] font-bold px-1.5 py-0.5 rounded-full bg-amber-400/20 text-amber-200 tabular-nums">0</span>
          </button>
          <button type="button" data-tab="security" onclick="switchTab('security')" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-teal-100/80 hover:bg-white/[0.06] hover:text-white text-left transition cursor-pointer">
            <span>&#128274;</span><span>Account Security</span>
          </button>
        </nav>
      </div>

      <!-- Sidebar Footer Coverage -->
      <div class="p-4 border-t border-white/10 bg-black/15 text-[11px] text-teal-200/80 space-y-1 tabular-nums">
        <div class="font-bold text-amber-300/95 tracking-tight">Labo Rice Coverage</div>
        <div>52 Barangays &bull; 2,860.19 ha</div>
        <div class="text-teal-300/75">3,063 RSBSA Farmers</div>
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
              Field Overview
            </h1>
            <p class="text-xs text-slate-500 truncate">
              Signed in as <span class="font-semibold text-slate-700"><?= htmlspecialchars($currentName) ?></span> &bull; Field Distribution &amp; Advisory
            </p>
          </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <button type="button" onclick="refreshAll(true)" class="h-9 inline-flex items-center gap-1.5 px-3 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 text-xs font-semibold text-slate-700 transition cursor-pointer">
            <span id="refresh-icon">&#8635;</span><span>Sync Registry</span>
          </button>

          <button type="button" onclick="switchTab('distribute')" class="h-9 inline-flex items-center gap-1.5 px-3.5 rounded-xl bg-[#0f766e] hover:bg-[#0d5e58] text-xs font-bold text-white shadow-xs transition cursor-pointer">
            <span>+</span><span>New Seed Release</span>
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
              <span class="text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Municipal Rice Area</span>
              <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-teal-50 text-teal-800 border border-teal-200/70">52 Brgys</span>
            </div>
            <div class="text-2xl sm:text-[26px] font-extrabold text-slate-900 mt-2.5 tracking-tight">2,860.19 <span class="text-sm font-semibold text-slate-500">ha</span></div>
            <div class="text-xs text-slate-500 mt-2">Irrigated <strong class="text-slate-700">1,662.34</strong> &bull; Rainfed <strong class="text-slate-700">1,197.85</strong></div>
          </div>

          <div class="bg-white rounded-2xl border border-slate-200/90 p-5 shadow-xs hover:border-slate-300 transition print-card">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">RSBSA Farmers Loaded</span>
              <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-slate-100 text-slate-700 border border-slate-200">Registry</span>
            </div>
            <div id="kpi-farmers" class="text-2xl sm:text-[26px] font-extrabold text-teal-700 mt-2.5 tracking-tight">0</div>
            <div class="text-xs text-slate-500 mt-2">Municipal total: <strong class="text-slate-700">3,063</strong> registered</div>
          </div>

          <div class="bg-white rounded-2xl border border-slate-200/90 p-5 shadow-xs hover:border-slate-300 transition print-card">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Releasable Seed Lots</span>
              <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-800 border border-emerald-200/70">Passed QA</span>
            </div>
            <div id="kpi-releasable" class="text-2xl sm:text-[26px] font-extrabold text-emerald-700 mt-2.5 tracking-tight">0</div>
            <div id="kpi-bags-avail" class="text-xs text-slate-500 mt-2">0 bags ready for issuance</div>
          </div>

          <div class="bg-white rounded-2xl border border-slate-200/90 p-5 shadow-xs hover:border-slate-300 transition print-card">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Open Field Reports</span>
              <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-amber-50 text-amber-800 border border-amber-200/80">Barangay</span>
            </div>
            <div id="kpi-open-feedback" class="text-2xl sm:text-[26px] font-extrabold text-amber-700 mt-2.5 tracking-tight">0</div>
            <div id="kpi-feedback-area" class="text-xs text-slate-500 mt-2">0.00 ha affected across reports</div>
          </div>
        </section>

        <!-- TAB 1: FIELD OVERVIEW -->
        <div id="panel-overview" class="tab-panel space-y-5">
          <section class="grid grid-cols-1 lg:grid-cols-12 gap-5">
            <div class="lg:col-span-8 bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs print-card">
              <div class="flex items-center justify-between gap-2 mb-4">
                <div>
                  <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Ready-for-Release Seed Lots</h2>
                  <p class="text-xs text-slate-500 mt-0.5">Active batches cleared by BPI-NSQCS viability inspection</p>
                </div>
                <button type="button" onclick="switchTab('distribute')" class="text-xs font-bold text-teal-700 hover:text-teal-900 hover:underline no-print cursor-pointer">
                  Issue Seeds &rarr;
                </button>
              </div>
              <div class="overflow-x-auto">
                <table class="w-full text-xs text-left border-collapse tabular-nums">
                  <thead>
                    <tr class="bg-slate-50 border-y border-slate-200 text-[11px] font-bold uppercase tracking-wider text-slate-600">
                      <th class="py-2.5 px-3">Lot #</th>
                      <th class="py-2.5 px-3">Variety</th>
                      <th class="py-2.5 px-3">Bags Left</th>
                      <th class="py-2.5 px-3">Germ %</th>
                      <th class="py-2.5 px-3">QA Status</th>
                    </tr>
                  </thead>
                  <tbody id="overview-lots-tbody" class="divide-y divide-slate-100"></tbody>
                </table>
              </div>
            </div>

            <div class="lg:col-span-4 bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs flex flex-col justify-between space-y-4 print-card">
              <div class="space-y-1">
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Field Technician Tasks</h2>
                <p class="text-xs text-slate-500">Select an action below to switch workspace views immediately.</p>
              </div>
              <div class="grid grid-cols-1 gap-2.5 no-print">
                <button type="button" onclick="switchTab('distribute')" class="w-full text-left px-4 py-3 rounded-xl border border-slate-200/90 hover:border-teal-600 hover:bg-teal-50/40 transition flex items-center justify-between group cursor-pointer">
                  <span class="text-xs font-bold text-slate-800 group-hover:text-teal-950">&#128230; Issue Seeds to RSBSA Farmer</span>
                  <span class="text-xs text-slate-400 group-hover:text-teal-700 transition">&rarr;</span>
                </button>
                <button type="button" onclick="switchTab('ecosystem')" class="w-full text-left px-4 py-3 rounded-xl border border-slate-200/90 hover:border-teal-600 hover:bg-teal-50/40 transition flex items-center justify-between group cursor-pointer">
                  <span class="text-xs font-bold text-slate-800 group-hover:text-teal-950">&#127806; Check Barangay Variety Match</span>
                  <span class="text-xs text-slate-400 group-hover:text-teal-700 transition">&rarr;</span>
                </button>
                <button type="button" onclick="switchTab('gis')" class="w-full text-left px-4 py-3 rounded-xl border border-slate-200/90 hover:border-teal-600 hover:bg-teal-50/40 transition flex items-center justify-between group cursor-pointer">
                  <span class="text-xs font-bold text-slate-800 group-hover:text-teal-950">&#128506; Open Labo GIS Hub Map</span>
                  <span class="text-xs text-slate-400 group-hover:text-teal-700 transition">&rarr;</span>
                </button>
                <button type="button" onclick="switchTab('trace')" class="w-full text-left px-4 py-3 rounded-xl border border-slate-200/90 hover:border-teal-600 hover:bg-teal-50/40 transition flex items-center justify-between group cursor-pointer">
                  <span class="text-xs font-bold text-slate-800 group-hover:text-teal-950">&#128269; Lookup Farmer / Trace Code</span>
                  <span class="text-xs text-slate-400 group-hover:text-teal-700 transition">&rarr;</span>
                </button>
                <button type="button" onclick="switchTab('monitoring')" class="w-full text-left px-4 py-3 rounded-xl border border-slate-200/90 hover:border-teal-600 hover:bg-teal-50/40 transition flex items-center justify-between group cursor-pointer">
                  <span class="text-xs font-bold text-slate-800 group-hover:text-teal-950">&#127806; Log Crop Check-In &amp; Yield</span>
                  <span class="text-xs text-slate-400 group-hover:text-teal-700 transition">&rarr;</span>
                </button>
                <button type="button" onclick="switchTab('feedback')" class="w-full text-left px-4 py-3 rounded-xl border border-slate-200/90 hover:border-teal-600 hover:bg-teal-50/40 transition flex items-center justify-between group cursor-pointer">
                  <span class="text-xs font-bold text-slate-800 group-hover:text-teal-950">&#128226; Review Barangay Germination Reports</span>
                  <span class="text-xs text-slate-400 group-hover:text-teal-700 transition">&rarr;</span>
                </button>
              </div>
            </div>
          </section>
        </div>

        <!-- TAB 2: ISSUE SEEDS TO FARMER -->
        <div id="panel-distribute" class="tab-panel hidden space-y-5">
          <section class="grid grid-cols-1 lg:grid-cols-12 gap-5">
            <div class="lg:col-span-8 bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs space-y-4 print-card">
              <div>
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Record Farmer Seed Distribution</h2>
                <p class="text-xs text-slate-500 mt-0.5">Enforces BPI-NSQCS viability clearance and checks farmer plot ecosystem compatibility.</p>
              </div>

              <form onsubmit="submitDistribution(event)" class="space-y-3.5 text-sm">
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3.5">
                  <div>
                    <label for="dist-farmer" class="block text-xs font-semibold text-slate-700 mb-1">RSBSA Registered Farmer</label>
                    <select id="dist-farmer" onchange="updateSelectedFarmerInfo()" required class="w-full h-10 border border-slate-300 rounded-xl px-3 bg-white"></select>
                  </div>
                  <div>
                    <label for="dist-batch" class="block text-xs font-semibold text-slate-700 mb-1">Warehouse Seed Lot</label>
                    <select id="dist-batch" required class="w-full h-10 border border-slate-300 rounded-xl px-3 bg-white"></select>
                  </div>
                </div>

                <div class="grid grid-cols-2 gap-3.5 tabular-nums">
                  <div>
                    <label for="dist-bags" class="block text-xs font-semibold text-slate-700 mb-1">Bags Released</label>
                    <input id="dist-bags" type="number" min="1" value="1" required class="w-full h-10 border border-slate-300 rounded-xl px-3" />
                  </div>
                  <div>
                    <label for="dist-area" class="block text-xs font-semibold text-slate-700 mb-1">Area Covered (ha)</label>
                    <input id="dist-area" type="number" step="0.01" min="0.01" value="1.00" required class="w-full h-10 border border-slate-300 rounded-xl px-3" />
                  </div>
                </div>

                <div>
                  <label for="dist-override" class="block text-xs font-semibold text-slate-700 mb-1">
                    Ecosystem Override Justification (Required only if variety mismatches farmer ecosystem)
                  </label>
                  <input id="dist-override" type="text" placeholder="e.g., Field technician verified supplemental shallow tube well" class="w-full h-10 border border-slate-300 rounded-xl px-3.5" />
                </div>

                <button type="submit" id="btn-submit-dist" class="w-full h-11 bg-[#0f766e] hover:bg-[#0d5e58] text-white rounded-xl text-xs font-bold transition shadow-xs cursor-pointer">
                  Record Distribution &amp; Generate Trace Code
                </button>
              </form>
              <div id="dist-feedback" class="text-xs font-semibold min-h-[1.25rem]"></div>
            </div>

            <!-- Selected Farmer Profile Card -->
            <div class="lg:col-span-4 bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs flex flex-col justify-between space-y-4 print-card">
              <div>
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Recipient Profile Summary</h2>
                <p class="text-xs text-slate-500 mt-0.5">Verify plot ecosystem before releasing bags</p>

                <div id="farmer-preview-box" class="mt-4 p-4 rounded-xl bg-teal-50/70 border border-teal-200/80 text-xs space-y-1.5">
                  <div class="text-slate-500">Select a farmer from the dropdown to view RSBSA and ecosystem details.</div>
                </div>
              </div>

              <div class="text-[11px] text-slate-500 border-t border-slate-100 pt-3 tabular-nums">
                Standard seeding guide: ~1 bag per hectare (Hybrid 15 kg/bag &bull; Inbred 20 kg/bag).
              </div>
            </div>
          </section>
        </div>

        <!-- TAB 3: ECOSYSTEM VARIETY MATCH -->
        <div id="panel-ecosystem" class="tab-panel hidden space-y-5">
          <section class="grid grid-cols-1 lg:grid-cols-12 gap-5">
            <div class="lg:col-span-4 bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs space-y-3 print-card">
              <div class="flex items-center justify-between">
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Filter by Barangay or Ecosystem</h2>
                <button type="button" onclick="resetRecommender()" class="text-xs font-bold text-teal-700 hover:underline no-print cursor-pointer">
                  Reset
                </button>
              </div>

              <div>
                <label for="brgy-select" class="block text-xs font-semibold text-slate-600 mb-1">Barangay (52 Barangays)</label>
                <select id="brgy-select" onchange="loadRecommendations(true)" class="w-full h-10 border border-slate-300 rounded-xl px-3 text-sm bg-white">
                  <option value="">-- Choose Barangay --</option>
                </select>
              </div>

              <div>
                <label for="eco-select" class="block text-xs font-semibold text-slate-600 mb-1">Rice Ecosystem</label>
                <select id="eco-select" onchange="loadRecommendations(false)" class="w-full h-10 border border-slate-300 rounded-xl px-3 text-sm bg-white">
                  <option value="Irrigated">Irrigated (1,662.34 ha)</option>
                  <option value="Rainfed-Lowland">Rainfed-Lowland (325.51 ha)</option>
                  <option value="Rainfed-Upland">Rainfed-Upland (872.34 ha)</option>
                </select>
              </div>

              <div id="eco-brgy-info" class="text-xs text-slate-700 bg-slate-50 p-3 rounded-xl border border-slate-200 hidden"></div>
            </div>

            <div class="lg:col-span-8 bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs space-y-3 print-card">
              <div>
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Recommended Palay Varieties</h2>
                <p class="text-xs text-slate-500 mt-0.5">Matched to target ecosystem traits and municipal subsidy catalog</p>
              </div>
              <div id="eco-results" class="grid grid-cols-1 md:grid-cols-2 gap-3 max-h-80 overflow-y-auto pr-1"></div>
            </div>
          </section>
        </div>

        <!-- TAB 4: LABO GIS MAP -->
        <div id="panel-gis" class="tab-panel hidden space-y-5">
          <section class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs print-card">
            <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
              <div>
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Labo Municipal GIS &amp; Seed Distribution Hub</h2>
                <p class="text-xs text-slate-500 mt-0.5 tabular-nums">14.1560&deg; N, 122.8310&deg; E &bull; Covering 52 barangays across 2,860.19 ha</p>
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
            <div id="labo-map" class="h-96 rounded-xl border border-slate-200 z-0 flex items-center justify-center text-xs text-slate-500">
              Loading Labo GIS Map...
            </div>
          </section>
        </div>

        <!-- TAB 5: RSBSA & LOT TRACE -->
        <div id="panel-trace" class="tab-panel hidden space-y-5">
          <section class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs space-y-3 print-card">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div>
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">RSBSA Farmer &amp; Seed Traceability Lookup</h2>
                <p class="text-xs text-slate-500 mt-0.5">Search by Trace Code, Lot Number, QR Token, RSBSA ID, or Farmer Surname</p>
              </div>
              <button type="button" onclick="clearTrace()" class="text-xs font-semibold text-slate-600 hover:text-slate-900 no-print cursor-pointer">
                Clear
              </button>
            </div>

            <form onsubmit="event.preventDefault(); runTrace();" class="flex gap-2">
              <input id="trace-input" type="text" placeholder="Enter Trace Code, Lot #, RSBSA ID, or Farmer Surname..." class="flex-1 h-10 border border-slate-300 rounded-xl px-3.5 text-sm" />
              <button type="submit" class="px-4 h-10 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold transition cursor-pointer">
                Search
              </button>
            </form>

            <div id="trace-results" class="space-y-2 max-h-72 overflow-y-auto pt-1">
              <p class="text-xs text-slate-400 italic">Enter a search term above to look up farmer seed releases.</p>
            </div>
          </section>
        </div>

        <!-- TAB 6: FIELD MONITORING, CROP HEALTH & YIELD REPORTING -->
        <div id="panel-monitoring" class="tab-panel hidden space-y-5">
          <section class="grid grid-cols-1 lg:grid-cols-12 gap-5">
            <!-- Check-In & Yield Form -->
            <div class="lg:col-span-7 bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs space-y-4 print-card">
              <div>
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Post-Distribution Field Check-In &amp; Yield Log</h2>
                <p class="text-xs text-slate-500 mt-0.5">Link follow-up observations, pest/typhoon stress, and harvest yields to a Trace Code and Lot #.</p>
              </div>

              <form onsubmit="submitFieldMonitoring(event)" class="space-y-3.5 text-sm">
                <div>
                  <label for="mon-issuance" class="block text-xs font-semibold text-slate-700 mb-1">Select Issued Seed Release (Auto-fills Trace &amp; Lot)</label>
                  <select id="mon-issuance" onchange="applySelectedIssuance()" class="w-full h-10 border border-slate-300 rounded-xl px-3 bg-white text-xs">
                    <option value="">-- Optional: Pick Recent Release or Enter Manually Below --</option>
                  </select>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 tabular-nums">
                  <div>
                    <label for="mon-trace" class="block text-xs font-semibold text-slate-700 mb-1">Trace Code *</label>
                    <input id="mon-trace" type="text" required placeholder="e.g. TRC-2026-001" class="w-full h-10 border border-slate-300 rounded-xl px-3 font-mono text-xs uppercase" />
                  </div>
                  <div>
                    <label for="mon-lot" class="block text-xs font-semibold text-slate-700 mb-1">Lot # *</label>
                    <input id="mon-lot" type="text" required placeholder="e.g. LOT-NSIC-222" class="w-full h-10 border border-slate-300 rounded-xl px-3 font-mono text-xs uppercase" />
                  </div>
                  <div>
                    <label for="mon-variety" class="block text-xs font-semibold text-slate-700 mb-1">Variety *</label>
                    <input id="mon-variety" type="text" required placeholder="e.g. NSIC Rc 222" class="w-full h-10 border border-slate-300 rounded-xl px-3 text-xs uppercase" />
                  </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 tabular-nums">
                  <div>
                    <label for="mon-eco" class="block text-xs font-semibold text-slate-700 mb-1">Ecosystem</label>
                    <select id="mon-eco" class="w-full h-10 border border-slate-300 rounded-xl px-3 bg-white text-xs">
                      <option value="Irrigated">Irrigated</option>
                      <option value="Rainfed-Lowland">Rainfed-Lowland</option>
                      <option value="Rainfed-Upland">Rainfed-Upland</option>
                    </select>
                  </div>
                  <div>
                    <label for="mon-date" class="block text-xs font-semibold text-slate-700 mb-1">Check-In Date</label>
                    <input id="mon-date" type="date" required class="w-full h-10 border border-slate-300 rounded-xl px-3 text-xs" />
                  </div>
                  <div>
                    <label for="mon-stage" class="block text-xs font-semibold text-slate-700 mb-1">Crop Stage</label>
                    <select id="mon-stage" class="w-full h-10 border border-slate-300 rounded-xl px-3 bg-white text-xs">
                      <option value="Emergence / Seedling">Emergence / Seedling</option>
                      <option value="Tillering / Vegetative">Tillering / Vegetative</option>
                      <option value="Panicle Initiation / Booting">Panicle Initiation / Booting</option>
                      <option value="Flowering / Maturity">Flowering / Maturity</option>
                      <option value="Harvest">Harvest</option>
                    </select>
                  </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-4 gap-3 tabular-nums">
                  <div>
                    <label for="mon-emergence" class="block text-xs font-semibold text-slate-700 mb-1">Emergence (%)</label>
                    <input id="mon-emergence" type="number" step="0.1" min="0" max="100" placeholder="0-100" class="w-full h-10 border border-slate-300 rounded-xl px-3 text-xs" />
                  </div>
                  <div>
                    <label for="mon-pest" class="block text-xs font-semibold text-slate-700 mb-1">Pest / Disease</label>
                    <select id="mon-pest" class="w-full h-10 border border-slate-300 rounded-xl px-3 bg-white text-xs">
                      <option value="None Observed">None Observed</option>
                      <option value="Stem Borers">Stem Borers</option>
                      <option value="Blast">Blast</option>
                      <option value="Tungro">Tungro</option>
                      <option value="Brown Planthopper / Leafhopper">Brown Planthopper / Leafhopper</option>
                      <option value="Bacterial Leaf Blight">Bacterial Leaf Blight</option>
                      <option value="Sheath Blight">Sheath Blight</option>
                      <option value="Other">Other</option>
                    </select>
                  </div>
                  <div>
                    <label for="mon-severity" class="block text-xs font-semibold text-slate-700 mb-1">Severity</label>
                    <select id="mon-severity" class="w-full h-10 border border-slate-300 rounded-xl px-3 bg-white text-xs">
                      <option value="None">None</option>
                      <option value="Low">Low</option>
                      <option value="Moderate">Moderate</option>
                      <option value="High">High</option>
                      <option value="Severe">Severe</option>
                    </select>
                  </div>
                  <div>
                    <label for="mon-lodging" class="block text-xs font-semibold text-slate-700 mb-1">Lodging (%)</label>
                    <input id="mon-lodging" type="number" step="0.1" min="0" max="100" value="0" class="w-full h-10 border border-slate-300 rounded-xl px-3 text-xs" />
                  </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 tabular-nums">
                  <div>
                    <label for="mon-weather" class="block text-xs font-semibold text-slate-700 mb-1">Weather / Typhoon Damage</label>
                    <select id="mon-weather" class="w-full h-10 border border-slate-300 rounded-xl px-3 bg-white text-xs">
                      <option value="None">None</option>
                      <option value="Typhoon / Strong Winds">Typhoon / Strong Winds</option>
                      <option value="Heavy Rain / Flooding">Heavy Rain / Flooding</option>
                      <option value="Drought / Dry Spell">Drought / Dry Spell</option>
                      <option value="Other">Other</option>
                    </select>
                  </div>
                  <div>
                    <label for="mon-weather-pct" class="block text-xs font-semibold text-slate-700 mb-1">Weather Affected Area (%)</label>
                    <input id="mon-weather-pct" type="number" step="0.1" min="0" max="100" value="0" class="w-full h-10 border border-slate-300 rounded-xl px-3 text-xs" />
                  </div>
                </div>

                <!-- Harvest & Yield Outcome Loop -->
                <div class="p-3.5 rounded-xl bg-emerald-50/60 border border-emerald-200/80 space-y-3 tabular-nums">
                  <div class="text-xs font-bold text-emerald-950">Harvest &amp; Yield Outcome (Estimated or Actual)</div>
                  <div class="grid grid-cols-1 sm:grid-cols-4 gap-3">
                    <div>
                      <label for="mon-yield-type" class="block text-xs font-semibold text-slate-700 mb-1">Yield Basis</label>
                      <select id="mon-yield-type" onchange="calcYieldRate()" class="w-full h-10 border border-slate-300 rounded-xl px-3 bg-white text-xs">
                        <option value="None">No Yield Yet</option>
                        <option value="Estimated">Estimated</option>
                        <option value="Actual">Actual</option>
                      </select>
                    </div>
                    <div>
                      <label for="mon-harv-area" class="block text-xs font-semibold text-slate-700 mb-1">Area (ha)</label>
                      <input id="mon-harv-area" type="number" step="0.01" min="0.01" oninput="calcYieldRate()" placeholder="e.g. 1.00" class="w-full h-10 border border-slate-300 rounded-xl px-3 bg-white text-xs" />
                    </div>
                    <div>
                      <label for="mon-total-kg" class="block text-xs font-semibold text-slate-700 mb-1">Total Harvest (kg)</label>
                      <input id="mon-total-kg" type="number" step="0.1" min="0" oninput="calcYieldRate()" placeholder="e.g. 4800" class="w-full h-10 border border-slate-300 rounded-xl px-3 bg-white text-xs" />
                    </div>
                    <div>
                      <label for="mon-yield-ha" class="block text-xs font-semibold text-slate-700 mb-1">Yield (kg/ha)</label>
                      <input id="mon-yield-ha" type="number" step="1" min="0" placeholder="Auto or manual" class="w-full h-10 border border-slate-300 rounded-xl px-3 bg-white text-xs" />
                    </div>
                  </div>
                </div>

                <div>
                  <label for="mon-notes" class="block text-xs font-semibold text-slate-700 mb-1">Field Observations / Agronomic Notes</label>
                  <input id="mon-notes" type="text" placeholder="e.g., Uniform tillering; minor stem borer entry noted along dike" class="w-full h-10 border border-slate-300 rounded-xl px-3.5 text-xs" />
                </div>

                <button type="submit" id="btn-submit-mon" class="w-full h-11 bg-[#0f766e] hover:bg-[#0d5e58] text-white rounded-xl text-xs font-bold transition shadow-xs cursor-pointer">
                  Save Field Check-In &amp; Yield Record
                </button>
              </form>
              <div id="mon-feedback" class="text-xs font-semibold min-h-[1.25rem]"></div>
            </div>

            <!-- Variety x Ecosystem Performance Leaderboard -->
            <div class="lg:col-span-5 bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs space-y-3 print-card">
              <div>
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Local Variety Yield &amp; Resilience</h2>
                <p class="text-xs text-slate-500 mt-0.5">Aggregated by variety &amp; Labo ecosystem from submitted logs</p>
              </div>
              <div id="mon-performance-list" class="space-y-2.5 max-h-[540px] overflow-y-auto pr-1 tabular-nums">
                <p class="text-xs text-slate-400 italic">No monitoring logs recorded yet.</p>
              </div>
            </div>
          </section>

          <!-- Recent Check-Ins Table -->
          <section class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs space-y-3 print-card">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div>
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Recent Field Check-Ins &amp; Harvest Outcomes</h2>
                <p class="text-xs text-slate-500 mt-0.5">Filter by Trace Code, Lot #, Variety, Barangay, or RSBSA Farmer</p>
              </div>
              <div class="flex gap-2 no-print">
                <input id="mon-filter" type="text" oninput="renderMonitoringLogs()" placeholder="Filter logs..." class="h-9 border border-slate-300 rounded-xl px-3 text-xs w-48" />
              </div>
            </div>
            <div class="overflow-x-auto">
              <table class="w-full text-xs text-left border-collapse tabular-nums">
                <thead>
                  <tr class="bg-slate-50 border-y border-slate-200 text-[11px] font-bold uppercase tracking-wider text-slate-600">
                    <th class="py-2.5 px-3">Date</th>
                    <th class="py-2.5 px-3">Trace / Lot</th>
                    <th class="py-2.5 px-3">Variety &amp; Eco</th>
                    <th class="py-2.5 px-3">Stage &amp; Emerg.</th>
                    <th class="py-2.5 px-3">Pest / Weather / Lodge</th>
                    <th class="py-2.5 px-3">Yield Outcome</th>
                  </tr>
                </thead>
                <tbody id="mon-logs-tbody" class="divide-y divide-slate-100"></tbody>
              </table>
            </div>
          </section>
        </div>

        <!-- TAB 7: BARANGAY FEEDBACK -->
        <div id="panel-feedback" class="tab-panel hidden space-y-5">
          <section class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs space-y-4 print-card">
            <div class="flex flex-wrap items-center justify-between gap-3">
              <div>
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Barangay Germination &amp; Field Feedback</h2>
                <p class="text-xs text-slate-500 mt-0.5">Review reports submitted from barangays, record field verification notes, and update status.</p>
              </div>
              <div class="flex flex-wrap items-center gap-2 no-print">
                <a href="barangay_feedback.php" target="_blank" rel="noopener noreferrer" class="h-9 inline-flex items-center px-3 rounded-xl border border-teal-700/30 bg-teal-50 hover:bg-teal-100 text-xs font-bold text-teal-900 transition">
                  Open Public Form &nearr;
                </a>
                <button type="button" onclick="loadBarangayFeedback(true)" class="h-9 px-3 rounded-xl border border-slate-300 hover:bg-slate-50 text-xs font-semibold text-slate-700 transition cursor-pointer">
                  Refresh Reports
                </button>
              </div>
            </div>

            <div class="flex flex-wrap items-center gap-2.5 no-print">
              <select id="fb-status-filter" onchange="loadBarangayFeedback(false)" class="h-9 border border-slate-300 rounded-xl px-3 text-xs font-semibold text-slate-700 bg-white">
                <option value="All">All Statuses</option>
                <option value="Open">Open</option>
                <option value="Under Investigation">Under Investigation</option>
                <option value="Retest Triggered">Retest Triggered</option>
                <option value="Resolved">Resolved</option>
                <option value="Closed">Closed</option>
              </select>
              <input id="fb-search-filter" type="text" oninput="renderFeedbackTable()" placeholder="Search report code, lot #, barangay, reporter..." class="h-9 border border-slate-300 rounded-xl px-3 text-xs w-64 max-w-full" />
            </div>

            <div class="overflow-x-auto">
              <table class="w-full text-xs text-left border-collapse tabular-nums">
                <thead>
                  <tr class="bg-slate-50 border-y border-slate-200 text-[11px] font-bold uppercase tracking-wider text-slate-600">
                    <th class="py-2.5 px-3">Report &amp; Date</th>
                    <th class="py-2.5 px-3">Barangay &amp; Lot</th>
                    <th class="py-2.5 px-3">Issue &amp; Impact</th>
                    <th class="py-2.5 px-3">Reporter &amp; Details</th>
                    <th class="py-2.5 px-3">Status &amp; OMAg Notes</th>
                    <th class="py-2.5 px-3">Action</th>
                  </tr>
                </thead>
                <tbody id="fb-tbody" class="divide-y divide-slate-100">
                  <tr><td colspan="6" class="py-6 text-center text-slate-400">Loading barangay feedback reports...</td></tr>
                </tbody>
              </table>
            </div>
          </section>
        </div>

        <!-- TAB 8: ACCOUNT SECURITY -->
        <div id="panel-security" class="tab-panel hidden space-y-5">
          <section id="change-password-section" class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs max-w-md space-y-3 no-print">
            <div>
              <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Change Technician Password</h2>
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

            <form method="POST" action="field_technician_dashboard.php" class="space-y-3 text-sm">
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

              <button type="submit" class="w-full h-10 bg-[#0f766e] hover:bg-[#0d5e58] text-white rounded-xl text-xs font-bold transition shadow-xs cursor-pointer">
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
      overview: 'Field Overview',
      distribute: 'Issue Seeds to Farmer',
      ecosystem: 'Ecosystem Variety Match',
      gis: 'Labo GIS Map',
      trace: 'RSBSA & Lot Trace',
      monitoring: 'Field & Yield Logs',
      feedback: 'Barangay Feedback',
      security: 'Account Security'
    };

    let cachedFarmers = [];
    let cachedBatches = [];
    let cachedBarangays = [];
    let cachedFeedbackReports = [];
    let cachedIssuances = [];
    let cachedMonitoringLogs = [];
    let cachedPerformance = [];

    const gisController = (() => {
      try {
        if (typeof LaboGisMapController === 'function') {
          return new LaboGisMapController({
            mapId: 'labo-map',
            center: LABO_CENTER,
            onSelectBarangay: (brgy) => {
              const brgySel = document.getElementById('brgy-select');
              if (brgySel) {
                brgySel.value = String(brgy.id);
                switchTab('ecosystem');
                loadRecommendations(true);
              }
            },
          });
        }
      } catch (e) {
        console.warn('GIS controller unavailable:', e);
      }
      return {
        map: null,
        init() {},
        setBarangays() {},
        setFilter() {},
        fitAll() {},
        focusBarangay() {},
      };
    })();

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
      setTimeout(() => {
        if (gisController.map && typeof gisController.map.invalidateSize === 'function') {
          gisController.map.invalidateSize();
        }
      }, 60);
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

    function toggleSidebar(open) {
      const sb = document.getElementById('sidebar');
      const bd = document.getElementById('sidebar-backdrop');
      if (!sb || !bd) return;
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

      document.querySelectorAll('#sidebar-nav .nav-btn').forEach(btn => {
        const isCurrent = btn.dataset.tab === tabName;
        btn.classList.toggle('is-active', isCurrent);
        btn.classList.toggle('text-white', isCurrent);
      });

      const heading = document.getElementById('page-heading');
      if (heading) heading.textContent = TAB_TITLES[tabName];
      toggleSidebar(false);

      if (tabName === 'gis') {
        initMapIfNeeded();
      } else if (tabName === 'feedback') {
        loadBarangayFeedback(false);
      }
    }

    function showBanner(msg, type = 'success') {
      const banner = document.getElementById('status-banner');
      if (!banner) return;
      banner.className = 'mx-4 sm:mx-6 mt-4 px-4 py-2.5 rounded-xl text-xs font-semibold border no-print ' + (
        type === 'error'
          ? 'bg-red-50 text-red-700 border-red-200'
          : 'bg-emerald-50 text-emerald-900 border-emerald-200'
      );
      banner.textContent = msg;
      banner.classList.remove('hidden');
      clearTimeout(window.__statusBannerTimer);
      window.__statusBannerTimer = setTimeout(() => banner.classList.add('hidden'), 4500);
    }

    function updateSelectedFarmerInfo() {
      const farmerId = document.getElementById('dist-farmer')?.value;
      const box = document.getElementById('farmer-preview-box');
      if (!box) return;
      const f = cachedFarmers.find(item => String(item.id) === String(farmerId));
      if (!f) {
        box.innerHTML = `<div class="text-slate-500">Select a farmer from the dropdown to view RSBSA and ecosystem details.</div>`;
        return;
      }
      box.innerHTML = `
        <div class="font-bold text-teal-950 text-sm">${escapeHtml(f.full_name)}</div>
        <div class="text-teal-900">RSBSA ID: <strong>${escapeHtml(f.rsbsa_number)}</strong></div>
        <div class="text-slate-700">Barangay: <strong>${escapeHtml(f.barangay_name)}</strong></div>
        <div class="text-slate-700">Plot Ecosystem: <span class="px-2 py-0.5 rounded bg-teal-100 text-teal-900 font-semibold">${escapeHtml(f.ecosystem_type)}</span></div>
      `;
    }

    async function loadTechData(showToast = false) {
      const icon = document.getElementById('refresh-icon');
      if (icon) icon.classList.add('animate-spin');

      try {
        const res = await fetch('api_dashboard.php');
        const text = await res.text();
        let data;
        try {
          data = JSON.parse(text);
        } catch (parseErr) {
          throw new Error('Invalid JSON response from api_dashboard.php');
        }

        if (!res.ok || data.error) {
          showBanner(data.error || 'Failed to load technician data.', 'error');
          return;
        }

        cachedFarmers   = Array.isArray(data.farmers) ? data.farmers : [];
        cachedBatches   = Array.isArray(data.batches) ? data.batches : [];
        cachedBarangays = Array.isArray(data.barangays) ? data.barangays : [];

        if (gisController.map) {
          gisController.setBarangays(cachedBarangays);
        }

        const brgySel = document.getElementById('brgy-select');
        if (brgySel && brgySel.options.length === 1 && cachedBarangays.length) {
          cachedBarangays.forEach(b => {
            const opt = document.createElement('option');
            opt.value = b.id;
            opt.textContent = `${b.id}. ${b.barangay_name} (${b.dominant_ecosystem} \u2022 ${parseFloat(b.total_rice_ha || 0).toFixed(2)} ha)`;
            brgySel.appendChild(opt);
          });
        }

        const kpiFarmers = document.getElementById('kpi-farmers');
        if (kpiFarmers) kpiFarmers.textContent = cachedFarmers.length.toLocaleString();

        const distFarmer = document.getElementById('dist-farmer');
        if (distFarmer) {
          distFarmer.innerHTML = cachedFarmers.length
            ? cachedFarmers.map(f =>
                `<option value="${escapeHtml(f.id)}">${escapeHtml(f.full_name)} (${escapeHtml(f.rsbsa_number)}) &mdash; ${escapeHtml(f.barangay_name)} [${escapeHtml(f.ecosystem_type)}]</option>`
              ).join('')
            : '<option value="">No RSBSA farmers available</option>';
        }
        updateSelectedFarmerInfo();

        let releasableLots = 0;
        let availBags = 0;
        const releasableBatchOptions = [];
        const overviewRows = [];

        cachedBatches.forEach(b => {
          const status = String(b.viability_status || '');
          const bags = Number(b.bags_remaining || 0);
          const isQuarantined = status.toLowerCase() === 'quarantined';
          if (!isQuarantined && bags > 0) {
            releasableLots += 1;
            availBags += bags;
            releasableBatchOptions.push(
              `<option value="${escapeHtml(b.id)}">${escapeHtml(b.lot_number)} &mdash; ${escapeHtml(b.variety_code)} (${bags} bags left)</option>`
            );
            overviewRows.push(`
              <tr>
                <td class="py-2.5 px-3 font-mono font-bold text-slate-900">${escapeHtml(b.lot_number)}</td>
                <td class="py-2.5 px-3 font-semibold text-slate-800">${escapeHtml(b.variety_code)}</td>
                <td class="py-2.5 px-3 font-bold text-teal-800">${bags}</td>
                <td class="py-2.5 px-3">${Number(b.latest_germination_pct || 0).toFixed(1)}%</td>
                <td class="py-2.5 px-3"><span class="px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-800 border border-emerald-200/70 font-semibold">${escapeHtml(status)}</span></td>
              </tr>
            `);
          }
        });

        const kpiReleasable = document.getElementById('kpi-releasable');
        const kpiBagsAvail = document.getElementById('kpi-bags-avail');
        const distBatch = document.getElementById('dist-batch');

        if (kpiReleasable) kpiReleasable.textContent = releasableLots.toLocaleString();
        if (kpiBagsAvail) kpiBagsAvail.textContent = `${availBags.toLocaleString()} bags ready for issuance`;
        if (distBatch) {
          distBatch.innerHTML = releasableBatchOptions.length
            ? releasableBatchOptions.join('')
            : '<option value="">No releasable seed lots available</option>';
        }

        const tbody = document.getElementById('overview-lots-tbody');
        if (tbody) {
          tbody.innerHTML = overviewRows.length
            ? overviewRows.join('')
            : '<tr><td colspan="5" class="py-4 px-3 text-center text-slate-500">No active releasable seed lots found.</td></tr>';
        }

        if (showToast) {
          showBanner('Registry and seed lots synced.', 'success');
        }
      } catch (err) {
        showBanner('Failed to load technician data.', 'error');
      } finally {
        if (icon) icon.classList.remove('animate-spin');
      }
    }

    function refreshAll(showToast = false) {
      return Promise.all([
        loadTechData(showToast),
        loadFieldMonitoringData(),
        loadBarangayFeedback(false)
      ]);
    }

    async function submitDistribution(event) {
      event.preventDefault();
      const btn = document.getElementById('btn-submit-dist');
      const feedback = document.getElementById('dist-feedback');
      const payload = {
        farmer_id: Number(document.getElementById('dist-farmer')?.value || 0),
        batch_id: Number(document.getElementById('dist-batch')?.value || 0),
        bags_released: Number(document.getElementById('dist-bags')?.value || 0),
        area_covered_ha: Number(document.getElementById('dist-area')?.value || 0),
        override_justification: (document.getElementById('dist-override')?.value || '').trim(),
        csrf_token: CSRF_TOKEN
      };

      if (btn) btn.disabled = true;
      if (feedback) feedback.textContent = 'Recording seed release...';

      try {
        const res = await fetch('api_dashboard.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload)
        });
        const data = await res.json();
        if (!res.ok || data.error) {
          const errMsg = data.error || 'Unable to record distribution.';
          if (feedback) {
            feedback.className = 'text-xs font-semibold text-red-700 min-h-[1.25rem]';
            feedback.textContent = errMsg;
          }
          showBanner(errMsg, 'error');
          return;
        }

        const code = data.distribution_code || data.trace_code || 'Recorded';
        if (feedback) {
          feedback.className = 'text-xs font-semibold text-emerald-800 min-h-[1.25rem]';
          feedback.textContent = `Distribution saved. Trace Code: ${code}`;
        }
        const overrideEl = document.getElementById('dist-override');
        if (overrideEl) overrideEl.value = '';
        showBanner(`Seed release recorded (${code}).`, 'success');
        await loadTechData(false);
        await loadFieldMonitoringData();
      } catch (err) {
        showBanner('Failed to submit distribution.', 'error');
      } finally {
        if (btn) btn.disabled = false;
      }
    }

    function resetRecommender() {
      const brgySel = document.getElementById('brgy-select');
      const info = document.getElementById('eco-brgy-info');
      const out = document.getElementById('eco-results');
      if (brgySel) brgySel.value = '';
      if (info) { info.classList.add('hidden'); info.innerHTML = ''; }
      if (out) out.innerHTML = '';
    }

    async function loadRecommendations(syncFromBarangay = false) {
      const brgySel = document.getElementById('brgy-select');
      const ecoSel = document.getElementById('eco-select');
      const info = document.getElementById('eco-brgy-info');
      const out = document.getElementById('eco-results');
      if (!ecoSel || !out) return;

      const selectedBrgy = cachedBarangays.find(b => String(b.id) === String(brgySel?.value || ''));
      if (syncFromBarangay && selectedBrgy && selectedBrgy.dominant_ecosystem) {
        const match = Array.from(ecoSel.options).find(o => o.value.toLowerCase() === String(selectedBrgy.dominant_ecosystem).toLowerCase());
        if (match) ecoSel.value = match.value;
      }

      if (info && selectedBrgy) {
        info.classList.remove('hidden');
        info.innerHTML = `<strong>${escapeHtml(selectedBrgy.barangay_name)}</strong> &bull; Ecosystem: <strong>${escapeHtml(selectedBrgy.dominant_ecosystem || 'N/A')}</strong> &bull; Area: <strong>${Number(selectedBrgy.total_rice_ha || 0).toFixed(2)} ha</strong>`;
      } else if (info) {
        info.classList.add('hidden');
      }

      if (selectedBrgy && gisController.map) {
        gisController.focusBarangay(selectedBrgy.id);
      }

      out.innerHTML = '<div class="text-xs text-slate-500">Loading variety matches...</div>';
      try {
        const res = await fetch(`api_dashboard.php?action=recommendations&ecosystem=${encodeURIComponent(ecoSel.value)}`);
        const data = await res.json();
        const items = Array.isArray(data.varieties) ? data.varieties : [];
        if (!items.length) {
          out.innerHTML = '<div class="text-xs text-slate-500">No varieties matched this ecosystem.</div>';
          return;
        }
        out.innerHTML = items.map(v => `
          <div class="p-3 rounded-xl border border-slate-200 bg-slate-50/70 text-xs">
            <div class="font-bold text-slate-900">${escapeHtml(v.variety_code)} <span class="text-teal-700 font-semibold">(${escapeHtml(v.seed_class)})</span></div>
            <div class="text-slate-600 mt-1">${escapeHtml(v.agronomic_traits || '')}</div>
          </div>
        `).join('');
      } catch (err) {
        out.innerHTML = '<div class="text-xs text-red-600">Unable to load variety recommendations.</div>';
      }
    }

    function clearTrace() {
      const inp = document.getElementById('trace-input');
      const out = document.getElementById('trace-results');
      if (inp) inp.value = '';
      if (out) out.innerHTML = '<p class="text-xs text-slate-400 italic">Enter a search term above to look up farmer seed releases.</p>';
    }

    async function runTrace() {
      const inp = document.getElementById('trace-input');
      const out = document.getElementById('trace-results');
      const q = inp ? inp.value.trim() : '';
      if (!q || !out) return;

      out.innerHTML = '<div class="text-xs text-slate-500">Searching traceability records...</div>';
      try {
        const res = await fetch(`api_dashboard.php?action=trace&q=${encodeURIComponent(q)}`);
        const data = await res.json();
        const rows = Array.isArray(data.results) ? data.results : [];
        if (!rows.length) {
          out.innerHTML = '<div class="text-xs text-slate-500">No matching records found.</div>';
          return;
        }
        out.innerHTML = rows.map(r => `
          <div class="p-3 rounded-xl border border-slate-200 bg-slate-50/70 text-xs flex flex-wrap items-center justify-between gap-2 tabular-nums">
            <div>
              <span class="font-mono font-bold text-slate-900">${escapeHtml(r.distribution_code || r.lot_number || 'Record')}</span>
              <span class="text-slate-700">&bull; Lot <strong class="font-mono">${escapeHtml(r.lot_number || '')}</strong></span>
              <span class="text-slate-600">&bull; ${escapeHtml(r.farmer_name || r.rsbsa_number || '')}</span>
            </div>
            <div class="text-slate-700 font-semibold">${Number(r.bags_released || 0)} bags &bull; ${Number(r.area_covered_ha || 0).toFixed(2)} ha</div>
          </div>
        `).join('');
      } catch (err) {
        out.innerHTML = '<div class="text-xs text-red-600">Trace lookup failed.</div>';
      }
    }

    function calcYieldRate() {
      const area = parseFloat(document.getElementById('mon-harv-area')?.value || '');
      const totalKg = parseFloat(document.getElementById('mon-total-kg')?.value || '');
      const yieldHaEl = document.getElementById('mon-yield-ha');
      if (yieldHaEl && area > 0 && totalKg >= 0) {
        yieldHaEl.value = Math.round(totalKg / area);
      }
    }

    function applySelectedIssuance() {
      const selVal = document.getElementById('mon-issuance')?.value || '';
      const found = cachedIssuances.find(item => String(item.distribution_id) === String(selVal));
      if (!found) return;
      const traceEl = document.getElementById('mon-trace');
      const lotEl = document.getElementById('mon-lot');
      const varEl = document.getElementById('mon-variety');
      if (traceEl) traceEl.value = found.trace_code || '';
      if (lotEl) lotEl.value = found.lot_number || '';
      if (varEl) varEl.value = found.variety_code || '';
      const ecoEl = document.getElementById('mon-eco');
      if (ecoEl && found.ecosystem_type) {
        const match = Array.from(ecoEl.options).find(o => o.value === found.ecosystem_type);
        if (match) ecoEl.value = match.value;
      }
      const areaEl = document.getElementById('mon-harv-area');
      if (areaEl && !areaEl.value && Number(found.area_covered_ha || 0) > 0) {
        areaEl.value = Number(found.area_covered_ha).toFixed(2);
      }
    }

    function renderPerformanceSummary() {
      const box = document.getElementById('mon-performance-list');
      if (!box) return;
      if (!cachedPerformance.length) {
        box.innerHTML = `<p class="text-xs text-slate-400 italic">No monitoring logs recorded yet.</p>`;
        return;
      }
      box.innerHTML = cachedPerformance.map(p => `
        <div class="p-3.5 rounded-xl border border-slate-200 bg-slate-50/75 text-xs space-y-1">
          <div class="flex items-center justify-between gap-2">
            <span class="font-bold text-slate-900">${escapeHtml(p.variety_code)}</span>
            <span class="px-2 py-0.5 rounded-full bg-teal-100 text-teal-900 font-semibold text-[11px]">${escapeHtml(p.ecosystem_type)}</span>
          </div>
          <div class="text-slate-700">
            Avg Yield: <strong>${p.avg_yield_kg_ha ? Number(p.avg_yield_kg_ha).toLocaleString() + ' kg/ha' : 'Pending harvest'}</strong>
            ${p.peak_actual_yield_kg_ha ? `&bull; Peak Actual: <strong>${Number(p.peak_actual_yield_kg_ha).toLocaleString()} kg/ha</strong>` : ''}
          </div>
          <div class="text-slate-500">
            Emergence: <strong>${p.avg_emergence_pct !== null ? Number(p.avg_emergence_pct).toFixed(1) + '%' : 'N/A'}</strong>
            &bull; Check-ins: <strong>${Number(p.check_ins_count || 0)}</strong>
            &bull; Pest Alerts: <strong>${Number(p.pest_alerts || 0)}</strong>
            &bull; Weather/Lodge: <strong>${Number(p.weather_lodging_cases || 0)}</strong>
          </div>
        </div>
      `).join('');
    }

    function renderMonitoringLogs() {
      const tbody = document.getElementById('mon-logs-tbody');
      if (!tbody) return;
      const q = (document.getElementById('mon-filter')?.value || '').trim().toLowerCase();
      const rows = cachedMonitoringLogs.filter(m => {
        if (!q) return true;
        return [
          m.trace_code, m.lot_number, m.variety_code, m.ecosystem_type,
          m.farmer_name, m.rsbsa_number, m.barangay_name, m.pest_disease_type, m.weather_damage_type
        ].some(v => String(v || '').toLowerCase().includes(q));
      });

      if (!rows.length) {
        tbody.innerHTML = `<tr><td colspan="6" class="py-5 text-center text-slate-400">No field monitoring logs match your filter.</td></tr>`;
        return;
      }

      tbody.innerHTML = rows.map(m => {
        const stressParts = [];
        if (m.pest_disease_type && m.pest_disease_type !== 'None Observed') {
          stressParts.push(`${escapeHtml(m.pest_disease_type)} (${escapeHtml(m.pest_disease_severity || 'Low')})`);
        }
        if (m.weather_damage_type && m.weather_damage_type !== 'None') {
          stressParts.push(`${escapeHtml(m.weather_damage_type)} ${Number(m.weather_damage_pct || 0).toFixed(0)}%`);
        }
        if (Number(m.lodging_pct || 0) > 0) {
          stressParts.push(`Lodging ${Number(m.lodging_pct).toFixed(0)}%`);
        }
        const stressText = stressParts.length ? stressParts.join(' &bull; ') : 'No major stress';

        const yieldText = (m.yield_record_type && m.yield_record_type !== 'None')
          ? `<strong>${escapeHtml(m.yield_record_type)}</strong>: ${m.yield_kg_per_ha ? Number(m.yield_kg_per_ha).toLocaleString() + ' kg/ha' : ''}${m.total_yield_kg ? ` (${Number(m.total_yield_kg).toLocaleString()} kg)` : ''}`
          : '<span class="text-slate-400">Not recorded</span>';

        return `
          <tr class="hover:bg-slate-50/70">
            <td class="py-2.5 px-3 whitespace-nowrap text-slate-700">${escapeHtml(m.check_in_date)}</td>
            <td class="py-2.5 px-3">
              <div class="font-mono font-bold text-slate-900">${escapeHtml(m.trace_code)}</div>
              <div class="font-mono text-[11px] text-slate-500">${escapeHtml(m.lot_number)}</div>
            </td>
            <td class="py-2.5 px-3">
              <div class="font-semibold text-slate-800">${escapeHtml(m.variety_code)}</div>
              <div class="text-[11px] text-teal-800">${escapeHtml(m.ecosystem_type)}${m.barangay_name ? ' &bull; ' + escapeHtml(m.barangay_name) : ''}</div>
            </td>
            <td class="py-2.5 px-3">
              <div class="font-semibold text-slate-800">${escapeHtml(m.crop_stage)}</div>
              <div class="text-[11px] text-slate-500">Emergence: ${m.emergence_rate_pct !== null && m.emergence_rate_pct !== '' ? Number(m.emergence_rate_pct).toFixed(1) + '%' : 'N/A'}</div>
            </td>
            <td class="py-2.5 px-3 text-slate-700">${stressText}</td>
            <td class="py-2.5 px-3 text-slate-800">${yieldText}</td>
          </tr>
        `;
      }).join('');
    }

    async function loadFieldMonitoringData() {
      try {
        const res = await fetch('api_monitoring.php');
        const data = await res.json();
        if (!res.ok || data.error) return;

        cachedMonitoringLogs = Array.isArray(data.logs) ? data.logs : [];
        cachedPerformance    = Array.isArray(data.performance) ? data.performance : [];
        cachedIssuances      = Array.isArray(data.issuances) ? data.issuances : [];

        const sel = document.getElementById('mon-issuance');
        if (sel) {
          const prev = sel.value;
          sel.innerHTML = `<option value="">-- Optional: Pick Recent Release or Enter Manually Below --</option>` +
            cachedIssuances.map(i =>
              `<option value="${escapeHtml(i.distribution_id)}">${escapeHtml(i.trace_code)} &bull; ${escapeHtml(i.lot_number)} (${escapeHtml(i.variety_code)}) &mdash; ${escapeHtml(i.farmer_name)} [${escapeHtml(i.ecosystem_type)}]</option>`
            ).join('');
          if (prev) sel.value = prev;
        }

        renderPerformanceSummary();
        renderMonitoringLogs();
      } catch (err) {
        // Silent fallback if table not yet populated
      }
    }

    async function submitFieldMonitoring(event) {
      event.preventDefault();
      const btn = document.getElementById('btn-submit-mon');
      const fb = document.getElementById('mon-feedback');
      const selIss = document.getElementById('mon-issuance')?.value || '';
      const matchedIss = cachedIssuances.find(i => String(i.distribution_id) === String(selIss));

      const payload = {
        distribution_id: matchedIss ? Number(matchedIss.distribution_id) : 0,
        trace_code: (document.getElementById('mon-trace')?.value || '').trim(),
        lot_number: (document.getElementById('mon-lot')?.value || '').trim(),
        variety_code: (document.getElementById('mon-variety')?.value || '').trim(),
        ecosystem_type: document.getElementById('mon-eco')?.value || 'Irrigated',
        check_in_date: document.getElementById('mon-date')?.value || '',
        crop_stage: document.getElementById('mon-stage')?.value || 'Emergence / Seedling',
        emergence_rate_pct: document.getElementById('mon-emergence')?.value || '',
        pest_disease_type: document.getElementById('mon-pest')?.value || 'None Observed',
        pest_disease_severity: document.getElementById('mon-severity')?.value || 'None',
        lodging_pct: document.getElementById('mon-lodging')?.value || '0',
        weather_damage_type: document.getElementById('mon-weather')?.value || 'None',
        weather_damage_pct: document.getElementById('mon-weather-pct')?.value || '0',
        yield_record_type: document.getElementById('mon-yield-type')?.value || 'None',
        harvest_area_ha: document.getElementById('mon-harv-area')?.value || '',
        total_yield_kg: document.getElementById('mon-total-kg')?.value || '',
        yield_kg_per_ha: document.getElementById('mon-yield-ha')?.value || '',
        field_notes: (document.getElementById('mon-notes')?.value || '').trim(),
        csrf_token: CSRF_TOKEN
      };

      if (btn) btn.disabled = true;
      if (fb) fb.textContent = 'Saving field monitoring log...';

      try {
        const res = await fetch('api_monitoring.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload)
        });
        const data = await res.json();
        if (!res.ok || data.error) {
          const msg = data.error || 'Could not save field monitoring log.';
          if (fb) {
            fb.className = 'text-xs font-semibold text-red-700 min-h-[1.25rem]';
            fb.textContent = msg;
          }
          showBanner(msg, 'error');
          return;
        }

        if (fb) {
          fb.className = 'text-xs font-semibold text-emerald-800 min-h-[1.25rem]';
          fb.textContent = data.message || 'Field monitoring log saved.';
        }
        const notesEl = document.getElementById('mon-notes');
        if (notesEl) notesEl.value = '';
        showBanner(data.message || 'Field check-in saved.', 'success');
        await loadFieldMonitoringData();
      } catch (err) {
        showBanner('Network error saving field check-in.', 'error');
      } finally {
        if (btn) btn.disabled = false;
      }
    }

    function feedbackBadgeClass(status) {
      if (status === 'Resolved' || status === 'Closed') return 'bg-emerald-100 text-emerald-900 border border-emerald-200';
      if (status === 'Retest Triggered') return 'bg-red-100 text-red-800 border border-red-200';
      if (status === 'Under Investigation') return 'bg-amber-100 text-amber-900 border border-amber-200';
      return 'bg-sky-100 text-sky-900 border border-sky-200';
    }

    function renderFeedbackTable() {
      const tbody = document.getElementById('fb-tbody');
      if (!tbody) return;

      const q = (document.getElementById('fb-search-filter')?.value || '').trim().toLowerCase();
      const rows = cachedFeedbackReports.filter(r => {
        if (!q) return true;
        return [
          r.report_code, r.barangay_name, r.lot_number, r.variety_code,
          r.reported_by_name, r.issue_type, r.details, r.distribution_code
        ].some(v => String(v || '').toLowerCase().includes(q));
      });

      if (!rows.length) {
        tbody.innerHTML = `<tr><td colspan="6" class="py-6 text-center text-slate-400">No barangay feedback reports match your filter.</td></tr>`;
        return;
      }

      const statuses = ['Open', 'Under Investigation', 'Retest Triggered', 'Resolved', 'Closed'];
      tbody.innerHTML = rows.map(r => {
        const curStatus = String(r.status || 'Open');
        const opts = statuses.map(st =>
          `<option value="${escapeHtml(st)}" ${st === curStatus ? 'selected' : ''}>${escapeHtml(st)}</option>`
        ).join('');

        return `
          <tr class="hover:bg-slate-50/70 align-top">
            <td class="py-3 px-3 whitespace-nowrap">
              <div class="font-mono font-bold text-slate-900">${escapeHtml(r.report_code)}</div>
              <div class="text-[11px] text-slate-500">${escapeHtml(r.observation_date || '')}</div>
              <span class="inline-block mt-1 px-2 py-0.5 rounded-full text-[10px] font-bold ${feedbackBadgeClass(curStatus)}">${escapeHtml(curStatus)}</span>
            </td>
            <td class="py-3 px-3">
              <div class="font-bold text-slate-800">${escapeHtml(r.barangay_name)}</div>
              <div class="font-mono text-[11px] text-teal-800">${escapeHtml(r.lot_number)} (${escapeHtml(r.variety_code)})</div>
              ${r.distribution_code ? `<div class="font-mono text-[10px] text-slate-500">Trace: ${escapeHtml(r.distribution_code)}</div>` : ''}
            </td>
            <td class="py-3 px-3">
              <div class="font-semibold text-slate-800">${escapeHtml(r.issue_type)}</div>
              <div class="text-[11px] text-slate-600">${Number(r.affected_bags || 0)} bags &bull; ${Number(r.affected_area_ha || 0).toFixed(2)} ha</div>
              ${r.estimated_emergence_pct !== null && r.estimated_emergence_pct !== '' ? `<div class="text-[11px] text-slate-500">Sprout: ~${escapeHtml(r.estimated_emergence_pct)}%</div>` : ''}
            </td>
            <td class="py-3 px-3 max-w-xs">
              <div class="font-semibold text-slate-800">${escapeHtml(r.reported_by_name)} <span class="text-[11px] font-normal text-slate-500">(${escapeHtml(r.reported_by_role || 'Barangay')})</span></div>
              <p class="text-slate-600 mt-0.5 line-clamp-3">${escapeHtml(r.details || '')}</p>
            </td>
            <td class="py-3 px-3 space-y-1.5 min-w-[190px]">
              <select id="fb-status-${Number(r.id)}" class="w-full h-8 border border-slate-300 rounded-lg px-2 text-xs bg-white font-semibold">
                ${opts}
              </select>
              <input id="fb-notes-${Number(r.id)}" type="text" value="${escapeHtml(r.review_notes || '')}" placeholder="OMAg verification notes..." class="w-full h-8 border border-slate-300 rounded-lg px-2 text-xs" />
            </td>
            <td class="py-3 px-3 whitespace-nowrap">
              <button type="button" onclick="saveFeedbackUpdate(${Number(r.id)})" class="h-8 px-3 rounded-lg bg-[#0f766e] hover:bg-[#0d5e58] text-white text-xs font-bold transition cursor-pointer">
                Update
              </button>
            </td>
          </tr>
        `;
      }).join('');
    }

    async function loadBarangayFeedback(showToast = false) {
      const status = document.getElementById('fb-status-filter')?.value || 'All';
      try {
        const res = await fetch(`api_barangay_feedback.php?status=${encodeURIComponent(status)}`);
        const data = await res.json();
        if (!res.ok || data.error) {
          if (showToast) showBanner(data.error || 'Unable to load barangay feedback.', 'error');
          return;
        }

        cachedFeedbackReports = Array.isArray(data.reports) ? data.reports : [];
        const sum = data.summary || {};
        const openCount = Number(sum.open ?? 0);
        const areaHa = Number(sum.affected_area_ha ?? 0);

        const navBadge = document.getElementById('nav-feedback-badge');
        if (navBadge) navBadge.textContent = String(openCount);

        const kpiOpen = document.getElementById('kpi-open-feedback');
        if (kpiOpen) kpiOpen.textContent = openCount.toLocaleString();

        const kpiArea = document.getElementById('kpi-feedback-area');
        if (kpiArea) kpiArea.textContent = `${areaHa.toFixed(2)} ha affected across reports`;

        renderFeedbackTable();
        if (showToast) showBanner('Barangay feedback reports synced.', 'success');
      } catch (err) {
        if (showToast) showBanner('Failed to fetch barangay feedback.', 'error');
      }
    }

    async function saveFeedbackUpdate(id) {
      const statusEl = document.getElementById(`fb-status-${id}`);
      const notesEl  = document.getElementById(`fb-notes-${id}`);
      if (!statusEl) return;

      try {
        const res = await fetch('api_barangay_feedback.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            id,
            status: statusEl.value,
            review_notes: notesEl ? notesEl.value.trim() : '',
            csrf_token: CSRF_TOKEN
          })
        });
        const data = await res.json();
        if (!res.ok || data.error) {
          showBanner(data.error || 'Unable to update report.', 'error');
          return;
        }
        showBanner(data.message || 'Feedback report updated.', 'success');
        await loadBarangayFeedback(false);
      } catch (err) {
        showBanner('Network error updating feedback report.', 'error');
      }
    }

    document.addEventListener('DOMContentLoaded', () => {
      const dateInp = document.getElementById('mon-date');
      if (dateInp && !dateInp.value) {
        dateInp.value = new Date().toISOString().split('T')[0];
      }
      switchTab(INITIAL_TAB);
      loadTechData(false);
      loadFieldMonitoringData();
      loadBarangayFeedback(false);
    });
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