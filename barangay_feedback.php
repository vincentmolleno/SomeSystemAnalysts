<?php
declare(strict_types=1);

session_start();
require_once __DIR__ . '/db.php';

if (empty($_SESSION['brgy_feedback_csrf'])) {
    $_SESSION['brgy_feedback_csrf'] = bin2hex(random_bytes(32));
}

$barangays = [];
$batches   = [];
$loadError = '';

try {
    $barangays = $pdo->query("
        SELECT id, barangay_name
        FROM barangays
        ORDER BY barangay_name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $batches = $pdo->query("
        SELECT sb.id, sb.lot_number, vc.variety_code, vc.seed_class
        FROM seed_batches sb
        JOIN variety_catalog vc ON vc.id = sb.variety_id
        ORDER BY sb.lot_number ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Barangay feedback lookup error: ' . $e->getMessage());
    $loadError = 'Unable to load barangay or seed batch lists. Please verify the database connection.';
}

$submitSuccess = '';
$createdCode   = '';
$submitError   = '';
$statusResult  = null;
$lookupError   = '';
$lookupCode    = '';

$old = [
    'barangay_id'             => 0,
    'cropping_season'         => 'Wet Season',
    'batch_id'                => 0,
    'trace_code'              => '',
    'issue_type'              => 'No Germination',
    'estimated_emergence_pct' => '',
    'affected_bags'           => '0',
    'affected_area_ha'        => '0.00',
    'sowing_date'             => '',
    'observation_date'        => date('Y-m-d'),
    'reported_by_name'        => '',
    'reported_by_role'        => 'Barangay Council / BAWAC',
    'contact_info'            => '',
    'details'                 => '',
];

// Handle status lookup by report code
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['check_code'])) {
    $lookupCode = strtoupper(trim((string)$_GET['check_code']));
    if ($lookupCode === '') {
        $lookupError = 'Please enter a report reference code (e.g., FDB-2026-A1B2).';
    } else {
        try {
            $q = $pdo->prepare("
                SELECT
                    f.report_code,
                    b.barangay_name,
                    sb.lot_number,
                    vc.variety_code,
                    vc.seed_class,
                    f.reported_by_name,
                    f.reported_by_role,
                    f.cropping_season,
                    f.issue_type,
                    f.estimated_emergence_pct,
                    f.affected_bags,
                    f.affected_area_ha,
                    f.sowing_date,
                    f.observation_date,
                    f.status,
                    f.review_notes,
                    f.updated_at
                FROM seed_field_feedback f
                JOIN barangays b ON b.id = f.barangay_id
                JOIN seed_batches sb ON sb.id = f.batch_id
                JOIN variety_catalog vc ON vc.id = sb.variety_id
                WHERE UPPER(f.report_code) = :code
                LIMIT 1
            ");
            $q->execute(['code' => $lookupCode]);
            $statusResult = $q->fetch(PDO::FETCH_ASSOC);
            if (!$statusResult) {
                $lookupError = 'No report found with reference code "' . $lookupCode . '".';
            }
        } catch (Throwable $e) {
            error_log('Feedback status lookup error: ' . $e->getMessage());
            $lookupError = 'Could not look up report status right now.';
        }
    }
}

// Handle new barangay feedback submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_feedback'])) {
    $token        = (string)($_POST['csrf_token'] ?? '');
    $honeypot     = trim((string)($_POST['website_url'] ?? ''));
    $barangayId   = (int)($_POST['barangay_id'] ?? 0);
    $batchId      = (int)($_POST['batch_id'] ?? 0);
    $traceCode    = strtoupper(trim((string)($_POST['trace_code'] ?? '')));
    $reporterName = trim((string)($_POST['reported_by_name'] ?? ''));
    $reporterRole = trim((string)($_POST['reported_by_role'] ?? 'Barangay Council / BAWAC'));
    $contactInfo  = trim((string)($_POST['contact_info'] ?? ''));
    $season       = trim((string)($_POST['cropping_season'] ?? 'Wet Season'));
    $issueType    = trim((string)($_POST['issue_type'] ?? 'No Germination'));
    $emergenceRaw = trim((string)($_POST['estimated_emergence_pct'] ?? ''));
    $bagsRaw      = trim((string)($_POST['affected_bags'] ?? '0'));
    $areaRaw      = trim((string)($_POST['affected_area_ha'] ?? '0'));
    $sowingDate   = trim((string)($_POST['sowing_date'] ?? ''));
    $obsDate      = trim((string)($_POST['observation_date'] ?? date('Y-m-d')));
    $details      = trim((string)($_POST['details'] ?? ''));
    $distId       = null;

    $emergencePct = null;
    $emergenceValid = true;
    if ($emergenceRaw !== '') {
        if (!is_numeric($emergenceRaw) || (float)$emergenceRaw < 0 || (float)$emergenceRaw > 100) {
            $emergenceValid = false;
        } else {
            $emergencePct = round((float)$emergenceRaw, 2);
        }
    }

    $affectedBags = is_numeric($bagsRaw) ? max(0, (int)$bagsRaw) : -1;
    $affectedHa   = is_numeric($areaRaw) ? max(0.0, round((float)$areaRaw, 2)) : -1.0;

    $old = [
        'barangay_id'             => $barangayId,
        'cropping_season'         => $season,
        'batch_id'                => $batchId,
        'trace_code'              => $traceCode,
        'issue_type'              => $issueType,
        'estimated_emergence_pct' => $emergenceRaw,
        'affected_bags'           => $affectedBags >= 0 ? (string)$affectedBags : '0',
        'affected_area_ha'        => $affectedHa >= 0 ? number_format($affectedHa, 2, '.', '') : '0.00',
        'sowing_date'             => $sowingDate,
        'observation_date'        => $obsDate !== '' ? $obsDate : date('Y-m-d'),
        'reported_by_name'        => $reporterName,
        'reported_by_role'        => $reporterRole,
        'contact_info'            => $contactInfo,
        'details'                 => $details,
    ];

    if (!hash_equals($_SESSION['brgy_feedback_csrf'], $token) || $honeypot !== '') {
        $submitError = 'Invalid form submission. Please refresh and try again.';
    } elseif (!$emergenceValid) {
        $submitError = 'Estimated sprout percentage must be a number between 0 and 100.';
    } elseif ($affectedBags < 0 || $affectedHa < 0) {
        $submitError = 'Affected bags and affected area must be zero or greater.';
    } else {
        try {
            if ($traceCode !== '') {
                $dStmt = $pdo->prepare("
                    SELECT sd.id, sd.batch_id, f.barangay_id
                    FROM seed_distributions sd
                    LEFT JOIN farmers f ON f.id = sd.farmer_id
                    WHERE UPPER(sd.distribution_code) = :code
                    LIMIT 1
                ");
                $dStmt->execute(['code' => $traceCode]);
                $dRow = $dStmt->fetch(PDO::FETCH_ASSOC);
                if (!$dRow) {
                    $submitError = 'Trace / Distribution Code "' . $traceCode . '" was not found. Leave it blank or check your release slip.';
                } else {
                    $distId = (int)$dRow['id'];
                    if ($batchId <= 0 && !empty($dRow['batch_id'])) {
                        $batchId = (int)$dRow['batch_id'];
                        $old['batch_id'] = $batchId;
                    }
                    if ($barangayId <= 0 && !empty($dRow['barangay_id'])) {
                        $barangayId = (int)$dRow['barangay_id'];
                        $old['barangay_id'] = $barangayId;
                    }
                }
            }

            if ($submitError === '') {
                if ($barangayId <= 0 || $batchId <= 0 || $reporterName === '' || $details === '') {
                    $submitError = 'Please select your Barangay, select a Seed Lot (or enter a valid Trace Code), and enter your name and field details.';
                } elseif ($sowingDate !== '' && $obsDate !== '' && $sowingDate > $obsDate) {
                    $submitError = 'Observation date cannot be earlier than the sowing date.';
                } else {
                    $allowedIssues = ['No Germination', 'Poor Germination', 'Patchy Emergence', 'Seedling Die-Off'];
                    $safeIssue  = in_array($issueType, $allowedIssues, true) ? $issueType : 'No Germination';
                    $safeSeason = in_array($season, ['Wet Season', 'Dry Season'], true) ? $season : 'Wet Season';

                    $checkCodeStmt = $pdo->prepare("SELECT 1 FROM seed_field_feedback WHERE report_code = :code LIMIT 1");
                    $code = '';
                    for ($attempt = 0; $attempt < 6; $attempt++) {
                        $candidate = 'FDB-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(2)));
                        $checkCodeStmt->execute(['code' => $candidate]);
                        if (!$checkCodeStmt->fetchColumn()) {
                            $code = $candidate;
                            break;
                        }
                    }
                    if ($code === '') {
                        $code = 'FDB-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));
                    }

                    $ins = $pdo->prepare("
                        INSERT INTO seed_field_feedback (
                            report_code, barangay_id, distribution_id, batch_id,
                            reported_by_name, reported_by_role, contact_info, cropping_season,
                            issue_type, estimated_emergence_pct, affected_bags, affected_area_ha,
                            sowing_date, observation_date, details, status
                        ) VALUES (
                            :code, :brgy, :dist_id, :batch_id,
                            :rep_name, :rep_role, :contact, :season,
                            :issue_type, :emerg_pct, :bags, :area_ha,
                            :sow_date, :obs_date, :details, 'Open'
                        )
                    ");
                    $ins->execute([
                        'code'       => $code,
                        'brgy'       => $barangayId,
                        'dist_id'    => $distId,
                        'batch_id'   => $batchId,
                        'rep_name'   => $reporterName,
                        'rep_role'   => $reporterRole !== '' ? $reporterRole : 'Barangay Council / BAWAC',
                        'contact'    => $contactInfo !== '' ? $contactInfo : null,
                        'season'     => $safeSeason,
                        'issue_type' => $safeIssue,
                        'emerg_pct'  => $emergencePct,
                        'bags'       => $affectedBags,
                        'area_ha'    => $affectedHa,
                        'sow_date'   => $sowingDate !== '' ? $sowingDate : null,
                        'obs_date'   => $obsDate !== '' ? $obsDate : date('Y-m-d'),
                        'details'    => $details,
                    ]);

                    $_SESSION['brgy_feedback_csrf'] = bin2hex(random_bytes(32));
                    $createdCode   = $code;
                    $submitSuccess = 'Your report has been submitted to OMAg Labo. Save your reference code to track verification.';
                    $old['trace_code'] = '';
                    $old['details'] = '';
                    $old['estimated_emergence_pct'] = '';
                    $old['affected_bags'] = '0';
                    $old['affected_area_ha'] = '0.00';
                }
            }
        } catch (Throwable $e) {
            error_log('Barangay feedback insert error: ' . $e->getMessage());
            $submitError = 'Unable to save report right now. Please try again.';
        }
    }
}

function feedbackStatusBadge(string $status): string
{
    return match ($status) {
        'Resolved', 'Resolved / Closed', 'Closed' => 'bg-emerald-100 text-emerald-900 border border-emerald-200',
        'Retest Triggered', 'Quarantined'          => 'bg-red-100 text-red-800 border border-red-200',
        'Under Investigation', 'Inspection Requested' => 'bg-amber-100 text-amber-900 border border-amber-200',
        'Assigned'                                  => 'bg-indigo-100 text-indigo-900 border border-indigo-200',
        default                                     => 'bg-sky-100 text-sky-900 border border-sky-200',
    };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Barangay Seed Feedback — OMAg Labo</title>
  <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-slate-100 text-slate-800 antialiased">
  <!-- Header -->
  <header class="bg-emerald-950 text-white border-b border-emerald-900">
    <div class="max-w-5xl mx-auto px-4 sm:px-6 py-4 flex flex-wrap items-center justify-between gap-3">
      <div class="flex items-center gap-3.5">
        <div class="w-11 h-11 rounded-xl bg-white p-1.5 flex items-center justify-center shadow shrink-0 overflow-hidden">
          <img
            src="omag_logo.jpg"
            alt="OMAg Labo"
            class="w-full h-full object-contain"
            onerror="this.classList.add('hidden'); this.nextElementSibling.classList.remove('hidden');"
          />
          <span class="hidden text-emerald-950 font-black text-xs">OMAg</span>
        </div>
        <div>
          <div class="text-[11px] font-bold uppercase tracking-widest text-amber-300">Municipality of Labo</div>
          <div class="text-base sm:text-lg font-extrabold leading-tight">OMAg Labo — Barangay Seed Feedback</div>
        </div>
      </div>

      <a href="login.php" class="px-3.5 py-2 rounded-lg bg-emerald-900 hover:bg-emerald-800 border border-emerald-700/80 text-xs font-semibold text-emerald-100 transition">
        &larr; Staff Sign In
      </a>
    </div>
  </header>

  <main class="max-w-5xl mx-auto px-4 sm:px-6 py-6 sm:py-8 grid grid-cols-1 lg:grid-cols-12 gap-6">
    <!-- Left Column: Submit Field Feedback -->
    <section class="lg:col-span-8 bg-white rounded-2xl border border-slate-200 shadow-sm p-6 sm:p-7 space-y-5">
      <div>
        <h1 class="text-xl font-extrabold text-slate-900">Report Seed Germination or Emergence Issue</h1>
        <p class="text-xs sm:text-sm text-slate-500 mt-1">
          Submit a field report if distributed palay seeds did not germinate or showed poor emergence. No staff login is required.
        </p>
      </div>

      <?php if ($loadError !== ''): ?>
        <div class="bg-red-50 border border-red-200 text-red-700 rounded-xl px-4 py-3 text-xs font-semibold">
          <?= htmlspecialchars($loadError) ?>
        </div>
      <?php endif; ?>

      <?php if ($submitError !== ''): ?>
        <div class="bg-red-50 border border-red-200 text-red-700 rounded-xl px-4 py-3 text-xs sm:text-sm font-semibold" role="alert">
          <?= htmlspecialchars($submitError) ?>
        </div>
      <?php endif; ?>

      <?php if ($submitSuccess !== ''): ?>
        <div class="bg-emerald-50 border border-emerald-300 text-emerald-950 rounded-xl p-4 space-y-2" role="status">
          <div class="text-sm font-bold text-emerald-900">Report Submitted</div>
          <p class="text-xs text-emerald-800"><?= htmlspecialchars($submitSuccess) ?></p>
          <div class="pt-1 flex flex-wrap items-center gap-2">
            <span class="text-xs font-semibold text-slate-600">Reference Code:</span>
            <span id="created-code-text" class="font-mono text-sm font-extrabold bg-white border border-emerald-300 px-2.5 py-1 rounded-lg text-emerald-900">
              <?= htmlspecialchars($createdCode) ?>
            </span>
            <button type="button" id="copy-code-btn" onclick="copyReportCode()" class="text-xs font-bold px-2.5 py-1 rounded-lg bg-emerald-900 text-white hover:bg-emerald-800 transition cursor-pointer">
              Copy Code
            </button>
            <a href="barangay_feedback.php?check_code=<?= urlencode($createdCode) ?>" class="text-xs font-bold text-emerald-900 underline ml-1">
              Track Now &rarr;
            </a>
          </div>
        </div>
      <?php endif; ?>

      <form method="POST" action="barangay_feedback.php" class="space-y-4">
        <input type="hidden" name="submit_feedback" value="1" />
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['brgy_feedback_csrf']) ?>" />
        <!-- Honeypot -->
        <div class="hidden" aria-hidden="true">
          <input type="text" name="website_url" tabindex="-1" autocomplete="off" />
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label for="barangay_id" class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">
              Barangay <span class="text-red-600">*</span>
            </label>
            <select id="barangay_id" name="barangay_id" required class="w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
              <option value="">-- Select Barangay --</option>
              <?php foreach ($barangays as $b): ?>
                <option value="<?= (int)$b['id'] ?>" <?= (int)$old['barangay_id'] === (int)$b['id'] ? 'selected' : '' ?>>
                  <?= htmlspecialchars($b['barangay_name']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div>
            <label for="cropping_season" class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">
              Cropping Season
            </label>
            <select id="cropping_season" name="cropping_season" class="w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
              <option value="Wet Season" <?= $old['cropping_season'] === 'Wet Season' ? 'selected' : '' ?>>Wet Season</option>
              <option value="Dry Season" <?= $old['cropping_season'] === 'Dry Season' ? 'selected' : '' ?>>Dry Season</option>
            </select>
          </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label for="batch_id" class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">
              Seed Lot / Variety <span class="text-slate-400 font-normal normal-case">(required if no Trace Code)</span>
            </label>
            <select id="batch_id" name="batch_id" class="w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
              <option value="">-- Select Seed Lot --</option>
              <?php foreach ($batches as $lot): ?>
                <option value="<?= (int)$lot['id'] ?>" <?= (int)$old['batch_id'] === (int)$lot['id'] ? 'selected' : '' ?>>
                  <?= htmlspecialchars($lot['lot_number'] . ' — ' . $lot['variety_code'] . ' (' . $lot['seed_class'] . ')') ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div>
            <label for="trace_code" class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">
              Trace / Release Code (Optional)
            </label>
            <input
              id="trace_code"
              name="trace_code"
              type="text"
              value="<?= htmlspecialchars($old['trace_code']) ?>"
              placeholder="e.g., DIST-2025-0001"
              class="w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm font-mono uppercase focus:outline-none focus:ring-2 focus:ring-emerald-600"
            />
          </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label for="issue_type" class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">
              Observed Problem <span class="text-red-600">*</span>
            </label>
            <select id="issue_type" name="issue_type" required class="w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600">
              <option value="No Germination" <?= $old['issue_type'] === 'No Germination' ? 'selected' : '' ?>>No Germination (Seeds did not sprout)</option>
              <option value="Poor Germination" <?= $old['issue_type'] === 'Poor Germination' ? 'selected' : '' ?>>Poor Germination (Low sprout rate)</option>
              <option value="Patchy Emergence" <?= $old['issue_type'] === 'Patchy Emergence' ? 'selected' : '' ?>>Patchy Emergence</option>
              <option value="Seedling Die-Off" <?= $old['issue_type'] === 'Seedling Die-Off' ? 'selected' : '' ?>>Seedling Die-Off</option>
            </select>
          </div>

          <div>
            <label for="estimated_emergence_pct" class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">
              Estimated Sprout % (Optional)
            </label>
            <input
              id="estimated_emergence_pct"
              name="estimated_emergence_pct"
              type="number"
              step="0.1"
              min="0"
              max="100"
              value="<?= htmlspecialchars($old['estimated_emergence_pct']) ?>"
              placeholder="e.g., 15"
              class="w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-emerald-600"
            />
          </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
          <div>
            <label for="affected_bags" class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">
              Affected Bags
            </label>
            <input id="affected_bags" name="affected_bags" type="number" min="0" value="<?= htmlspecialchars($old['affected_bags']) ?>" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-emerald-600" />
          </div>

          <div>
            <label for="affected_area_ha" class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">
              Affected Area (ha)
            </label>
            <input id="affected_area_ha" name="affected_area_ha" type="number" step="0.01" min="0" value="<?= htmlspecialchars($old['affected_area_ha']) ?>" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-emerald-600" />
          </div>

          <div>
            <label for="sowing_date" class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">
              Sowing Date
            </label>
            <input id="sowing_date" name="sowing_date" type="date" value="<?= htmlspecialchars($old['sowing_date']) ?>" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-emerald-600" />
          </div>

          <div>
            <label for="observation_date" class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">
              Observation Date <span class="text-red-600">*</span>
            </label>
            <input id="observation_date" name="observation_date" type="date" required value="<?= htmlspecialchars($old['observation_date']) ?>" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-emerald-600" />
          </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
          <div>
            <label for="reported_by_name" class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">
              Reported By (Full Name) <span class="text-red-600">*</span>
            </label>
            <input id="reported_by_name" name="reported_by_name" type="text" required value="<?= htmlspecialchars($old['reported_by_name']) ?>" placeholder="Juan Dela Cruz" class="w-full rounded-xl border border-slate-300 px-3.5 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-emerald-600" />
          </div>

          <div>
            <label for="reported_by_role" class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">
              Designation
            </label>
            <input id="reported_by_role" name="reported_by_role" type="text" value="<?= htmlspecialchars($old['reported_by_role']) ?>" class="w-full rounded-xl border border-slate-300 px-3.5 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-emerald-600" />
          </div>

          <div>
            <label for="contact_info" class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">
              Mobile Number
            </label>
            <input id="contact_info" name="contact_info" type="text" value="<?= htmlspecialchars($old['contact_info']) ?>" placeholder="09XX-XXX-XXXX" class="w-full rounded-xl border border-slate-300 px-3.5 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-emerald-600" />
          </div>
        </div>

        <div>
          <label for="details" class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">
            Field Observation &amp; Details <span class="text-red-600">*</span>
          </label>
          <textarea
            id="details"
            name="details"
            rows="3"
            required
            placeholder="Describe soaking/sowing conditions, number of affected farmers, and what was observed in the seedbed or field..."
            class="w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-emerald-600"
          ><?= htmlspecialchars($old['details']) ?></textarea>
        </div>

        <button
          type="submit"
          class="w-full sm:w-auto px-6 py-3 rounded-xl bg-emerald-800 hover:bg-emerald-900 text-white font-bold text-sm shadow-sm transition cursor-pointer"
        >
          Submit Barangay Report
        </button>
      </form>
    </section>

    <!-- Right Column: Track Existing Report -->
    <aside class="lg:col-span-4 space-y-5">
      <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-6 space-y-4">
        <div>
          <h2 class="text-base font-extrabold text-slate-900">Check Report Status</h2>
          <p class="text-xs text-slate-500 mt-0.5">Enter your reference code to check OMAg verification progress.</p>
        </div>

        <form method="GET" action="barangay_feedback.php" class="space-y-2.5">
          <input
            type="text"
            name="check_code"
            value="<?= htmlspecialchars($lookupCode) ?>"
            placeholder="e.g., FDB-2026-A1B2"
            class="w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm font-mono uppercase focus:outline-none focus:ring-2 focus:ring-emerald-600"
          />
          <button type="submit" class="w-full py-2.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold transition cursor-pointer">
            Track Report
          </button>
        </form>

        <?php if ($lookupError !== ''): ?>
          <div class="bg-red-50 border border-red-200 text-red-700 rounded-xl p-3 text-xs font-semibold">
            <?= htmlspecialchars($lookupError) ?>
          </div>
        <?php endif; ?>

        <?php if ($statusResult): ?>
          <div class="bg-slate-50 border border-slate-200 rounded-xl p-3.5 space-y-2 text-xs">
            <div class="flex items-center justify-between gap-2">
              <span class="font-mono font-bold text-slate-900"><?= htmlspecialchars($statusResult['report_code']) ?></span>
              <span class="px-2 py-0.5 rounded-full font-bold <?= feedbackStatusBadge((string)$statusResult['status']) ?>">
                <?= htmlspecialchars($statusResult['status']) ?>
              </span>
            </div>
            <div class="text-slate-700 space-y-0.5">
              <div><strong>Barangay:</strong> <?= htmlspecialchars($statusResult['barangay_name']) ?></div>
              <div><strong>Seed Lot:</strong> <span class="font-mono"><?= htmlspecialchars($statusResult['lot_number']) ?></span> (<?= htmlspecialchars($statusResult['variety_code'] . ' / ' . $statusResult['seed_class']) ?>)</div>
              <div><strong>Issue:</strong> <?= htmlspecialchars($statusResult['issue_type']) ?><?= $statusResult['estimated_emergence_pct'] !== null ? ' (' . htmlspecialchars((string)$statusResult['estimated_emergence_pct']) . '% sprout)' : '' ?></div>
              <div><strong>Impact:</strong> <?= (int)$statusResult['affected_bags'] ?> bags &bull; <?= number_format((float)$statusResult['affected_area_ha'], 2) ?> ha</div>
              <div><strong>Observed:</strong> <?= htmlspecialchars((string)$statusResult['observation_date']) ?> (<?= htmlspecialchars((string)$statusResult['cropping_season']) ?>)</div>
              <div><strong>Reported By:</strong> <?= htmlspecialchars((string)$statusResult['reported_by_name']) ?></div>
            </div>
            <?php if (!empty($statusResult['review_notes'])): ?>
              <div class="pt-1.5 border-t border-slate-200 text-slate-700">
                <strong>OMAg Notes:</strong> <?= htmlspecialchars($statusResult['review_notes']) ?>
              </div>
            <?php endif; ?>
            <?php if (!empty($statusResult['updated_at'])): ?>
              <div class="text-[11px] text-slate-400">Updated: <?= htmlspecialchars((string)$statusResult['updated_at']) ?></div>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      </div>

      <div class="bg-emerald-950 text-emerald-100 rounded-2xl p-5 text-xs space-y-2">
        <div class="font-bold text-amber-300 uppercase tracking-wider text-[11px]">Verification Process</div>
        <p class="leading-relaxed text-emerald-200">
          Submitted reports are routed to the assigned Field Technician and Seed Inspector for field inspection and BPI-NSQCS warehouse sample retesting.
        </p>
      </div>
    </aside>
  </main>

  <script>
    function copyReportCode() {
      const el = document.getElementById('created-code-text');
      const btn = document.getElementById('copy-code-btn');
      if (!el || !navigator.clipboard) return;
      navigator.clipboard.writeText(el.textContent.trim()).then(() => {
        if (btn) {
          const prev = btn.textContent;
          btn.textContent = 'Copied!';
          setTimeout(() => { btn.textContent = prev; }, 1600);
        }
      }).catch(() => {});
    }
  </script>
</body>
</html>