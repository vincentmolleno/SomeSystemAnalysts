<?php
declare(strict_types=1);

session_start();

$role = (string)($_SESSION['role'] ?? '');
if (!isset($_SESSION['user_id']) || !in_array($role, ['admin', 'admin_agriculturist'], true)) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/db.php';

$currentUserId = (int)$_SESSION['user_id'];
$currentName   = (string)($_SESSION['full_name'] ?? 'Fermin V. Loredo');
$currentTitle  = (string)($_SESSION['position_title'] ?? 'Municipal Agriculturist');
$currentRole   = (string)($_SESSION['role'] ?? 'admin_agriculturist');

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
            error_log('Admin password update error: ' . $e->getMessage());
            $pwError = 'Unable to update password right now.';
        }
    }
}

$barangays = [];
$batches   = [];
$stats     = [
    'total_rice_ha' => 2860.19,
    'irrigated_ha'  => 1662.34,
    'rainfed_ha'    => 1197.85,
    'brgy_count'    => 52,
];

try {
    $barangays = $pdo->query("
        SELECT id, barangay_name, dominant_ecosystem, total_rice_ha, center_lat, center_lng
        FROM barangays
        ORDER BY barangay_name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($barangays)) {
        $dbTotalHa = 0.0;
        $dbIrrHa   = 0.0;
        $dbRainHa  = 0.0;
        foreach ($barangays as $b) {
            $ha = (float)($b['total_rice_ha'] ?? 0);
            $eco = strtolower((string)($b['dominant_ecosystem'] ?? ''));
            $dbTotalHa += $ha;
            if (str_contains($eco, 'irrig')) {
                $dbIrrHa += $ha;
            } elseif (str_contains($eco, 'rainfed')) {
                $dbRainHa += $ha;
            }
        }
        if ($dbTotalHa > 0) {
            $stats['total_rice_ha'] = round($dbTotalHa, 2);
            $stats['irrigated_ha']  = round($dbIrrHa, 2);
            $stats['rainfed_ha']    = round($dbRainHa, 2);
            $stats['brgy_count']    = count($barangays);
        }
    }

    $batches = $pdo->query("
        SELECT sb.id, sb.lot_number, sb.viability_status, sb.bags_remaining, vc.variety_code, vc.seed_class
        FROM seed_batches sb
        JOIN variety_catalog vc ON vc.id = sb.variety_id
        ORDER BY sb.lot_number ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Admin lookup fallback: ' . $e->getMessage());
}

$activeTabAfterPost = isset($_POST['change_password']) ? 'security' : 'overview';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Municipal Agriculturist Command — OMAg Labo</title>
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
  <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
  <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
  <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
  <script src="labo_gis_map.js"></script>
  <style>
    .tabular-nums { font-variant-numeric: tabular-nums; }
    .admin-sidebar {
      background-color: #052e26;
      background-image:
        radial-gradient(circle at 15% 10%, rgba(16, 185, 129, 0.16), transparent 45%),
        linear-gradient(180deg, #06382e 0%, #04231d 100%);
    }
    .report-official-header { display: none; }
    @media print {
      body * { visibility: hidden !important; }
      body.printing-report .report-printable,
      body.printing-report .report-printable * { visibility: visible !important; }
      body.printing-report .report-printable {
        position: absolute !important;
        left: 0 !important;
        top: 0 !important;
        width: 100% !important;
        max-width: 100% !important;
        margin: 0 !important;
        padding: 16px !important;
        background: #ffffff !important;
        box-shadow: none !important;
        border: none !important;
      }
      body.printing-report .report-printable .report-official-header {
        display: block !important;
      }
      body.printing-report .report-printable .no-print {
        display: none !important;
      }
      body.printing-report .report-printable .print-card {
        box-shadow: none !important;
        border: 1px solid #cbd5e1 !important;
        break-inside: avoid;
      }
      body.printing-report .report-printable table {
        page-break-inside: auto;
      }
      body.printing-report .report-printable tr {
        page-break-inside: avoid;
        page-break-after: auto;
      }
    }
  </style>
</head>
<body class="bg-[#f1f5f9] text-slate-800 antialiased selection:bg-emerald-800 selection:text-white">
  <!-- Mobile Sidebar Backdrop -->
  <div id="sidebar-backdrop" onclick="toggleSidebar(false)" class="fixed inset-0 bg-slate-950/55 z-30 hidden lg:hidden no-print"></div>

  <div class="min-h-screen flex">
    <!-- Left Sidebar -->
    <aside id="sidebar" class="fixed lg:sticky lg:top-0 lg:h-screen inset-y-0 left-0 z-40 w-64 admin-sidebar text-emerald-50 flex flex-col justify-between transform -translate-x-full lg:translate-x-0 transition-transform duration-150 border-r border-emerald-950/80 overflow-y-auto no-print">
      <div>
        <!-- Brand Header -->
        <div class="px-5 py-4 border-b border-white/10 flex items-center justify-between">
          <div class="flex items-center gap-3 min-w-0">
            <div class="w-10 h-10 rounded-full bg-white p-0.5 shadow-md ring-2 ring-emerald-400/30 flex items-center justify-center shrink-0 overflow-hidden">
              <img
                src="omag_logo.png"
                alt="OMAg Labo"
                class="w-full h-full object-cover rounded-full"
                onerror="this.classList.add('hidden'); this.nextElementSibling.classList.remove('hidden');"
              />
              <span class="hidden text-emerald-950 font-extrabold text-xs">OL</span>
            </div>
            <div class="min-w-0">
              <div class="text-sm font-extrabold tracking-tight text-white truncate">OMAg Labo</div>
              <div class="text-[11px] text-emerald-200/75 truncate">Camarines Norte &bull; Palay</div>
            </div>
          </div>
          <button type="button" onclick="toggleSidebar(false)" class="lg:hidden text-emerald-200 hover:text-white text-sm px-2 py-1 cursor-pointer" aria-label="Close sidebar">
            &#10005;
          </button>
        </div>

        <!-- Role Pill -->
        <div class="px-5 py-3.5 bg-white/[0.04] border-b border-white/10">
          <div class="text-[10px] font-bold uppercase tracking-[0.14em] text-amber-300/90">Active Workspace</div>
          <div class="text-xs font-bold text-white mt-1 truncate"><?= htmlspecialchars($currentTitle) ?></div>
          <div class="inline-flex items-center gap-1.5 mt-1.5 text-[10px] font-mono bg-emerald-950/90 text-emerald-200 border border-emerald-700/50 px-2 py-0.5 rounded-md">
            <span class="h-1.5 w-1.5 rounded-full bg-emerald-400"></span>
            <?= htmlspecialchars($currentRole) ?>
          </div>
        </div>

        <!-- In-Place Navigation -->
        <nav class="p-3 space-y-1 text-[13px]" aria-label="Dashboard sections">
          <button type="button" data-tab="overview" onclick="switchTab('overview')" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-left transition cursor-pointer">
            <svg class="w-4 h-4 shrink-0 opacity-85" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 13h8V3H3v10zm0 8h8v-6H3v6zm10 0h8V11h-8v10zm0-18v6h8V3h-8z"/></svg>
            <span class="truncate">Executive Overview</span>
          </button>
          <button type="button" data-tab="financials" onclick="switchTab('financials')" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-left transition cursor-pointer">
            <svg class="w-4 h-4 shrink-0 opacity-85" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            <span class="truncate">Financial &amp; Stock Ledger</span>
          </button>
          <button type="button" data-tab="clusters" onclick="switchTab('clusters')" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-left transition cursor-pointer">
            <svg class="w-4 h-4 shrink-0 opacity-85" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"/></svg>
            <span class="truncate">DA RFO 5 Clusters</span>
          </button>
          <button type="button" data-tab="audit" onclick="switchTab('audit')" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-left transition cursor-pointer">
            <svg class="w-4 h-4 shrink-0 opacity-85" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>
            <span class="truncate">Quarantine &amp; Audit Log</span>
          </button>
          <button type="button" data-tab="feedback" onclick="switchTab('feedback')" class="nav-btn w-full flex items-center justify-between gap-2 px-3 py-2.5 rounded-xl text-left transition cursor-pointer">
            <span class="flex items-center gap-2.5 min-w-0">
              <svg class="w-4 h-4 shrink-0 opacity-85" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M11 5.882V19.24a1.76 1.76 0 01-3.417.592l-2.147-6.15M18 13a3 3 0 100-6M5.436 13.683A4.001 4.001 0 017 6h1.832c4.1 0 7.625-1.234 9.168-3v14c-1.543-1.766-5.067-3-9.168-3H7a3.988 3.988 0 01-1.564-.317z"/></svg>
              <span class="truncate">Barangay Feedback</span>
            </span>
            <span id="nav-feedback-count" class="text-[10px] font-bold px-1.5 py-0.5 rounded-full bg-amber-400/20 text-amber-200 tabular-nums">0</span>
          </button>
          <button type="button" data-tab="status" onclick="switchTab('status')" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-left transition cursor-pointer">
            <svg class="w-4 h-4 shrink-0 opacity-85" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
            <span class="truncate">Status Reports</span>
          </button>
          <button type="button" data-tab="governance" onclick="switchTab('governance')" class="nav-btn w-full flex items-center justify-between gap-2.5 px-3 py-2.5 rounded-xl text-left transition cursor-pointer">
            <span class="flex items-center gap-2.5"><span>&#9878;&#65039;</span><span>Governance &amp; Escalations</span></span>
            <span id="gov-attention-badge" class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-amber-400/20 text-amber-200 tabular-nums">0</span>
          </button>
          <button type="button" data-tab="gis" onclick="switchTab('gis')" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-left transition cursor-pointer">
            <svg class="w-4 h-4 shrink-0 opacity-85" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 20l-5.447-2.724A1 1 0 013 16.382V5.618a1 1 0 011.447-.894L9 7m0 13l6-3m-6 3V7m6 10l4.553 2.276A1 1 0 0021 18.382V7.618a1 1 0 00-.553-.894L15 4m0 13V4m0 0L9 7"/></svg>
            <span class="truncate">GIS &amp; Ecosystems</span>
          </button>
          <button type="button" data-tab="trace" onclick="switchTab('trace')" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-left transition cursor-pointer">
            <svg class="w-4 h-4 shrink-0 opacity-85" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            <span class="truncate">Batch &amp; RSBSA Trace</span>
          </button>
          <button type="button" data-tab="master-data" onclick="switchTab('master-data')" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-left transition cursor-pointer">
            <svg class="w-4 h-4 shrink-0 opacity-85" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 7v10c0 2.21 3.582 4 8 4s8-1.79 8-4V7M4 7c0 2.21 3.582 4 8 4s8-1.79 8-4M4 7c0-2.21 3.582-4 8-4s8 1.79 8 4m0 5c0 2.21-3.582 4-8 4s-8-1.79-8-4"/></svg>
            <span class="truncate">Master Data &amp; Catalog</span>
          </button>
          <button type="button" data-tab="security" onclick="switchTab('security')" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-left transition cursor-pointer">
            <svg class="w-4 h-4 shrink-0 opacity-85" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
            <span class="truncate">Account Security</span>
          </button>
        </nav>
      </div>

      <!-- Sidebar Footer Info -->
      <div class="px-5 pt-3.5 pb-5 border-t border-white/10 bg-black/20 text-[11px] text-emerald-200/80 space-y-1 leading-relaxed tabular-nums">
        <div class="font-bold text-amber-300/95">Endorsement Ref: Apr 3, 2025</div>
        <div>7 Clusters &bull; 13 Assns &bull; 1,212 Farmers</div>
        <div class="text-emerald-300/75">1,398.8524 ha &bull; DA RFO 5</div>
      </div>
    </aside>

    <!-- Main Content Column -->
    <div class="flex-1 flex flex-col min-w-0">
      <!-- Top Utility Bar -->
      <header class="sticky top-0 z-20 bg-white/95 backdrop-blur-xs border-b border-slate-200/90 px-4 sm:px-6 py-3 flex flex-wrap items-center justify-between gap-3 no-print">
        <div class="flex items-center gap-3 min-w-0">
          <button type="button" onclick="toggleSidebar(true)" class="lg:hidden p-2 rounded-xl border border-slate-200 text-slate-700 hover:bg-slate-50 text-sm cursor-pointer" aria-label="Open sidebar">
            &#9776;
          </button>
          <div class="min-w-0">
            <h1 id="page-heading" class="text-base sm:text-xl font-extrabold text-slate-900 tracking-tight leading-tight truncate">
              Executive Overview
            </h1>
            <p class="text-xs text-slate-500 truncate">
              Signed in as <span class="font-semibold text-slate-700"><?= htmlspecialchars($currentName) ?></span> &bull; OMAg Labo, Camarines Norte
            </p>
          </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <!-- Cropping Season Filter -->
          <div class="flex items-center gap-1.5 bg-slate-50 border border-slate-300 rounded-xl px-3 h-9">
            <label for="season-filter" class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Season:</label>
            <select id="season-filter" onchange="refreshAll(false)" class="bg-transparent text-xs font-semibold text-slate-800 focus:outline-none cursor-pointer">
              <option value="All">All Seasons</option>
              <option value="Wet Season">Wet Season</option>
              <option value="Dry Season">Dry Season</option>
            </select>
          </div>

          <button type="button" id="btn-refresh" onclick="refreshAll(true)" class="h-9 inline-flex items-center gap-1.5 px-3 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 text-xs font-semibold text-slate-700 transition cursor-pointer">
            <span id="refresh-icon">&#8635;</span><span>Sync</span>
          </button>

          <span class="hidden sm:inline-block h-6 w-px bg-slate-200 mx-0.5"></span>

          <button type="button" id="btn-scan" onclick="runAlertScan()" class="h-9 inline-flex items-center gap-1.5 px-3.5 rounded-xl bg-[#065f46] hover:bg-[#044e3a] text-xs font-bold text-white shadow-xs transition cursor-pointer">
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
            <span>Alert Scan</span>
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
      <div id="status-banner" class="mx-4 sm:mx-6 mt-4 px-4 py-2.5 rounded-xl text-xs font-semibold border hidden no-print" role="status" aria-live="polite"></div>

      <!-- Workspace Container -->
      <main class="p-4 sm:p-6 pt-5 space-y-5 max-w-[1440px] w-full mx-auto">
        <!-- Always-Visible Top KPI Strip -->
        <section class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 tabular-nums no-print">
          <div class="bg-white rounded-2xl border border-slate-200/90 border-l-4 border-l-emerald-700 p-5 shadow-xs hover:border-slate-300 transition">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Municipal Rice Area</span>
              <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-800 border border-emerald-200/70"><?= (int)$stats['brgy_count'] ?> Brgys</span>
            </div>
            <div class="text-2xl sm:text-[26px] font-extrabold text-slate-900 mt-2.5 tracking-tight"><?= number_format((float)$stats['total_rice_ha'], 2) ?> <span class="text-sm font-semibold text-slate-500">ha</span></div>
            <div class="text-xs text-slate-500 mt-2">Irrigated: <strong class="text-slate-700"><?= number_format((float)$stats['irrigated_ha'], 2) ?></strong> &bull; Rainfed: <strong class="text-slate-700"><?= number_format((float)$stats['rainfed_ha'], 2) ?></strong></div>
          </div>

          <div class="bg-white rounded-2xl border border-slate-200/90 border-l-4 border-l-emerald-600 p-5 shadow-xs hover:border-slate-300 transition">
            <div class="flex items-center justify-between gap-2">
              <span id="kpi-disbursed-label" class="text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Disbursed Value (All)</span>
              <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-800 border border-emerald-200/70">Issued</span>
            </div>
            <div id="kpi-disbursed" class="text-2xl sm:text-[26px] font-extrabold text-emerald-700 mt-2.5 tracking-tight">&#8369;0.00</div>
            <div class="text-xs text-slate-500 mt-2">Hybrid &#8369;5,000/15kg &bull; Inbred &#8369;1,280/20kg</div>
          </div>

          <div class="bg-white rounded-2xl border border-slate-200/90 border-l-4 border-l-blue-600 p-5 shadow-xs hover:border-slate-300 transition">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Warehouse Stock Value</span>
              <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-blue-50 text-blue-800 border border-blue-200/70">On Hand</span>
            </div>
            <div id="kpi-stock" class="text-2xl sm:text-[26px] font-extrabold text-blue-700 mt-2.5 tracking-tight">&#8369;0.00</div>
            <div id="kpi-batch-count" class="text-xs text-slate-500 mt-2">0 seed lots monitored</div>
          </div>

          <div class="bg-white rounded-2xl border border-slate-200/90 border-l-4 border-l-amber-500 p-5 shadow-xs hover:border-slate-300 transition">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Variance &amp; Retest Watch</span>
              <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-amber-50 text-amber-800 border border-amber-200/80">Audit</span>
            </div>
            <div id="kpi-retests" class="text-2xl sm:text-[26px] font-extrabold text-amber-600 mt-2.5 tracking-tight">0</div>
            <div id="kpi-variance-sub" class="text-xs text-slate-500 mt-2">0 cluster/override variances &bull; 0 retest/quarantine watch</div>
          </div>
        </section>

        <!-- Quick Batch-to-Barangay Destination Tracer -->
        <section class="bg-white rounded-2xl border border-slate-200/90 p-4 sm:p-5 shadow-xs space-y-3 no-print">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
              <h2 class="text-sm font-extrabold text-slate-900 tracking-tight">Batch Destination Tracer</h2>
              <p class="text-xs text-slate-500">Trace any seed lot across recipient barangays, bags issued, and covered rice area.</p>
            </div>
            <button type="button" onclick="clearQuickBatchTrace()" class="text-xs font-semibold text-slate-500 hover:text-slate-800 cursor-pointer">
              Clear
            </button>
          </div>

          <form onsubmit="event.preventDefault(); traceBatchToBarangays();" class="flex flex-col sm:flex-row gap-2">
            <div class="relative flex-1">
              <svg class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
              <input
                id="quick-lot-trace-input"
                type="text"
                list="known-seed-lots"
                placeholder="Select or type a lot number (e.g., LOT-2025-NSIC-RC222-01)..."
                class="w-full h-10 border border-slate-300 focus:border-emerald-700 focus:ring-2 focus:ring-emerald-700/15 focus:outline-none rounded-xl pl-10 pr-3.5 text-xs sm:text-sm font-mono text-slate-800 transition"
              />
            </div>
            <button type="submit" class="h-10 px-4 rounded-xl bg-[#065f46] hover:bg-[#044e3a] text-white text-xs font-bold transition cursor-pointer shrink-0">
              Trace Barangays
            </button>
          </form>

          <?php if (!empty($batches)): ?>
            <div class="flex flex-wrap items-center gap-1.5 pt-0.5">
              <span class="text-[11px] font-semibold text-slate-400 mr-1">Active Lots:</span>
              <?php foreach (array_slice($batches, 0, 5) as $lotChip): ?>
                <button
                  type="button"
                  onclick="quickTraceLotChip(<?= htmlspecialchars(json_encode((string)$lotChip['lot_number']), ENT_QUOTES) ?>)"
                  class="text-[11px] font-mono font-semibold px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-emerald-50 text-slate-700 hover:text-emerald-900 border border-slate-200/80 hover:border-emerald-300 transition cursor-pointer"
                >
                  <?= htmlspecialchars((string)$lotChip['lot_number']) ?>
                </button>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>

          <div id="quick-batch-trace-result" class="hidden pt-1"></div>
        </section>

        <!-- Viability, Retest & Cluster Variance Alerts Panel -->
        <section id="alerts-panel" class="bg-amber-50/90 border border-amber-300 rounded-2xl p-4 shadow-xs hidden no-print">
          <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
            <h2 class="text-sm font-bold text-amber-950 flex items-center gap-2">
              <svg class="w-4 h-4 text-amber-700 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
              <span>Ecosystem, Cluster Variance &amp; Viability Alerts</span>
            </h2>
            <button type="button" onclick="document.getElementById('alerts-panel').classList.add('hidden')" class="text-xs font-semibold text-amber-900 hover:underline cursor-pointer">
              Hide
            </button>
          </div>
          <ul id="alerts-list" class="text-xs text-amber-950 space-y-1.5 list-disc pl-5"></ul>
        </section>

        <!-- TAB 1: EXECUTIVE OVERVIEW -->
        <div id="panel-overview" class="tab-panel space-y-5">
          <section class="grid grid-cols-1 lg:grid-cols-12 gap-5">
            <div class="lg:col-span-7 bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs flex flex-col justify-between">
              <div>
                <div class="flex items-center justify-between gap-2 mb-4">
                  <div>
                    <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Disbursed vs. Remaining Stock Snapshot</h2>
                    <p id="overview-season-note" class="text-xs text-slate-500 mt-0.5">Filtered by: All Seasons</p>
                  </div>
                  <button type="button" onclick="switchTab('financials')" class="text-xs font-bold text-emerald-700 hover:text-emerald-900 hover:underline cursor-pointer">
                    Open Full Ledger &rarr;
                  </button>
                </div>
                <div class="h-72 pb-2">
                  <canvas id="overview-chart"></canvas>
                </div>
              </div>
              <div class="pt-3 mt-2 border-t border-slate-100 flex flex-wrap items-center justify-between gap-2 text-xs text-slate-500 tabular-nums">
                <span>Municipal Target Coverage: <strong class="text-slate-800"><?= number_format((float)$stats['total_rice_ha'], 2) ?> ha</strong> across <?= (int)$stats['brgy_count'] ?> barangays</span>
                <button type="button" onclick="printSectionReport('financials')" class="font-semibold text-slate-700 hover:text-emerald-800 cursor-pointer">
                  Print Valuation Summary &rarr;
                </button>
              </div>
            </div>

            <!-- Actionable Priority & Governance Watch -->
            <div class="lg:col-span-5 bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs flex flex-col justify-between space-y-4">
              <div class="space-y-3">
                <div class="flex items-center justify-between gap-2">
                  <div>
                    <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Actionable Priority Queue</h2>
                    <p class="text-xs text-slate-500 mt-0.5">Variances, retest lots, and field escalations needing oversight</p>
                  </div>
                  <button type="button" onclick="switchTab('status')" class="text-xs font-bold text-emerald-700 hover:underline cursor-pointer">
                    All Reports &rarr;
                  </button>
                </div>

                <div id="overview-priority-feed" class="space-y-2.5 max-h-64 overflow-y-auto pr-0.5 tabular-nums">
                  <div class="p-3 rounded-xl border border-slate-200 bg-slate-50 text-xs text-slate-500">
                    Loading priority items...
                  </div>
                </div>
              </div>

              <div class="grid grid-cols-2 gap-2.5 pt-2 border-t border-slate-100">
                <button type="button" onclick="switchTab('feedback')" class="px-3.5 py-2.5 rounded-xl border border-slate-200 hover:border-emerald-600 hover:bg-emerald-50/50 text-left transition cursor-pointer">
                  <div class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Field Reports</div>
                  <div id="overview-feedback-summary" class="text-xs font-extrabold text-slate-900 mt-0.5">0 Logged</div>
                </button>
                <button type="button" onclick="switchTab('gis')" class="px-3.5 py-2.5 rounded-xl border border-slate-200 hover:border-emerald-600 hover:bg-emerald-50/50 text-left transition cursor-pointer">
                  <div class="text-[10px] font-bold uppercase tracking-wider text-slate-400">GIS &amp; Ecosystems</div>
                  <div class="text-xs font-extrabold text-slate-900 mt-0.5"><?= (int)$stats['brgy_count'] ?> Barangays &rarr;</div>
                </button>
              </div>
            </div>
          </section>
        </div>

        <!-- TAB: GOVERNANCE & ESCALATIONS -->
        <div id="panel-governance" class="tab-panel hidden space-y-6">
          <!-- 1. Field Feedback Triage & Resolution -->
          <section class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
              <div>
                <h2 class="text-base font-extrabold text-slate-900">1. Field Feedback Triage &amp; Resolution</h2>
                <p class="text-xs text-slate-500">Assign technicians/inspectors, order formal field visits or retests, and close reports with mandatory resolution notes.</p>
              </div>
              <div class="flex flex-wrap gap-2 text-xs">
                <select id="gov-fb-status" onchange="renderGovernanceFeedback()" class="h-9 border border-slate-300 rounded-xl px-2.5 bg-white font-semibold">
                  <option value="ALL">All Statuses</option>
                  <option value="Open">Open</option>
                  <option value="Assigned">Assigned</option>
                  <option value="Inspection Requested">Inspection Requested</option>
                  <option value="Resolved / Closed">Resolved / Closed</option>
                </select>
                <select id="gov-fb-severity" onchange="renderGovernanceFeedback()" class="h-9 border border-slate-300 rounded-xl px-2.5 bg-white font-semibold">
                  <option value="ALL">All Urgencies</option>
                  <option value="Critical">Critical</option>
                  <option value="High">High</option>
                  <option value="Medium">Medium</option>
                  <option value="Low">Low</option>
                </select>
                <input id="gov-fb-brgy" type="text" oninput="renderGovernanceFeedback()" placeholder="Filter barangay..." class="h-9 border border-slate-300 rounded-xl px-3 w-40" />
              </div>
            </div>

            <div class="overflow-x-auto">
              <table class="w-full text-xs text-left border-collapse tabular-nums">
                <thead>
                  <tr class="bg-slate-50 border-y border-slate-200 text-[11px] font-bold uppercase text-slate-600">
                    <th class="py-2.5 px-3">Report &amp; Age</th>
                    <th class="py-2.5 px-3">Barangay / Lot</th>
                    <th class="py-2.5 px-3">Issue &amp; Urgency</th>
                    <th class="py-2.5 px-3">Assignee</th>
                    <th class="py-2.5 px-3">Governance Action</th>
                  </tr>
                </thead>
                <tbody id="gov-fb-tbody" class="divide-y divide-slate-100"></tbody>
              </table>
            </div>
          </section>

          <!-- 2. Batch Quarantine / Retest Approvals -->
          <section class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
              <div>
                <h2 class="text-base font-extrabold text-slate-900">2. Batch Quarantine / Retest Approvals &amp; Lock Control</h2>
                <p class="text-xs text-slate-500">BPI-NSQCS thresholds: Germination &ge; 85.0% and Moisture &le; 14.0%. Locked lots are blocked at database trigger level.</p>
              </div>
              <label class="inline-flex items-center gap-2 text-xs font-semibold text-slate-700 cursor-pointer">
                <input id="gov-batch-flagged-only" type="checkbox" checked onchange="renderGovernanceBatches()" class="rounded border-slate-300" />
                Flagged Lots Only
              </label>
            </div>

            <div class="overflow-x-auto">
              <table class="w-full text-xs text-left border-collapse tabular-nums">
                <thead>
                  <tr class="bg-slate-50 border-y border-slate-200 text-[11px] font-bold uppercase text-slate-600">
                    <th class="py-2.5 px-3">Lot &amp; Variety</th>
                    <th class="py-2.5 px-3">Lab Metrics vs. Threshold</th>
                    <th class="py-2.5 px-3">Retest Due</th>
                    <th class="py-2.5 px-3">Lock &amp; Status</th>
                    <th class="py-2.5 px-3">Approval Decision</th>
                  </tr>
                </thead>
                <tbody id="gov-batch-tbody" class="divide-y divide-slate-100"></tbody>
              </table>
            </div>
          </section>

          <!-- 3. Cluster Override & DA RFO 5 Allocation Review -->
          <section class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
              <div>
                <h2 class="text-base font-extrabold text-slate-900">3. Cluster Override &amp; DA RFO 5 Allocation Review</h2>
                <p class="text-xs text-slate-500">Audit allocation overrides, inspect |variance| &ge; 15% clusters, and clear DA RFO 5 sign-off before exporting reports.</p>
              </div>
              <div class="flex items-center gap-3">
                <label class="inline-flex items-center gap-2 text-xs font-semibold text-slate-700 cursor-pointer">
                  <input id="gov-cluster-highvar" type="checkbox" onchange="renderGovernanceClusters()" class="rounded border-slate-300" />
                  High Variance (&ge;15%) Only
                </label>
                <a id="da-export-link" href="export_financial_pdf.php" target="_blank" class="h-9 inline-flex items-center px-3.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold">
                  Export DA RFO 5 Report
                </a>
              </div>
            </div>

            <div id="da-signoff-warning" class="hidden rounded-xl bg-amber-50 border border-amber-300 px-4 py-2.5 text-xs font-semibold text-amber-900"></div>

            <div class="overflow-x-auto">
              <table class="w-full text-xs text-left border-collapse tabular-nums">
                <thead>
                  <tr class="bg-slate-50 border-y border-slate-200 text-[11px] font-bold uppercase text-slate-600">
                    <th class="py-2.5 px-3">Cluster &amp; Season</th>
                    <th class="py-2.5 px-3">Baseline vs. Current</th>
                    <th class="py-2.5 px-3">Variance &amp; Overrides</th>
                    <th class="py-2.5 px-3">Last Override / Reason</th>
                    <th class="py-2.5 px-3">DA RFO 5 Review</th>
                  </tr>
                </thead>
                <tbody id="gov-cluster-tbody" class="divide-y divide-slate-100"></tbody>
              </table>
            </div>
          </section>
        </div>

        <!-- TAB 2: FINANCIAL & STOCK LEDGER (ISOLATED PRINTABLE REPORT) -->
        <div id="panel-financials" class="tab-panel report-printable hidden space-y-5">
          <div class="report-official-header border-b-2 border-slate-900 pb-3 mb-4">
            <div class="flex items-start justify-between gap-4">
              <div>
                <div class="text-[11px] font-bold uppercase tracking-widest text-emerald-900">
                  Republic of the Philippines &bull; Province of Camarines Norte &bull; Municipality of Labo
                </div>
                <h2 class="text-lg font-extrabold text-slate-900 mt-0.5">
                  Office of the Municipal Agriculturist &mdash; Seed Subsidy &amp; Stock Valuation Report
                </h2>
                <p id="print-fin-meta" class="text-xs text-slate-600 mt-1">
                  Season Scope: All Seasons &bull; Prepared by: <?= htmlspecialchars($currentName) ?> (<?= htmlspecialchars($currentTitle) ?>)
                </p>
              </div>
              <div id="print-fin-date" class="text-xs text-slate-600 text-right tabular-nums"></div>
            </div>
          </div>

          <section class="grid grid-cols-1 sm:grid-cols-3 gap-4 tabular-nums">
            <div class="bg-white rounded-2xl border border-slate-200/90 p-4 shadow-xs print-card">
              <div class="flex items-center justify-between gap-2">
                <span class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Total Disbursed Subsidy Value</span>
                <span id="fin-disbursed-share" class="text-[11px] font-bold text-emerald-700">0.0%</span>
              </div>
              <div id="fin-summary-disbursed" class="text-xl font-extrabold text-emerald-700 mt-1">&#8369;0.00</div>
              <div id="fin-summary-disbursed-bags" class="text-xs text-slate-500 mt-0.5">0 bags issued</div>
              <div class="w-full h-1.5 bg-slate-100 rounded-full overflow-hidden mt-2.5">
                <div id="fin-disbursed-bar" class="h-full bg-emerald-600 rounded-full transition-all duration-300" style="width: 0%"></div>
              </div>
            </div>

            <div class="bg-white rounded-2xl border border-slate-200/90 p-4 shadow-xs print-card">
              <div class="flex items-center justify-between gap-2">
                <span class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Remaining Warehouse Stock Value</span>
                <span id="fin-stock-share" class="text-[11px] font-bold text-blue-700">0.0%</span>
              </div>
              <div id="fin-summary-stock" class="text-xl font-extrabold text-blue-700 mt-1">&#8369;0.00</div>
              <div id="fin-summary-stock-bags" class="text-xs text-slate-500 mt-0.5">0 bags on hand</div>
              <div class="w-full h-1.5 bg-slate-100 rounded-full overflow-hidden mt-2.5">
                <div id="fin-stock-bar" class="h-full bg-blue-600 rounded-full transition-all duration-300" style="width: 0%"></div>
              </div>
            </div>

            <div class="bg-white rounded-2xl border border-slate-200/90 p-4 shadow-xs print-card">
              <div class="flex items-center justify-between gap-2">
                <span class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Combined Seed Program Valuation</span>
                <span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded-full bg-slate-100 text-slate-600">Gross</span>
              </div>
              <div id="fin-summary-total" class="text-xl font-extrabold text-slate-900 mt-1">&#8369;0.00</div>
              <div id="fin-summary-total-bags" class="text-xs text-slate-500 mt-0.5">Disbursed + Warehouse On Hand</div>
              <div class="w-full h-1.5 bg-slate-100 rounded-full overflow-hidden mt-2.5 flex">
                <div id="fin-combo-disb-seg" class="h-full bg-emerald-600 transition-all duration-300" style="width: 0%"></div>
                <div id="fin-combo-stock-seg" class="h-full bg-blue-600 transition-all duration-300" style="width: 0%"></div>
              </div>
            </div>
          </section>

          <section class="grid grid-cols-1 xl:grid-cols-12 gap-5">
            <div class="xl:col-span-7 bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs flex flex-col justify-between print-card">
              <div>
                <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
                  <div>
                    <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Financial Valuation: Disbursed vs. Remaining Stock (&#8369;)</h2>
                    <p id="fin-season-note" class="text-xs text-slate-500 mt-0.5">Season scope: All Seasons</p>
                  </div>
                  <div class="flex flex-wrap items-center gap-2 no-print">
                    <button type="button" onclick="exportFinancialCsv()" class="h-9 px-3 rounded-xl border border-slate-300 hover:bg-slate-50 text-xs font-semibold text-slate-700 transition cursor-pointer">
                      Export CSV
                    </button>
                    <button type="button" onclick="exportFinancialPdf()" class="h-9 px-3.5 rounded-xl bg-[#065f46] hover:bg-[#044e3a] text-white text-xs font-bold transition cursor-pointer">
                      Export PDF
                    </button>
                    <button type="button" onclick="printSectionReport('financials')" class="h-9 px-3.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold transition cursor-pointer">
                      Print Report
                    </button>
                  </div>
                </div>
                <div class="h-72 pb-2">
                  <canvas id="fin-chart"></canvas>
                </div>
              </div>
              <div class="pt-3 mt-2 border-t border-slate-100 flex flex-wrap items-center justify-between gap-2 text-xs text-slate-500 tabular-nums">
                <span>Hybrid vs. Inbred seed class valuation across active warehouse lots</span>
                <span id="fin-at-risk-note" class="font-semibold text-amber-800">At-risk stock: &#8369;0.00</span>
              </div>
            </div>

            <div class="xl:col-span-5 bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs flex flex-col justify-between space-y-4 print-card">
              <div class="space-y-3">
                <div>
                  <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Pricing &amp; Compliance Benchmarks</h2>
                  <p class="text-xs text-slate-500 mt-0.5">Standard valuation and BPI-NSQCS rules enforced across OMAg Labo</p>
                </div>

                <div class="space-y-2.5 text-xs tabular-nums">
                  <div class="p-3 rounded-xl bg-emerald-50/80 border border-emerald-200/80 flex items-center justify-between gap-2">
                    <div>
                      <div class="font-bold text-emerald-950">Hybrid Palay Seeds (15 kg / bag)</div>
                      <div id="fin-hybrid-split" class="text-[11px] text-emerald-800 mt-0.5">Disbursed: &#8369;0.00 &bull; Stock: &#8369;0.00</div>
                    </div>
                    <span class="font-extrabold text-emerald-900 shrink-0">&#8369;5,000/bag</span>
                  </div>

                  <div class="p-3 rounded-xl bg-sky-50/80 border border-sky-200/80 flex items-center justify-between gap-2">
                    <div>
                      <div class="font-bold text-sky-950">Inbred Certified/Registered (20 kg / bag)</div>
                      <div id="fin-inbred-split" class="text-[11px] text-sky-800 mt-0.5">Disbursed: &#8369;0.00 &bull; Stock: &#8369;0.00</div>
                    </div>
                    <span class="font-extrabold text-sky-900 shrink-0">&#8369;1,280/bag</span>
                  </div>

                  <div class="p-3 rounded-xl bg-slate-50 border border-slate-200">
                    <div class="font-bold text-slate-900">BPI-NSQCS Quality Thresholds</div>
                    <div class="text-slate-600 mt-0.5">Germination <strong>&ge; 85%</strong> and Moisture <strong>&le; 14.0%</strong>. Failing lots are auto-quarantined.</div>
                  </div>
                </div>
              </div>

              <div class="pt-3 border-t border-slate-100 flex items-center justify-between text-xs text-slate-500 tabular-nums">
                <span>RSBSA Registry Baseline</span>
                <strong class="text-slate-800">3,063 Farmers</strong>
              </div>
            </div>
          </section>

          <section class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs space-y-3.5 print-card">
            <div class="flex flex-wrap items-center justify-between gap-3">
              <div>
                <h3 class="text-base font-extrabold text-slate-900 tracking-tight">Itemized Seed Lot Subsidy &amp; Stock Ledger</h3>
                <p class="text-xs text-slate-500 mt-0.5">Per-lot breakdown of disbursed subsidy value and remaining warehouse inventory value</p>
              </div>
              <div class="flex flex-wrap items-center gap-2 no-print">
                <div class="inline-flex rounded-xl bg-slate-100 p-1 text-[11px] font-bold">
                  <button type="button" data-fin-filter="all" onclick="setFinancialClassFilter('all')" class="fin-filter-btn px-2.5 py-1 rounded-lg bg-white text-slate-900 shadow-2xs cursor-pointer">All</button>
                  <button type="button" data-fin-filter="hybrid" onclick="setFinancialClassFilter('hybrid')" class="fin-filter-btn px-2.5 py-1 rounded-lg text-slate-600 hover:text-slate-900 cursor-pointer">Hybrid</button>
                  <button type="button" data-fin-filter="inbred" onclick="setFinancialClassFilter('inbred')" class="fin-filter-btn px-2.5 py-1 rounded-lg text-slate-600 hover:text-slate-900 cursor-pointer">Inbred</button>
                  <button type="button" data-fin-filter="risk" onclick="setFinancialClassFilter('risk')" class="fin-filter-btn px-2.5 py-1 rounded-lg text-slate-600 hover:text-slate-900 cursor-pointer">Retest / Quarantine</button>
                </div>
                <input id="fin-lot-search" type="text" oninput="renderFinancialLedgerTable()" placeholder="Filter lot # or variety..." class="h-9 border border-slate-300 rounded-xl px-3 text-xs w-48" />
              </div>
            </div>

            <div class="overflow-x-auto">
              <table class="w-full text-xs text-left border-collapse tabular-nums">
                <thead>
                  <tr class="bg-slate-50 border-y border-slate-200 text-[11px] font-bold uppercase tracking-wider text-slate-600">
                    <th class="py-2.5 px-3">Lot #</th>
                    <th class="py-2.5 px-3">Variety &amp; Class</th>
                    <th class="py-2.5 px-3 text-right">Unit Cost</th>
                    <th class="py-2.5 px-3 text-right">Bags Issued</th>
                    <th class="py-2.5 px-3 text-right">Disbursed (&#8369;)</th>
                    <th class="py-2.5 px-3 text-right">Bags Left</th>
                    <th class="py-2.5 px-3 text-right">Stock Value (&#8369;)</th>
                    <th class="py-2.5 px-3">Viability</th>
                  </tr>
                </thead>
                <tbody id="fin-ledger-tbody" class="divide-y divide-slate-100"></tbody>
                <tfoot id="fin-ledger-tfoot" class="bg-slate-50 border-t-2 border-slate-300 font-extrabold text-slate-900"></tfoot>
              </table>
            </div>

            <div class="report-official-header pt-8 mt-6 border-t border-slate-200 grid grid-cols-2 gap-8 text-xs text-slate-700">
              <div>
                <div class="font-semibold text-slate-500 uppercase text-[10px] tracking-wider">Prepared &amp; Verified By</div>
                <div class="mt-8 border-t border-slate-400 pt-1 font-bold text-slate-900"><?= htmlspecialchars($currentName) ?></div>
                <div><?= htmlspecialchars($currentTitle) ?>, OMAg Labo</div>
              </div>
              <div>
                <div class="font-semibold text-slate-500 uppercase text-[10px] tracking-wider">Noted By</div>
                <div class="mt-8 border-t border-slate-400 pt-1 font-bold text-slate-900">Municipal Accounting / Budget Office</div>
                <div>LGU Labo, Camarines Norte</div>
              </div>
            </div>
          </section>
        </div>

        <!-- TAB 3: DA RFO 5 CLUSTERS & VARIANCES -->
        <div id="panel-clusters" class="tab-panel report-printable hidden space-y-5">
          <div class="report-official-header border-b-2 border-slate-900 pb-3 mb-4">
            <div class="text-[11px] font-bold uppercase tracking-widest text-emerald-900">
              Republic of the Philippines &bull; Province of Camarines Norte &bull; Municipality of Labo
            </div>
            <h2 class="text-lg font-extrabold text-slate-900 mt-0.5">
              OMAg Labo &mdash; DA RFO 5 Endorsed Cluster Accomplishment &amp; Variance Report
            </h2>
            <p class="text-xs text-slate-600 mt-1">Endorsement Ref: April 3, 2025 &bull; Prepared by: <?= htmlspecialchars($currentName) ?></p>
          </div>

          <!-- Cluster Accomplishment Summary Strip -->
          <section class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 tabular-nums">
            <div class="bg-white rounded-2xl border border-slate-200/90 p-4 shadow-xs print-card">
              <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Endorsed Farmer Target</div>
              <div id="cls-sum-target-farmers" class="text-xl font-extrabold text-slate-900 mt-1">1,212</div>
              <div id="cls-sum-actual-farmers" class="text-xs text-slate-500 mt-0.5">0 served (0.0%)</div>
              <div class="w-full h-1.5 bg-slate-100 rounded-full overflow-hidden mt-2.5">
                <div id="cls-farmer-bar" class="h-full bg-emerald-600 rounded-full transition-all duration-300" style="width: 0%"></div>
              </div>
            </div>

            <div class="bg-white rounded-2xl border border-slate-200/90 p-4 shadow-xs print-card">
              <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Endorsed Area Target</div>
              <div id="cls-sum-target-area" class="text-xl font-extrabold text-slate-900 mt-1">1,398.8524 <span class="text-xs font-semibold text-slate-500">ha</span></div>
              <div id="cls-sum-actual-area" class="text-xs text-slate-500 mt-0.5">0.00 ha covered (0.0%)</div>
              <div class="w-full h-1.5 bg-slate-100 rounded-full overflow-hidden mt-2.5">
                <div id="cls-area-bar" class="h-full bg-blue-600 rounded-full transition-all duration-300" style="width: 0%"></div>
              </div>
            </div>

            <div class="bg-white rounded-2xl border border-slate-200/90 p-4 shadow-xs print-card">
              <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Remaining Accomplishment Gap</div>
              <div id="cls-sum-gap-farmers" class="text-xl font-extrabold text-amber-700 mt-1">1,212 <span class="text-xs font-semibold text-slate-500">farmers</span></div>
              <div id="cls-sum-gap-area" class="text-xs text-slate-500 mt-0.5">1,398.85 ha unserved</div>
            </div>

            <div class="bg-white rounded-2xl border border-slate-200/90 p-4 shadow-xs print-card">
              <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Variance &amp; Override Watch</div>
              <div id="cls-sum-variances" class="text-xl font-extrabold text-amber-700 mt-1">0 <span class="text-xs font-semibold text-slate-500">clusters</span></div>
              <div id="cls-sum-overrides" class="text-xs text-slate-500 mt-0.5">0 total overrides logged</div>
            </div>
          </section>

          <section class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs space-y-4 print-card">
            <div class="flex flex-wrap items-center justify-between gap-3">
              <div>
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">DA RFO 5 Endorsed Cluster Accomplishment &amp; Variance Report</h2>
                <p class="text-xs text-slate-500 mt-0.5 tabular-nums">
                  Endorsed April 3, 2025 to Rodel P. Tornilla &bull; 7 Clusters &bull; 13 Associations &bull; 1,212 Farmers &bull; 1,398.8524 ha
                </p>
              </div>
              <div class="flex flex-wrap items-center gap-2 no-print">
                <div class="inline-flex rounded-xl bg-slate-100 p-1 text-[11px] font-bold">
                  <button type="button" data-cls-pill="all" onclick="setClusterStatusPill('all')" class="cls-pill-btn px-2.5 py-1 rounded-lg bg-white text-slate-900 shadow-2xs cursor-pointer">All</button>
                  <button type="button" data-cls-pill="variance" onclick="setClusterStatusPill('variance')" class="cls-pill-btn px-2.5 py-1 rounded-lg text-slate-600 hover:text-slate-900 cursor-pointer">Variance</button>
                  <button type="button" data-cls-pill="ontrack" onclick="setClusterStatusPill('ontrack')" class="cls-pill-btn px-2.5 py-1 rounded-lg text-slate-600 hover:text-slate-900 cursor-pointer">On Track</button>
                </div>
                <label class="inline-flex items-center gap-1.5 text-xs font-semibold text-slate-700 bg-amber-50 border border-amber-200 px-3 py-1.5 rounded-xl cursor-pointer">
                  <input id="variance-only-toggle" type="checkbox" onchange="syncClusterVarianceCheckbox()" class="rounded text-amber-600" />
                  <span>Variance Only</span>
                </label>
                <input id="cluster-filter" type="text" oninput="renderClusterTable()" placeholder="Filter cluster or status..." class="h-9 border border-slate-300 rounded-xl px-3 text-xs w-44" />
                <button type="button" onclick="exportClusterCsv()" class="h-9 px-3 rounded-xl border border-slate-300 hover:bg-slate-50 text-xs font-semibold text-slate-700 transition cursor-pointer">
                  Export CSV
                </button>
                <button type="button" onclick="printSectionReport('clusters')" class="h-9 px-3.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold transition cursor-pointer">
                  Print Report
                </button>
              </div>
            </div>

            <div class="overflow-x-auto">
              <table class="w-full text-sm text-left border-collapse tabular-nums">
                <thead>
                  <tr class="bg-slate-50 border-y border-slate-200 text-[11px] font-bold uppercase tracking-wider text-slate-600">
                    <th class="py-2.5 px-3">Cluster &amp; Endorsement</th>
                    <th class="py-2.5 px-3 text-right">Target Farmers</th>
                    <th class="py-2.5 px-3 text-right">Target Area (ha)</th>
                    <th class="py-2.5 px-3">Farmers Served &amp; Progress</th>
                    <th class="py-2.5 px-3">Area Covered &amp; Progress</th>
                    <th class="py-2.5 px-3 text-center">Overrides</th>
                    <th class="py-2.5 px-3">Variance Status</th>
                  </tr>
                </thead>
                <tbody id="cluster-tbody" class="divide-y divide-slate-100 text-xs sm:text-sm"></tbody>
                <tfoot id="cluster-tfoot" class="bg-slate-50 border-t-2 border-slate-300 font-extrabold text-slate-900 text-xs"></tfoot>
              </table>
            </div>

            <div class="report-official-header pt-8 mt-6 border-t border-slate-200 grid grid-cols-2 gap-8 text-xs text-slate-700">
              <div>
                <div class="font-semibold text-slate-500 uppercase text-[10px] tracking-wider">Prepared &amp; Submitted By</div>
                <div class="mt-8 border-t border-slate-400 pt-1 font-bold text-slate-900"><?= htmlspecialchars($currentName) ?></div>
                <div><?= htmlspecialchars($currentTitle) ?>, OMAg Labo</div>
              </div>
              <div>
                <div class="font-semibold text-slate-500 uppercase text-[10px] tracking-wider">Endorsement Reference</div>
                <div class="mt-8 border-t border-slate-400 pt-1 font-bold text-slate-900">DA RFO 5 Cluster Submission</div>
                <div>Ref: April 3, 2025 &bull; Labo, Camarines Norte</div>
              </div>
            </div>
          </section>
        </div>

        <!-- TAB 4: BATCH QUARANTINE & RELEASE AUDIT LOG -->
        <div id="panel-audit" class="tab-panel report-printable hidden space-y-5">
          <div class="report-official-header border-b-2 border-slate-900 pb-3 mb-4">
            <div class="text-[11px] font-bold uppercase tracking-widest text-emerald-900">
              Republic of the Philippines &bull; Province of Camarines Norte &bull; Municipality of Labo
            </div>
            <h2 class="text-lg font-extrabold text-slate-900 mt-0.5">
              OMAg Labo &mdash; Batch Quarantine &amp; Viability Audit Log
            </h2>
            <p class="text-xs text-slate-600 mt-1">Prepared by: <?= htmlspecialchars($currentName) ?></p>
          </div>

          <section class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs print-card">
            <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
              <div>
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Batch Quarantine &amp; Release Audit Log</h2>
                <p class="text-xs text-slate-500 mt-0.5">Accountability trail of seed viability evaluations, quarantine actions, and BPI-NSQCS readings</p>
              </div>
              <div class="flex flex-wrap items-center gap-2 no-print">
                <input id="audit-filter" type="text" oninput="renderAuditTable()" placeholder="Filter lot #, inspector, or status..." class="h-9 border border-slate-300 rounded-xl px-3 text-xs w-52" />
                <button type="button" onclick="exportAuditCsv()" class="h-9 px-3 rounded-xl border border-slate-300 hover:bg-slate-50 text-xs font-semibold text-slate-700 transition cursor-pointer">
                  Export CSV
                </button>
                <button type="button" onclick="printSectionReport('audit')" class="h-9 px-3.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold transition cursor-pointer">
                  Print Audit Log
                </button>
              </div>
            </div>

            <div class="overflow-x-auto">
              <table class="w-full text-sm text-left border-collapse tabular-nums">
                <thead>
                  <tr class="bg-slate-50 border-y border-slate-200 text-[11px] font-bold uppercase tracking-wider text-slate-600">
                    <th class="py-2.5 px-3">Date</th>
                    <th class="py-2.5 px-3">Lot # / Variety</th>
                    <th class="py-2.5 px-3">Germ %</th>
                    <th class="py-2.5 px-3">Moist %</th>
                    <th class="py-2.5 px-3">Action / Decision</th>
                    <th class="py-2.5 px-3">Actor / Role</th>
                    <th class="py-2.5 px-3">Current Lot State</th>
                  </tr>
                </thead>
                <tbody id="audit-tbody" class="divide-y divide-slate-100 text-xs sm:text-sm"></tbody>
              </table>
            </div>
          </section>
        </div>

        <!-- TAB 5: BARANGAY FIELD FEEDBACK OVERSIGHT -->
        <div id="panel-feedback" class="tab-panel report-printable hidden space-y-5">
          <div class="report-official-header border-b-2 border-slate-900 pb-3 mb-4">
            <div class="text-[11px] font-bold uppercase tracking-widest text-emerald-900">
              Republic of the Philippines &bull; Province of Camarines Norte &bull; Municipality of Labo
            </div>
            <h2 class="text-lg font-extrabold text-slate-900 mt-0.5">
              OMAg Labo &mdash; Barangay Germination &amp; Field Feedback Summary
            </h2>
            <p class="text-xs text-slate-600 mt-1">Prepared by: <?= htmlspecialchars($currentName) ?></p>
          </div>

          <section class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs space-y-4 print-card">
            <div class="flex flex-wrap items-center justify-between gap-3">
              <div>
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Barangay Germination &amp; Field Feedback Escalations</h2>
                <p class="text-xs text-slate-500 mt-0.5">Municipal visibility into emergence complaints, affected bags/hectares, and inspector retest actions</p>
              </div>
              <div class="flex flex-wrap items-center gap-2 no-print">
                <a href="barangay_feedback.php" target="_blank" rel="noopener noreferrer" class="h-9 inline-flex items-center px-3 rounded-xl border border-emerald-700/30 bg-emerald-50 hover:bg-emerald-100 text-xs font-bold text-emerald-900 transition">
                  Public Feedback Form &nearr;
                </a>
                <button type="button" onclick="loadStatusReport(true)" class="h-9 px-3 rounded-xl border border-slate-300 hover:bg-slate-50 text-xs font-semibold text-slate-700 transition cursor-pointer">
                  Sync Reports
                </button>
              </div>
            </div>

            <div class="overflow-x-auto">
              <table class="w-full text-xs text-left border-collapse tabular-nums">
                <thead>
                  <tr class="bg-slate-50 border-y border-slate-200 text-[11px] font-bold uppercase tracking-wider text-slate-600">
                    <th class="py-2.5 px-3">Report Code</th>
                    <th class="py-2.5 px-3">Barangay</th>
                    <th class="py-2.5 px-3">Issue / Observation</th>
                    <th class="py-2.5 px-3">Date</th>
                    <th class="py-2.5 px-3">Status</th>
                  </tr>
                </thead>
                <tbody id="admin-feedback-tbody" class="divide-y divide-slate-100">
                  <tr><td colspan="5" class="py-5 text-center text-slate-400">Syncing field feedback reports...</td></tr>
                </tbody>
              </table>
            </div>
          </section>
        </div>

        <!-- TAB 6: CONSOLIDATED STATUS REPORTS -->
        <div id="panel-status" class="tab-panel report-printable hidden space-y-5">
          <div class="report-official-header border-b-2 border-slate-900 pb-3 mb-4">
            <div class="text-[11px] font-bold uppercase tracking-widest text-emerald-900">
              Republic of the Philippines &bull; Province of Camarines Norte &bull; Municipality of Labo
            </div>
            <h2 class="text-lg font-extrabold text-slate-900 mt-0.5">
              OMAg Labo &mdash; Consolidated Program, Lot &amp; Field Status Report
            </h2>
            <p class="text-xs text-slate-600 mt-1">Prepared by: <?= htmlspecialchars($currentName) ?></p>
          </div>

          <section class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs space-y-4 print-card">
            <div class="flex flex-wrap items-center justify-between gap-3">
              <div>
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Consolidated Status Report</h2>
                <p class="text-xs text-slate-500 mt-0.5">Live status across DA RFO 5 clusters, seed batch viability, and barangay field reports</p>
              </div>
              <div class="flex flex-wrap items-center gap-2 no-print">
                <select id="status-report-filter" onchange="renderStatusReportView()" class="h-9 border border-slate-300 rounded-xl px-3 text-xs font-semibold text-slate-700 bg-white">
                  <option value="all">All Status Items</option>
                  <option value="variance">Cluster Variances Only</option>
                  <option value="quarantine">Quarantine / Retest Lots</option>
                  <option value="field">Field Feedback Reports</option>
                </select>
                <button type="button" onclick="loadStatusReport(true)" class="h-9 px-3 rounded-xl border border-slate-300 hover:bg-slate-50 text-xs font-semibold text-slate-700 transition cursor-pointer">
                  Refresh Status
                </button>
                <button type="button" onclick="printSectionReport('status')" class="h-9 px-3.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold transition cursor-pointer">
                  Print Status Report
                </button>
              </div>
            </div>

            <div id="status-report-summary" class="grid grid-cols-1 sm:grid-cols-3 gap-3 tabular-nums"></div>

            <div class="overflow-x-auto">
              <table class="w-full text-xs text-left border-collapse tabular-nums">
                <thead>
                  <tr class="bg-slate-50 border-y border-slate-200 text-[11px] font-bold uppercase tracking-wider text-slate-600">
                    <th class="py-2.5 px-3">Category</th>
                    <th class="py-2.5 px-3">Reference / Item</th>
                    <th class="py-2.5 px-3">Details / Metrics</th>
                    <th class="py-2.5 px-3">Status</th>
                  </tr>
                </thead>
                <tbody id="status-report-tbody" class="divide-y divide-slate-100"></tbody>
              </table>
            </div>
          </section>
        </div>

        <!-- TAB 7: GIS & ECOSYSTEMS -->
        <div id="panel-gis" class="tab-panel hidden space-y-5">
          <section class="grid grid-cols-1 lg:grid-cols-12 gap-5">
            <div class="lg:col-span-8 bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs">
              <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                <div>
                  <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Labo Municipal GIS &amp; Seed Hub Map</h2>
                  <p class="text-xs text-slate-500 mt-0.5 tabular-nums">Center coordinates: 14.1560&deg; N, 122.8310&deg; E &bull; All <?= (int)$stats['brgy_count'] ?> Barangays &bull; Labo, Camarines Norte</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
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
              <div id="labo-map" class="h-80 rounded-xl border border-slate-200 z-0"></div>
            </div>

            <div class="lg:col-span-4 bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs flex flex-col justify-between space-y-3">
              <div class="space-y-3">
                <div class="flex items-center justify-between">
                  <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Ecosystem Variety Match</h2>
                  <button type="button" onclick="resetRecommender()" class="text-xs font-bold text-emerald-700 hover:underline cursor-pointer">
                    Reset
                  </button>
                </div>

                <div>
                  <label for="brgy-select" class="block text-xs font-semibold text-slate-600 mb-1">Barangay (<?= (int)$stats['brgy_count'] ?> Barangays)</label>
                  <select id="brgy-select" onchange="loadRecommendations(true)" class="w-full h-10 border border-slate-300 rounded-xl px-3 text-xs sm:text-sm bg-white">
                    <option value="">-- Select Barangay --</option>
                    <?php foreach ($barangays as $brgy): ?>
                      <option
                        value="<?= (int)$brgy['id'] ?>"
                        data-eco="<?= htmlspecialchars((string)($brgy['dominant_ecosystem'] ?? '')) ?>"
                        data-ha="<?= htmlspecialchars((string)($brgy['total_rice_ha'] ?? '0')) ?>"
                        data-lat="<?= htmlspecialchars((string)($brgy['center_lat'] ?? '')) ?>"
                        data-lng="<?= htmlspecialchars((string)($brgy['center_lng'] ?? '')) ?>"
                      >
                        <?= htmlspecialchars($brgy['barangay_name']) ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </div>

                <div>
                  <label for="eco-select" class="block text-xs font-semibold text-slate-600 mb-1">Rice Ecosystem</label>
                  <select id="eco-select" onchange="loadRecommendations(false)" class="w-full h-10 border border-slate-300 rounded-xl px-3 text-xs sm:text-sm bg-white">
                    <option value="Irrigated">Irrigated (1,662.34 ha)</option>
                    <option value="Rainfed-Lowland">Rainfed-Lowland (325.51 ha)</option>
                    <option value="Rainfed-Upland">Rainfed-Upland (872.34 ha)</option>
                  </select>
                </div>

                <div id="eco-brgy-info" class="text-xs text-slate-700 bg-slate-50 p-3 rounded-xl border border-slate-200 hidden"></div>
                <div id="eco-results" class="space-y-2 max-h-48 overflow-y-auto pr-1"></div>
              </div>
            </div>
          </section>
        </div>

        <!-- TAB 8: BATCH & RSBSA TRACE -->
        <div id="panel-trace" class="tab-panel hidden space-y-5">
          <section id="area-batch-investigation-panel" class="bg-white rounded-2xl border border-slate-200/90 p-5 sm:p-6 shadow-xs space-y-5">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 pb-4">
              <div>
                <div class="text-[11px] font-bold uppercase tracking-[0.14em] text-emerald-700">Oversight &amp; Traceback</div>
                <h2 class="text-lg font-extrabold text-slate-900 tracking-tight">Area Seed Monitoring &amp; Batch Investigation</h2>
                <p class="text-xs text-slate-500 mt-0.5">
                  Inspect distributed varieties and lots per barangay, or trace a seed lot across affected barangays and non-germination feedback reports.
                </p>
              </div>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
              <div class="rounded-2xl border border-slate-200/90 bg-slate-50/70 p-4 space-y-3">
                <label for="trace-barangay-select" class="block text-xs font-bold uppercase tracking-wider text-slate-700">
                  1. Monitor Seeds by Barangay Area
                </label>
                <div class="flex flex-col sm:flex-row gap-2">
                  <select
                    id="trace-barangay-select"
                    class="flex-1 h-10 rounded-xl border border-slate-300 bg-white px-3.5 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-emerald-700/30"
                  >
                    <option value="">-- Select Barangay (<?= (int)$stats['brgy_count'] ?> in Labo) --</option>
                    <?php foreach ($barangays as $brgy): ?>
                      <option value="<?= (int)$brgy['id'] ?>"><?= htmlspecialchars($brgy['barangay_name']) ?></option>
                    <?php endforeach; ?>
                  </select>
                  <button
                    type="button"
                    onclick="runAreaSeedTrace()"
                    class="h-10 px-4 rounded-xl bg-[#065f46] hover:bg-[#044e3a] text-white text-xs font-bold transition cursor-pointer shrink-0"
                  >
                    Inspect Area
                  </button>
                </div>
              </div>

              <div class="rounded-2xl border border-slate-200/90 bg-slate-50/70 p-4 space-y-3">
                <label for="trace-lot-input" class="block text-xs font-bold uppercase tracking-wider text-slate-700">
                  2. Trace Non-Germination by Seed Lot
                </label>
                <div class="flex flex-col sm:flex-row gap-2">
                  <input
                    id="trace-lot-input"
                    type="text"
                    list="known-seed-lots"
                    placeholder="Select or type a lot number (e.g., LOT-2025-NK5017-02)..."
                    class="flex-1 h-10 rounded-xl border border-slate-300 bg-white px-3.5 text-sm font-mono text-slate-800 focus:outline-none focus:ring-2 focus:ring-emerald-700/30"
                  />
                  <datalist id="known-seed-lots">
                    <?php foreach ($batches as $lotRow): ?>
                      <option value="<?= htmlspecialchars($lotRow['lot_number']) ?>"></option>
                    <?php endforeach; ?>
                  </datalist>
                  <button
                    type="button"
                    onclick="runBatchInvestigationTrace()"
                    class="h-10 px-4 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold transition cursor-pointer shrink-0"
                  >
                    Trace Batch
                  </button>
                </div>
              </div>
            </div>

            <div id="area-batch-trace-output" class="space-y-4">
              <div class="rounded-2xl border border-dashed border-slate-300 p-5 text-xs text-slate-500 text-center">
                Select a barangay to see which seed varieties and lots were distributed there, or enter a seed lot number to trace affected barangays and feedback reports.
              </div>
            </div>
          </section>

          <section class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div>
                <h2 class="text-base font-extrabold text-slate-900 tracking-tight">End-to-End Seed Traceability Lookup</h2>
                <p class="text-xs text-slate-500 mt-0.5">Query by Lot Number, QR Token, Trace Code, RSBSA Number, or Farmer Surname</p>
              </div>
              <button type="button" onclick="clearTrace()" class="text-xs font-semibold text-slate-600 hover:text-slate-900 cursor-pointer">
                Clear
              </button>
            </div>

            <form onsubmit="event.preventDefault(); runTrace();" class="flex gap-2">
              <input id="trace-input" type="text" placeholder="Enter lot #, QR token, trace code, RSBSA ID, or surname..." class="flex-1 h-10 border border-slate-300 rounded-xl px-3.5 text-sm" />
              <button type="submit" class="px-4 h-10 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold transition cursor-pointer">
                Search Trace
              </button>
            </form>

            <div id="trace-results" class="space-y-2 max-h-72 overflow-y-auto pt-1">
              <p class="text-xs text-slate-400 italic">Enter a search query above to inspect seed distribution and lot lineage.</p>
            </div>
          </section>
        </div>

        <!-- TAB 9: MASTER DATA & CATALOG -->
        <div id="panel-master-data" class="tab-panel hidden space-y-5">
          <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
            <iframe
              id="master-data-frame"
              data-src="admin_master_data.php?embed=1"
              title="OMAg Labo Master Data &amp; Catalog Management"
              class="w-full min-h-[82vh] border-0 block"
              loading="lazy"
            ></iframe>
          </div>
        </div>

        <!-- TAB 10: ACCOUNT SECURITY -->
        <div id="panel-security" class="tab-panel hidden space-y-5">
          <section id="change-password-section" class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs max-w-md space-y-4">
            <div>
              <h2 class="text-base font-extrabold text-slate-900 tracking-tight">Change Admin Password</h2>
              <p class="text-xs text-slate-500 mt-0.5">Update credentials for <strong><?= htmlspecialchars($currentName) ?></strong></p>
            </div>

            <?php if ($pwMessage !== ''): ?>
              <div class="bg-emerald-50 text-emerald-800 text-xs font-semibold p-3 rounded-xl border border-emerald-200" role="alert">
                <?= htmlspecialchars($pwMessage) ?>
              </div>
            <?php endif; ?>

            <?php if ($pwError !== ''): ?>
              <div class="bg-red-50 text-red-700 text-xs font-semibold p-3 rounded-xl border border-red-200" role="alert">
                <?= htmlspecialchars($pwError) ?>
              </div>
            <?php endif; ?>

            <form method="POST" action="admin_dashboard.php" class="space-y-3 text-sm" onsubmit="return validatePasswordForm()">
              <input type="hidden" name="change_password" value="1" />
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>" />

              <div>
                <label for="current_password" class="block text-xs font-semibold text-slate-700 mb-1">Current Password</label>
                <input id="current_password" type="password" name="current_password" required autocomplete="current-password" class="w-full h-10 border border-slate-300 rounded-xl px-3" />
              </div>

              <div>
                <label for="new_password" class="block text-xs font-semibold text-slate-700 mb-1">New Password (min. 8 chars)</label>
                <input id="new_password" type="password" name="new_password" minlength="8" required autocomplete="new-password" oninput="updatePasswordStrength()" class="w-full h-10 border border-slate-300 rounded-xl px-3" />
                <div class="mt-1.5 flex items-center justify-between text-[11px] text-slate-500">
                  <span>Password strength:</span>
                  <span id="pw-strength-label" class="font-bold text-slate-600">Enter at least 8 chars</span>
                </div>
              </div>

              <div>
                <label for="confirm_password" class="block text-xs font-semibold text-slate-700 mb-1">Confirm New Password</label>
                <input id="confirm_password" type="password" name="confirm_password" minlength="8" required autocomplete="new-password" class="w-full h-10 border border-slate-300 rounded-xl px-3" />
              </div>

              <button type="submit" class="w-full h-10 bg-[#065f46] hover:bg-[#044e3a] text-white font-bold text-xs rounded-xl transition shadow-xs cursor-pointer">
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
    const LABO_CENTER = [14.1560, 122.8310];
    const ADMIN_BARANGAYS = <?= json_encode($barangays) ?>;

    let overviewChart = null;
    let finChart = null;
    let activeFinancialClassFilter = 'all';
    let activeClusterPill = 'all';
    let isSyncing = false;
    let govState = { staff: [], feedback: [], batches: [], clusters: [], batch_decisions: [], cluster_overrides: [], audit_logs: [] };

    const gisController = new LaboGisMapController({
      mapId: 'labo-map',
      center: LABO_CENTER,
      onSelectBarangay: (brgy) => {
        const brgySel = document.getElementById('brgy-select');
        if (brgySel) {
          brgySel.value = String(brgy.id);
          loadRecommendations(true);
        }
      },
    });

    let lastFinancialData = {
      disbursed: 0,
      stock: 0,
      hybridDisbursed: 0,
      inbredDisbursed: 0,
      hybridStock: 0,
      inbredStock: 0,
      disbursedBags: 0,
      stockBags: 0,
      atRiskStockValue: 0,
      lotRows: [],
    };
    let lastClusterRows = [];
    let lastAuditRows = [];
    let lastStatusReport = { summary: {}, clusters: [], batches: [], field_reports: [] };

    const TAB_TITLES = {
      overview: 'Executive Overview',
      financials: 'Financial & Stock Ledger',
      clusters: 'DA RFO 5 Clusters & Variances',
      audit: 'Quarantine & Audit Log',
      feedback: 'Barangay Field Feedback',
      status: 'Consolidated Status Reports',
      governance: 'Governance & Escalations',
      gis: 'Labo GIS & Ecosystems',
      trace: 'Batch & RSBSA Trace',
      'master-data': 'Master Data & Catalog',
      security: 'Account Security',
    };

    function updatePasswordStrength() {
      const pw = document.getElementById('new_password')?.value || '';
      const label = document.getElementById('pw-strength-label');
      if (!label) return;
      if (!pw.length) {
        label.textContent = 'Enter at least 8 chars';
        label.className = 'font-bold text-slate-600';
        return;
      }
      let score = 0;
      if (pw.length >= 8) score++;
      if (pw.length >= 12) score++;
      if (/[A-Z]/.test(pw) && /[a-z]/.test(pw)) score++;
      if (/[0-9]/.test(pw)) score++;
      if (/[^A-Za-z0-9]/.test(pw)) score++;

      if (score <= 2) {
        label.textContent = 'Weak';
        label.className = 'font-bold text-red-600';
      } else if (score <= 3) {
        label.textContent = 'Moderate';
        label.className = 'font-bold text-amber-600';
      } else {
        label.textContent = 'Strong';
        label.className = 'font-bold text-emerald-700';
      }
    }

    function validatePasswordForm() {
      const cur = document.getElementById('current_password')?.value || '';
      const npw = document.getElementById('new_password')?.value || '';
      const cpw = document.getElementById('confirm_password')?.value || '';
      if (npw.length < 8) {
        showBanner('New password must be at least 8 characters long.', 'error');
        return false;
      }
      if (npw !== cpw) {
        showBanner('New password and confirmation do not match.', 'error');
        return false;
      }
      if (npw === cur) {
        showBanner('New password must be different from your current password.', 'error');
        return false;
      }
      return true;
    }

    function toggleSidebar(show) {
      const sidebar = document.getElementById('sidebar');
      const backdrop = document.getElementById('sidebar-backdrop');
      if (!sidebar || !backdrop) return;
      if (show) {
        sidebar.classList.remove('-translate-x-full');
        backdrop.classList.remove('hidden');
      } else {
        sidebar.classList.add('-translate-x-full');
        backdrop.classList.add('hidden');
      }
    }

    function switchTab(tabName) {
      const target = TAB_TITLES[tabName] ? tabName : 'overview';
      document.querySelectorAll('.tab-panel').forEach((panel) => panel.classList.add('hidden'));
      const activePanel = document.getElementById(`panel-${target}`);
      if (activePanel) activePanel.classList.remove('hidden');

      document.querySelectorAll('.nav-btn').forEach((btn) => {
        const btnTab = btn.getAttribute('data-tab');
        const isCurrent = btnTab === target;
        const hasBadge = btnTab === 'feedback' || btnTab === 'governance';
        btn.className = `nav-btn w-full flex items-center ${hasBadge ? 'justify-between gap-2' : 'gap-2.5'} px-3 py-2.5 rounded-xl text-left transition cursor-pointer ` + (
          isCurrent
            ? 'bg-emerald-800/90 text-white font-bold shadow-xs ring-1 ring-emerald-400/20'
            : 'text-emerald-100/80 hover:bg-white/[0.06] hover:text-white'
        );
      });

      const heading = document.getElementById('page-heading');
      if (heading) heading.textContent = TAB_TITLES[target];

      if (target === 'gis') {
        initLaboMapIfNeeded();
        setTimeout(() => { if (gisController.map) gisController.map.invalidateSize(); }, 100);
      } else if (target === 'status' || target === 'feedback') {
        renderStatusReportView();
        renderAdminFeedbackTable();
      } else if (target === 'governance') {
        loadGovernanceState();
      } else if (target === 'financials') {
        renderCharts();
      } else if (target === 'clusters') {
        renderClusterSummaryAndTable();
      } else if (target === 'master-data') {
        const frame = document.getElementById('master-data-frame');
        if (frame) {
          if (!frame.getAttribute('src') && frame.dataset.src) {
            frame.setAttribute('src', frame.dataset.src);
          } else if (frame.contentWindow && typeof frame.contentWindow.refreshAllMasterData === 'function') {
            frame.contentWindow.refreshAllMasterData();
          }
        }
      }

      try {
        window.history.replaceState(null, '', `#${target}`);
      } catch (e) {}

      toggleSidebar(false);
    }

    function printSectionReport(tabName) {
      const panelId = tabName === 'financials' ? 'panel-financials'
        : tabName === 'clusters' ? 'panel-clusters'
        : tabName === 'audit' ? 'panel-audit'
        : tabName === 'feedback' ? 'panel-feedback'
        : tabName === 'status' ? 'panel-status'
        : null;
      if (!panelId) {
        window.print();
        return;
      }
      switchTab(tabName);
      const season = document.getElementById('season-filter')?.value || 'All';
      const printDate = document.getElementById('print-fin-date');
      const printMeta = document.getElementById('print-fin-meta');
      if (printDate) {
        printDate.textContent = 'Generated: ' + new Date().toLocaleString('en-PH');
      }
      if (printMeta) {
        printMeta.textContent = `Season Scope: ${season === 'All' ? 'All Seasons' : season} \u2022 Prepared by: <?= htmlspecialchars($currentName) ?> (<?= htmlspecialchars($currentTitle) ?>)`;
      }

      document.body.classList.add('printing-report');
      setTimeout(() => {
        window.print();
        setTimeout(() => {
          document.body.classList.remove('printing-report');
        }, 250);
      }, 120);
    }

    function showBanner(message, type = 'info') {
      const banner = document.getElementById('status-banner');
      if (!banner) return;
      banner.className = 'mx-4 sm:mx-6 mt-4 px-4 py-2.5 rounded-xl text-xs font-semibold border no-print';
      if (type === 'success') {
        banner.classList.add('bg-emerald-50', 'border-emerald-300', 'text-emerald-900');
      } else if (type === 'warn') {
        banner.classList.add('bg-amber-50', 'border-amber-300', 'text-amber-950');
      } else if (type === 'error') {
        banner.classList.add('bg-red-50', 'border-red-300', 'text-red-800');
      } else {
        banner.classList.add('bg-slate-50', 'border-slate-300', 'text-slate-800');
      }
      banner.textContent = message;
      banner.classList.remove('hidden');
    }

    function formatPeso(amount) {
      return '\u20B1' + Number(amount || 0).toLocaleString('en-PH', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
      });
    }

    function escapeHtml(value) {
      return String(value ?? '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#039;');
    }

    function toggleAlertsPanel() {
      const panel = document.getElementById('alerts-panel');
      if (panel) panel.classList.toggle('hidden');
    }

    const commonChartOptions = {
      responsive: true,
      maintainAspectRatio: false,
      layout: {
        padding: {
          top: 8,
          right: 12,
          bottom: 12,
          left: 4,
        },
      },
    };

    function renderCharts() {
      const ovCtx = document.getElementById('overview-chart');
      if (ovCtx && typeof Chart !== 'undefined') {
        if (overviewChart) overviewChart.destroy();
        overviewChart = new Chart(ovCtx, {
          type: 'bar',
          data: {
            labels: ['Disbursed Value (\u20B1)', 'Remaining Stock Value (\u20B1)'],
            datasets: [{
              label: 'Valuation (PHP)',
              data: [Number(lastFinancialData.disbursed || 0), Number(lastFinancialData.stock || 0)],
              backgroundColor: ['#047857', '#1d4ed8'],
              borderRadius: 8,
              maxBarThickness: 110,
            }],
          },
          options: {
            ...commonChartOptions,
            plugins: { legend: { display: false } },
            scales: {
              y: {
                beginAtZero: true,
                grid: { color: '#e2e8f0' },
                ticks: { color: '#64748b', font: { family: 'Inter, system-ui, sans-serif', size: 11 } },
              },
              x: {
                grid: { display: false },
                ticks: { color: '#334155', padding: 6, font: { family: 'Inter, system-ui, sans-serif', size: 12, weight: '600' } },
              },
            },
          },
        });
      }

      const finCtx = document.getElementById('fin-chart');
      if (finCtx && typeof Chart !== 'undefined') {
        if (finChart) finChart.destroy();
        finChart = new Chart(finCtx, {
          type: 'bar',
          data: {
            labels: ['Hybrid Seeds (\u20B15,000/15kg)', 'Inbred Seeds (\u20B11,280/20kg)'],
            datasets: [
              {
                label: 'Disbursed (\u20B1)',
                data: [Number(lastFinancialData.hybridDisbursed || 0), Number(lastFinancialData.inbredDisbursed || 0)],
                backgroundColor: '#059669',
                borderRadius: 8,
                maxBarThickness: 84,
              },
              {
                label: 'Warehouse Stock (\u20B1)',
                data: [Number(lastFinancialData.hybridStock || 0), Number(lastFinancialData.inbredStock || 0)],
                backgroundColor: '#2563eb',
                borderRadius: 8,
                maxBarThickness: 84,
              },
            ],
          },
          options: {
            ...commonChartOptions,
            scales: {
              y: {
                beginAtZero: true,
                grid: { color: '#e2e8f0' },
                ticks: { color: '#64748b', font: { family: 'Inter, system-ui, sans-serif', size: 11 } },
              },
              x: {
                grid: { display: false },
                ticks: { color: '#334155', padding: 6, font: { family: 'Inter, system-ui, sans-serif', size: 12, weight: '600' } },
              },
            },
          },
        });
      }
    }

    async function loadGovernanceState() {
      try {
        const res = await fetch('api_admin_command.php?action=governance_state');
        const data = await res.json();
        if (!res.ok || data.error) {
          showBanner(data.error || 'Failed to load governance state.', 'error');
          return;
        }
        govState = data;

        const openFb = (data.feedback || []).filter(f => f.status !== 'Resolved / Closed').length;
        const flaggedLots = (data.batches || []).filter(b => Number(b.is_flagged) === 1).length;
        const unreviewedClusters = (data.clusters || []).filter(c => Number(c.needs_da_signoff_attention) === 1).length;

        const badge = document.getElementById('gov-attention-badge');
        if (badge) badge.textContent = String(openFb + flaggedLots + unreviewedClusters);

        renderGovernanceFeedback();
        renderGovernanceBatches();
        renderGovernanceClusters();
      } catch (e) {
        // Ignore if governance endpoint is unavailable
      }
    }

    function renderGovernanceFeedback() {
      const tbody = document.getElementById('gov-fb-tbody');
      if (!tbody) return;

      const stFilter = document.getElementById('gov-fb-status')?.value || 'ALL';
      const sevFilter = document.getElementById('gov-fb-severity')?.value || 'ALL';
      const brgyFilter = (document.getElementById('gov-fb-brgy')?.value || '').trim().toLowerCase();

      const staffOptions = (govState.staff || []).map(s =>
        `<option value="${s.id}">${escapeHtml(s.full_name)} (${escapeHtml(s.role)})</option>`
      ).join('');

      const rows = (govState.feedback || []).filter(f => {
        if (stFilter !== 'ALL' && f.status !== stFilter) return false;
        if (sevFilter !== 'ALL' && f.severity !== sevFilter) return false;
        if (brgyFilter && !String(f.barangay_name || '').toLowerCase().includes(brgyFilter)) return false;
        return true;
      });

      if (!rows.length) {
        tbody.innerHTML = `<tr><td colspan="5" class="py-5 text-center text-slate-400">No barangay feedback items match current filters.</td></tr>`;
        return;
      }

      tbody.innerHTML = rows.map(f => {
        const isAging = f.status !== 'Resolved / Closed' && (!f.assigned_to_user_id || Number(f.age_hours) >= 48);
        return `
          <tr class="${isAging ? 'bg-amber-50/60' : ''}">
            <td class="py-2.5 px-3">
              <div class="font-mono font-bold text-slate-900">${escapeHtml(f.report_code)}</div>
              <div class="text-[11px] ${isAging ? 'text-amber-800 font-bold' : 'text-slate-500'}">${Number(f.age_hours)}h ago &bull; ${escapeHtml(f.status)}</div>
            </td>
            <td class="py-2.5 px-3">
              <div class="font-bold text-slate-800">${escapeHtml(f.barangay_name)}</div>
              <div class="font-mono text-[11px] text-slate-600">Lot ${escapeHtml(f.lot_number)} (${escapeHtml(f.variety_code)})</div>
            </td>
            <td class="py-2.5 px-3">
              <span class="px-2 py-0.5 rounded-full font-bold ${f.severity === 'Critical' || f.severity === 'High' ? 'bg-red-100 text-red-800' : 'bg-slate-100 text-slate-700'}">${escapeHtml(f.severity)}</span>
              <div class="font-semibold text-slate-800 mt-1">${escapeHtml(f.issue_type)} (${Number(f.affected_bags)} bags)</div>
            </td>
            <td class="py-2.5 px-3">
              <select id="fb-assignee-${f.id}" class="h-8 border border-slate-300 rounded-lg px-2 bg-white">
                <option value="">-- Unassigned --</option>
                ${staffOptions}
              </select>
              ${f.assigned_to_name ? `<div class="text-[11px] text-emerald-800 mt-1">Current: ${escapeHtml(f.assigned_to_name)}</div>` : ''}
            </td>
            <td class="py-2.5 px-3 space-y-1.5">
              <input id="fb-note-${f.id}" type="text" placeholder="Triage / inspection / mandatory resolution note..." class="w-full h-8 border border-slate-300 rounded-lg px-2.5" />
              <div class="flex flex-wrap gap-1.5">
                <button type="button" onclick="submitFeedbackAction(${f.id}, 'assign')" class="px-2.5 py-1 rounded-lg bg-slate-800 text-white font-semibold cursor-pointer">Assign</button>
                <button type="button" onclick="submitFeedbackAction(${f.id}, 'request_inspection', 'field_visit', ${f.batch_id})" class="px-2.5 py-1 rounded-lg bg-sky-700 text-white font-semibold cursor-pointer">Field Visit</button>
                <button type="button" onclick="submitFeedbackAction(${f.id}, 'request_inspection', 'seed_retest', ${f.batch_id})" class="px-2.5 py-1 rounded-lg bg-amber-700 text-white font-semibold cursor-pointer">Seed Retest</button>
                <button type="button" onclick="submitFeedbackAction(${f.id}, 'resolve')" class="px-2.5 py-1 rounded-lg bg-emerald-700 text-white font-semibold cursor-pointer">Resolve / Close</button>
              </div>
            </td>
          </tr>
        `;
      }).join('');

      rows.forEach(f => {
        const sel = document.getElementById(`fb-assignee-${f.id}`);
        if (sel && f.assigned_to_user_id) sel.value = String(f.assigned_to_user_id);
      });
    }

    async function submitFeedbackAction(feedbackId, operation, inspectionType = 'field_visit', linkedLotId = 0) {
      const assignedTo = Number(document.getElementById(`fb-assignee-${feedbackId}`)?.value || 0);
      const notes = document.getElementById(`fb-note-${feedbackId}`)?.value.trim() || '';

      const res = await fetch('api_admin_command.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'triage_feedback',
          csrf_token: CSRF_TOKEN,
          feedback_id: feedbackId,
          operation,
          assigned_to_user_id: assignedTo,
          inspection_type: inspectionType,
          linked_lot_id: linkedLotId,
          notes
        })
      });
      const data = await res.json();
      if (!res.ok || data.error) {
        showBanner(data.error || 'Feedback action failed.', 'error');
        return;
      }
      showBanner(data.message, 'success');
      await loadGovernanceState();
    }

    function renderGovernanceBatches() {
      const tbody = document.getElementById('gov-batch-tbody');
      if (!tbody) return;
      const flaggedOnly = document.getElementById('gov-batch-flagged-only')?.checked ?? true;

      const rows = (govState.batches || []).filter(b => !flaggedOnly || Number(b.is_flagged) === 1);
      if (!rows.length) {
        tbody.innerHTML = `<tr><td colspan="5" class="py-5 text-center text-slate-400">No seed batches require quality intervention.</td></tr>`;
        return;
      }

      tbody.innerHTML = rows.map(b => {
        const germ = Number(b.latest_germination_pct);
        const moist = Number(b.latest_moisture_pct);
        const locked = Number(b.distribution_locked) === 1;
        return `
          <tr class="${locked ? 'bg-red-50/40' : ''}">
            <td class="py-2.5 px-3">
              <div class="font-mono font-bold text-slate-900">${escapeHtml(b.lot_number)}</div>
              <div class="text-[11px] text-slate-600">${escapeHtml(b.variety_code)} (${escapeHtml(b.seed_class)}) &bull; ${Number(b.bags_remaining)} bags</div>
            </td>
            <td class="py-2.5 px-3">
              <div class="${germ < 85 ? 'text-red-700 font-bold' : 'text-emerald-800'}">Germ: ${germ.toFixed(2)}% <span class="text-slate-400">(min 85.0%)</span></div>
              <div class="${moist > 14 ? 'text-red-700 font-bold' : 'text-emerald-800'}">Moisture: ${moist.toFixed(2)}% <span class="text-slate-400">(max 14.0%)</span></div>
            </td>
            <td class="py-2.5 px-3">
              <div>${escapeHtml(b.next_retest_due_date)}</div>
              <div class="text-[11px] ${Number(b.days_to_retest) <= 14 ? 'text-amber-700 font-bold' : 'text-slate-500'}">${Number(b.days_to_retest)} days left</div>
            </td>
            <td class="py-2.5 px-3">
              <span class="px-2 py-0.5 rounded-full font-bold ${locked ? 'bg-red-100 text-red-800' : 'bg-emerald-100 text-emerald-800'}">
                ${locked ? 'LOCKED' : 'RELEASED'} (${escapeHtml(b.quality_status)})
              </span>
              ${b.quarantine_reason ? `<div class="text-[11px] text-slate-600 mt-1">${escapeHtml(b.quarantine_reason)}</div>` : ''}
            </td>
            <td class="py-2.5 px-3 space-y-1.5">
              <input id="batch-reason-${b.batch_id}" type="text" placeholder="Mandatory decision reason..." class="w-full h-8 border border-slate-300 rounded-lg px-2.5" />
              <div class="flex flex-wrap gap-1.5">
                <button type="button" onclick="submitBatchDecision(${b.batch_id}, 'quarantined')" class="px-2.5 py-1 rounded-lg bg-red-700 text-white font-semibold cursor-pointer">Quarantine / Hold</button>
                <button type="button" onclick="submitBatchDecision(${b.batch_id}, 'retest_requested')" class="px-2.5 py-1 rounded-lg bg-amber-700 text-white font-semibold cursor-pointer">Order Retest</button>
                <button type="button" onclick="submitBatchDecision(${b.batch_id}, 'released')" class="px-2.5 py-1 rounded-lg bg-emerald-700 text-white font-semibold cursor-pointer">Approve / Release</button>
              </div>
            </td>
          </tr>
        `;
      }).join('');
    }

    async function submitBatchDecision(batchId, decision) {
      const reason = document.getElementById(`batch-reason-${batchId}`)?.value.trim() || '';
      const res = await fetch('api_admin_command.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'batch_quality_decision',
          csrf_token: CSRF_TOKEN,
          batch_id: batchId,
          decision,
          reason
        })
      });
      const data = await res.json();
      if (!res.ok || data.error) {
        showBanner(data.error || 'Batch decision failed.', 'error');
        return;
      }
      showBanner(data.message, 'success');
      await loadGovernanceState();
    }

    function renderGovernanceClusters() {
      const tbody = document.getElementById('gov-cluster-tbody');
      const warnBox = document.getElementById('da-signoff-warning');
      if (!tbody) return;

      const highVarOnly = document.getElementById('gov-cluster-highvar')?.checked ?? false;
      const attentionCount = (govState.clusters || []).filter(c => Number(c.needs_da_signoff_attention) === 1).length;

      if (warnBox) {
        if (attentionCount > 0) {
          warnBox.classList.remove('hidden');
          warnBox.textContent = `${attentionCount} high-variance cluster(s) (|variance| >= 15%) still require a documented override reason or DA RFO 5 review sign-off before export.`;
        } else {
          warnBox.classList.add('hidden');
        }
      }

      const rows = (govState.clusters || []).filter(c => !highVarOnly || Number(c.abs_variance_pct) >= 15);
      if (!rows.length) {
        tbody.innerHTML = `<tr><td colspan="5" class="py-5 text-center text-slate-400">No cluster allocation records match filter.</td></tr>`;
        return;
      }

      tbody.innerHTML = rows.map(c => {
        const highVar = Number(c.abs_variance_pct) >= 15;
        return `
          <tr class="${Number(c.needs_da_signoff_attention) === 1 ? 'bg-amber-50/60' : ''}">
            <td class="py-2.5 px-3">
              <div class="font-bold text-slate-900">Cluster ${Number(c.cluster_number)}</div>
              <div class="text-[11px] text-slate-500">${escapeHtml(c.season_year)} &bull; ${escapeHtml(c.endorsement_status)}</div>
            </td>
            <td class="py-2.5 px-3">
              <div>Base: <strong>${Number(c.baseline_allocation).toFixed(2)}</strong></div>
              <div>Curr: <strong>${Number(c.current_allocation).toFixed(2)}</strong></div>
            </td>
            <td class="py-2.5 px-3">
              <span class="px-2 py-0.5 rounded-full font-bold ${highVar ? 'bg-red-100 text-red-800' : 'bg-slate-100 text-slate-700'}">
                ${Number(c.variance_pct).toFixed(2)}%
              </span>
              <div class="text-[11px] text-slate-500 mt-1">Overrides: <strong>${Number(c.override_count)}</strong></div>
            </td>
            <td class="py-2.5 px-3">
              <div class="text-slate-700">${escapeHtml(c.override_reason || 'No override logged')}</div>
              ${c.last_override_by_name ? `<div class="text-[11px] text-slate-500">By ${escapeHtml(c.last_override_by_name)} (${escapeHtml(c.last_override_at || '')})</div>` : ''}
            </td>
            <td class="py-2.5 px-3 space-y-1.5">
              <div class="flex gap-1.5">
                <input id="cl-val-${c.cluster_allocation_id}" type="number" step="0.01" min="0" value="${Number(c.current_allocation).toFixed(2)}" class="w-24 h-8 border border-slate-300 rounded-lg px-2" />
                <input id="cl-note-${c.cluster_allocation_id}" type="text" placeholder="Override / DA review note..." class="flex-1 h-8 border border-slate-300 rounded-lg px-2" />
              </div>
              <div class="flex flex-wrap gap-1.5">
                <button type="button" onclick="submitClusterAction(${c.cluster_allocation_id}, 'override')" class="px-2.5 py-1 rounded-lg bg-slate-800 text-white font-semibold cursor-pointer">Save Override</button>
                <button type="button" onclick="submitClusterAction(${c.cluster_allocation_id}, 'review', 'reviewed')" class="px-2.5 py-1 rounded-lg bg-emerald-700 text-white font-semibold cursor-pointer">Mark Reviewed</button>
                <button type="button" onclick="submitClusterAction(${c.cluster_allocation_id}, 'review', 'flagged')" class="px-2.5 py-1 rounded-lg bg-amber-700 text-white font-semibold cursor-pointer">Flag for DA</button>
              </div>
            </td>
          </tr>
        `;
      }).join('');
    }

    async function submitClusterAction(clusterAllocationId, operation, daReviewStatus = 'reviewed') {
      const newAllocation = Number(document.getElementById(`cl-val-${clusterAllocationId}`)?.value || 0);
      const reason = document.getElementById(`cl-note-${clusterAllocationId}`)?.value.trim() || '';

      const res = await fetch('api_admin_command.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'cluster_allocation_action',
          csrf_token: CSRF_TOKEN,
          cluster_allocation_id: clusterAllocationId,
          operation,
          new_allocation: newAllocation,
          da_review_status: daReviewStatus,
          reason
        })
      });
      const data = await res.json();
      if (!res.ok || data.error) {
        showBanner(data.error || 'Cluster action failed.', 'error');
        return;
      }
      showBanner(data.message, 'success');
      await loadGovernanceState();
    }

    function setFinancialClassFilter(filterKey) {
      activeFinancialClassFilter = filterKey;
      document.querySelectorAll('.fin-filter-btn').forEach((btn) => {
        const active = btn.getAttribute('data-fin-filter') === filterKey;
        btn.className = 'fin-filter-btn px-2.5 py-1 rounded-lg cursor-pointer transition ' + (
          active ? 'bg-white text-slate-900 shadow-2xs' : 'text-slate-600 hover:text-slate-900'
        );
      });
      renderFinancialLedgerTable();
    }

    function setClusterStatusPill(pillKey) {
      activeClusterPill = pillKey;
      const chk = document.getElementById('variance-only-toggle');
      if (chk) chk.checked = pillKey === 'variance';
      document.querySelectorAll('.cls-pill-btn').forEach((btn) => {
        const active = btn.getAttribute('data-cls-pill') === pillKey;
        btn.className = 'cls-pill-btn px-2.5 py-1 rounded-lg cursor-pointer transition ' + (
          active ? 'bg-white text-slate-900 shadow-2xs' : 'text-slate-600 hover:text-slate-900'
        );
      });
      renderClusterTable();
    }

    function syncClusterVarianceCheckbox() {
      const chk = document.getElementById('variance-only-toggle');
      const nextPill = chk && chk.checked ? 'variance' : 'all';
      activeClusterPill = nextPill;
      document.querySelectorAll('.cls-pill-btn').forEach((btn) => {
        const active = btn.getAttribute('data-cls-pill') === nextPill;
        btn.className = 'cls-pill-btn px-2.5 py-1 rounded-lg cursor-pointer transition ' + (
          active ? 'bg-white text-slate-900 shadow-2xs' : 'text-slate-600 hover:text-slate-900'
        );
      });
      renderClusterTable();
    }

    function renderOverviewPriorityFeed() {
      const feed = document.getElementById('overview-priority-feed');
      const fbSummary = document.getElementById('overview-feedback-summary');
      const navFbCount = document.getElementById('nav-feedback-count');
      if (!feed) return;

      const fieldReports = Array.isArray(lastStatusReport.field_reports) ? lastStatusReport.field_reports : [];
      if (fbSummary) fbSummary.textContent = `${fieldReports.length} ${fieldReports.length === 1 ? 'Report' : 'Reports'}`;
      if (navFbCount) navFbCount.textContent = String(fieldReports.length);

      const items = [];

      lastClusterRows.forEach((c) => {
        const isVar = Number(c.variance_flag || 0) === 1 || Number(c.override_count || 0) > 0;
        if (isVar) {
          items.push({
            title: c.cluster_name || ('Cluster ' + (c.cluster_number || '')),
            meta: `${Number(c.actual_farmers_served || 0)}/${Number(c.target_farmers || 0)} farmers \u2022 ${Number(c.override_count || 0)} overrides`,
            badge: 'Cluster Variance',
            badgeClass: 'bg-amber-100 text-amber-900',
            tab: 'clusters',
          });
        }
      });

      (lastStatusReport.batches || []).forEach((b) => {
        const st = String(b.viability_status || '');
        if (st.toLowerCase().includes('quarantin') || st.toLowerCase().includes('retest')) {
          items.push({
            title: `${b.lot_number} (${b.variety_code})`,
            meta: `${Number(b.bags_remaining || 0)} bags remaining \u2022 ${st}`,
            badge: st.toLowerCase().includes('quarantin') ? 'Quarantined' : 'Retest Watch',
            badgeClass: st.toLowerCase().includes('quarantin') ? 'bg-red-100 text-red-800' : 'bg-amber-100 text-amber-900',
            tab: 'audit',
          });
        }
      });

      fieldReports.slice(0, 2).forEach((r) => {
        items.push({
          title: `${r.barangay_name || 'Barangay'} \u2022 ${r.issue_type || 'Feedback'}`,
          meta: `${r.report_code || ''} \u2022 ${r.status || 'Open'}`,
          badge: 'Field Escalation',
          badgeClass: 'bg-sky-100 text-sky-900',
          tab: 'feedback',
        });
      });

      if (!items.length) {
        feed.innerHTML = `
          <div class="p-3.5 rounded-xl border border-emerald-200/80 bg-emerald-50/50 text-xs text-emerald-900 font-medium">
            All monitored clusters and seed lots are currently within baseline thresholds.
          </div>
        `;
        return;
      }

      feed.innerHTML = items.slice(0, 4).map((it) => `
        <button
          type="button"
          onclick="switchTab('${it.tab}')"
          class="w-full text-left p-3 rounded-xl border border-slate-200/90 hover:border-emerald-600/60 hover:bg-slate-50/80 transition flex items-start justify-between gap-2 cursor-pointer"
        >
          <div class="min-w-0">
            <div class="text-xs font-bold text-slate-900 truncate">${escapeHtml(it.title)}</div>
            <div class="text-[11px] text-slate-500 mt-0.5 truncate">${escapeHtml(it.meta)}</div>
          </div>
          <span class="shrink-0 text-[10px] font-bold px-2 py-0.5 rounded-full ${it.badgeClass}">${escapeHtml(it.badge)}</span>
        </button>
      `).join('');
    }

    function renderAdminFeedbackTable() {
      const tbody = document.getElementById('admin-feedback-tbody');
      if (!tbody) return;
      const reports = Array.isArray(lastStatusReport.field_reports) ? lastStatusReport.field_reports : [];
      if (!reports.length) {
        tbody.innerHTML = '<tr><td colspan="5" class="py-5 px-3 text-center text-slate-400">No barangay field feedback reports recorded yet.</td></tr>';
        return;
      }
      tbody.innerHTML = reports.map((r) => `
        <tr class="hover:bg-slate-50/70">
          <td class="py-2.5 px-3 font-mono font-bold text-slate-900">${escapeHtml(r.report_code || '')}</td>
          <td class="py-2.5 px-3 font-semibold text-slate-800">${escapeHtml(r.barangay_name || '')}</td>
          <td class="py-2.5 px-3 text-slate-700">${escapeHtml(r.issue_type || 'Observation')}</td>
          <td class="py-2.5 px-3 text-slate-500">${escapeHtml(r.report_date || '')}</td>
          <td class="py-2.5 px-3"><span class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-sky-100 text-sky-900">${escapeHtml(r.status || 'Open')}</span></td>
        </tr>
      `).join('');
    }

    function renderFinancialLedgerTable() {
      const tbody = document.getElementById('fin-ledger-tbody');
      const tfoot = document.getElementById('fin-ledger-tfoot');
      if (!tbody) return;

      const filterText = (document.getElementById('fin-lot-search')?.value || '').trim().toLowerCase();
      const rows = (lastFinancialData.lotRows || []).filter((r) => {
        const cls = String(r.seed_class || '').toLowerCase();
        const st  = String(r.viability_status || '').toLowerCase();
        if (activeFinancialClassFilter === 'hybrid' && !cls.includes('hybrid')) return false;
        if (activeFinancialClassFilter === 'inbred' && cls.includes('hybrid')) return false;
        if (activeFinancialClassFilter === 'risk' && !(st.includes('quarantin') || st.includes('retest'))) return false;

        if (!filterText) return true;
        return String(r.lot_number || '').toLowerCase().includes(filterText) ||
               String(r.variety_code || '').toLowerCase().includes(filterText) ||
               String(r.seed_class || '').toLowerCase().includes(filterText);
      });

      if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="8" class="py-5 px-3 text-center text-slate-500">No seed lot valuation records match this filter.</td></tr>';
        if (tfoot) tfoot.innerHTML = '';
        return;
      }

      let sumIssuedBags = 0;
      let sumDisbursed = 0;
      let sumRemainingBags = 0;
      let sumStock = 0;

      tbody.innerHTML = rows.map((r) => {
        const bagsIssued = Number(r.bags_issued || 0);
        const disbursedVal = Number(r.disbursed_value || 0);
        const bagsRemaining = Number(r.bags_remaining || 0);
        const stockVal = Number(r.stock_value || 0);
        const unitCost = Number(r.unit_cost || 0);

        sumIssuedBags += bagsIssued;
        sumDisbursed += disbursedVal;
        sumRemainingBags += bagsRemaining;
        sumStock += stockVal;

        const status = String(r.viability_status || 'Monitored');
        const badgeClass = status.toLowerCase().includes('quarantin')
          ? 'bg-red-100 text-red-800 border border-red-200'
          : (status.toLowerCase().includes('retest')
            ? 'bg-amber-100 text-amber-800 border border-amber-200'
            : 'bg-emerald-100 text-emerald-800 border border-emerald-200');

        return `
          <tr class="hover:bg-slate-50/70">
            <td class="py-2.5 px-3 font-mono font-bold text-slate-900">${escapeHtml(r.lot_number)}</td>
            <td class="py-2.5 px-3 font-semibold text-slate-800">${escapeHtml(r.variety_code)} <span class="text-slate-400 font-normal">(${escapeHtml(r.seed_class || '')})</span></td>
            <td class="py-2.5 px-3 text-right">${formatPeso(unitCost)}</td>
            <td class="py-2.5 px-3 text-right font-semibold">${bagsIssued.toLocaleString()}</td>
            <td class="py-2.5 px-3 text-right font-bold text-emerald-800">${formatPeso(disbursedVal)}</td>
            <td class="py-2.5 px-3 text-right font-semibold">${bagsRemaining.toLocaleString()}</td>
            <td class="py-2.5 px-3 text-right font-bold text-blue-800">${formatPeso(stockVal)}</td>
            <td class="py-2.5 px-3"><span class="px-2 py-0.5 rounded-full text-[11px] font-semibold ${badgeClass}">${escapeHtml(status)}</span></td>
          </tr>
        `;
      }).join('');

      if (tfoot) {
        tfoot.innerHTML = `
          <tr>
            <td colspan="3" class="py-3 px-3 text-right uppercase text-[11px] tracking-wider text-slate-600">Filtered Schedule Totals (${rows.length} lots)</td>
            <td class="py-3 px-3 text-right">${sumIssuedBags.toLocaleString()}</td>
            <td class="py-3 px-3 text-right text-emerald-800">${formatPeso(sumDisbursed)}</td>
            <td class="py-3 px-3 text-right">${sumRemainingBags.toLocaleString()}</td>
            <td class="py-3 px-3 text-right text-blue-800">${formatPeso(sumStock)}</td>
            <td class="py-3 px-3 text-[11px] text-slate-500">Total: ${formatPeso(sumDisbursed + sumStock)}</td>
          </tr>
        `;
      }
    }

    function renderClusterSummaryAndTable() {
      const allRows = Array.isArray(lastClusterRows) ? lastClusterRows : [];

      let totTargetFarmers = 0;
      let totTargetArea = 0;
      let totActualFarmers = 0;
      let totActualArea = 0;
      let totOverrides = 0;
      let totVarianceClusters = 0;

      allRows.forEach((c) => {
        totTargetFarmers += Number(c.target_farmers || 0);
        totTargetArea += Number(c.target_area_ha || 0);
        totActualFarmers += Number(c.actual_farmers_served || 0);
        totActualArea += Number(c.actual_area_ha || 0);
        totOverrides += Number(c.override_count || 0);
        if (Number(c.variance_flag || 0) === 1 || Number(c.override_count || 0) > 0) {
          totVarianceClusters += 1;
        }
      });

      const farmerPct = totTargetFarmers > 0 ? Math.min(100, (totActualFarmers / totTargetFarmers) * 100) : 0;
      const areaPct = totTargetArea > 0 ? Math.min(100, (totActualArea / totTargetArea) * 100) : 0;
      const gapFarmers = Math.max(0, totTargetFarmers - totActualFarmers);
      const gapArea = Math.max(0, totTargetArea - totActualArea);

      const elTargetF = document.getElementById('cls-sum-target-farmers');
      const elActualF = document.getElementById('cls-sum-actual-farmers');
      const elBarF = document.getElementById('cls-farmer-bar');
      const elTargetA = document.getElementById('cls-sum-target-area');
      const elActualA = document.getElementById('cls-sum-actual-area');
      const elBarA = document.getElementById('cls-area-bar');
      const elGapF = document.getElementById('cls-sum-gap-farmers');
      const elGapA = document.getElementById('cls-sum-gap-area');
      const elVar = document.getElementById('cls-sum-variances');
      const elOvr = document.getElementById('cls-sum-overrides');

      if (elTargetF) elTargetF.textContent = totTargetFarmers.toLocaleString();
      if (elActualF) elActualF.textContent = `${totActualFarmers.toLocaleString()} served (${farmerPct.toFixed(1)}%)`;
      if (elBarF) elBarF.style.width = `${farmerPct.toFixed(1)}%`;

      if (elTargetA) elTargetA.innerHTML = `${totTargetArea.toFixed(4)} <span class="text-xs font-semibold text-slate-500">ha</span>`;
      if (elActualA) elActualA.textContent = `${totActualArea.toFixed(2)} ha covered (${areaPct.toFixed(1)}%)`;
      if (elBarA) elBarA.style.width = `${areaPct.toFixed(1)}%`;

      if (elGapF) elGapF.innerHTML = `${gapFarmers.toLocaleString()} <span class="text-xs font-semibold text-slate-500">farmers</span>`;
      if (elGapA) elGapA.textContent = `${gapArea.toFixed(2)} ha unserved`;

      if (elVar) elVar.innerHTML = `${totVarianceClusters} <span class="text-xs font-semibold text-slate-500">/ ${allRows.length} clusters</span>`;
      if (elOvr) elOvr.textContent = `${totOverrides.toLocaleString()} total overrides logged`;

      renderClusterTable();
    }

    function renderClusterTable() {
      const tbody = document.getElementById('cluster-tbody');
      const tfoot = document.getElementById('cluster-tfoot');
      if (!tbody) return;

      const filterText = (document.getElementById('cluster-filter')?.value || '').trim().toLowerCase();
      const varianceOnly = Boolean(document.getElementById('variance-only-toggle')?.checked) || activeClusterPill === 'variance';
      const onTrackOnly = activeClusterPill === 'ontrack' && !varianceOnly;

      const rows = lastClusterRows.filter((row) => {
        const isVariance = Number(row.variance_flag || 0) === 1 || Number(row.override_count || 0) > 0;
        if (varianceOnly && !isVariance) return false;
        if (onTrackOnly && isVariance) return false;
        if (!filterText) return true;
        return JSON.stringify(row).toLowerCase().includes(filterText);
      });

      if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="7" class="py-5 px-3 text-center text-xs text-slate-500">No cluster records match the current filter.</td></tr>';
        if (tfoot) tfoot.innerHTML = '';
        return;
      }

      let subTargetF = 0;
      let subTargetA = 0;
      let subActualF = 0;
      let subActualA = 0;
      let subOverrides = 0;

      tbody.innerHTML = rows.map((row) => {
        const assocCount = Number(row.total_associations || 0);
        const targetF = Number(row.target_farmers || 0);
        const targetA = Number(row.target_area_ha || 0);
        const actualF = Number(row.actual_farmers_served || 0);
        const actualA = Number(row.actual_area_ha || 0);
        const overrides = Number(row.override_count || 0);
        const isVar = Number(row.variance_flag || 0) === 1 || overrides > 0;

        subTargetF += targetF;
        subTargetA += targetA;
        subActualF += actualF;
        subActualA += actualA;
        subOverrides += overrides;

        const fPct = Number(row.farmer_completion_pct ?? (targetF > 0 ? (actualF / targetF) * 100 : 0));
        const aPct = Number(row.area_completion_pct ?? (targetA > 0 ? (actualA / targetA) * 100 : 0));
        const statusLabel = row.variance_status || (isVar ? 'Under Target' : 'On Track');

        return `
          <tr class="hover:bg-slate-50/80 transition">
            <td class="py-3 px-3 align-top">
              <div class="font-bold text-slate-900">${escapeHtml(row.cluster_name || ('Cluster ' + (row.cluster_number || '')))}</div>
              <div class="text-[11px] text-slate-500 mt-0.5">${assocCount} ${assocCount === 1 ? 'association' : 'associations'} &bull; ${escapeHtml(row.endorsement_status || 'Endorsed to DA RFO 5')}</div>
            </td>
            <td class="py-3 px-3 text-right font-semibold text-slate-800 align-top">${targetF.toLocaleString()}</td>
            <td class="py-3 px-3 text-right text-slate-700 align-top">${targetA.toFixed(4)}</td>
            <td class="py-3 px-3 align-top min-w-[155px]">
              <div class="flex items-baseline justify-between gap-2">
                <span class="font-bold text-slate-900">${actualF.toLocaleString()}</span>
                <span class="text-[11px] font-semibold text-slate-500">${fPct.toFixed(1)}%</span>
              </div>
              <div class="w-full h-1.5 bg-slate-100 rounded-full overflow-hidden mt-1.5">
                <div class="h-full ${isVar ? 'bg-amber-500' : 'bg-emerald-600'} rounded-full" style="width: ${Math.min(100, Math.max(0, fPct)).toFixed(1)}%"></div>
              </div>
            </td>
            <td class="py-3 px-3 align-top min-w-[165px]">
              <div class="flex items-baseline justify-between gap-2">
                <span class="font-semibold text-slate-800">${actualA.toFixed(2)} ha</span>
                <span class="text-[11px] text-slate-500">${aPct.toFixed(1)}%</span>
              </div>
              <div class="w-full h-1.5 bg-slate-100 rounded-full overflow-hidden mt-1.5">
                <div class="h-full ${isVar ? 'bg-amber-400' : 'bg-blue-600'} rounded-full" style="width: ${Math.min(100, Math.max(0, aPct)).toFixed(1)}%"></div>
              </div>
            </td>
            <td class="py-3 px-3 text-center align-top">
              <span class="inline-flex items-center justify-center min-w-6 px-2 py-0.5 rounded-full text-xs font-bold ${overrides > 0 ? 'bg-amber-100 text-amber-900' : 'bg-slate-100 text-slate-600'}">${overrides}</span>
            </td>
            <td class="py-3 px-3 align-top">
              <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold ${isVar ? 'bg-amber-100 text-amber-900 border border-amber-200/80' : 'bg-emerald-50 text-emerald-800 border border-emerald-200/70'}">
                ${escapeHtml(statusLabel)}
              </span>
            </td>
          </tr>
        `;
      }).join('');

      if (tfoot) {
        tfoot.innerHTML = `
          <tr>
            <td class="py-3 px-3 uppercase text-[11px] tracking-wider text-slate-600">Displayed Totals (${rows.length} of ${lastClusterRows.length} clusters)</td>
            <td class="py-3 px-3 text-right">${subTargetF.toLocaleString()}</td>
            <td class="py-3 px-3 text-right">${subTargetA.toFixed(4)}</td>
            <td class="py-3 px-3">${subActualF.toLocaleString()} farmers</td>
            <td class="py-3 px-3">${subActualA.toFixed(2)} ha</td>
            <td class="py-3 px-3 text-center">${subOverrides}</td>
            <td class="py-3 px-3 text-[11px] text-slate-500">Ref: Apr 3, 2025</td>
          </tr>
        `;
      }
    }

    function exportClusterCsv() {
      const season = document.getElementById('season-filter')?.value || 'All';
      const lines = [
        [csvCell('OMAg Labo DA RFO 5 Cluster Accomplishment Report'), csvCell('Season Scope: ' + season), csvCell('Ref: April 3, 2025')],
        [],
        [
          csvCell('Cluster'),
          csvCell('Associations'),
          csvCell('Target Farmers'),
          csvCell('Target Area (ha)'),
          csvCell('Farmers Served'),
          csvCell('Area Covered (ha)'),
          csvCell('Overrides'),
          csvCell('Variance Status'),
        ],
        ...lastClusterRows.map((c) => [
          csvCell(c.cluster_name || ('Cluster ' + (c.cluster_number || ''))),
          Number(c.total_associations || 0),
          Number(c.target_farmers || 0),
          Number(c.target_area_ha || 0).toFixed(4),
          Number(c.actual_farmers_served || 0),
          Number(c.actual_area_ha || 0).toFixed(4),
          Number(c.override_count || 0),
          csvCell(c.variance_status || (Number(c.variance_flag || 0) === 1 ? 'Under Target' : 'On Track')),
        ]),
      ];
      downloadCsv('omag_labo_da_rfo5_clusters.csv', lines.map((r) => r.join(',')).join('\n'));
      showBanner('DA RFO 5 cluster accomplishment CSV exported.', 'success');
    }

    function renderAuditTable() {
      const tbody = document.getElementById('audit-tbody');
      if (!tbody) return;
      const filterText = (document.getElementById('audit-filter')?.value || '').trim().toLowerCase();

      const rows = lastAuditRows.filter((row) => {
        if (!filterText) return true;
        return JSON.stringify(row).toLowerCase().includes(filterText);
      });

      if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="7" class="py-4 px-3 text-center text-xs text-slate-500">No quarantine or viability audit entries found.</td></tr>';
        return;
      }

      tbody.innerHTML = rows.map((row) => `
        <tr class="hover:bg-slate-50/70">
          <td class="py-2.5 px-3 whitespace-nowrap">${escapeHtml(row.test_date || '')}</td>
          <td class="py-2.5 px-3 font-mono text-xs font-bold text-slate-900">${escapeHtml(row.lot_number || '')} <span class="font-sans font-normal text-slate-600">(${escapeHtml(row.variety_code || '')})</span></td>
          <td class="py-2.5 px-3">${row.germination_pct !== null && row.germination_pct !== undefined ? Number(row.germination_pct).toFixed(1) + '%' : '&mdash;'}</td>
          <td class="py-2.5 px-3">${row.moisture_content_pct !== null && row.moisture_content_pct !== undefined ? Number(row.moisture_content_pct).toFixed(1) + '%' : '&mdash;'}</td>
          <td class="py-2.5 px-3">${escapeHtml(row.decision_label || row.action_taken || 'Evaluated')}</td>
          <td class="py-2.5 px-3">${escapeHtml(row.actor_name || 'Assigned Seed Inspector')} <span class="text-xs text-slate-500">(${escapeHtml(row.actor_role || '')})</span></td>
          <td class="py-2.5 px-3">
            <span class="px-2.5 py-0.5 rounded-full text-xs font-semibold bg-slate-100 text-slate-800">
              ${escapeHtml(row.current_lot_status || 'Monitored')}
            </span>
          </td>
        </tr>
      `).join('');
    }

    async function loadStatusReport(showToast = false) {
      const season = document.getElementById('season-filter')?.value || 'All';
      try {
        const res = await fetch(`api_status_report.php?season=${encodeURIComponent(season)}`);
        const data = await res.json();
        if (!res.ok || data.error) {
          throw new Error(data.error || 'Unable to load status report.');
        }
        lastStatusReport = data;
        renderStatusReportView();
        renderOverviewPriorityFeed();
        renderAdminFeedbackTable();
        if (showToast) {
          showBanner('Consolidated status report updated.', 'success');
        }
      } catch (err) {
        renderStatusReportView();
        renderOverviewPriorityFeed();
        renderAdminFeedbackTable();
        if (showToast) {
          showBanner(err.message || 'Could not load api_status_report.php.', 'warn');
        }
      }
    }

    function renderStatusReportView() {
      const filter = document.getElementById('status-report-filter')?.value || 'all';
      const sumBox = document.getElementById('status-report-summary');
      const tbody  = document.getElementById('status-report-tbody');
      if (!tbody) return;

      const s = lastStatusReport.summary || {};
      if (sumBox) {
        sumBox.innerHTML = `
          <div class="rounded-xl border border-slate-200 bg-slate-50 p-3.5">
            <div class="text-[11px] font-bold uppercase text-slate-500">Cluster Variances</div>
            <div class="text-lg font-extrabold text-amber-700 mt-0.5">${Number(s.cluster_variances || 0)} / ${Number(s.clusters_total || 0)} clusters</div>
          </div>
          <div class="rounded-xl border border-slate-200 bg-slate-50 p-3.5">
            <div class="text-[11px] font-bold uppercase text-slate-500">Quarantine / Retest Lots</div>
            <div class="text-lg font-extrabold text-red-700 mt-0.5">${Number(s.batches_quarantined || 0)} quarantined &bull; ${Number(s.batches_retest_watch || 0)} retest</div>
          </div>
          <div class="rounded-xl border border-slate-200 bg-slate-50 p-3.5">
            <div class="text-[11px] font-bold uppercase text-slate-500">Field Feedback Reports</div>
            <div class="text-lg font-extrabold text-emerald-800 mt-0.5">${Number(s.field_reports_total || 0)} logged</div>
          </div>
        `;
      }

      const items = [];

      if (filter === 'all' || filter === 'variance') {
        (lastStatusReport.clusters || []).forEach((c) => {
          const isVar = Number(c.variance_flag || 0) === 1 || Number(c.override_count || 0) > 0;
          if (filter === 'variance' && !isVar) return;
          items.push({
            category: 'Cluster Accomplishment',
            ref: c.cluster_name || ('Cluster ' + (c.cluster_number || '')),
            metrics: `Farmers: ${Number(c.actual_farmers_served || 0)}/${Number(c.target_farmers || 0)} \u2022 Area: ${Number(c.actual_area_ha || 0).toFixed(2)}/${Number(c.target_area_ha || 0).toFixed(2)} ha`,
            status: c.variance_status || (isVar ? 'Under Target / Variance' : 'On Track'),
            badge: isVar ? 'bg-amber-100 text-amber-900' : 'bg-emerald-50 text-emerald-800',
          });
        });
      }

      if (filter === 'all' || filter === 'quarantine') {
        (lastStatusReport.batches || []).forEach((b) => {
          const st = String(b.viability_status || 'Monitored');
          const flagged = st.toLowerCase().includes('quarantin') || st.toLowerCase().includes('retest');
          if (filter === 'quarantine' && !flagged) return;
          items.push({
            category: 'Seed Batch Viability',
            ref: `${b.lot_number || ''} (${b.variety_code || ''})`,
            metrics: `Class: ${b.seed_class || 'N/A'} \u2022 Remaining: ${Number(b.bags_remaining || 0)} bags`,
            status: st,
            badge: st.toLowerCase().includes('quarantin') ? 'bg-red-100 text-red-800' : (flagged ? 'bg-amber-100 text-amber-800' : 'bg-emerald-50 text-emerald-800'),
          });
        });
      }

      if (filter === 'all' || filter === 'field') {
        (lastStatusReport.field_reports || []).forEach((r) => {
          items.push({
            category: 'Field Monitoring',
            ref: `${r.report_code || ''} \u2022 ${r.barangay_name || ''}`,
            metrics: `${r.issue_type || 'Observation'}${r.report_date ? ' \u2022 ' + r.report_date : ''}`,
            status: r.status || 'Open',
            badge: 'bg-sky-100 text-sky-900',
          });
        });
      }

      if (!items.length) {
        tbody.innerHTML = '<tr><td colspan="4" class="py-5 px-3 text-center text-slate-500">No status records match the selected filter.</td></tr>';
        return;
      }

      tbody.innerHTML = items.map((row) => `
        <tr class="hover:bg-slate-50/70">
          <td class="py-2.5 px-3 font-semibold text-slate-700">${escapeHtml(row.category)}</td>
          <td class="py-2.5 px-3 font-mono font-bold text-slate-900">${escapeHtml(row.ref)}</td>
          <td class="py-2.5 px-3 text-slate-600">${escapeHtml(row.metrics)}</td>
          <td class="py-2.5 px-3"><span class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold ${row.badge}">${escapeHtml(row.status)}</span></td>
        </tr>
      `).join('');
    }

    function downloadCsv(filename, csvText) {
      const blob = new Blob([csvText], { type: 'text/csv;charset=utf-8;' });
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = filename;
      a.click();
      URL.revokeObjectURL(url);
    }

    function csvCell(val) {
      return `"${String(val ?? '').replaceAll('"', '""')}"`;
    }

    function exportFinancialCsv() {
      const season = document.getElementById('season-filter')?.value || 'All';
      const lines = [
        [csvCell('OMAg Labo Financial & Stock Valuation Report'), csvCell('Season Scope: ' + season), csvCell('Generated: ' + new Date().toISOString())],
        [],
        [csvCell('Summary Category'), csvCell('Disbursed Value (PHP)'), csvCell('Remaining Stock Value (PHP)')],
        [csvCell('Hybrid Seeds (15kg/bag)'), lastFinancialData.hybridDisbursed, lastFinancialData.hybridStock],
        [csvCell('Inbred Seeds (20kg/bag)'), lastFinancialData.inbredDisbursed, lastFinancialData.inbredStock],
        [csvCell('Total Valuation'), lastFinancialData.disbursed, lastFinancialData.stock],
        [],
        [
          csvCell('Lot Number'),
          csvCell('Variety Code'),
          csvCell('Seed Class'),
          csvCell('Unit Cost (PHP)'),
          csvCell('Bags Issued'),
          csvCell('Disbursed Value (PHP)'),
          csvCell('Bags Remaining'),
          csvCell('Stock Value (PHP)'),
          csvCell('Viability Status'),
        ],
        ...(lastFinancialData.lotRows || []).map((r) => [
          csvCell(r.lot_number || ''),
          csvCell(r.variety_code || ''),
          csvCell(r.seed_class || ''),
          Number(r.unit_cost || 0).toFixed(2),
          Number(r.bags_issued || 0),
          Number(r.disbursed_value || 0).toFixed(2),
          Number(r.bags_remaining || 0),
          Number(r.stock_value || 0).toFixed(2),
          csvCell(r.viability_status || ''),
        ]),
      ];
      const slugSeason = season.toLowerCase().replace(/[^a-z0-9]+/g, '_');
      downloadCsv(`omag_labo_financial_report_${slugSeason}.csv`, lines.map((r) => r.join(',')).join('\n'));
      showBanner('Itemized financial & stock CSV exported.', 'success');
    }

    function exportFinancialPdf() {
      const season = document.getElementById('season-filter')?.value || 'All';
      window.open(`export_financial_pdf.php?season=${encodeURIComponent(season)}`, '_blank', 'noopener');
    }

    function exportAuditCsv() {
      const lines = [
        ['Date', 'Lot Number', 'Variety', 'Germination %', 'Moisture %', 'Action', 'Lot Status'],
        ...lastAuditRows.map((r) => [
          csvCell(r.test_date || ''),
          csvCell(r.lot_number || ''),
          csvCell(r.variety_code || ''),
          r.germination_pct ?? '',
          r.moisture_content_pct ?? '',
          csvCell(r.decision_label || r.action_taken || ''),
          csvCell(r.current_lot_status || ''),
        ]),
      ];
      downloadCsv('omag_labo_quarantine_audit.csv', lines.map((r) => r.join(',')).join('\n'));
      showBanner('Quarantine & viability audit CSV exported.', 'success');
    }

    function initLaboMapIfNeeded() {
      gisController.init();
      gisController.setBarangays(ADMIN_BARANGAYS);
    }

    function applyGisFilters() {
      const eco = document.getElementById('gis-eco-filter')?.value || 'All';
      const search = document.getElementById('gis-brgy-search')?.value || '';
      gisController.init();
      gisController.setFilter({ ecosystem: eco, search });
    }

    function resetMapView() {
      initLaboMapIfNeeded();
      const ecoFilter = document.getElementById('gis-eco-filter');
      const searchInput = document.getElementById('gis-brgy-search');
      if (ecoFilter) ecoFilter.value = 'All';
      if (searchInput) searchInput.value = '';
      gisController.setFilter({ ecosystem: 'All', search: '' });
      gisController.fitAll();
    }

    function resetRecommender() {
      const brgySel = document.getElementById('brgy-select');
      const infoBox = document.getElementById('eco-brgy-info');
      const resBox = document.getElementById('eco-results');
      if (brgySel) brgySel.value = '';
      if (infoBox) { infoBox.classList.add('hidden'); infoBox.innerHTML = ''; }
      if (resBox) resBox.innerHTML = '';
      resetMapView();
    }

    async function loadRecommendations(syncFromBarangay = false) {
      const brgySel = document.getElementById('brgy-select');
      const ecoSel = document.getElementById('eco-select');
      const infoBox = document.getElementById('eco-brgy-info');
      const resBox = document.getElementById('eco-results');
      if (!brgySel || !ecoSel || !resBox) return;

      const opt = brgySel.options[brgySel.selectedIndex];
      const brgyName = opt && opt.value ? opt.text : '';
      const domEco = opt?.dataset?.eco || '';
      const brgyHa = opt?.dataset?.ha || '';

      if (syncFromBarangay && domEco) {
        const matched = Array.from(ecoSel.options).find((o) => o.value.toLowerCase() === domEco.toLowerCase());
        if (matched) ecoSel.value = matched.value;
      }

      if (infoBox && brgyName) {
        infoBox.classList.remove('hidden');
        infoBox.innerHTML = `<strong>${escapeHtml(brgyName)}</strong> &bull; Dominant: <strong>${escapeHtml(domEco || 'N/A')}</strong> &bull; Rice Area: <strong>${Number(brgyHa || 0).toFixed(2)} ha</strong>`;
      } else if (infoBox) {
        infoBox.classList.add('hidden');
      }

      if (brgySel.value) {
        initLaboMapIfNeeded();
        gisController.focusBarangay(brgySel.value);
      }

      resBox.innerHTML = '<div class="text-xs text-slate-500">Checking suitable varieties...</div>';
      try {
        const res = await fetch(`api_admin_command.php?action=recommendations&ecosystem=${encodeURIComponent(ecoSel.value)}`);
        const data = await res.json();
        const items = Array.isArray(data.varieties) ? data.varieties : [];
        if (!items.length) {
          resBox.innerHTML = '<div class="text-xs text-slate-500">No catalog varieties matched this ecosystem.</div>';
          return;
        }
        resBox.innerHTML = items.map((v) => `
          <div class="p-2.5 rounded-xl border border-slate-200 bg-slate-50/70 text-xs">
            <div class="font-bold text-slate-900">${escapeHtml(v.variety_code)} <span class="text-emerald-700 font-semibold">(${escapeHtml(v.seed_class)})</span></div>
            <div class="text-slate-600 mt-0.5">${escapeHtml(v.agronomic_traits || '')}</div>
          </div>
        `).join('');
      } catch (e) {
        resBox.innerHTML = '<div class="text-xs text-red-600">Unable to load ecosystem recommendations.</div>';
      }
    }

    function quickTraceLotChip(lotNumber) {
      const input = document.getElementById('quick-lot-trace-input');
      if (input) input.value = lotNumber;
      traceBatchToBarangays();
    }

    function clearQuickBatchTrace() {
      const input = document.getElementById('quick-lot-trace-input');
      const box = document.getElementById('quick-batch-trace-result');
      if (input) input.value = '';
      if (box) {
        box.classList.add('hidden');
        box.innerHTML = '';
      }
    }

    async function traceBatchToBarangays() {
      const input = document.getElementById('quick-lot-trace-input');
      const box = document.getElementById('quick-batch-trace-result');
      const lot = input ? input.value.trim() : '';
      if (!box) return;

      box.classList.remove('hidden');
      if (!lot) {
        box.innerHTML = '<div class="text-xs text-red-600 font-semibold">Please enter or choose a seed lot number.</div>';
        return;
      }

      box.innerHTML = `<div class="text-xs text-slate-500">Tracing barangay destinations for <strong class="font-mono">${escapeHtml(lot)}</strong>...</div>`;

      try {
        const res = await fetch(`api_batch_area_trace.php?lot_number=${encodeURIComponent(lot)}`);
        const data = await res.json();
        if (!res.ok || data.error) {
          box.innerHTML = `<div class="rounded-xl border border-red-200 bg-red-50 px-3.5 py-2.5 text-xs font-semibold text-red-700">${escapeHtml(data.error || 'Lot not found.')}</div>`;
          return;
        }

        const batch = data.batch || {};
        const areas = Array.isArray(data.affected_areas) ? data.affected_areas : [];

        if (!areas.length) {
          box.innerHTML = `
            <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-xs text-slate-600">
              Lot <strong class="font-mono text-slate-900">${escapeHtml(batch.lot_number || lot)}</strong> (${escapeHtml(batch.variety_code || '')}) has <strong>no barangay distributions</strong> recorded yet. Remaining in warehouse: <strong>${Number(batch.bags_remaining || 0)}</strong> bags.
            </div>
          `;
          return;
        }

        const brgyListHtml = areas.map((a) => `
          <div class="rounded-xl border border-emerald-200/80 bg-emerald-50/40 px-3.5 py-2.5 flex flex-wrap items-center justify-between gap-2 text-xs tabular-nums">
            <div>
              <span class="font-extrabold text-slate-900">${escapeHtml(a.barangay_name)}</span>
              <span class="text-slate-500">&bull; ${escapeHtml(a.dominant_ecosystem || 'N/A')}</span>
            </div>
            <div class="flex items-center gap-3 font-semibold text-slate-800">
              <span>${Number(a.farmers_served || 0)} farmers</span>
              <span class="text-emerald-800 font-bold">${Number(a.bags_released || 0).toLocaleString()} bags</span>
              <span>${Number(a.area_covered_ha || 0).toFixed(2)} ha</span>
            </div>
          </div>
        `).join('');

        box.innerHTML = `
          <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-3.5 space-y-2.5 tabular-nums">
            <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
              <div>
                <span class="font-mono font-extrabold text-slate-900">${escapeHtml(batch.lot_number || lot)}</span>
                <span class="text-slate-600">(${escapeHtml(batch.variety_code || '')} &bull; ${escapeHtml(batch.seed_class || '')})</span>
              </div>
              <div class="font-bold text-emerald-800">
                Sent to ${areas.length} ${areas.length === 1 ? 'barangay' : 'barangays'} &bull; ${Number(data.total_bags_sent || 0).toLocaleString()} bags (${Number(data.total_area_ha || 0).toFixed(2)} ha)
              </div>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
              ${brgyListHtml}
            </div>
          </div>
        `;
      } catch (err) {
        box.innerHTML = '<div class="rounded-xl border border-red-200 bg-red-50 px-3.5 py-2.5 text-xs font-semibold text-red-700">Unable to reach api_batch_area_trace.php.</div>';
      }
    }

    function renderAreaBatchTraceError(message) {
      const out = document.getElementById('area-batch-trace-output');
      if (!out) return;
      out.innerHTML = `
        <div class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-xs font-semibold text-red-700">
          ${escapeHtml(message)}
        </div>
      `;
    }

    function renderAreaBatchTraceLoading(label) {
      const out = document.getElementById('area-batch-trace-output');
      if (!out) return;
      out.innerHTML = `
        <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-4 text-xs font-medium text-slate-600">
          Loading ${escapeHtml(label)}...
        </div>
      `;
    }

    async function runAreaSeedTrace() {
      const select = document.getElementById('trace-barangay-select');
      const barangayId = select ? select.value : '';
      if (!barangayId) {
        renderAreaBatchTraceError('Please choose a barangay first.');
        return;
      }

      renderAreaBatchTraceLoading('barangay seed distribution breakdown');

      try {
        const res = await fetch(`api_batch_area_trace.php?barangay_id=${encodeURIComponent(barangayId)}`);
        const data = await res.json();
        if (!res.ok || data.error) {
          renderAreaBatchTraceError(data.error || 'Failed to load area distribution data.');
          return;
        }

        const brgy = data.barangay || {};
        const seeds = Array.isArray(data.seeds) ? data.seeds : [];
        const feedback = Array.isArray(data.feedback) ? data.feedback : [];

        const totalBags = seeds.reduce((sum, r) => sum + Number(r.bags_released || 0), 0);
        const totalArea = seeds.reduce((sum, r) => sum + Number(r.area_covered_ha || 0), 0);

        const seedRowsHtml = seeds.length
          ? seeds.map((row) => `
              <tr class="border-t border-slate-100 hover:bg-slate-50/80">
                <td class="py-2.5 px-3 font-mono text-xs font-bold text-slate-900">${escapeHtml(row.lot_number)}</td>
                <td class="py-2.5 px-3 text-xs font-semibold text-slate-800">${escapeHtml(row.variety_code)}</td>
                <td class="py-2.5 px-3 text-xs text-slate-600">${escapeHtml(row.seed_class)}</td>
                <td class="py-2.5 px-3 text-xs font-bold text-slate-900 text-right">${Number(row.bags_released || 0)}</td>
                <td class="py-2.5 px-3 text-xs text-slate-700 text-right">${Number(row.area_covered_ha || 0).toFixed(2)} ha</td>
                <td class="py-2.5 px-3 text-xs">
                  <span class="px-2 py-0.5 rounded-full font-semibold bg-slate-100 text-slate-700">
                    ${escapeHtml(row.batch_status || 'Unknown')}
                  </span>
                </td>
                <td class="py-2.5 px-3 text-right">
                  <button
                    type="button"
                    onclick="traceSpecificLot(${JSON.stringify(String(row.lot_number || ''))})"
                    class="text-xs font-bold text-emerald-800 hover:underline cursor-pointer"
                  >
                    Trace Lot &rarr;
                  </button>
                </td>
              </tr>
            `).join('')
          : `
              <tr>
                <td colspan="7" class="py-5 px-3 text-center text-xs text-slate-500">
                  No seed distributions recorded for ${escapeHtml(brgy.barangay_name || 'this barangay')} yet.
                </td>
              </tr>
            `;

        const feedbackHtml = feedback.length
          ? `
              <div class="rounded-xl border border-amber-200 bg-amber-50/70 p-3.5 space-y-2">
                <div class="text-xs font-bold uppercase tracking-wider text-amber-900">
                  Field Feedback in ${escapeHtml(brgy.barangay_name)} (${feedback.length})
                </div>
                <div class="space-y-1.5">
                  ${feedback.map((fb) => `
                    <div class="bg-white rounded-lg border border-amber-200/80 px-3 py-2 text-xs flex flex-wrap items-center justify-between gap-2">
                      <div>
                        <span class="font-mono font-bold text-slate-900">${escapeHtml(fb.report_code)}</span>
                        <span class="text-slate-600">&bull; Lot <strong class="font-mono">${escapeHtml(fb.lot_number)}</strong> (${escapeHtml(fb.variety_code)})</span>
                        <span class="text-slate-800">&bull; ${escapeHtml(fb.issue_type)}</span>
                      </div>
                      <span class="px-2 py-0.5 rounded-full font-bold bg-amber-100 text-amber-900">
                        ${escapeHtml(fb.status)}
                      </span>
                    </div>
                  `).join('')}
                </div>
              </div>
            `
          : '';

        document.getElementById('area-batch-trace-output').innerHTML = `
          <div class="space-y-3.5 tabular-nums">
            <div class="flex flex-wrap items-center justify-between gap-2 bg-slate-50 rounded-xl border border-slate-200 px-4 py-3">
              <div>
                <div class="text-sm font-extrabold text-slate-900">${escapeHtml(brgy.barangay_name)}</div>
                <div class="text-xs text-slate-500">
                  Dominant Ecosystem: <strong class="text-slate-700">${escapeHtml(brgy.dominant_ecosystem || 'N/A')}</strong>
                  &bull; Rice Area: <strong class="text-slate-700">${Number(brgy.total_rice_ha || 0).toFixed(2)} ha</strong>
                </div>
              </div>
              <div class="flex items-center gap-4 text-xs">
                <div><span class="text-slate-500">Bags Distributed:</span> <strong class="text-slate-900">${totalBags}</strong></div>
                <div><span class="text-slate-500">Area Covered:</span> <strong class="text-slate-900">${totalArea.toFixed(2)} ha</strong></div>
              </div>
            </div>

            <div class="overflow-x-auto rounded-xl border border-slate-200">
              <table class="w-full text-left border-collapse">
                <thead class="bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-500">
                  <tr>
                    <th class="py-2.5 px-3">Lot Number</th>
                    <th class="py-2.5 px-3">Variety</th>
                    <th class="py-2.5 px-3">Class</th>
                    <th class="py-2.5 px-3 text-right">Bags</th>
                    <th class="py-2.5 px-3 text-right">Area</th>
                    <th class="py-2.5 px-3">Batch Status</th>
                    <th class="py-2.5 px-3 text-right">Action</th>
                  </tr>
                </thead>
                <tbody>${seedRowsHtml}</tbody>
              </table>
            </div>

            ${feedbackHtml}
          </div>
        `;
      } catch (err) {
        renderAreaBatchTraceError('Network or server error while loading area seed trace.');
      }
    }

    function traceSpecificLot(lotNumber) {
      const input = document.getElementById('trace-lot-input');
      if (input) input.value = lotNumber;
      runBatchInvestigationTrace();
    }

    async function runBatchInvestigationTrace() {
      const input = document.getElementById('trace-lot-input');
      const lotNumber = input ? input.value.trim() : '';
      if (!lotNumber) {
        renderAreaBatchTraceError('Please enter or select a seed lot number first.');
        return;
      }

      renderAreaBatchTraceLoading(`batch investigation for ${lotNumber}`);

      try {
        const res = await fetch(`api_batch_area_trace.php?lot_number=${encodeURIComponent(lotNumber)}`);
        const data = await res.json();
        if (!res.ok || data.error) {
          renderAreaBatchTraceError(data.error || 'Failed to load batch investigation trace.');
          return;
        }

        const batch = data.batch || {};
        const areas = Array.isArray(data.affected_areas) ? data.affected_areas : [];
        const reports = Array.isArray(data.feedback_reports) ? data.feedback_reports : [];
        const tests = Array.isArray(data.viability_history) ? data.viability_history : [];

        const areaRowsHtml = areas.length
          ? areas.map((a) => `
              <tr class="border-t border-slate-100">
                <td class="py-2 px-3 text-xs font-bold text-slate-900">${escapeHtml(a.barangay_name)}</td>
                <td class="py-2 px-3 text-xs text-slate-600">${escapeHtml(a.dominant_ecosystem || 'N/A')}</td>
                <td class="py-2 px-3 text-xs text-slate-700 text-right">${Number(a.farmers_served || 0)}</td>
                <td class="py-2 px-3 text-xs font-bold text-slate-900 text-right">${Number(a.bags_released || 0)}</td>
                <td class="py-2 px-3 text-xs text-slate-700 text-right">${Number(a.area_covered_ha || 0).toFixed(2)} ha</td>
              </tr>
            `).join('')
          : `
              <tr>
                <td colspan="5" class="py-4 px-3 text-center text-xs text-slate-500">
                  No barangay distributions recorded yet for this lot.
                </td>
              </tr>
            `;

        const reportsHtml = reports.length
          ? reports.map((r) => `
              <div class="rounded-lg border border-slate-200 bg-white p-3 text-xs space-y-1">
                <div class="flex items-center justify-between gap-2">
                  <span class="font-mono font-bold text-slate-900">${escapeHtml(r.report_code)} &mdash; ${escapeHtml(r.barangay_name)}</span>
                  <span class="px-2 py-0.5 rounded-full font-bold bg-amber-100 text-amber-900">${escapeHtml(r.status)}</span>
                </div>
                <div class="text-slate-700">
                  <strong>Issue:</strong> ${escapeHtml(r.issue_type)} &bull;
                  <strong>Affected:</strong> ${Number(r.affected_bags || 0)} bags / ${Number(r.affected_area_ha || 0).toFixed(2)} ha &bull;
                  <strong>Observed:</strong> ${escapeHtml(r.observation_date || 'N/A')}
                </div>
                <div class="text-slate-600">${escapeHtml(r.details || '')}</div>
              </div>
            `).join('')
          : `<div class="text-xs text-slate-500">No barangay non-germination/field reports logged for this lot.</div>`;

        const latestTest = tests.length ? tests[0] : null;
        const germVal = batch.latest_germination_pct ?? latestTest?.germination_pct;
        const moistVal = batch.latest_moisture_pct ?? latestTest?.moisture_content_pct;

        document.getElementById('area-batch-trace-output').innerHTML = `
          <div class="space-y-4 tabular-nums">
            <div class="rounded-xl border border-slate-200 bg-slate-50 p-4 flex flex-wrap items-center justify-between gap-3">
              <div>
                <div class="text-xs font-bold uppercase tracking-wider text-slate-500">Seed Batch / Lot</div>
                <div class="text-base font-extrabold text-slate-900 font-mono">
                  ${escapeHtml(batch.lot_number)}
                  <span class="font-sans text-xs font-semibold text-slate-600 ml-1">
                    (${escapeHtml(batch.variety_code)} &bull; ${escapeHtml(batch.seed_class)})
                  </span>
                </div>
                <div class="text-xs text-slate-500 mt-0.5">
                  Warehouse: <strong class="text-slate-700">${escapeHtml(batch.warehouse_location || 'N/A')}</strong> &bull;
                  Remaining: <strong class="text-slate-700">${Number(batch.bags_remaining || 0)}</strong> / ${Number(batch.bags_received || 0)} bags
                </div>
              </div>
              <div class="flex flex-wrap items-center gap-3 text-xs">
                <div class="bg-white border border-slate-200 rounded-lg px-3 py-2">
                  <div class="text-slate-400 text-[10px] uppercase font-bold">Germination</div>
                  <div class="font-bold text-slate-900">${germVal !== null && germVal !== undefined ? `${Number(germVal).toFixed(1)}%` : 'N/A'}</div>
                </div>
                <div class="bg-white border border-slate-200 rounded-lg px-3 py-2">
                  <div class="text-slate-400 text-[10px] uppercase font-bold">Moisture</div>
                  <div class="font-bold text-slate-900">${moistVal !== null && moistVal !== undefined ? `${Number(moistVal).toFixed(1)}%` : 'N/A'}</div>
                </div>
                <span class="px-2.5 py-1 rounded-full font-bold bg-emerald-100 text-emerald-900">
                  ${escapeHtml(batch.viability_status || 'Unknown')}
                </span>
              </div>
            </div>

            <div>
              <div class="text-xs font-bold uppercase tracking-wider text-slate-600 mb-2">
                Barangays That Received This Batch (${areas.length})
              </div>
              <div class="overflow-x-auto rounded-xl border border-slate-200">
                <table class="w-full text-left border-collapse">
                  <thead class="bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-500">
                    <tr>
                      <th class="py-2 px-3">Barangay</th>
                      <th class="py-2 px-3">Ecosystem</th>
                      <th class="py-2 px-3 text-right">Farmers</th>
                      <th class="py-2 px-3 text-right">Bags Released</th>
                      <th class="py-2 px-3 text-right">Area Covered</th>
                    </tr>
                  </thead>
                  <tbody>${areaRowsHtml}</tbody>
                </table>
              </div>
            </div>

            <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-3.5 space-y-2">
              <div class="text-xs font-bold uppercase tracking-wider text-slate-700">
                Linked Field Feedback Reports (${reports.length})
              </div>
              <div class="space-y-2">${reportsHtml}</div>
            </div>
          </div>
        `;
      } catch (err) {
        renderAreaBatchTraceError('Network or server error while tracing seed batch.');
      }
    }

    function clearTrace() {
      const input = document.getElementById('trace-input');
      const out = document.getElementById('trace-results');
      if (input) input.value = '';
      if (out) out.innerHTML = '<p class="text-xs text-slate-400 italic">Enter a search query above to inspect seed distribution and lot lineage.</p>';
    }

    async function runTrace() {
      const input = document.getElementById('trace-input');
      const out = document.getElementById('trace-results');
      const q = input ? input.value.trim() : '';
      if (!q || !out) return;

      out.innerHTML = '<div class="text-xs text-slate-500">Searching records...</div>';
      try {
        const res = await fetch(`api_admin_command.php?action=trace&q=${encodeURIComponent(q)}`);
        const data = await res.json();
        const rows = Array.isArray(data.results) ? data.results : [];
        if (!rows.length) {
          out.innerHTML = '<div class="text-xs text-slate-500">No matching distribution or lot records found.</div>';
          return;
        }
        out.innerHTML = rows.map((r) => `
          <div class="p-3 rounded-xl border border-slate-200 bg-slate-50/70 text-xs flex flex-wrap items-center justify-between gap-2 tabular-nums">
            <div>
              <span class="font-mono font-bold text-slate-900">${escapeHtml(r.distribution_code || r.lot_number || 'Record')}</span>
              <span class="text-slate-700">&bull; Lot <strong class="font-mono">${escapeHtml(r.lot_number || '')}</strong></span>
              <span class="text-slate-600">&bull; ${escapeHtml(r.farmer_name || r.rsbsa_number || '')}</span>
            </div>
            <div class="text-slate-700 font-semibold">${Number(r.bags_released || 0)} bags &bull; ${Number(r.area_covered_ha || 0).toFixed(2)} ha</div>
          </div>
        `).join('');
      } catch (e) {
        out.innerHTML = '<div class="text-xs text-red-600">Trace lookup failed.</div>';
      }
    }

    function resolveUnitCost(row) {
      const explicit = Number(row.unit_cost || row.unit_cost_php || 0);
      if (explicit > 0) return explicit;
      const seedClass = String(row.seed_class || '').toLowerCase();
      return seedClass.includes('hybrid') ? 5000 : 1280;
    }

    function updateFinancialSummaryBars() {
      const d = Number(lastFinancialData.disbursed || 0);
      const s = Number(lastFinancialData.stock || 0);
      const total = d + s;

      const dPct = total > 0 ? (d / total) * 100 : 0;
      const sPct = total > 0 ? (s / total) * 100 : 0;

      const dShare = document.getElementById('fin-disbursed-share');
      const sShare = document.getElementById('fin-stock-share');
      const dBar = document.getElementById('fin-disbursed-bar');
      const sBar = document.getElementById('fin-stock-bar');
      const cDisb = document.getElementById('fin-combo-disb-seg');
      const cStock = document.getElementById('fin-combo-stock-seg');
      const totBagsEl = document.getElementById('fin-summary-total-bags');
      const hSplit = document.getElementById('fin-hybrid-split');
      const iSplit = document.getElementById('fin-inbred-split');
      const riskNote = document.getElementById('fin-at-risk-note');

      if (dShare) dShare.textContent = `${dPct.toFixed(1)}%`;
      if (sShare) sShare.textContent = `${sPct.toFixed(1)}%`;
      if (dBar) dBar.style.width = `${Math.min(100, Math.max(0, dPct)).toFixed(1)}%`;
      if (sBar) sBar.style.width = `${Math.min(100, Math.max(0, sPct)).toFixed(1)}%`;
      if (cDisb) cDisb.style.width = `${Math.min(100, Math.max(0, dPct)).toFixed(1)}%`;
      if (cStock) cStock.style.width = `${Math.min(100, Math.max(0, sPct)).toFixed(1)}%`;

      if (totBagsEl) {
        const combBags = Number(lastFinancialData.disbursedBags || 0) + Number(lastFinancialData.stockBags || 0);
        totBagsEl.textContent = `${combBags.toLocaleString()} total bags accounted`;
      }
      if (hSplit) {
        hSplit.textContent = `Disbursed: ${formatPeso(lastFinancialData.hybridDisbursed)} \u2022 Stock: ${formatPeso(lastFinancialData.hybridStock)}`;
      }
      if (iSplit) {
        iSplit.textContent = `Disbursed: ${formatPeso(lastFinancialData.inbredDisbursed)} \u2022 Stock: ${formatPeso(lastFinancialData.inbredStock)}`;
      }
      if (riskNote) {
        riskNote.textContent = `At-risk stock: ${formatPeso(lastFinancialData.atRiskStockValue)}`;
      }
    }

    async function refreshAll(showToast = false) {
      if (isSyncing) return;
      isSyncing = true;

      const season = document.getElementById('season-filter')?.value || 'All';
      const icon = document.getElementById('refresh-icon');
      const btnRefresh = document.getElementById('btn-refresh');
      if (icon) icon.classList.add('animate-spin');
      if (btnRefresh) btnRefresh.disabled = true;

      const labelText = season === 'All' ? 'All Seasons' : season;
      const dLabel = document.getElementById('kpi-disbursed-label');
      const ovNote = document.getElementById('overview-season-note');
      const finNote = document.getElementById('fin-season-note');
      if (dLabel) dLabel.textContent = `Disbursed Value (${season === 'All' ? 'All' : season.replace(' Season', '')})`;
      if (ovNote) ovNote.textContent = `Filtered by: ${labelText}`;
      if (finNote) finNote.textContent = `Season scope: ${labelText}`;

      try {
        const res = await fetch(`api_admin_command.php?season=${encodeURIComponent(season)}`);
        const data = await res.json();
        if (!res.ok || data.error) {
          throw new Error(data.error || 'Failed to sync dashboard data.');
        }

        const finRows = Array.isArray(data.financial_report) ? data.financial_report : [];
        const batchList = Array.isArray(data.batches) ? data.batches : [];
        const distList = Array.isArray(data.distributions) ? data.distributions : [];

        const issuedByLot = new Map();
        distList.forEach((d) => {
          const lot = String(d.lot_number || '');
          if (!lot) return;
          const bags = Number(d.bags_released ?? d.bags_distributed ?? d.quantity_bags ?? 0);
          issuedByLot.set(lot, (issuedByLot.get(lot) || 0) + bags);
        });

        let disbursedTotal = 0;
        let stockTotal = 0;
        let hybridDisbursed = 0;
        let inbredDisbursed = 0;
        let hybridStock = 0;
        let inbredStock = 0;
        let disbursedBags = 0;
        let stockBags = 0;
        let atRiskStockValue = 0;
        let lotRows = [];

        if (finRows.length) {
          finRows.forEach((r) => {
            const unitCost = resolveUnitCost(r);
            const rawDisb = Number(r.disbursed_subsidy_value_php ?? r.disbursed_value_php ?? 0);
            const rawStock = Number(r.remaining_stock_value_php ?? r.stock_value_php ?? 0);
            const lotKey = String(r.lot_number || '');
            const bRem = Number(r.bags_remaining ?? r.remaining_bags ?? (unitCost > 0 ? Math.round(rawStock / unitCost) : 0));
            const bIssued = Number(
              r.bags_disbursed ?? r.bags_released ?? r.bags_distributed ??
              (issuedByLot.get(lotKey) ?? (unitCost > 0 ? Math.round(rawDisb / unitCost) : 0))
            );
            const dVal = rawDisb > 0 ? rawDisb : (bIssued * unitCost);
            const sVal = rawStock > 0 ? rawStock : (bRem * unitCost);
            const seedClass = String(r.seed_class || '');
            const statusStr = String(r.viability_status || 'Monitored');

            disbursedTotal += dVal;
            stockTotal += sVal;
            disbursedBags += bIssued;
            stockBags += bRem;

            if (statusStr.toLowerCase().includes('quarantin') || statusStr.toLowerCase().includes('retest')) {
              atRiskStockValue += sVal;
            }

            if (seedClass.toLowerCase().includes('hybrid')) {
              hybridDisbursed += dVal;
              hybridStock += sVal;
            } else {
              inbredDisbursed += dVal;
              inbredStock += sVal;
            }

            if (r.lot_number) {
              lotRows.push({
                lot_number: r.lot_number,
                variety_code: r.variety_code || '',
                seed_class: seedClass,
                unit_cost: unitCost,
                bags_issued: bIssued,
                disbursed_value: dVal,
                bags_remaining: bRem,
                stock_value: sVal,
                viability_status: statusStr,
              });
            }
          });
        }

        if (!lotRows.length && batchList.length) {
          lotRows = batchList.map((b) => {
            const unitCost = resolveUnitCost(b);
            const bagsRem = Number(b.bags_remaining || 0);
            const bagsIssued = issuedByLot.get(String(b.lot_number || '')) || 0;
            const dVal = bagsIssued * unitCost;
            const sVal = bagsRem * unitCost;
            const seedClass = String(b.seed_class || '');
            const statusStr = String(b.viability_status || 'Monitored');

            disbursedTotal += dVal;
            stockTotal += sVal;
            disbursedBags += bagsIssued;
            stockBags += bagsRem;

            if (statusStr.toLowerCase().includes('quarantin') || statusStr.toLowerCase().includes('retest')) {
              atRiskStockValue += sVal;
            }

            if (seedClass.toLowerCase().includes('hybrid')) {
              hybridDisbursed += dVal;
              hybridStock += sVal;
            } else {
              inbredDisbursed += dVal;
              inbredStock += sVal;
            }

            return {
              lot_number: b.lot_number || '',
              variety_code: b.variety_code || '',
              seed_class: seedClass,
              unit_cost: unitCost,
              bags_issued: bagsIssued,
              disbursed_value: dVal,
              bags_remaining: bagsRem,
              stock_value: sVal,
              viability_status: statusStr,
            };
          });
        }

        lastFinancialData = {
          disbursed: disbursedTotal,
          stock: stockTotal,
          hybridDisbursed,
          inbredDisbursed,
          hybridStock,
          inbredStock,
          disbursedBags,
          stockBags,
          atRiskStockValue,
          lotRows,
        };

        const retestCount = batchList.filter((b) => {
          const status = String(b.viability_status || '').toLowerCase();
          const days = Number(b.days_until_due ?? 999);
          return status.includes('retest') || status.includes('quarantin') || days <= 14;
        }).length;

        lastClusterRows = Array.isArray(data.cluster_status) ? data.cluster_status : [];
        lastAuditRows = Array.isArray(data.audit_log) ? data.audit_log : [];

        const varCount = lastClusterRows.filter((c) => Number(c.variance_flag || 0) === 1).length;

        document.getElementById('kpi-disbursed').textContent = formatPeso(lastFinancialData.disbursed);
        document.getElementById('kpi-stock').textContent = formatPeso(lastFinancialData.stock);
        document.getElementById('kpi-batch-count').textContent = `${batchList.length} seed lots monitored`;
        document.getElementById('kpi-retests').textContent = String(retestCount + varCount);
        document.getElementById('kpi-variance-sub').textContent = `${varCount} cluster/override variances \u2022 ${retestCount} retest/quarantine watch`;

        document.getElementById('fin-summary-disbursed').textContent = formatPeso(lastFinancialData.disbursed);
        document.getElementById('fin-summary-disbursed-bags').textContent = `${lastFinancialData.disbursedBags.toLocaleString()} bags issued`;
        document.getElementById('fin-summary-stock').textContent = formatPeso(lastFinancialData.stock);
        document.getElementById('fin-summary-stock-bags').textContent = `${lastFinancialData.stockBags.toLocaleString()} bags on hand`;
        document.getElementById('fin-summary-total').textContent = formatPeso(lastFinancialData.disbursed + lastFinancialData.stock);
        updateFinancialSummaryBars();

        const vAlerts = Array.isArray(data.variance_alerts) ? data.variance_alerts : [];
        const pAlerts = Array.isArray(data.pending_alerts) ? data.pending_alerts : [];
        const combinedAlerts = [
          ...vAlerts.map((a) => a.message || a.type || ''),
          ...pAlerts.map((n) => n.message_body || ''),
        ].filter(Boolean);

        const badge = document.getElementById('alert-badge');
        const alertsList = document.getElementById('alerts-list');
        if (badge) badge.textContent = `Alerts: ${combinedAlerts.length}`;
        if (alertsList) {
          alertsList.innerHTML = combinedAlerts.length
            ? combinedAlerts.map((msg) => `<li>${escapeHtml(msg)}</li>`).join('')
            : '<li>No active variance or viability alerts for the selected season.</li>';
        }

        renderCharts();
        renderFinancialLedgerTable();
        renderClusterSummaryAndTable();
        renderAuditTable();
        await loadStatusReport(false);
        await loadGovernanceState();

        if (showToast) {
          showBanner(`Synced OMAg Labo command data (${labelText}).`, 'success');
        }
      } catch (e) {
        updateFinancialSummaryBars();
        renderCharts();
        renderFinancialLedgerTable();
        renderClusterSummaryAndTable();
        await loadStatusReport(false);
        if (showToast) {
          showBanner(e.message || 'Could not reach api_admin_command.php.', 'warn');
        }
      } finally {
        isSyncing = false;
        if (icon) icon.classList.remove('animate-spin');
        if (btnRefresh) btnRefresh.disabled = false;
      }
    }

    async function runAlertScan() {
      const btn = document.getElementById('btn-scan');
      if (btn) btn.disabled = true;
      try {
        const res = await fetch('api_admin_command.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ action: 'scan_alerts', csrf_token: CSRF_TOKEN }),
        });
        const data = await res.json();
        await refreshAll(false);
        const panel = document.getElementById('alerts-panel');
        if (panel) panel.classList.remove('hidden');
        showBanner(data.message || 'Alert scan completed.', 'info');
      } catch (e) {
        await refreshAll(false);
        showBanner('Alert scan refreshed current dashboard alerts.', 'info');
      } finally {
        if (btn) btn.disabled = false;
      }
    }

    document.addEventListener('DOMContentLoaded', () => {
      const hashTab = (window.location.hash || '').replace(/^#/, '');
      const startingTab = TAB_TITLES[hashTab] ? hashTab : INITIAL_TAB;
      switchTab(startingTab);
      refreshAll(false);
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