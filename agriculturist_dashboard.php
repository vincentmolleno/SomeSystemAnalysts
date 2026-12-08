<?php
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    session_start();
}

header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
date_default_timezone_set('Asia/Manila');

// ---- Config ---------------------------------------------------------------
$ALLOW_DEMO_SESSION = false;                 // true ONLY on a local dev machine
$OMAG_LOGO = 'omag_logo.jpg';         // put the OMAg logo here
$LGU_LOGO  = 'lgu_labo.jpg';         // put the Municipality of Labo seal here
const PASS_THRESHOLD = 85.0;                 // germination % needed to be Viable
const RETEST_WARN_DAYS = 15;                 // "due soon" window
const LOW_STOCK_BAGS = 5;                    // low-stock threshold (viable lots)

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function valid_date(string $d): bool {
    $x = DateTime::createFromFormat('Y-m-d', $d);
    return $x && $x->format('Y-m-d') === $d;
}
function logo_slot(string $src, string $alt, string $cls = 'w-9 h-9', string $fallback = 'LOGO'): string {
    return '<span class="relative inline-flex ' . $cls . ' shrink-0 items-center justify-center rounded-lg border border-dashed border-slate-400/70 bg-white/80 text-[8px] font-bold leading-tight text-slate-500 text-center overflow-hidden">'
         . h($fallback) . '<img src="' . h($src) . '" alt="' . h($alt) . '" class="absolute inset-0 h-full w-full bg-white object-contain" onerror="this.remove()"></span>';
}

// ---- Auth -----------------------------------------------------------------
if (empty($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    if ($ALLOW_DEMO_SESSION) {
        $_SESSION['logged_in'] = true;
        $_SESSION['user_id']   = 2;
        $_SESSION['full_name'] = 'OMAg Seed Coordinator';
        $_SESSION['position']  = 'Agricultural Technologist';
        $_SESSION['role']      = 'agriculturist';
    } else {
        header('Location: login.php');
        exit;
    }
}
if (!in_array($_SESSION['role'] ?? '', ['agriculturist', 'admin'], true)) {
    header('Location: login.php?error=unauthorized');
    exit;
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
function verify_csrf(): void {
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        http_response_code(403);
        die('Invalid or missing security token. Please refresh the page and try again.');
    }
}

// ---- Database -------------------------------------------------------------
try {
    $pdo = new PDO('mysql:host=localhost;dbname=seeds_labo;charset=utf8mb4', 'root', '', [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
} catch (PDOException $e) {
    error_log('Database connection failed: ' . $e->getMessage());
    die('Unable to connect to the database. Please contact the system administrator.');
}

// ---- One-time flash data (Post/Redirect/Get) -----------------------------
$allowedTabs = ['dashboard', 'viability', 'alerts', 'recommendation', 'traceability', 'feedback', 'lookup', 'reports'];
$flash_success        = $_SESSION['flash_success'] ?? '';
$flash_error          = $_SESSION['flash_error'] ?? '';
$last_release_receipt = $_SESSION['last_release_receipt'] ?? null;
$active_tab           = $_SESSION['flash_tab'] ?? 'dashboard';
unset($_SESSION['flash_success'], $_SESSION['flash_error'], $_SESSION['last_release_receipt'], $_SESSION['flash_tab']);
if (isset($_GET['tab']) && in_array($_GET['tab'], $allowedTabs, true)) {
    $active_tab = $_GET['tab'];
}
if (!in_array($active_tab, $allowedTabs, true)) {
    $active_tab = 'dashboard';
}

// ============================================================================
// POST ACTIONS
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    verify_csrf();
    $action = (string)$_POST['action'];
    $flash_success = '';
    $flash_error   = '';
    $last_release_receipt = null;

    $tabMap = [
        'log_viability_test' => 'viability', 'flag_lot_retest' => 'viability',
        'mark_notification_read' => 'alerts', 'run_viability_scan' => 'alerts', 'bulk_resolve_notifications' => 'alerts',
        'create_distribution' => 'recommendation', 'add_feedback' => 'feedback',
    ];
    $active_tab = $tabMap[$action] ?? 'dashboard';

    try {
        // 1. VIABILITY TESTING ------------------------------------------------
        if ($action === 'log_viability_test') {
            $lot_id    = (int)($_POST['seed_lot_id'] ?? 0);
            $germ      = (float)($_POST['germination_rate'] ?? -1);
            $test_date = trim((string)($_POST['test_date'] ?? ''));
            $notes     = trim((string)($_POST['notes'] ?? ''));

            if ($lot_id <= 0) throw new Exception('Please select a seed lot.');
            if ($germ < 0 || $germ > 100) throw new Exception('Germination must be between 0 and 100%.');
            if (!valid_date($test_date) || $test_date > date('Y-m-d')) throw new Exception('Test date must be a valid date and not in the future.');

            $li = $pdo->prepare('SELECT lot_number, viability_status FROM seed_lots WHERE id = ?');
            $li->execute([$lot_id]);
            $lotRow = $li->fetch();
            if (!$lotRow) throw new Exception('Seed lot not found.');
            if ($lotRow['viability_status'] === 'Expired') throw new Exception("Lot {$lotRow['lot_number']} is Expired and cannot be retested. Ask the administrator to review it.");

            $pass       = $germ >= PASS_THRESHOLD;
            $next_test  = date('Y-m-d', strtotime($test_date . ' +6 months'));
            $res_status = $pass ? 'Passed (>=85%)' : 'Failed (<85%)';
            $lot_status = $pass ? 'Viable' : 'Quarantined';

            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO viability_tests (seed_lot_id, test_date, germination_rate, result_status, tested_by, next_scheduled_test, notes) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$lot_id, $test_date, $germ, $res_status, (int)$_SESSION['user_id'], $next_test, $notes]);
            $pdo->prepare('UPDATE seed_lots SET last_tested_date = ?, next_test_due_date = ?, viability_percentage = ?, viability_status = ? WHERE id = ?')
                ->execute([$test_date, $next_test, $germ, $lot_status, $lot_id]);
            // a fresh test satisfies any open retest-due alert for this lot
            $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE seed_lot_id = ? AND notification_type = 'Viability Test Due' AND is_read = 0")->execute([$lot_id]);
            if (!$pass) {
                $pdo->prepare("INSERT INTO notifications (seed_lot_id, notification_type, title, message, due_date) VALUES (?, 'Low Viability Alert', ?, ?, ?)")
                    ->execute([$lot_id, "Quarantined: {$lotRow['lot_number']}", "Germination recorded at {$germ}% (<85%). Lot {$lotRow['lot_number']} was automatically quarantined.", $test_date]);
            }
            $pdo->commit();
            $flash_success = "Germination test saved ({$germ}%). Lot {$lotRow['lot_number']} is now {$lot_status}.";

        } elseif ($action === 'flag_lot_retest') {
            $lot_id = (int)($_POST['seed_lot_id'] ?? 0);
            $li = $pdo->prepare('SELECT lot_number, viability_status, next_test_due_date FROM seed_lots WHERE id = ?');
            $li->execute([$lot_id]);
            $lotRow = $li->fetch();
            if (!$lotRow) throw new Exception('Seed lot not found.');
            if ($lotRow['viability_status'] !== 'Viable') throw new Exception('Only Viable lots can be flagged for retesting.');

            $pdo->beginTransaction();
            $pdo->prepare("UPDATE seed_lots SET viability_status = 'Needs Retesting' WHERE id = ?")->execute([$lot_id]);
            $ex = $pdo->prepare("SELECT 1 FROM notifications WHERE seed_lot_id = ? AND notification_type = 'Viability Test Due' AND is_read = 0 LIMIT 1");
            $ex->execute([$lot_id]);
            if (!$ex->fetch()) {
                $pdo->prepare("INSERT INTO notifications (seed_lot_id, notification_type, title, message, due_date) VALUES (?, 'Viability Test Due', ?, ?, ?)")
                    ->execute([$lot_id, "Retesting Flagged: {$lotRow['lot_number']}", "Lot {$lotRow['lot_number']} was manually flagged for germination retesting.", $lotRow['next_test_due_date'] ?: date('Y-m-d')]);
            }
            $pdo->commit();
            $flash_success = "Lot {$lotRow['lot_number']} flagged for retesting and withheld from release.";
        }

        // 2. ALERTS -----------------------------------------------------------
        elseif ($action === 'mark_notification_read') {
            $nid = (int)($_POST['notification_id'] ?? 0);
            if ($nid <= 0) throw new Exception('Invalid alert.');
            $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE id = ?')->execute([$nid]);
            $flash_success = 'Alert marked as resolved.';

        } elseif ($action === 'bulk_resolve_notifications') {
            $ids = $_POST['notification_ids'] ?? [];
            if (!is_array($ids) || !$ids) throw new Exception('Please select at least one alert.');
            $clean = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
            if (!$clean) throw new Exception('No valid alerts were selected.');
            $ph = implode(',', array_fill(0, count($clean), '?'));
            $st = $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id IN ($ph) AND is_read = 0");
            $st->execute($clean);
            $flash_success = $st->rowCount() . ' alert(s) marked as resolved.';

        } elseif ($action === 'run_viability_scan') {
            $dueLots = $pdo->query("
                SELECT sl.id, sl.lot_number, sv.variety_name, sl.next_test_due_date
                FROM seed_lots sl JOIN seed_varieties sv ON sl.variety_id = sv.id
                WHERE sl.available_bags > 0 AND sl.next_test_due_date IS NOT NULL
                  AND sl.next_test_due_date <= DATE_ADD(CURDATE(), INTERVAL " . RETEST_WARN_DAYS . " DAY)
                  AND sl.viability_status IN ('Viable', 'Needs Retesting')
                  AND NOT EXISTS (SELECT 1 FROM notifications n WHERE n.seed_lot_id = sl.id AND n.notification_type = 'Viability Test Due' AND n.is_read = 0)
            ")->fetchAll();

            $pdo->beginTransaction();
            $updLot   = $pdo->prepare("UPDATE seed_lots SET viability_status = 'Needs Retesting' WHERE id = ?");
            $insNotif = $pdo->prepare("INSERT INTO notifications (seed_lot_id, notification_type, title, message, due_date) VALUES (?, 'Viability Test Due', ?, ?, ?)");
            foreach ($dueLots as $dl) {
                $updLot->execute([(int)$dl['id']]);
                $insNotif->execute([(int)$dl['id'], "Retesting Due: {$dl['lot_number']}",
                    "Lot {$dl['lot_number']} ({$dl['variety_name']}) requires ragdoll germination testing (Due: {$dl['next_test_due_date']}).", $dl['next_test_due_date']]);
            }
            $pdo->commit();
            $flash_success = 'Viability scan completed (' . count($dueLots) . ' new alert(s) generated).';
        }

        // 3. DISTRIBUTION -----------------------------------------------------
        elseif ($action === 'create_distribution') {
            $farmer_id = (int)($_POST['farmer_id'] ?? 0);
            $lot_id    = (int)($_POST['seed_lot_id'] ?? 0);
            $bags      = (int)($_POST['bags_released'] ?? 0);
            $season    = trim((string)($_POST['cropping_season'] ?? ''));
            $year      = (int)($_POST['cropping_year'] ?? 0);
            $dist_date = trim((string)($_POST['date_distributed'] ?? ''));

            if ($farmer_id <= 0 || $lot_id <= 0) throw new Exception('Please select both a registered farmer and a viable seed lot.');
            if (!in_array($season, ['Wet Season', 'Dry Season'], true)) throw new Exception('Invalid cropping season.');
            if ($year < 2000 || $year > (int)date('Y') + 1) throw new Exception('Invalid cropping year.');
            if (!valid_date($dist_date) || $dist_date > date('Y-m-d')) throw new Exception('Release date must be valid and not in the future.');

            $fs = $pdo->prepare('SELECT f.id, f.rsbsa_number, f.first_name, f.last_name, f.barangay_id, f.farm_area_ha, f.ecosystem_type, b.name AS barangay_name
                                 FROM farmers f JOIN barangays b ON f.barangay_id = b.id WHERE f.id = ? AND f.is_active = 1');
            $fs->execute([$farmer_id]);
            $farmer = $fs->fetch();
            if (!$farmer) throw new Exception('Selected farmer was not found or is inactive.');

            $ls = $pdo->prepare('SELECT sl.id, sl.lot_number, sl.available_bags, sl.bag_weight_kg, sl.unit_cost_php, sl.viability_status, sl.viability_percentage, sl.next_test_due_date,
                                        sv.variety_name, sv.seed_type, sv.suitable_irrigated, sv.suitable_rainfed_lowland, sv.suitable_rainfed_upland
                                 FROM seed_lots sl JOIN seed_varieties sv ON sl.variety_id = sv.id WHERE sl.id = ?');
            $ls->execute([$lot_id]);
            $lot = $ls->fetch();
            if (!$lot || $lot['viability_status'] !== 'Viable') throw new Exception('Selected seed lot is not marked Viable.');
            if (!empty($lot['next_test_due_date']) && $lot['next_test_due_date'] < date('Y-m-d')) {
                throw new Exception("Lot {$lot['lot_number']} is past its retest due date ({$lot['next_test_due_date']}). Log a new germination test before releasing.");
            }
            if ($bags <= 0 || $bags > (int)$lot['available_bags']) throw new Exception("Invalid bag quantity. Available in {$lot['lot_number']}: {$lot['available_bags']} bag(s).");

            // Technical guard-rails (need explicit confirmation to override)
            $area = (float)$farmer['farm_area_ha'];
            $cap  = max(2, min(20, (int)ceil($area * 2) + 2));
            $alr  = $pdo->prepare("SELECT COALESCE(SUM(bags_released),0) FROM distributions WHERE farmer_id = ? AND cropping_season = ? AND cropping_year = ? AND status <> 'Cancelled'");
            $alr->execute([$farmer_id, $season, $year]);
            $already = (int)$alr->fetchColumn();
            $suitable = match ($farmer['ecosystem_type']) {
                'Irrigated'       => (int)$lot['suitable_irrigated'],
                'Rainfed-Lowland' => (int)$lot['suitable_rainfed_lowland'],
                'Rainfed-Upland'  => (int)$lot['suitable_rainfed_upland'],
                default           => 0,
            };
            $exceptions = [];
            if (!$suitable) $exceptions[] = "{$lot['variety_name']} is not listed as suitable for {$farmer['ecosystem_type']} farms";
            if ($already + $bags > $cap) $exceptions[] = 'this release brings the farmer to ' . ($already + $bags) . " bag(s) for {$season} {$year}, above the {$cap}-bag guidance cap";
            if ($exceptions && empty($_POST['ack_override'])) {
                throw new Exception('Confirmation required: ' . implode('; ', $exceptions) . '. Tick the override confirmation to proceed.');
            }

            $total_wt   = $bags * (float)$lot['bag_weight_kg'];
            $total_cost = $bags * (float)$lot['unit_cost_php'];
            $dist_code  = 'DIST-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));

            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO distributions (distribution_code, farmer_id, barangay_id, seed_lot_id, bags_released, total_weight_kg, total_financial_value_php, cropping_season, cropping_year, date_distributed, released_by, status)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Released')")
                ->execute([$dist_code, $farmer_id, (int)$farmer['barangay_id'], $lot_id, $bags, $total_wt, $total_cost, $season, $year, $dist_date, (int)$_SESSION['user_id']]);
            $upd = $pdo->prepare('UPDATE seed_lots SET available_bags = available_bags - ? WHERE id = ? AND available_bags >= ?');
            $upd->execute([$bags, $lot_id, $bags]);
            if ($upd->rowCount() === 0) throw new Exception('Stock changed while saving. Please verify remaining bags and retry.');
            $pdo->commit();

            $last_release_receipt = [
                'distribution_code' => $dist_code, 'date_distributed' => $dist_date, 'cropping_season' => $season, 'cropping_year' => $year,
                'farmer_name' => $farmer['last_name'] . ', ' . $farmer['first_name'], 'rsbsa_number' => $farmer['rsbsa_number'],
                'barangay_name' => $farmer['barangay_name'], 'ecosystem_type' => $farmer['ecosystem_type'], 'farm_area_ha' => $area,
                'lot_number' => $lot['lot_number'], 'variety_name' => $lot['variety_name'], 'seed_type' => $lot['seed_type'],
                'viability_pct' => (float)$lot['viability_percentage'], 'bags_released' => $bags, 'bag_weight_kg' => (float)$lot['bag_weight_kg'],
                'total_weight_kg' => $total_wt, 'unit_cost_php' => (float)$lot['unit_cost_php'], 'total_value_php' => $total_cost,
                'released_by' => $_SESSION['full_name'] ?? 'OMAg Staff', 'released_position' => $_SESSION['position'] ?? '',
                'override' => $exceptions ? implode('; ', $exceptions) : '',
            ];
            $flash_success = "Distribution {$dist_code} recorded and deducted from {$lot['lot_number']}.";
        }

        // 4. FEEDBACK ---------------------------------------------------------
        elseif ($action === 'add_feedback') {
            $distribution_id = (int)($_POST['distribution_id'] ?? 0);
            $germination     = trim((string)($_POST['field_germination_rating'] ?? 'Good'));
            $pest            = trim((string)($_POST['pest_disease_observed'] ?? ''));
            $yield_raw       = trim((string)($_POST['harvest_yield_cavans'] ?? ''));
            $yield           = ($yield_raw !== '') ? (float)$yield_raw : null;
            $stage           = trim((string)($_POST['crop_stage'] ?? 'Harvest'));
            $obs_date        = trim((string)($_POST['observation_date'] ?? date('Y-m-d')));
            $notes_raw       = trim((string)($_POST['feedback_notes'] ?? ''));

            if ($distribution_id <= 0) throw new Exception('Please select a distribution record.');
            if (!in_array($germination, ['Excellent', 'Good', 'Fair', 'Poor'], true)) throw new Exception('Invalid germination rating.');
            if (!in_array($stage, ['Seedling', 'Vegetative', 'Reproductive', 'Ripening', 'Harvest'], true)) $stage = 'Harvest';
            if (!valid_date($obs_date) || $obs_date > date('Y-m-d')) throw new Exception('Observation date must be valid and not in the future.');
            if ($yield !== null && $yield < 0) throw new Exception('Yield cannot be negative.');
            if ($pest === '') $pest = 'None';

            $ds = $pdo->prepare('SELECT d.id, d.status, d.distribution_code, d.farmer_id, d.seed_lot_id, sl.lot_number, b.name AS barangay_name
                                 FROM distributions d JOIN seed_lots sl ON d.seed_lot_id = sl.id JOIN barangays b ON d.barangay_id = b.id WHERE d.id = ?');
            $ds->execute([$distribution_id]);
            $dist = $ds->fetch();
            if (!$dist) throw new Exception('Selected distribution record was not found.');
            if ($dist['status'] === 'Cancelled') throw new Exception('Cannot log feedback on a cancelled release.');

            $hasPest = strtolower($pest) !== 'none';
            $poor    = $germination === 'Poor';
            $review  = $poor || $hasPest;
            $final   = trim("[{$stage} | {$obs_date}]" . ($notes_raw !== '' ? " {$notes_raw}" : ''));
            if ($review) $final .= ' — Flagged for agronomist/technologist review';

            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO farmer_feedbacks (distribution_id, farmer_id, field_germination_rating, pest_disease_observed, harvest_yield_cavans, feedback_notes) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$distribution_id, (int)$dist['farmer_id'], $germination, $pest, $yield, $final]);
            if ($poor || $hasPest) {
                $title = $poor ? 'Poor Germination Reported' : 'Pest / Disease Observed';
                $msg   = $poor ? "Poor field germination on {$dist['distribution_code']} ({$dist['lot_number']} in {$dist['barangay_name']})."
                               : "{$pest} reported on {$dist['distribution_code']} ({$dist['lot_number']} in {$dist['barangay_name']}).";
                $pdo->prepare("INSERT INTO notifications (seed_lot_id, notification_type, title, message) VALUES (?, 'Farmer Feedback Alert', ?, ?)")
                    ->execute([(int)$dist['seed_lot_id'], $title, $msg]);
            }
            $pdo->commit();
            $flash_success = $review ? 'Field feedback recorded and flagged for technical review.' : 'Field feedback recorded.';
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e instanceof PDOException) {
            error_log('DB error in agriculturist_dashboard: ' . $e->getMessage());
            $flash_error = 'A database error occurred. Please check your input and try again.';
        } else {
            $flash_error = $e->getMessage();
        }
    }

    $_SESSION['flash_success']        = $flash_success;
    $_SESSION['flash_error']          = $flash_error;
    $_SESSION['last_release_receipt'] = $last_release_receipt;
    $_SESSION['flash_tab']            = $active_tab;
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}

// ============================================================================
// DATA
// ============================================================================
$today = date('Y-m-d');
$soon  = date('Y-m-d', strtotime('+' . RETEST_WARN_DAYS . ' days'));

$barangays_list    = $pdo->query('SELECT * FROM barangays ORDER BY brgy_number ASC')->fetchAll();
$associations_list = $pdo->query('SELECT a.*, c.cluster_number, c.cluster_name FROM associations a JOIN clusters c ON a.cluster_id = c.id ORDER BY c.cluster_number ASC, a.id ASC')->fetchAll();
$varieties_list    = $pdo->query('SELECT * FROM seed_varieties ORDER BY seed_type ASC, id ASC')->fetchAll();
$seed_lots_list    = $pdo->query("
    SELECT sl.*, sv.variety_name, sv.seed_type
    FROM seed_lots sl JOIN seed_varieties sv ON sl.variety_id = sv.id
    ORDER BY CASE WHEN sl.viability_status = 'Viable' AND sl.available_bags > 0 THEN 0 ELSE 1 END ASC, sl.date_received ASC, sl.next_test_due_date ASC, sl.id ASC
")->fetchAll();
$viability_logs = $pdo->query('
    SELECT vt.*, sl.lot_number, sv.variety_name, u.full_name AS tester_name
    FROM viability_tests vt JOIN seed_lots sl ON vt.seed_lot_id = sl.id JOIN seed_varieties sv ON sl.variety_id = sv.id JOIN users u ON vt.tested_by = u.id
    ORDER BY vt.test_date DESC, vt.id DESC
')->fetchAll();
$notifications_list = $pdo->query('
    SELECT n.*, sl.lot_number, sl.viability_status, sl.available_bags, sv.variety_name
    FROM notifications n LEFT JOIN seed_lots sl ON n.seed_lot_id = sl.id LEFT JOIN seed_varieties sv ON sl.variety_id = sv.id
    ORDER BY n.is_read ASC, CASE WHEN n.due_date IS NOT NULL AND n.due_date < CURDATE() THEN 0 ELSE 1 END ASC, n.created_at DESC
')->fetchAll();
$farmers_list = $pdo->query('
    SELECT f.*, b.name AS barangay_name, a.name AS association_name
    FROM farmers f JOIN barangays b ON f.barangay_id = b.id LEFT JOIN associations a ON f.association_id = a.id
    ORDER BY f.last_name ASC, f.first_name ASC
')->fetchAll();
$active_farmers_list = array_values(array_filter($farmers_list, fn($f) => (int)$f['is_active'] === 1));
$distributions_list = $pdo->query('
    SELECT d.*, sl.lot_number, sv.variety_name, sv.seed_type, b.name AS barangay_name, c.cluster_number, a.name AS association_name,
           CONCAT(f.last_name, ", ", f.first_name) AS farmer_name, f.rsbsa_number
    FROM distributions d
    JOIN seed_lots sl ON d.seed_lot_id = sl.id JOIN seed_varieties sv ON sl.variety_id = sv.id
    JOIN barangays b ON d.barangay_id = b.id JOIN farmers f ON d.farmer_id = f.id
    LEFT JOIN associations a ON f.association_id = a.id LEFT JOIN clusters c ON a.cluster_id = c.id
    ORDER BY d.id DESC
')->fetchAll();
$feedbacks_list = $pdo->query('
    SELECT fb.*, d.distribution_code, sl.lot_number, sv.variety_name, b.name AS barangay_name, CONCAT(f.last_name, ", ", f.first_name) AS farmer_name
    FROM farmer_feedbacks fb
    JOIN distributions d ON fb.distribution_id = d.id JOIN seed_lots sl ON d.seed_lot_id = sl.id JOIN seed_varieties sv ON sl.variety_id = sv.id
    JOIN farmers f ON fb.farmer_id = f.id JOIN barangays b ON f.barangay_id = b.id
    ORDER BY fb.submitted_at DESC
')->fetchAll();

// Report (period-filtered, excludes cancelled releases)
$rep_year   = (isset($_GET['rep_year']) && ctype_digit((string)$_GET['rep_year'])) ? (int)$_GET['rep_year'] : 0;
$rep_season = in_array($_GET['rep_season'] ?? '', ['Wet Season', 'Dry Season'], true) ? $_GET['rep_season'] : '';
$rp = []; $rcond = '';
if ($rep_year > 0)      { $rcond .= ' AND d.cropping_year = ?';   $rp[] = $rep_year; }
if ($rep_season !== '') { $rcond .= ' AND d.cropping_season = ?'; $rp[] = $rep_season; }
$rs = $pdo->prepare("
    SELECT b.*, b.name AS barangay_name,
           COUNT(DISTINCT d.farmer_id) AS total_farmers_served,
           COALESCE(SUM(d.bags_released), 0) AS total_bags_distributed,
           COALESCE(SUM(d.total_weight_kg), 0) AS total_weight_kg,
           COALESCE(SUM(d.total_financial_value_php), 0) AS total_cost_php
    FROM barangays b LEFT JOIN distributions d ON d.barangay_id = b.id AND d.status <> 'Cancelled' $rcond
    GROUP BY b.id ORDER BY b.brgy_number ASC");
$rs->execute($rp);
$status_report = $rs->fetchAll();
$rep_years = $pdo->query('SELECT DISTINCT cropping_year FROM distributions ORDER BY cropping_year DESC')->fetchAll(PDO::FETCH_COLUMN);

// Derived data ---------------------------------------------------------------
$kpi_viable_lots = $kpi_quarantined = $kpi_retest = $kpi_viable_bags = 0;
$overdue_lots = $due_soon_lots = $quarantined_lots = $low_stock_lots = [];
foreach ($seed_lots_list as $sl) {
    $st = $sl['viability_status']; $avail = (int)$sl['available_bags']; $due = $sl['next_test_due_date'] ?? '';
    if ($st === 'Viable') { $kpi_viable_lots++; $kpi_viable_bags += $avail; if ($avail > 0 && $avail <= LOW_STOCK_BAGS) $low_stock_lots[] = $sl; }
    if ($st === 'Quarantined') { $kpi_quarantined++; $quarantined_lots[] = $sl; }
    if ($st === 'Needs Retesting') $kpi_retest++;
    if ($st !== 'Expired' && $avail > 0 && $due !== '') {
        if ($due < $today) $overdue_lots[] = $sl; elseif ($due <= $soon) $due_soon_lots[] = $sl;
    }
}
$unresolved = $overdue_alerts = 0;
foreach ($notifications_list as $n) {
    if ((int)$n['is_read'] === 0) { $unresolved++; if (!empty($n['due_date']) && $n['due_date'] < $today) $overdue_alerts++; }
}
$kpi_alerts = $unresolved;
$kpi_total_bags = $kpi_dist_value = 0.0;
$farmerSeasonBags = []; $farmerLifetime = []; $releasesByLot = [];
foreach ($distributions_list as $d) {
    if ($d['status'] === 'Cancelled') continue;
    $kpi_total_bags += (int)$d['bags_released']; $kpi_dist_value += (float)$d['total_financial_value_php'];
    $k = $d['farmer_id'] . '|' . $d['cropping_season'] . '|' . $d['cropping_year'];
    $farmerSeasonBags[$k] = ($farmerSeasonBags[$k] ?? 0) + (int)$d['bags_released'];
    $farmerLifetime[$d['farmer_id']] = ($farmerLifetime[$d['farmer_id']] ?? 0) + (int)$d['bags_released'];
    $lid = (int)$d['seed_lot_id'];
    $releasesByLot[$lid]['n']     = ($releasesByLot[$lid]['n'] ?? 0) + 1;
    $releasesByLot[$lid]['bags']  = ($releasesByLot[$lid]['bags'] ?? 0) + (int)$d['bags_released'];
    $releasesByLot[$lid]['value'] = ($releasesByLot[$lid]['value'] ?? 0) + (float)$d['total_financial_value_php'];
    $releasesByLot[$lid]['brgys'][$d['barangay_name']] = true;
}
$testsByLot = [];
foreach ($viability_logs as $vl) {
    $testsByLot[(int)$vl['seed_lot_id']][] = [
        'date' => $vl['test_date'], 'rate' => (float)$vl['germination_rate'], 'result' => $vl['result_status'],
        'tester' => $vl['tester_name'], 'notes' => $vl['notes'] ?? '', 'next' => $vl['next_scheduled_test'] ?? '',
    ];
}
$lotData = [];
foreach ($seed_lots_list as $sl) {
    $r = $releasesByLot[(int)$sl['id']] ?? [];
    $lotData[(int)$sl['id']] = [
        'id' => (int)$sl['id'], 'lot' => $sl['lot_number'], 'variety' => $sl['variety_name'], 'type' => $sl['seed_type'],
        'supplier' => $sl['source_supplier'] ?? '', 'received' => $sl['date_received'] ?? '', 'total' => (int)$sl['total_bags_received'],
        'avail' => (int)$sl['available_bags'], 'weight' => (float)$sl['bag_weight_kg'], 'cost' => (float)$sl['unit_cost_php'],
        'viab' => (float)$sl['viability_percentage'], 'status' => $sl['viability_status'], 'last' => $sl['last_tested_date'] ?? '',
        'next' => $sl['next_test_due_date'] ?? '', 'rel_n' => (int)($r['n'] ?? 0), 'rel_bags' => (int)($r['bags'] ?? 0),
        'rel_value' => (float)($r['value'] ?? 0), 'rel_brgys' => isset($r['brgys']) ? count($r['brgys']) : 0,
    ];
}
$viableLots = array_values(array_filter($seed_lots_list, fn($sl) => $sl['viability_status'] === 'Viable' && (int)$sl['available_bags'] > 0
    && (empty($sl['next_test_due_date']) || $sl['next_test_due_date'] >= $today)));
$defaultSeason = ((int)date('n') >= 5 && (int)date('n') <= 10) ? 'Wet Season' : 'Dry Season';
$periodLabel = ($rep_season !== '' ? $rep_season : 'All Seasons') . ' / ' . ($rep_year > 0 ? 'CY ' . $rep_year : 'All Years');
$repCode = 'RPT-OMAG-TECH-' . date('Ymd-His');
$traceBarangays = array_values(array_unique(array_column($distributions_list, 'barangay_name'))); sort($traceBarangays);
$traceVarieties = array_values(array_unique(array_column($distributions_list, 'variety_name'))); sort($traceVarieties);
$alertTypes = array_values(array_unique(array_column($notifications_list, 'notification_type'))); sort($alertTypes);
$csrf = h($_SESSION['csrf_token']);

$navItems = [
    ['Operations', 'dashboard',      'layout-dashboard', 'Dashboard'],
    ['',           'viability',      'microscope',       'Viability & Lot Quality'],
    ['',           'alerts',         'bell-ring',        'Testing Alerts'],
    ['Seed Release', 'recommendation', 'sparkles',       'Recommendation & Release'],
    ['',           'traceability',   'qr-code',          'Lot & Barangay Trace'],
    ['',           'feedback',       'clipboard-check',  'Farmer Field Feedback'],
    ['Reference',  'lookup',         'search',           'RSBSA & Cluster Lookup'],
    ['',           'reports',        'map-pin',          'Status Report & GIS Map'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Agriculturist Console | OMAg Labo — Palay Seed System</title>
  <link rel="icon" type="image/jpeg" href="omag_logo.jpg">
  <link rel="shortcut icon" href="omag_logo.jpg">
  <script src="https://cdn.tailwindcss.com"></script>
  <script src="https://unpkg.com/lucide@latest"></script>
  <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
  <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style type="text/tailwindcss">
    @layer components {
      .inp  { @apply w-full px-3 py-2 text-sm border border-slate-300 rounded-lg bg-slate-50/60 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700; }
      .inp-sm { @apply px-3 py-2 text-xs border border-slate-300 rounded-lg bg-slate-50/70 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700; }
      .lbl  { @apply block text-xs font-semibold text-slate-600 mb-1; }
      .card { @apply bg-white rounded-2xl border border-slate-200/90 shadow-sm; }
      .btn  { @apply inline-flex items-center justify-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-lg border transition cursor-pointer disabled:opacity-45 disabled:cursor-not-allowed; }
      .btn-primary { @apply btn bg-emerald-800 hover:bg-emerald-900 border-emerald-800 text-white; }
      .btn-ghost   { @apply btn bg-white hover:bg-slate-50 border-slate-300 text-slate-700; }
      .btn-amber   { @apply btn bg-amber-50 hover:bg-amber-100 border-amber-300 text-amber-800; }
      .btn-green   { @apply btn bg-emerald-50 hover:bg-emerald-100 border-emerald-600 text-emerald-800; }
      .btn-red     { @apply btn bg-white hover:bg-red-50 border-red-200 text-red-700; }
      .th { @apply py-3 px-4 whitespace-nowrap; }
      .td { @apply py-3 px-4; }
      .thead { @apply bg-slate-50/90 text-slate-600 uppercase border-b border-slate-200/80 text-[11px] tracking-wider; }
    }
  </style>
  <style>
    body { font-family: 'Inter', sans-serif; font-variant-numeric: tabular-nums; }
    .tab-panel { display: none; }
    .tab-panel.active { display: block; animation: fadeIn .16s ease-out; }
    @keyframes fadeIn { from { opacity: 0; transform: translateY(3px); } to { opacity: 1; transform: none; } }
    .nav-btn { color: #d1fae5; border-left: 3px solid transparent; }
    .nav-btn:hover { background: rgba(255,255,255,.07); color: #fff; }
    .nav-btn.active { background: rgba(16,185,129,.16); color: #fff; border-left-color: #fbbf24; font-weight: 600; }
    .nav-btn.active i { color: #fbbf24; }
    ::-webkit-scrollbar { width: 6px; height: 6px; } ::-webkit-scrollbar-thumb { background: rgba(100,116,139,.3); border-radius: 9999px; }
    @page { size: A4 landscape; margin: 10mm; }
    @media print {
      .no-print { display: none !important; }
      .print-full { margin-left: 0 !important; width: 100% !important; }
      body { background: #fff !important; }
      #officialReportSheet { border: 0 !important; box-shadow: none !important; }
      #officialReportSheet table { font-size: 9px; }
      #officialReportSheet tr { page-break-inside: avoid; }
      thead { display: table-header-group; } tfoot { display: table-footer-group; }
    }
  </style>
</head>
<body class="bg-[#f4f7f5] text-slate-800 antialiased selection:bg-emerald-100">

<div id="sidebarBackdrop" onclick="toggleMobileSidebar(false)" class="no-print fixed inset-0 z-30 hidden bg-slate-950/50 lg:hidden"></div>

<div class="min-h-screen flex">
  <!-- SIDEBAR -->
  <aside id="sidebar" class="no-print w-64 bg-[#052e23] text-emerald-100 flex flex-col shrink-0 fixed inset-y-0 left-0 z-40 -translate-x-full lg:translate-x-0 transition-transform duration-200 border-r border-emerald-900/80 shadow-xl">
    <div class="px-4 py-4 border-b border-emerald-900/90 flex items-center justify-between bg-[#04241b]">
      <div class="flex items-center gap-3 min-w-0">
        <?= logo_slot($OMAG_LOGO, 'OMAg logo', 'w-10 h-10', 'OMAg') ?>
        <div class="min-w-0">
          <div class="flex items-center gap-1.5">
            <p class="text-xs font-bold uppercase tracking-wider text-white truncate">OMAg Labo</p>
            <span class="px-1.5 py-0.5 text-[9px] font-bold uppercase rounded bg-sky-400/20 text-sky-200 border border-sky-400/30">Tech</span>
          </div>
          <p class="text-[11px] text-emerald-300/75 truncate">Seed Coordinator Console</p>
        </div>
      </div>
      <button type="button" onclick="toggleMobileSidebar(false)" class="lg:hidden p-1.5 rounded-lg text-emerald-300 hover:bg-white/10"><i data-lucide="x" class="w-4 h-4"></i></button>
    </div>

    <nav class="flex-1 overflow-y-auto py-3.5 px-2.5 space-y-0.5 text-[13px]">
      <?php foreach ($navItems as [$section, $key, $icon, $label]): ?>
        <?php if ($section !== ''): ?><div class="pt-3.5 pb-1 px-3 text-[10px] font-semibold uppercase tracking-widest text-emerald-400/65"><?= h($section) ?></div><?php endif; ?>
        <button type="button" data-tab="<?= $key ?>" onclick="switchTab('<?= $key ?>')" class="nav-btn w-full flex items-center justify-between gap-2.5 px-3 py-2 rounded-lg text-left font-medium transition cursor-pointer">
          <span class="flex items-center gap-2.5 min-w-0"><i data-lucide="<?= $icon ?>" class="w-4 h-4 shrink-0 text-emerald-300/80"></i><span class="truncate"><?= h($label) ?></span></span>
          <?php if ($key === 'alerts' && $kpi_alerts > 0): ?><span class="px-1.5 py-0.5 text-[10px] font-bold rounded-full bg-amber-400 text-emerald-950"><?= (int)$kpi_alerts ?></span><?php endif; ?>
          <?php if ($key === 'viability' && count($overdue_lots) > 0): ?><span class="px-1.5 py-0.5 text-[10px] font-bold rounded-full bg-rose-500 text-white"><?= count($overdue_lots) ?></span><?php endif; ?>
        </button>
      <?php endforeach; ?>
    </nav>

    <div class="p-3.5 border-t border-emerald-900/90 bg-[#04241b]">
      <div class="flex items-center justify-between gap-2">
        <div class="flex items-center gap-2.5 min-w-0">
          <div class="w-8 h-8 rounded-full bg-emerald-800/90 border border-emerald-700/70 flex items-center justify-center text-xs font-bold text-amber-300 shrink-0"><?= h(strtoupper(substr((string)($_SESSION['full_name'] ?? 'U'), 0, 1))) ?></div>
          <div class="min-w-0">
            <p class="text-xs font-semibold text-white truncate"><?= h($_SESSION['full_name'] ?? '') ?></p>
            <p class="text-[11px] text-emerald-300/75 truncate"><?= h($_SESSION['position'] ?? '') ?></p>
          </div>
        </div>
        <a href="login.php?action=logout" data-logout-url="login.php?action=logout" title="Sign Out" class="js-logout-trigger p-2 rounded-lg text-emerald-300 hover:text-red-200 hover:bg-red-500/20 transition shrink-0"><i data-lucide="log-out" class="w-4 h-4"></i></a>
      </div>
    </div>
  </aside>

  <!-- MAIN -->
  <main class="print-full flex-1 lg:ml-64 min-w-0 flex flex-col">
    <header class="no-print sticky top-0 z-20 bg-white/95 backdrop-blur-md border-b border-slate-200/90 px-4 sm:px-6 py-3 flex items-center justify-between gap-3">
      <div class="flex items-center gap-3 min-w-0">
        <button type="button" onclick="toggleMobileSidebar(true)" aria-label="Open menu" class="lg:hidden p-2 rounded-lg border border-slate-200 text-slate-700 hover:bg-slate-50"><i data-lucide="menu" class="w-4 h-4"></i></button>
        <div class="min-w-0">
          <h1 id="pageTitle" class="text-base sm:text-lg font-bold text-slate-900 tracking-tight truncate">Dashboard</h1>
          <p class="text-xs text-slate-500 truncate">Municipality of Labo, Camarines Norte &bull; Office of the Municipal Agriculturist</p>
        </div>
      </div>
      <div class="flex items-center gap-2 shrink-0">
        <form method="POST" class="inline">
          <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="run_viability_scan">
          <button type="submit" class="btn-ghost"><i data-lucide="refresh-cw" class="w-3.5 h-3.5 text-emerald-700"></i><span class="hidden sm:inline">Scan Viability Due</span><span class="sm:hidden">Scan</span></button>
        </form>
        <button type="button" onclick="switchTab('alerts')" title="Testing alerts" class="relative p-2 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-600 cursor-pointer">
          <i data-lucide="bell" class="w-4 h-4"></i>
          <?php if ($kpi_alerts > 0): ?><span class="absolute -top-1 -right-1 min-w-[16px] h-4 px-1 rounded-full bg-amber-500 text-[10px] font-bold text-slate-950 flex items-center justify-center"><?= (int)$kpi_alerts ?></span><?php endif; ?>
        </button>
      </div>
    </header>

    <div class="p-4 sm:p-6 max-w-[1440px] w-full mx-auto space-y-6 flex-1">

      <?php if ($flash_success): ?>
        <div class="no-print p-3.5 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-900 text-sm flex items-center justify-between gap-3">
          <span class="flex items-center gap-2.5 font-medium"><i data-lucide="check-circle-2" class="w-4 h-4 text-emerald-600 shrink-0"></i><?= h($flash_success) ?></span>
          <button type="button" onclick="this.parentElement.remove()" class="text-emerald-700 hover:text-emerald-950 text-xs font-semibold px-2 py-1 rounded hover:bg-emerald-100/70 cursor-pointer">Dismiss</button>
        </div>
      <?php endif; ?>
      <?php if ($flash_error): ?>
        <div class="no-print p-3.5 rounded-xl bg-red-50 border border-red-200 text-red-900 text-sm flex items-center justify-between gap-3">
          <span class="flex items-center gap-2.5 font-medium"><i data-lucide="alert-triangle" class="w-4 h-4 text-red-600 shrink-0"></i><?= h($flash_error) ?></span>
          <button type="button" onclick="this.parentElement.remove()" class="text-red-700 hover:text-red-950 text-xs font-semibold px-2 py-1 rounded hover:bg-red-100/70 cursor-pointer">Dismiss</button>
        </div>
      <?php endif; ?>

      <!-- ================= TAB: DASHBOARD ================= -->
      <section id="tab-dashboard" class="tab-panel space-y-6">
        <div class="grid grid-cols-2 xl:grid-cols-5 gap-4">
          <?php foreach ([
            ['Viable Lots', $kpi_viable_lots, number_format($kpi_viable_bags) . ' bags on hand', 'border-t-emerald-600', 'text-emerald-800'],
            ['Overdue Retests', count($overdue_lots), count($due_soon_lots) . ' more due in ' . RETEST_WARN_DAYS . ' days', 'border-t-rose-500', 'text-rose-700'],
            ['Retest / Quarantined', $kpi_retest + $kpi_quarantined, $kpi_retest . ' retest • ' . $kpi_quarantined . ' quarantined', 'border-t-amber-500', 'text-amber-700'],
            ['Bags Released', number_format((int)$kpi_total_bags), '₱' . number_format($kpi_dist_value, 2), 'border-t-sky-600', 'text-slate-900'],
            ['Open Alerts', $kpi_alerts, $overdue_alerts . ' overdue • ' . count($feedbacks_list) . ' feedbacks', 'border-t-violet-500', 'text-slate-900'],
          ] as [$t, $v, $sub, $bc, $tc]): ?>
            <div class="card p-4 border-t-4 <?= $bc ?>">
              <p class="text-[11px] font-bold uppercase tracking-wider text-slate-500"><?= h($t) ?></p>
              <p class="text-2xl font-bold <?= $tc ?> mt-1.5"><?= h($v) ?></p>
              <p class="text-xs text-slate-500 mt-1 truncate"><?= h($sub) ?></p>
            </div>
          <?php endforeach; ?>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
          <div class="card overflow-hidden">
            <div class="px-5 py-3.5 border-b border-slate-100 flex items-center justify-between">
              <h2 class="text-sm font-bold text-slate-900">Retest Queue</h2>
              <button type="button" onclick="switchTab('viability'); setLotStatusFilter('DUE')" class="text-xs font-semibold text-emerald-800 hover:underline cursor-pointer">View all</button>
            </div>
            <?php $queue = array_merge($overdue_lots, $due_soon_lots); ?>
            <div class="divide-y divide-slate-100 max-h-72 overflow-y-auto">
              <?php if (!$queue): ?><p class="p-6 text-center text-xs text-slate-400">No lots are due for retesting. 🎉</p>
              <?php else: foreach (array_slice($queue, 0, 12) as $ql): $od = $ql['next_test_due_date'] < $today; ?>
                <div class="px-5 py-2.5 flex items-center justify-between gap-3 text-xs">
                  <div class="min-w-0">
                    <p class="font-bold text-slate-900 truncate"><?= h($ql['lot_number']) ?> <span class="font-normal text-slate-500">— <?= h($ql['variety_name']) ?></span></p>
                    <p class="<?= $od ? 'text-rose-700 font-semibold' : 'text-amber-700' ?>"><?= $od ? 'Overdue since ' : 'Due ' ?><?= h($ql['next_test_due_date']) ?> &bull; <?= (int)$ql['available_bags'] ?> bags</p>
                  </div>
                  <button type="button" class="btn-green shrink-0" onclick="jumpToLogTest(<?= (int)$ql['id'] ?>)"><i data-lucide="flask-conical" class="w-3.5 h-3.5"></i>Log Test</button>
                </div>
              <?php endforeach; endif; ?>
            </div>
          </div>

          <div class="card overflow-hidden">
            <div class="px-5 py-3.5 border-b border-slate-100 flex items-center justify-between">
              <h2 class="text-sm font-bold text-slate-900">Open Alerts</h2>
              <button type="button" onclick="switchTab('alerts')" class="text-xs font-semibold text-emerald-800 hover:underline cursor-pointer">Manage</button>
            </div>
            <div class="divide-y divide-slate-100 max-h-72 overflow-y-auto">
              <?php $openAlerts = array_values(array_filter($notifications_list, fn($n) => (int)$n['is_read'] === 0)); ?>
              <?php if (!$openAlerts): ?><p class="p-6 text-center text-xs text-slate-400">No unresolved alerts.</p>
              <?php else: foreach (array_slice($openAlerts, 0, 8) as $oa): ?>
                <div class="px-5 py-2.5 text-xs">
                  <p class="font-bold text-slate-900"><?= h($oa['title']) ?> <span class="ml-1 px-1.5 py-0.5 text-[10px] rounded bg-amber-100 text-amber-800 font-bold uppercase"><?= h($oa['notification_type']) ?></span></p>
                  <p class="text-slate-500 truncate"><?= h($oa['message']) ?></p>
                </div>
              <?php endforeach; endif; ?>
            </div>
          </div>

          <div class="card overflow-hidden">
            <div class="px-5 py-3.5 border-b border-slate-100"><h2 class="text-sm font-bold text-slate-900">Quarantined &amp; Low-Stock Lots</h2></div>
            <div class="divide-y divide-slate-100 max-h-60 overflow-y-auto text-xs">
              <?php if (!$quarantined_lots && !$low_stock_lots): ?><p class="p-6 text-center text-slate-400">Nothing needs attention.</p><?php endif; ?>
              <?php foreach ($quarantined_lots as $ql): ?>
                <div class="px-5 py-2.5 flex items-center justify-between gap-3"><span><strong><?= h($ql['lot_number']) ?></strong> — <?= h($ql['variety_name']) ?> <span class="ml-1 px-2 py-0.5 rounded-full bg-red-100 text-red-800 font-semibold">Quarantined <?= h($ql['viability_percentage']) ?>%</span></span>
                  <button type="button" class="btn-ghost" onclick="openLotModal(<?= (int)$ql['id'] ?>)">Details</button></div>
              <?php endforeach; ?>
              <?php foreach ($low_stock_lots as $ql): ?>
                <div class="px-5 py-2.5 flex items-center justify-between gap-3"><span><strong><?= h($ql['lot_number']) ?></strong> — <?= h($ql['variety_name']) ?> <span class="ml-1 px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 font-semibold">Low stock: <?= (int)$ql['available_bags'] ?> bag(s)</span></span>
                  <button type="button" class="btn-ghost" onclick="openLotModal(<?= (int)$ql['id'] ?>)">Details</button></div>
              <?php endforeach; ?>
            </div>
          </div>

          <div class="card overflow-hidden">
            <div class="px-5 py-3.5 border-b border-slate-100 flex items-center justify-between">
              <h2 class="text-sm font-bold text-slate-900">Latest Releases</h2>
              <button type="button" onclick="switchTab('traceability')" class="text-xs font-semibold text-emerald-800 hover:underline cursor-pointer">Open trace</button>
            </div>
            <div class="divide-y divide-slate-100 max-h-60 overflow-y-auto text-xs">
              <?php if (!$distributions_list): ?><p class="p-6 text-center text-slate-400">No releases recorded yet.</p><?php endif; ?>
              <?php foreach (array_slice($distributions_list, 0, 6) as $d): ?>
                <div class="px-5 py-2.5 flex items-center justify-between gap-3">
                  <span class="min-w-0"><strong class="text-emerald-800"><?= h($d['distribution_code']) ?></strong> &bull; <?= h($d['farmer_name']) ?><br><span class="text-slate-500"><?= h($d['barangay_name']) ?> &bull; <?= h($d['lot_number']) ?> &bull; <?= (int)$d['bags_released'] ?> bags</span></span>
                  <span class="text-slate-400 shrink-0"><?= h($d['date_distributed']) ?></span>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
      </section>

      <!-- ================= TAB: VIABILITY ================= -->
      <section id="tab-viability" class="tab-panel space-y-6">
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
          <div class="lg:col-span-5 card p-5" id="logTestCard">
            <h2 class="text-sm font-bold text-slate-900 mb-3 flex items-center gap-2"><i data-lucide="flask-conical" class="w-4 h-4 text-amber-600"></i>Log Germination / Ragdoll Test</h2>
            <form method="POST" class="space-y-3">
              <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="log_viability_test">
              <div>
                <label class="lbl">Seed Lot</label>
                <select name="seed_lot_id" id="testLotSelect" required class="inp">
                  <?php foreach ($seed_lots_list as $sl): if ($sl['viability_status'] === 'Expired') continue; ?>
                    <option value="<?= (int)$sl['id'] ?>"><?= h($sl['lot_number']) ?> — <?= h($sl['variety_name']) ?> (<?= h($sl['viability_percentage']) ?>% • <?= h($sl['viability_status']) ?>)</option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="grid grid-cols-2 gap-3">
                <div><label class="lbl">Test Date</label><input type="date" name="test_date" value="<?= $today ?>" max="<?= $today ?>" required class="inp"></div>
                <div><label class="lbl">Germination (%)</label><input type="number" step="0.01" min="0" max="100" name="germination_rate" id="germInput" oninput="previewGerm()" required placeholder="e.g., 91.00" class="inp"></div>
              </div>
              <p id="germPreview" class="hidden text-xs font-semibold rounded-lg px-3 py-2"></p>
              <div><label class="lbl">Testing Notes</label><textarea name="notes" rows="2" placeholder="Sample count, moisture/storage condition..." class="inp"></textarea></div>
              <button type="submit" class="btn-primary w-full py-2.5 text-sm">Record Test Result</button>
            </form>
          </div>

          <div class="lg:col-span-7 card p-5 flex flex-col">
            <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
              <h2 class="text-sm font-bold text-slate-900">Viability Test Audit Log</h2>
              <div class="flex items-center gap-2">
                <input type="text" id="logSearch" oninput="filterLogs()" placeholder="Search lot, variety, tester..." class="inp-sm w-48">
                <select id="logResult" onchange="filterLogs()" class="inp-sm"><option value="ALL">All results</option><option value="pass">Passed</option><option value="fail">Failed</option></select>
              </div>
            </div>
            <div class="overflow-auto max-h-72 flex-1">
              <table id="logTable" class="w-full text-left text-xs">
                <thead class="thead sticky top-0"><tr><th class="th">Date</th><th class="th">Lot</th><th class="th">Variety</th><th class="th">Rate</th><th class="th">Next Due</th><th class="th">Tester</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                  <?php if (!$viability_logs): ?><tr><td colspan="6" class="py-6 text-center text-slate-400">No germination tests logged yet.</td></tr>
                  <?php else: foreach ($viability_logs as $vl): $ok = (float)$vl['germination_rate'] >= PASS_THRESHOLD; ?>
                    <tr class="log-row" data-result="<?= $ok ? 'pass' : 'fail' ?>">
                      <td class="td"><?= h($vl['test_date']) ?></td><td class="td font-bold"><?= h($vl['lot_number']) ?></td><td class="td"><?= h($vl['variety_name']) ?></td>
                      <td class="td font-bold <?= $ok ? 'text-emerald-700' : 'text-red-600' ?>"><?= h($vl['germination_rate']) ?>%</td>
                      <td class="td"><?= h($vl['next_scheduled_test'] ?: '—') ?></td><td class="td"><?= h($vl['tester_name']) ?></td>
                    </tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>

        <div class="card overflow-hidden">
          <div class="px-5 py-4 border-b border-slate-100 space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-3">
              <div><h2 class="text-sm font-bold text-slate-900">Seed Lot Quality &amp; Shelf-Life Schedule</h2><p class="text-xs text-slate-500">6-month viability cycle &bull; &ge;<?= (int)PASS_THRESHOLD ?>% germination passes</p></div>
              <button type="button" class="btn-ghost" onclick="exportTableCsv('lotTable', 'seed_lot_quality')"><i data-lucide="download" class="w-3.5 h-3.5 text-emerald-700"></i>Export CSV</button>
            </div>
            <div class="flex flex-wrap items-center gap-2">
              <input type="text" id="lotSearch" oninput="filterLots()" placeholder="Search lot number or variety..." class="inp-sm w-full sm:w-64">
              <select id="lotStatus" onchange="filterLots()" class="inp-sm">
                <option value="ALL">All statuses</option><option value="Viable">Viable</option><option value="Needs Retesting">Needs Retesting</option><option value="Quarantined">Quarantined</option><option value="Expired">Expired</option><option value="DUE">Overdue / due soon</option><option value="LOW">Low stock</option>
              </select>
              <button type="button" class="btn-ghost" onclick="document.getElementById('lotSearch').value='';document.getElementById('lotStatus').value='ALL';filterLots()">Reset</button>
              <span class="text-xs text-slate-500 ml-auto"><span id="lotCount"><?= count($seed_lots_list) ?></span> lot(s) shown</span>
            </div>
          </div>
          <div class="overflow-x-auto">
            <table id="lotTable" class="w-full text-left text-xs">
              <thead class="thead"><tr><th class="th">Lot Number</th><th class="th">Variety</th><th class="th">Available</th><th class="th">Last Tested</th><th class="th">Next Test Due</th><th class="th">Viability</th><th class="th">Status</th><th class="th no-csv text-right">Actions</th></tr></thead>
              <tbody class="divide-y divide-slate-100">
                <?php foreach ($seed_lots_list as $sl):
                  $st = $sl['viability_status']; $due = $sl['next_test_due_date'] ?? ''; $avail = (int)$sl['available_bags'];
                  $isOver = ($due !== '' && $due < $today && $st !== 'Expired' && $avail > 0);
                  $isSoon = ($due !== '' && !$isOver && $due <= $soon && $st !== 'Expired' && $avail > 0);
                  $isLow  = ($st === 'Viable' && $avail > 0 && $avail <= LOW_STOCK_BAGS);
                  $badge = match ($st) { 'Viable' => 'bg-emerald-100 text-emerald-800 border-emerald-200', 'Needs Retesting' => 'bg-amber-100 text-amber-800 border-amber-200', default => 'bg-red-100 text-red-800 border-red-200' };
                  $canRelease = ($st === 'Viable' && $avail > 0 && !$isOver);
                ?>
                <tr class="lot-row hover:bg-slate-50/80" data-status="<?= h($st) ?>" data-due="<?= ($isOver || $isSoon) ? '1' : '0' ?>" data-low="<?= $isLow ? '1' : '0' ?>" data-search="<?= h(strtolower($sl['lot_number'] . ' ' . $sl['variety_name'])) ?>">
                  <td class="td font-bold text-slate-900"><?= h($sl['lot_number']) ?></td>
                  <td class="td"><?= h($sl['variety_name']) ?> <span class="text-slate-400">(<?= h($sl['seed_type']) ?>)</span></td>
                  <td class="td font-semibold"><?= $avail ?> / <?= (int)$sl['total_bags_received'] ?> bags<?= $isLow ? ' <span class="ml-1 px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 text-[10px] font-bold">LOW</span>' : '' ?></td>
                  <td class="td"><?= h($sl['last_tested_date'] ?: '—') ?></td>
                  <td class="td font-medium whitespace-nowrap"><?= h($due ?: '—') ?><?= $isOver ? ' <span class="ml-1 px-1.5 py-0.5 rounded bg-red-600 text-white text-[10px] font-bold">OVERDUE</span>' : ($isSoon ? ' <span class="ml-1 px-1.5 py-0.5 rounded bg-amber-500 text-slate-950 text-[10px] font-bold">SOON</span>' : '') ?></td>
                  <td class="td font-bold"><?= h($sl['viability_percentage']) ?>%</td>
                  <td class="td"><span class="px-2 py-0.5 rounded-full font-semibold border <?= $badge ?>"><?= h($st) ?></span></td>
                  <td class="td text-right whitespace-nowrap space-x-1">
                    <?php if ($st !== 'Expired'): ?><button type="button" class="btn-green" onclick="jumpToLogTest(<?= (int)$sl['id'] ?>)"><i data-lucide="flask-conical" class="w-3 h-3"></i>Test</button><?php endif; ?>
                    <button type="button" class="btn-ghost" onclick="openLotModal(<?= (int)$sl['id'] ?>)"><i data-lucide="eye" class="w-3 h-3"></i>Details</button>
                    <?php if ($canRelease): ?><button type="button" class="btn-ghost" onclick="jumpToRelease(<?= (int)$sl['id'] ?>)"><i data-lucide="send" class="w-3 h-3"></i>Release</button><?php endif; ?>
                    <?php if ($st === 'Viable'): ?>
                      <form method="POST" class="inline" onsubmit="return confirm('Flag <?= h($sl['lot_number']) ?> for retesting? It will be withheld from release until a new test is logged.')">
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="flag_lot_retest"><input type="hidden" name="seed_lot_id" value="<?= (int)$sl['id'] ?>">
                        <button type="submit" class="btn-amber">Flag Retest</button>
                      </form>
                    <?php endif; ?>
                  </td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- ================= TAB: ALERTS ================= -->
      <section id="tab-alerts" class="tab-panel space-y-4">
        <div class="card p-4 space-y-3">
          <div class="flex flex-wrap items-center gap-2">
            <h2 class="text-sm font-bold text-slate-900">Testing &amp; Field Alerts Queue</h2>
            <span class="px-2 py-0.5 text-[11px] font-semibold rounded-full bg-slate-100 text-slate-700"><?= (int)$unresolved ?> Unresolved</span>
            <?php if ($overdue_alerts > 0): ?><span class="px-2 py-0.5 text-[11px] font-bold rounded-full bg-rose-100 text-rose-800 border border-rose-200"><?= (int)$overdue_alerts ?> Overdue</span><?php endif; ?>
          </div>
          <div class="grid grid-cols-1 sm:grid-cols-12 gap-2.5 pt-2 border-t border-slate-100">
            <div class="sm:col-span-5"><input type="text" id="alertSearch" oninput="filterAlerts()" placeholder="Search lot, variety, title, message..." class="inp-sm w-full"></div>
            <div class="sm:col-span-3"><select id="alertType" onchange="filterAlerts()" class="inp-sm w-full"><option value="ALL">All alert types</option><?php foreach ($alertTypes as $at): ?><option value="<?= h($at) ?>"><?= h($at) ?></option><?php endforeach; ?></select></div>
            <div class="sm:col-span-2"><select id="alertStatus" onchange="filterAlerts()" class="inp-sm w-full"><option value="ALL">All statuses</option><option value="UNRESOLVED">Unresolved</option><option value="OVERDUE">Overdue only</option><option value="RESOLVED">Resolved</option></select></div>
            <div class="sm:col-span-2"><button type="button" class="btn-ghost w-full py-2" onclick="resetAlertFilters()">Reset</button></div>
          </div>
        </div>

        <form id="bulkAlertsForm" method="POST" onsubmit="return confirmBulkResolve()">
          <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="bulk_resolve_notifications">
          <?php if ($unresolved > 0): ?>
            <div class="mb-3 px-4 py-2.5 rounded-xl bg-slate-100/90 border border-slate-200/80 flex flex-wrap items-center justify-between gap-2 text-xs">
              <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer select-none"><input type="checkbox" id="selectAllAlerts" onchange="toggleAllAlerts(this.checked)" class="w-4 h-4 rounded border-slate-300 text-emerald-700"> Select all visible unresolved (<span id="selectedAlertCount">0</span> selected)</label>
              <button type="submit" id="bulkResolveBtn" disabled class="btn-primary"><i data-lucide="check-check" class="w-3.5 h-3.5"></i>Resolve Selected</button>
            </div>
          <?php endif; ?>
          <div id="alertsList" class="space-y-3">
            <?php if (!$notifications_list): ?><div class="card p-8 text-center text-xs text-slate-400">No alerts found.</div>
            <?php else: foreach ($notifications_list as $n):
              $isRead = (int)$n['is_read'] === 1; $dd = $n['due_date'] ?? null;
              $isOver = (!$isRead && !empty($dd) && $dd < $today);
              $isSoon = (!$isRead && !empty($dd) && !$isOver && $dd <= $soon);
              $daysOver = $isOver ? (int)floor((strtotime($today) - strtotime($dd)) / 86400) : 0;
              $cardStyle = $isRead ? 'border-slate-200 opacity-65' : ($isOver ? 'border-rose-300 bg-rose-50/30' : (($isSoon || $n['notification_type'] === 'Low Viability Alert') ? 'border-amber-300' : 'border-slate-200'));
              $badgeStyle = $isRead ? 'bg-slate-100 text-slate-700' : ($isOver ? 'bg-rose-100 text-rose-800' : (($isSoon || $n['notification_type'] === 'Low Viability Alert') ? 'bg-amber-100 text-amber-800' : 'bg-sky-100 text-sky-800'));
              $blob = strtolower(($n['notification_type'] ?? '') . ' ' . ($n['title'] ?? '') . ' ' . ($n['message'] ?? '') . ' ' . ($n['lot_number'] ?? '') . ' ' . ($n['variety_name'] ?? ''));
            ?>
              <div class="alert-item card p-4 <?= $cardStyle ?> flex flex-col sm:flex-row sm:items-start justify-between gap-4" data-type="<?= h($n['notification_type']) ?>" data-status="<?= $isRead ? 'RESOLVED' : 'UNRESOLVED' ?>" data-overdue="<?= $isOver ? '1' : '0' ?>" data-search="<?= h($blob) ?>">
                <div class="flex items-start gap-3 min-w-0">
                  <?php if (!$isRead): ?><input type="checkbox" name="notification_ids[]" value="<?= (int)$n['id'] ?>" onchange="syncBulk()" class="alert-checkbox mt-1 w-4 h-4 rounded border-slate-300 text-emerald-700 shrink-0 cursor-pointer"><?php endif; ?>
                  <div class="space-y-1.5 min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                      <span class="px-2 py-0.5 text-[10px] font-bold uppercase rounded-md <?= $badgeStyle ?>"><?= h($n['notification_type']) ?></span>
                      <?php if ($isOver): ?><span class="px-2 py-0.5 text-[10px] font-bold uppercase rounded-md bg-red-600 text-white">Overdue by <?= $daysOver ?> <?= $daysOver === 1 ? 'day' : 'days' ?></span>
                      <?php elseif ($isSoon): ?><span class="px-2 py-0.5 text-[10px] font-bold uppercase rounded-md bg-amber-500 text-slate-950">Due within <?= RETEST_WARN_DAYS ?>d</span><?php endif; ?>
                      <h3 class="text-sm font-bold text-slate-900"><?= h($n['title']) ?></h3>
                    </div>
                    <?php if (!empty($n['lot_number'])): ?>
                      <div class="flex flex-wrap items-center gap-2 text-[11px] text-slate-600 bg-slate-50 border border-slate-200/70 rounded-lg px-2.5 py-1">
                        <span>Lot: <strong class="text-slate-800"><?= h($n['lot_number']) ?></strong></span>
                        <?php if (!empty($n['variety_name'])): ?><span>&bull; <strong class="text-slate-800"><?= h($n['variety_name']) ?></strong></span><?php endif; ?>
                        <span>&bull; Stock: <strong class="text-slate-800"><?= (int)$n['available_bags'] ?> bags</strong></span>
                        <span>&bull; Status: <strong class="text-slate-800"><?= h($n['viability_status']) ?></strong></span>
                      </div>
                    <?php endif; ?>
                    <p class="text-xs text-slate-600 leading-relaxed"><?= h($n['message']) ?></p>
                    <p class="text-[11px] text-slate-400">Created: <?= h($n['created_at']) ?><?php if (!empty($dd)): ?> &bull; Due: <span class="<?= $isOver ? 'text-rose-700 font-bold' : 'text-slate-600 font-medium' ?>"><?= h($dd) ?></span><?php endif; ?></p>
                  </div>
                </div>
                <div class="flex items-center gap-2 shrink-0">
                  <?php if (!empty($n['seed_lot_id']) && !$isRead && ($n['viability_status'] ?? '') !== 'Expired'): ?><button type="button" class="btn-green" onclick="jumpToLogTest(<?= (int)$n['seed_lot_id'] ?>)"><i data-lucide="flask-conical" class="w-3.5 h-3.5"></i>Log Test</button><?php endif; ?>
                  <?php if (!$isRead): ?><button type="button" class="btn-primary" onclick="resolveSingle(<?= (int)$n['id'] ?>, <?= $isOver ? 'true' : 'false' ?>)">Resolve</button>
                  <?php else: ?><span class="inline-flex items-center gap-1 text-xs font-medium text-slate-400"><i data-lucide="check-circle-2" class="w-3.5 h-3.5 text-emerald-600"></i>Resolved</span><?php endif; ?>
                </div>
              </div>
            <?php endforeach; endif; ?>
          </div>
        </form>
        <form id="singleResolveForm" method="POST" class="hidden"><input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="mark_notification_read"><input type="hidden" name="notification_id" id="singleResolveId"></form>
      </section>

      <!-- ================= TAB: RECOMMENDATION & RELEASE ================= -->
      <section id="tab-recommendation" class="tab-panel space-y-6">
        <?php if ($last_release_receipt): $rc = $last_release_receipt; ?>
          <div id="releaseReceiptCard" class="bg-white rounded-2xl border-2 border-emerald-600 shadow-md overflow-hidden">
            <div class="bg-[#052e23] text-white px-5 py-3.5 flex flex-wrap items-center justify-between gap-3">
              <div><p class="text-xs font-bold uppercase tracking-wider text-amber-300">Official Seed Release Acknowledgment Slip</p>
                <p class="text-[11px] text-emerald-200/85">OMAg Labo &bull; Reference: <strong><?= h($rc['distribution_code']) ?></strong></p></div>
              <div class="no-print flex items-center gap-2">
                <button type="button" onclick="printReleaseReceipt()" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-amber-400 hover:bg-amber-300 text-emerald-950 text-xs font-bold cursor-pointer"><i data-lucide="printer" class="w-3.5 h-3.5"></i>Print Release Slip</button>
                <button type="button" onclick="document.getElementById('releaseReceiptCard').remove()" class="px-2.5 py-1.5 rounded-lg bg-white/10 hover:bg-white/20 text-white text-xs font-medium cursor-pointer">Close</button>
              </div>
            </div>
            <div class="p-5 grid grid-cols-1 md:grid-cols-3 gap-4 text-xs bg-emerald-50/30">
              <div class="bg-white p-3.5 rounded-xl border border-slate-200/80 space-y-1"><p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Beneficiary Farmer</p><p class="text-sm font-bold"><?= h($rc['farmer_name']) ?></p><p>RSBSA: <strong><?= h($rc['rsbsa_number']) ?></strong></p><p>Barangay: <strong><?= h($rc['barangay_name']) ?></strong> (<?= h($rc['ecosystem_type']) ?> &bull; <?= number_format($rc['farm_area_ha'], 2) ?> ha)</p></div>
              <div class="bg-white p-3.5 rounded-xl border border-slate-200/80 space-y-1"><p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Seed Lot &amp; Traceability</p><p class="text-sm font-bold text-emerald-800"><?= h($rc['lot_number']) ?></p><p>Variety: <strong><?= h($rc['variety_name']) ?></strong> (<?= h($rc['seed_type']) ?>)</p><p>Viability: <strong><?= number_format($rc['viability_pct'], 2) ?>%</strong> &bull; <?= h($rc['cropping_season']) ?> <?= (int)$rc['cropping_year'] ?></p></div>
              <div class="bg-white p-3.5 rounded-xl border border-slate-200/80 space-y-1"><p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Allocation &amp; Valuation</p><p class="text-sm font-bold"><?= (int)$rc['bags_released'] ?> Bags (<?= number_format($rc['total_weight_kg'], 2) ?> kg)</p><p>Subsidy Value: <strong class="text-emerald-800">₱<?= number_format($rc['total_value_php'], 2) ?></strong></p><p class="text-slate-500">Released by: <?= h($rc['released_by']) ?> on <?= h($rc['date_distributed']) ?></p></div>
              <?php if ($rc['override'] !== ''): ?><div class="md:col-span-3 text-[11px] text-amber-900 bg-amber-50 border border-amber-300 rounded-lg px-3 py-2">Released with override confirmation: <?= h($rc['override']) ?>.</div><?php endif; ?>
            </div>
          </div>
        <?php endif; ?>

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
          <div class="lg:col-span-5 card p-5 space-y-4 self-start">
            <div class="flex items-center justify-between gap-2">
              <div><h2 class="text-sm font-bold text-slate-900">Ecosystem Seed Adviser</h2><p class="text-xs text-slate-500">Matches varieties to the farm parcel &amp; barangay</p></div>
              <span id="syncPill" class="hidden px-2 py-0.5 text-[10px] font-bold uppercase rounded-full bg-emerald-100 text-emerald-800 border border-emerald-200">Synced to farmer</span>
            </div>
            <div>
              <label class="lbl" for="recBrgy">Target Barangay</label>
              <select id="recBrgy" onchange="renderRecommendation(false, null); refreshRelease()" class="inp">
                <?php foreach ($barangays_list as $b): ?>
                  <option value="<?= (int)$b['id'] ?>" data-name="<?= h($b['name']) ?>" data-irr="<?= (float)$b['irrigated_ha'] ?>" data-low="<?= (float)$b['rainfed_lowland_ha'] ?>" data-upl="<?= (float)$b['rainfed_upland_ha'] ?>" data-dom="<?= h($b['dominant_ecosystem']) ?>">#<?= (int)$b['brgy_number'] ?> — <?= h($b['name']) ?> (<?= h($b['dominant_ecosystem']) ?>)</option>
                <?php endforeach; ?>
              </select>
            </div>
            <div id="recBox" class="p-4 rounded-xl bg-slate-50/80 border border-slate-200/80 space-y-3 text-xs"></div>
          </div>

          <div class="lg:col-span-7 card p-5 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2"><i data-lucide="send" class="w-4 h-4 text-emerald-700"></i>Record Seed Distribution Release</h2>
              <div class="flex items-center gap-1.5"><span class="px-2 py-0.5 text-[11px] font-semibold rounded-md bg-emerald-50 text-emerald-800 border border-emerald-200/80">FIFO priority</span><span class="px-2 py-0.5 text-[11px] font-medium rounded-md bg-slate-100 text-slate-600">&ge;<?= (int)PASS_THRESHOLD ?>% viable &amp; not overdue</span></div>
            </div>
            <form method="POST" id="releaseForm" class="grid grid-cols-1 sm:grid-cols-2 gap-3.5 text-sm">
              <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="create_distribution">
              <div class="sm:col-span-2 space-y-1.5">
                <div class="flex items-center justify-between gap-2"><label class="lbl !mb-0" for="relFarmer">RSBSA Farmer (active)</label>
                  <input type="text" id="farmerQuick" oninput="filterFarmerOptions()" placeholder="Quick filter name / RSBSA / barangay..." class="inp-sm w-60 !py-1"></div>
                <select name="farmer_id" id="relFarmer" onchange="onFarmerSelected()" required class="inp">
                  <option value="">-- Select registered farmer --</option>
                  <?php foreach ($active_farmers_list as $f): ?>
                    <option value="<?= (int)$f['id'] ?>" data-brgy-id="<?= (int)$f['barangay_id'] ?>" data-brgy-name="<?= h($f['barangay_name']) ?>" data-eco="<?= h($f['ecosystem_type']) ?>" data-area="<?= (float)$f['farm_area_ha'] ?>"><?= h($f['rsbsa_number']) ?> — <?= h($f['last_name'] . ', ' . $f['first_name']) ?> (<?= h($f['barangay_name']) ?> | <?= h($f['ecosystem_type']) ?> | <?= number_format((float)$f['farm_area_ha'], 2) ?> ha)</option>
                  <?php endforeach; ?>
                </select>
                <div id="farmerBanner" class="hidden p-3 rounded-xl bg-emerald-50/70 border border-emerald-200/90 text-xs text-emerald-950 space-y-1.5">
                  <div class="flex flex-wrap items-center justify-between gap-2"><span id="farmerBannerText"></span><button type="button" onclick="applySuggestedBags()" class="btn-primary !py-1">Apply suggested bags</button></div>
                  <p id="capGuide" class="text-[11px] text-emerald-800"></p>
                </div>
              </div>

              <div class="sm:col-span-2 space-y-1.5">
                <div class="flex flex-wrap items-center justify-between gap-2"><label class="lbl !mb-0" for="relLot">Viable Seed Lot (FIFO order)</label>
                  <div class="flex items-center gap-2 text-[11px]">
                    <label class="inline-flex items-center gap-1.5 text-slate-600 font-medium cursor-pointer"><input type="checkbox" id="recOnly" onchange="filterLotOptions()" class="rounded border-slate-300 text-emerald-700"> Recommended only</label>
                    <input type="text" id="lotQuick" oninput="filterLotOptions()" placeholder="Filter lot / variety..." class="inp-sm w-36 !py-1"></div></div>
                <select name="seed_lot_id" id="relLot" onchange="refreshRelease()" required class="inp">
                  <?php if (!$viableLots): ?><option value="">No releasable seed lots in stock</option>
                  <?php else: foreach ($viableLots as $i => $sl): ?>
                    <option value="<?= (int)$sl['id'] ?>" data-avail="<?= (int)$sl['available_bags'] ?>" data-weight="<?= (float)$sl['bag_weight_kg'] ?>" data-cost="<?= (float)$sl['unit_cost_php'] ?>" data-variety="<?= h($sl['variety_name']) ?>" data-viab="<?= (float)$sl['viability_percentage'] ?>" data-due="<?= h($sl['next_test_due_date']) ?>" data-fifo="<?= $i === 0 ? '1' : '0' ?>">
                      <?= $i === 0 ? '[FIFO FIRST] ' : '' ?><?= h($sl['lot_number']) ?> — <?= h($sl['variety_name']) ?> (<?= (int)$sl['available_bags'] ?> bags • <?= (float)$sl['bag_weight_kg'] ?>kg • <?= number_format((float)$sl['viability_percentage'], 1) ?>% • due <?= h($sl['next_test_due_date']) ?>)</option>
                  <?php endforeach; endif; ?>
                </select>
                <div id="lotMeta" class="flex flex-wrap items-center justify-between gap-2 text-[11px] text-slate-500 px-1"></div>
                <p id="warnSuit" class="hidden text-xs font-medium text-amber-900 bg-amber-50 border border-amber-300 rounded-lg px-3 py-2"></p>
                <p id="warnCap" class="hidden text-xs font-medium text-rose-800 bg-rose-50 border border-rose-200 rounded-lg px-3 py-2"></p>
                <label id="ackWrap" class="hidden items-start gap-2 text-xs font-semibold text-slate-700 bg-slate-50 border border-slate-300 rounded-lg px-3 py-2 cursor-pointer"><input type="checkbox" name="ack_override" id="ackOverride" value="1" onchange="refreshRelease()" class="mt-0.5 rounded border-slate-300 text-emerald-700"><span>I have reviewed the warning(s) above and confirm this release as a technical exception.</span></label>
              </div>

              <div><label class="lbl" for="relBags">Bags to Release</label><input type="number" name="bags_released" id="relBags" oninput="refreshRelease()" min="1" value="2" required class="inp"></div>
              <div><label class="lbl" for="relDate">Date Released</label><input type="date" name="date_distributed" id="relDate" max="<?= $today ?>" value="<?= $today ?>" onchange="autoSeason()" required class="inp"></div>
              <div><label class="lbl" for="relSeason">Cropping Season <span class="text-[10px] font-normal text-emerald-700">(auto)</span></label>
                <select name="cropping_season" id="relSeason" onchange="refreshRelease()" class="inp"><option value="Wet Season" <?= $defaultSeason === 'Wet Season' ? 'selected' : '' ?>>Wet Season (May – Oct)</option><option value="Dry Season" <?= $defaultSeason === 'Dry Season' ? 'selected' : '' ?>>Dry Season (Nov – Apr)</option></select></div>
              <div><label class="lbl" for="relYear">Cropping Year</label><input type="number" name="cropping_year" id="relYear" onchange="refreshRelease()" value="<?= date('Y') ?>" min="2000" max="<?= (int)date('Y') + 1 ?>" required class="inp"></div>

              <div class="sm:col-span-2 p-3.5 rounded-xl bg-slate-50 border border-slate-200/90 grid grid-cols-3 gap-2 text-xs">
                <div><span class="block text-[10px] uppercase tracking-wider text-slate-400 font-semibold">Total Weight</span><strong id="estWeight" class="text-sm">0.00 kg</strong></div>
                <div><span class="block text-[10px] uppercase tracking-wider text-slate-400 font-semibold">Subsidy Value</span><strong id="estValue" class="text-sm text-emerald-800">₱0.00</strong></div>
                <div><span class="block text-[10px] uppercase tracking-wider text-slate-400 font-semibold">Remaining Stock</span><strong id="estRemain" class="text-sm">—</strong></div>
              </div>
              <div class="sm:col-span-2"><button type="submit" id="releaseBtn" class="btn-primary w-full py-2.5 text-sm">Confirm &amp; Release Seeds</button></div>
            </form>
          </div>
        </div>
      </section>

      <!-- ================= TAB: TRACEABILITY ================= -->
      <section id="tab-traceability" class="tab-panel space-y-4">
        <div class="card p-4 space-y-3">
          <div class="flex flex-wrap items-center justify-between gap-3">
            <div><h2 class="text-sm font-bold text-slate-900">End-to-End Seed Lot &amp; Barangay Traceability</h2><p class="text-xs text-slate-500">Trace releases by lot, barangay, cluster, variety, season, farmer or status</p></div>
            <div class="flex items-center gap-2">
              <button type="button" class="btn-ghost" onclick="exportTableCsv('traceTable', 'lot_traceability')"><i data-lucide="download" class="w-3.5 h-3.5 text-emerald-700"></i>Export CSV</button>
              <button type="button" class="btn-ghost" onclick="resetTraceFilters()">Reset</button>
            </div>
          </div>
          <div class="grid grid-cols-1 sm:grid-cols-12 gap-2.5 pt-2 border-t border-slate-100">
            <div class="sm:col-span-4"><input type="text" id="traceSearch" oninput="filterTrace()" placeholder="Search release code, lot, barangay, farmer, RSBSA..." class="inp-sm w-full"></div>
            <div class="sm:col-span-2"><select id="traceBrgy" onchange="filterTrace()" class="inp-sm w-full"><option value="ALL">All barangays</option><?php foreach ($traceBarangays as $tb): ?><option value="<?= h(strtolower($tb)) ?>"><?= h($tb) ?></option><?php endforeach; ?></select></div>
            <div class="sm:col-span-2"><select id="traceVar" onchange="filterTrace()" class="inp-sm w-full"><option value="ALL">All varieties</option><?php foreach ($traceVarieties as $tv): ?><option value="<?= h(strtolower($tv)) ?>"><?= h($tv) ?></option><?php endforeach; ?></select></div>
            <div class="sm:col-span-2"><select id="traceCluster" onchange="filterTrace()" class="inp-sm w-full"><option value="ALL">All clusters</option><?php foreach (array_unique(array_filter(array_column($associations_list, 'cluster_number'))) as $cn): ?><option value="<?= (int)$cn ?>">Cluster <?= (int)$cn ?></option><?php endforeach; ?></select></div>
            <div class="sm:col-span-1"><select id="traceSeason" onchange="filterTrace()" class="inp-sm w-full"><option value="ALL">Season</option><option value="wet season">Wet</option><option value="dry season">Dry</option></select></div>
            <div class="sm:col-span-1"><select id="traceStatus" onchange="filterTrace()" class="inp-sm w-full"><option value="ALL">Status</option><option value="Released">Released</option><option value="Cancelled">Cancelled</option></select></div>
          </div>
        </div>
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
          <div class="card px-4 py-3"><span class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Matching Releases</span><p id="trCount" class="text-base font-bold mt-0.5">0</p></div>
          <div class="card px-4 py-3"><span class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Bags Released</span><p id="trBags" class="text-base font-bold text-emerald-800 mt-0.5">0 bags</p></div>
          <div class="card px-4 py-3"><span class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Seed Weight</span><p id="trWeight" class="text-base font-bold mt-0.5">0.00 kg</p></div>
          <div class="card px-4 py-3"><span class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Subsidy Value</span><p id="trValue" class="text-base font-bold text-emerald-800 mt-0.5">₱0.00</p></div>
        </div>
        <div class="card overflow-hidden"><div class="overflow-x-auto">
          <table id="traceTable" class="w-full text-left text-xs">
            <thead class="thead"><tr><th class="th">Release &amp; Season</th><th class="th">Lot Number</th><th class="th">Variety</th><th class="th">Barangay / Cluster</th><th class="th">RSBSA Farmer</th><th class="th">Bags / Weight</th><th class="th text-right">Value (PHP)</th><th class="th">Date &amp; Status</th><th class="th no-csv text-right">Slip</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
              <?php if (!$distributions_list): ?><tr><td colspan="9" class="py-8 text-center text-slate-400">No seed distributions recorded yet.</td></tr>
              <?php else: foreach ($distributions_list as $d):
                $season = trim($d['cropping_season'] . ' ' . $d['cropping_year']);
                $badge = $d['status'] === 'Released' ? 'bg-emerald-100 text-emerald-800 border-emerald-200' : ($d['status'] === 'Cancelled' ? 'bg-rose-100 text-rose-800 border-rose-200' : 'bg-slate-100 text-slate-700 border-slate-200');
                $payload = h(json_encode(['code' => $d['distribution_code'], 'lot' => $d['lot_number'], 'variety' => $d['variety_name'], 'type' => $d['seed_type'], 'barangay' => $d['barangay_name'], 'farmer' => $d['farmer_name'], 'rsbsa' => $d['rsbsa_number'], 'bags' => (int)$d['bags_released'], 'kg' => (float)$d['total_weight_kg'], 'php' => (float)$d['total_financial_value_php'], 'season' => $season, 'date' => $d['date_distributed'], 'status' => $d['status']]));
              ?>
                <tr class="trace-row hover:bg-slate-50/80" data-bags="<?= (int)$d['bags_released'] ?>" data-weight="<?= (float)$d['total_weight_kg'] ?>" data-cost="<?= (float)$d['total_financial_value_php'] ?>" data-barangay="<?= h(strtolower($d['barangay_name'])) ?>" data-variety="<?= h(strtolower($d['variety_name'])) ?>" data-cluster="<?= (int)($d['cluster_number'] ?? 0) ?>" data-season="<?= h(strtolower($d['cropping_season'])) ?>" data-status="<?= h($d['status']) ?>" data-lot="<?= h($d['lot_number']) ?>" data-lot-id="<?= (int)$d['seed_lot_id'] ?>">
                  <td class="td font-bold text-emerald-800 whitespace-nowrap"><?= h($d['distribution_code']) ?><span class="block text-[10px] font-semibold text-slate-500"><?= h($season) ?></span></td>
                  <td class="td font-semibold whitespace-nowrap"><button type="button" onclick="openLotModal(<?= (int)$d['seed_lot_id'] ?>)" class="underline decoration-slate-300 hover:text-emerald-800 hover:decoration-emerald-700 cursor-pointer"><?= h($d['lot_number']) ?></button></td>
                  <td class="td"><span class="font-medium"><?= h($d['variety_name']) ?></span><span class="block text-[10px] text-slate-400"><?= h($d['seed_type']) ?></span></td>
                  <td class="td whitespace-nowrap"><?= h($d['barangay_name']) ?><?= !empty($d['cluster_number']) ? ' <span class="text-slate-400">• C' . (int)$d['cluster_number'] . '</span>' : '' ?></td>
                  <td class="td"><span class="font-medium"><?= h($d['farmer_name']) ?></span><span class="block text-[11px] text-slate-400"><?= h($d['rsbsa_number']) ?></span></td>
                  <td class="td whitespace-nowrap font-medium"><?= (int)$d['bags_released'] ?> bags <span class="text-slate-400">(<?= number_format((float)$d['total_weight_kg'], 0) ?> kg)</span></td>
                  <td class="td text-right font-semibold whitespace-nowrap">₱<?= number_format((float)$d['total_financial_value_php'], 2) ?></td>
                  <td class="td whitespace-nowrap"><span class="block"><?= h($d['date_distributed']) ?></span><span class="inline-block mt-0.5 px-2 py-0.5 text-[10px] font-bold rounded-full border <?= $badge ?>"><?= h($d['status']) ?></span></td>
                  <td class="td text-right"><button type="button" class="btn-ghost" onclick='printSlip(<?= $payload ?>)'><i data-lucide="printer" class="w-3 h-3"></i>Slip</button></td>
                </tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
        </div></div>
      </section>

      <!-- ================= TAB: FEEDBACK ================= -->
      <section id="tab-feedback" class="tab-panel space-y-6">
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
          <div class="lg:col-span-4 card p-5 self-start">
            <h2 class="text-sm font-bold text-slate-900 mb-3">Log Field Monitoring Feedback</h2>
            <form method="POST" class="space-y-3">
              <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="add_feedback">
              <div><label class="lbl">Distribution Record</label>
                <select name="distribution_id" required class="inp">
                  <?php foreach ($distributions_list as $d): if ($d['status'] === 'Cancelled') continue; ?><option value="<?= (int)$d['id'] ?>"><?= h($d['distribution_code']) ?> — <?= h($d['farmer_name']) ?> (<?= h($d['lot_number']) ?>)</option><?php endforeach; ?>
                </select></div>
              <div><label class="lbl">Field Germination Rating</label>
                <select name="field_germination_rating" required class="inp"><option>Excellent</option><option selected>Good</option><option>Fair</option><option value="Poor">Poor (triggers alert)</option></select></div>
              <div class="grid grid-cols-2 gap-3">
                <div><label class="lbl">Crop Stage</label><select name="crop_stage" class="inp"><option>Seedling</option><option>Vegetative</option><option>Reproductive</option><option>Ripening</option><option selected>Harvest</option></select></div>
                <div><label class="lbl">Observation Date</label><input type="date" name="observation_date" max="<?= $today ?>" value="<?= $today ?>" class="inp"></div>
              </div>
              <div><label class="lbl">Harvest Yield (Cavans)</label><input type="number" step="0.01" min="0" name="harvest_yield_cavans" placeholder="Optional" class="inp"></div>
              <div><label class="lbl">Pest / Disease Observed</label><input type="text" name="pest_disease_observed" placeholder="None / Rat / Blast / BPH / Tungro..." class="inp"></div>
              <div><label class="lbl">Field Observations</label><textarea name="feedback_notes" rows="2" class="inp"></textarea></div>
              <button type="submit" class="btn-primary w-full py-2.5 text-sm">Submit Field Feedback</button>
            </form>
          </div>
          <div class="lg:col-span-8 card overflow-hidden">
            <div class="px-5 py-4 border-b border-slate-100 space-y-3">
              <div class="flex flex-wrap items-center justify-between gap-2"><h2 class="text-sm font-bold text-slate-900">Recorded Field Feedbacks</h2>
                <button type="button" class="btn-ghost" onclick="exportTableCsv('fbTable', 'field_feedback')"><i data-lucide="download" class="w-3.5 h-3.5 text-emerald-700"></i>Export CSV</button></div>
              <div class="flex flex-wrap items-center gap-2">
                <input type="text" id="fbSearch" oninput="filterFeedback()" placeholder="Search farmer, barangay, lot, pest, notes..." class="inp-sm w-full sm:w-64">
                <select id="fbRating" onchange="filterFeedback()" class="inp-sm"><option value="ALL">All ratings</option><option>Excellent</option><option>Good</option><option>Fair</option><option>Poor</option></select>
                <label class="inline-flex items-center gap-1.5 text-xs text-slate-600 font-medium cursor-pointer"><input type="checkbox" id="fbFlagged" onchange="filterFeedback()" class="rounded border-slate-300 text-emerald-700"> Flagged for review only</label>
                <span class="text-xs text-slate-500 ml-auto"><span id="fbCount"><?= count($feedbacks_list) ?></span> shown</span>
              </div>
            </div>
            <div class="overflow-x-auto max-h-[560px]">
              <table id="fbTable" class="w-full text-left text-xs">
                <thead class="thead sticky top-0"><tr><th class="th">Farmer / Barangay</th><th class="th">Lot / Variety</th><th class="th">Germination</th><th class="th">Yield</th><th class="th">Pest &amp; Notes</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                  <?php if (!$feedbacks_list): ?><tr><td colspan="5" class="py-8 text-center text-slate-400">No field feedback recorded yet.</td></tr>
                  <?php else: foreach ($feedbacks_list as $fb): $flag = stripos((string)$fb['feedback_notes'], 'Flagged for') !== false; ?>
                    <tr class="fb-row hover:bg-slate-50/80" data-rating="<?= h($fb['field_germination_rating']) ?>" data-flag="<?= $flag ? '1' : '0' ?>">
                      <td class="td font-semibold"><?= h($fb['farmer_name']) ?><br><span class="text-slate-400 font-normal"><?= h($fb['barangay_name']) ?></span></td>
                      <td class="td"><?= h($fb['lot_number']) ?><br><span class="text-slate-500"><?= h($fb['variety_name']) ?></span></td>
                      <td class="td"><span class="px-2 py-0.5 rounded-full font-semibold <?= $fb['field_germination_rating'] === 'Poor' ? 'bg-red-100 text-red-700' : 'bg-emerald-100 text-emerald-800' ?>"><?= h($fb['field_germination_rating']) ?></span></td>
                      <td class="td font-bold"><?= $fb['harvest_yield_cavans'] !== null ? h($fb['harvest_yield_cavans']) . ' cav' : '—' ?></td>
                      <td class="td"><?= h($fb['pest_disease_observed'] ?: 'None') ?> — <?= h($fb['feedback_notes']) ?><?= $flag ? ' <span class="ml-1 px-1.5 py-0.5 rounded bg-rose-100 text-rose-700 text-[10px] font-bold">REVIEW</span>' : '' ?></td>
                    </tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </section>

      <!-- ================= TAB: LOOKUP ================= -->
      <section id="tab-lookup" class="tab-panel space-y-6">
        <div class="card overflow-hidden">
          <div class="px-5 py-4 border-b border-slate-100 flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-sm font-bold text-slate-900">Agricultural Clusters &amp; Farmer Associations</h2>
            <div class="flex items-center gap-2">
              <input type="text" id="assocSearch" oninput="filterRows('assocTable', 'assocSearch')" placeholder="Search association, president, cluster..." class="inp-sm w-60">
              <button type="button" class="btn-ghost" onclick="exportTableCsv('assocTable', 'associations')"><i data-lucide="download" class="w-3.5 h-3.5 text-emerald-700"></i>CSV</button>
            </div>
          </div>
          <div class="overflow-x-auto">
            <table id="assocTable" class="w-full text-left text-xs">
              <thead class="thead"><tr><th class="th">Cluster</th><th class="th">Association</th><th class="th">President</th><th class="th text-right">Farmers</th><th class="th text-right">Area (ha)</th><th class="th">Preferred Hybrid / Inbred</th></tr></thead>
              <tbody class="divide-y divide-slate-100">
                <?php foreach ($associations_list as $a): ?>
                  <tr class="hover:bg-slate-50/80"><td class="td font-bold">Cluster <?= (int)$a['cluster_number'] ?></td><td class="td font-semibold text-slate-900"><?= h($a['name']) ?></td><td class="td"><?= h($a['president_name']) ?></td>
                    <td class="td text-right font-semibold"><?= (int)$a['registered_farmers_count'] ?></td><td class="td text-right"><?= number_format((float)$a['total_area_ha'], 2) ?></td>
                    <td class="td text-slate-600"><?= h($a['preferred_hybrid_notes'] ?? '') ?> | <?= h($a['preferred_inbred_notes'] ?? '') ?></td></tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

        <div class="card overflow-hidden">
          <div class="px-5 py-4 border-b border-slate-100 space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-3">
              <div><h2 class="text-sm font-bold text-slate-900">RSBSA Registered Farmers</h2><p class="text-xs text-slate-500"><span id="farmerCount"><?= count($farmers_list) ?></span> of <?= count($farmers_list) ?> farmer(s) shown &bull; read-only reference</p></div>
              <button type="button" class="btn-ghost" onclick="exportTableCsv('farmerTable', 'rsbsa_farmers')"><i data-lucide="download" class="w-3.5 h-3.5 text-emerald-700"></i>Export CSV</button>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-12 gap-2.5">
              <div class="sm:col-span-5"><input type="text" id="farmerSearch" oninput="filterFarmers()" placeholder="Search RSBSA #, name, barangay, association, contact..." class="inp-sm w-full"></div>
              <div class="sm:col-span-3"><select id="farmerBrgy" onchange="filterFarmers()" class="inp-sm w-full"><option value="ALL">All barangays</option><?php foreach ($barangays_list as $b): ?><option value="<?= h(strtolower($b['name'])) ?>"><?= h($b['name']) ?></option><?php endforeach; ?></select></div>
              <div class="sm:col-span-2"><select id="farmerEco" onchange="filterFarmers()" class="inp-sm w-full"><option value="ALL">All ecosystems</option><option>Irrigated</option><option>Rainfed-Lowland</option><option>Rainfed-Upland</option></select></div>
              <div class="sm:col-span-2"><select id="farmerStatus" onchange="filterFarmers()" class="inp-sm w-full"><option value="ALL">All status</option><option value="active">Active</option><option value="inactive">Inactive</option></select></div>
            </div>
          </div>
          <div class="overflow-x-auto max-h-[560px]">
            <table id="farmerTable" class="w-full text-left text-xs">
              <thead class="thead sticky top-0"><tr><th class="th">RSBSA No.</th><th class="th">Farmer</th><th class="th">Barangay</th><th class="th">Association</th><th class="th">Area &amp; Ecosystem</th><th class="th text-right">Bags Received</th><th class="th">Status</th><th class="th no-csv text-right">Action</th></tr></thead>
              <tbody class="divide-y divide-slate-100">
                <?php if (!$farmers_list): ?><tr><td colspan="8" class="py-8 text-center text-slate-400">No RSBSA farmer records available.</td></tr>
                <?php else: foreach ($farmers_list as $f): $act = (int)$f['is_active'] === 1; ?>
                  <tr class="farmer-row hover:bg-slate-50/80" data-brgy="<?= h(strtolower($f['barangay_name'])) ?>" data-eco="<?= h($f['ecosystem_type']) ?>" data-status="<?= $act ? 'active' : 'inactive' ?>">
                    <td class="td font-bold"><?= h($f['rsbsa_number']) ?></td>
                    <td class="td"><?= h($f['last_name'] . ', ' . $f['first_name']) ?><?= !empty($f['contact_number']) ? '<span class="block text-[11px] text-slate-400">' . h($f['contact_number']) . '</span>' : '' ?></td>
                    <td class="td"><?= h($f['barangay_name']) ?></td><td class="td"><?= h($f['association_name'] ?? 'Independent') ?></td>
                    <td class="td"><?= h($f['farm_area_ha']) ?> ha &bull; <?= h($f['ecosystem_type']) ?></td>
                    <td class="td text-right font-semibold"><?= (int)($farmerLifetime[$f['id']] ?? 0) ?></td>
                    <td class="td"><span class="px-2 py-0.5 rounded-full font-semibold <?= $act ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-600' ?>"><?= $act ? 'Active' : 'Inactive' ?></span></td>
                    <td class="td text-right"><?php if ($act): ?><button type="button" class="btn-green" onclick="jumpToReleaseFarmer(<?= (int)$f['id'] ?>)"><i data-lucide="send" class="w-3 h-3"></i>Release Seeds</button><?php else: ?><span class="text-slate-300">—</span><?php endif; ?></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- ================= TAB: REPORTS ================= -->
      <section id="tab-reports" class="tab-panel space-y-5">
        <?php
          $t_irr = $t_low = $t_upl = $t_ha = $t_wt = $t_cost = 0.0; $t_srv = $t_bags = 0;
          foreach ($status_report as $r) {
              $t_irr += (float)$r['irrigated_ha']; $t_low += (float)$r['rainfed_lowland_ha']; $t_upl += (float)$r['rainfed_upland_ha']; $t_ha += (float)$r['total_ha'];
              $t_srv += (int)$r['total_farmers_served']; $t_bags += (int)$r['total_bags_distributed']; $t_wt += (float)$r['total_weight_kg']; $t_cost += (float)$r['total_cost_php'];
          }
        ?>
        <div class="no-print card overflow-hidden">
          <div class="px-5 py-4 border-b border-slate-100 flex flex-wrap items-center justify-between gap-3">
            <div><h2 class="text-sm font-bold text-slate-900">Barangay Ecosystem &amp; Distribution Map</h2><p class="text-xs text-slate-500">Marker size = rice area &bull; colour = dominant ecosystem &bull; click a marker for details</p></div>
            <div class="flex flex-wrap items-center gap-3 text-xs font-medium text-slate-600 bg-slate-50 px-3 py-1.5 rounded-lg border border-slate-200/70">
              <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-full bg-emerald-600"></span>Irrigated</span>
              <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-full bg-amber-500"></span>Rainfed-Lowland</span>
              <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-full bg-sky-600"></span>Rainfed-Upland</span>
            </div>
          </div>
          <div id="agriMap" class="h-[480px] w-full z-10"></div>
        </div>

        <div class="no-print card p-4 space-y-3">
          <div class="flex flex-wrap items-center justify-between gap-3">
            <div><h2 class="text-sm font-bold text-slate-900">Status Report</h2><p class="text-xs text-slate-500">Pick a period, filter rows, then print or export.</p></div>
            <div class="flex items-center gap-2">
              <button type="button" class="btn-ghost py-2" onclick="exportTableCsv('financialReportTable', 'barangay_status_report')"><i data-lucide="download" class="w-3.5 h-3.5 text-emerald-700"></i>Export CSV</button>
              <button type="button" class="btn-ghost py-2" onclick="exportReportPdf()"><i data-lucide="file-down" class="w-3.5 h-3.5 text-emerald-700"></i>Export PDF</button>
              <button type="button" class="btn-primary py-2" onclick="window.print()"><i data-lucide="printer" class="w-3.5 h-3.5"></i>Print / Save as PDF</button>
            </div>
          </div>
          <form method="GET" class="flex flex-wrap items-end gap-2.5 pt-2.5 border-t border-slate-100">
            <input type="hidden" name="tab" value="reports">
            <div><label class="lbl">Cropping Year</label><select name="rep_year" class="inp-sm"><option value="0">All years</option><?php foreach ($rep_years as $y): ?><option value="<?= (int)$y ?>" <?= $rep_year === (int)$y ? 'selected' : '' ?>><?= (int)$y ?></option><?php endforeach; ?></select></div>
            <div><label class="lbl">Season</label><select name="rep_season" class="inp-sm"><option value="">All seasons</option><option <?= $rep_season === 'Wet Season' ? 'selected' : '' ?>>Wet Season</option><option <?= $rep_season === 'Dry Season' ? 'selected' : '' ?>>Dry Season</option></select></div>
            <button type="submit" class="btn bg-slate-800 hover:bg-slate-900 border-slate-800 text-white py-2">Apply Period</button>
          </form>
          <div class="grid grid-cols-1 sm:grid-cols-12 gap-2.5 pt-2.5 border-t border-slate-100">
            <div class="sm:col-span-5"><input type="text" id="reportSearch" oninput="filterReport()" placeholder="Search barangay name or #..." class="inp-sm w-full"></div>
            <div class="sm:col-span-3"><select id="reportEco" onchange="filterReport()" class="inp-sm w-full"><option value="ALL">All dominant ecosystems</option><option>Irrigated</option><option>Rainfed-Lowland</option><option>Rainfed-Upland</option></select></div>
            <div class="sm:col-span-2"><select id="reportAct" onchange="filterReport()" class="inp-sm w-full"><option value="ALL">All barangays</option><option value="WITH">With releases</option><option value="ZERO">No releases</option></select></div>
            <div class="sm:col-span-2"><button type="button" class="btn-ghost w-full py-2" onclick="resetReportFilters()">Reset</button></div>
          </div>
        </div>

        <div id="officialReportSheet" class="bg-white rounded-2xl border border-slate-200/90 shadow-sm overflow-hidden">
          <div class="px-6 pt-5 pb-4 border-b-4 border-double border-emerald-900">
            <div class="flex items-center justify-between gap-4">
              <?= logo_slot($LGU_LOGO, 'Municipality of Labo seal', 'w-20 h-20', 'LGU SEAL') ?>
              <div class="text-center flex-1 space-y-0.5">
                <p class="text-[11px] uppercase tracking-widest text-slate-600">Republic of the Philippines</p>
                <p class="text-[11px] uppercase tracking-widest text-slate-600">Province of Camarines Norte &bull; Municipality of Labo</p>
                <h2 class="text-lg font-bold text-emerald-950 tracking-tight">OFFICE OF THE MUNICIPAL AGRICULTURIST</h2>
              </div>
              <?= logo_slot($OMAG_LOGO, 'OMAg logo', 'w-20 h-20', 'OMAg LOGO') ?>
            </div>
            <div class="mt-4 text-center"><h3 class="text-base font-bold uppercase tracking-wide">Palay Seed Distribution &amp; Operational Status Report</h3><p class="text-xs text-slate-600 mt-0.5">Reporting Period: <strong><?= h($periodLabel) ?></strong></p></div>
            <div class="mt-4 grid grid-cols-2 sm:grid-cols-4 gap-x-6 gap-y-1 text-[11px] text-slate-600 border border-slate-300 rounded-lg px-4 py-2.5">
              <p><span class="font-semibold text-slate-800">Report No.:</span> <?= $repCode ?></p><p><span class="font-semibold text-slate-800">Generated:</span> <?= date('F d, Y h:i A') ?></p>
              <p><span class="font-semibold text-slate-800">Prepared By:</span> Fermin V. Loredo</p><p><span class="font-semibold text-slate-800">Cancelled releases:</span> excluded</p>
            </div>
          </div>
          <div class="px-6 py-4 grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs bg-slate-50/60 border-b border-slate-200">
            <div class="bg-white px-3.5 py-2.5 rounded-xl border border-slate-200"><span class="block text-[10px] font-bold uppercase tracking-wider text-slate-400">Total Rice Area</span><strong id="sumArea" class="text-sm"><?= number_format($t_ha, 2) ?> ha</strong><span id="sumEco" class="block text-[10px] text-slate-500">Irr: <?= number_format($t_irr, 1) ?> • RL: <?= number_format($t_low, 1) ?> • RU: <?= number_format($t_upl, 1) ?></span></div>
            <div class="bg-white px-3.5 py-2.5 rounded-xl border border-slate-200"><span class="block text-[10px] font-bold uppercase tracking-wider text-slate-400">Beneficiaries Served</span><strong id="sumServed" class="text-sm"><?= number_format($t_srv) ?> farmers</strong><span class="block text-[10px] text-slate-500">Across <span id="sumBrgy"><?= count($status_report) ?></span> barangay(s)</span></div>
            <div class="bg-white px-3.5 py-2.5 rounded-xl border border-slate-200"><span class="block text-[10px] font-bold uppercase tracking-wider text-slate-400">Seeds Released</span><strong id="sumBags" class="text-sm text-emerald-900"><?= number_format($t_bags) ?> bags</strong><span id="sumWt" class="block text-[10px] text-slate-500"><?= number_format($t_wt, 2) ?> kg</span></div>
            <div class="bg-white px-3.5 py-2.5 rounded-xl border border-slate-200"><span class="block text-[10px] font-bold uppercase tracking-wider text-slate-400">Financial Value</span><strong id="sumCost" class="text-sm text-emerald-900">₱<?= number_format($t_cost, 2) ?></strong><span id="sumAvg" class="block text-[10px] text-slate-500">Avg. ₱<?= number_format($t_bags > 0 ? $t_cost / $t_bags : 0, 2) ?> / bag</span></div>
          </div>
          <div class="overflow-x-auto">
            <table id="financialReportTable" class="w-full text-left text-xs border-collapse">
              <thead><tr class="bg-slate-100 text-slate-800 uppercase border-y-2 border-slate-300 text-[10.5px] tracking-wider">
                <th class="py-2.5 px-2.5 w-10">#</th><th class="py-2.5 px-3">Barangay</th><th class="py-2.5 px-3">Dominant</th><th class="py-2.5 px-2.5 text-right">Irrigated (ha)</th><th class="py-2.5 px-2.5 text-right">Rainfed-Low (ha)</th><th class="py-2.5 px-2.5 text-right">Rainfed-Up (ha)</th><th class="py-2.5 px-2.5 text-right">Total (ha)</th><th class="py-2.5 px-2.5 text-right">Served</th><th class="py-2.5 px-2.5 text-right">Bags</th><th class="py-2.5 px-2.5 text-right">Weight (kg)</th><th class="py-2.5 px-3 text-right">Value (₱)</th></tr></thead>
              <tbody class="divide-y divide-slate-200/80">
                <?php foreach ($status_report as $r): ?>
                  <tr class="rep-row even:bg-slate-50/50 hover:bg-emerald-50/40" data-num="<?= (int)$r['brgy_number'] ?>" data-name="<?= h(strtolower($r['barangay_name'])) ?>" data-eco="<?= h($r['dominant_ecosystem']) ?>" data-irr="<?= (float)$r['irrigated_ha'] ?>" data-low="<?= (float)$r['rainfed_lowland_ha'] ?>" data-upl="<?= (float)$r['rainfed_upland_ha'] ?>" data-tot="<?= (float)$r['total_ha'] ?>" data-srv="<?= (int)$r['total_farmers_served'] ?>" data-bags="<?= (int)$r['total_bags_distributed'] ?>" data-wt="<?= (float)$r['total_weight_kg'] ?>" data-cost="<?= (float)$r['total_cost_php'] ?>">
                    <td class="py-2 px-2.5 text-slate-500"><?= (int)$r['brgy_number'] ?></td><td class="py-2 px-3 font-semibold whitespace-nowrap"><?= h($r['barangay_name']) ?></td><td class="py-2 px-3"><?= h($r['dominant_ecosystem']) ?></td>
                    <td class="py-2 px-2.5 text-right"><?= number_format((float)$r['irrigated_ha'], 2) ?></td><td class="py-2 px-2.5 text-right"><?= number_format((float)$r['rainfed_lowland_ha'], 2) ?></td><td class="py-2 px-2.5 text-right"><?= number_format((float)$r['rainfed_upland_ha'], 2) ?></td>
                    <td class="py-2 px-2.5 text-right font-bold"><?= number_format((float)$r['total_ha'], 2) ?></td><td class="py-2 px-2.5 text-right"><?= number_format((int)$r['total_farmers_served']) ?></td><td class="py-2 px-2.5 text-right font-medium"><?= number_format((int)$r['total_bags_distributed']) ?></td>
                    <td class="py-2 px-2.5 text-right"><?= number_format((float)$r['total_weight_kg'], 2) ?></td><td class="py-2 px-3 text-right font-semibold <?= (float)$r['total_cost_php'] > 0 ? 'text-emerald-900' : 'text-slate-400' ?>">₱<?= number_format((float)$r['total_cost_php'], 2) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
              <tfoot><tr class="bg-emerald-50/90 font-bold border-t-2 border-b-2 border-emerald-900 text-xs">
                <td colspan="3" class="py-2.5 px-3 uppercase tracking-wide">Municipal Total (<span id="ftCount"><?= count($status_report) ?></span>)</td>
                <td id="ftIrr" class="py-2.5 px-2.5 text-right"><?= number_format($t_irr, 2) ?></td><td id="ftLow" class="py-2.5 px-2.5 text-right"><?= number_format($t_low, 2) ?></td><td id="ftUpl" class="py-2.5 px-2.5 text-right"><?= number_format($t_upl, 2) ?></td><td id="ftTot" class="py-2.5 px-2.5 text-right"><?= number_format($t_ha, 2) ?></td>
                <td id="ftSrv" class="py-2.5 px-2.5 text-right"><?= number_format($t_srv) ?></td><td id="ftBags" class="py-2.5 px-2.5 text-right"><?= number_format($t_bags) ?></td><td id="ftWt" class="py-2.5 px-2.5 text-right"><?= number_format($t_wt, 2) ?></td><td id="ftCost" class="py-2.5 px-3 text-right">₱<?= number_format($t_cost, 2) ?></td></tr></tfoot>
            </table>
          </div>
          <div class="px-6 py-6 border-t border-slate-200 text-xs">
            <p class="text-[11px] text-slate-500 mb-8"><em>Certification:</em> This report is a true and correct summary of the rice area registry and seed distribution transactions recorded in the OMAg Labo Palay Seed System as of <?= date('F d, Y') ?>.</p>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-8">
              <?php foreach ([['Prepared by:', 'Fermin V. Loredo', 'Acting Municipal Agriculturist']] as $sig): ?>
                <div><p class="text-[10px] font-bold uppercase tracking-wider text-slate-400 mb-8"><?= h($sig[0]) ?></p><div class="border-t border-slate-700 pt-1.5 text-center"><p class="font-bold"><?= h($sig[1]) ?></p><p class="text-[11px] text-slate-500"><?= h($sig[2]) ?></p><p class="text-[10px] text-slate-400">Signature over printed name / Date</p></div></div>
              <?php endforeach; ?>
            </div>
            <p class="mt-6 pt-3 border-t border-dashed border-slate-300 text-[10px] text-slate-400 text-center"><?= $repCode ?> &bull; System-generated by OMAg Labo Palay Seed Traceability System &bull; Period: <?= h($periodLabel) ?></p>
          </div>
        </div>
      </section>

    </div>
  </main>
</div>

<!-- LOT DETAIL MODAL -->
<div id="lotModal" style="display:none" class="fixed inset-0 z-50 items-center justify-center bg-slate-950/60 p-4" role="dialog" aria-modal="true" aria-labelledby="lotModalTitle">
  <div class="w-full max-w-xl max-h-[90vh] overflow-y-auto rounded-2xl bg-white p-6 shadow-xl border border-slate-200 space-y-4">
    <div class="flex items-start justify-between gap-3 border-b border-slate-100 pb-3">
      <div><p class="text-[10px] font-bold uppercase tracking-wider text-emerald-700">Seed Lot Chain-of-Custody</p><h3 id="lotModalTitle" class="text-base font-bold text-slate-900 mt-0.5">Lot</h3></div>
      <button type="button" onclick="closeLotModal()" class="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100 cursor-pointer"><i data-lucide="x" class="w-4 h-4"></i></button>
    </div>
    <div id="lotModalBody" class="text-xs space-y-3 text-slate-700"></div>
    <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-100">
      <div class="flex gap-2"><button type="button" id="lmTest" class="btn-green">Log Test</button><button type="button" id="lmTrace" class="btn-ghost">Show in Trace</button></div>
      <button type="button" onclick="closeLotModal()" class="btn-primary">Close</button>
    </div>
  </div>
</div>

<!-- LOGOUT MODAL -->
<div id="logoutConfirmModal" style="display:none" class="fixed inset-0 z-50 items-center justify-center bg-slate-950/60 p-4" role="dialog" aria-modal="true" aria-labelledby="logoutModalTitle">
  <div class="w-full max-w-sm rounded-2xl bg-white p-6 shadow-xl border border-slate-200">
    <div class="flex items-start gap-3.5">
      <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-amber-100 text-amber-700"><i data-lucide="log-out" class="w-5 h-5"></i></div>
      <div><h3 id="logoutModalTitle" class="text-base font-semibold text-slate-900">Confirm Sign Out</h3><p class="mt-1 text-sm text-slate-600">Are you sure you want to log out of your OMAg Labo session? Any unsaved form changes will be lost.</p></div>
    </div>
    <div class="mt-6 flex items-center justify-end gap-2.5">
      <button type="button" id="cancelLogoutBtn" class="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 cursor-pointer">Cancel</button>
      <a id="confirmLogoutBtn" href="login.php?action=logout" class="rounded-xl bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700">Yes, Log Out</a>
    </div>
  </div>
</div>

<script>
lucide.createIcons();

/* ---------- data from PHP ---------- */
const varietiesData   = <?= json_encode($varieties_list) ?>;
const lotData         = <?= json_encode($lotData) ?>;
const testsByLot      = <?= json_encode($testsByLot) ?>;
const farmerSeasonBags= <?= json_encode($farmerSeasonBags) ?>;
const reportBarangays = <?= json_encode($status_report) ?>;
const OMAG_LOGO       = <?= json_encode($OMAG_LOGO) ?>;
const LGU_LOGO        = <?= json_encode($LGU_LOGO) ?>;
const PASS = <?= (float)PASS_THRESHOLD ?>;
const initialTab      = <?= json_encode($active_tab) ?>;

const tabTitles = {
  dashboard: 'Dashboard', viability: 'Viability Testing & Seed Lot Quality', alerts: 'Testing & Field Alerts',
  recommendation: 'Ecosystem Recommendation & Seed Release', traceability: 'End-to-End Lot & Barangay Traceability',
  feedback: 'Farmer Feedback & Field Monitoring', lookup: 'RSBSA Farmer & Cluster Lookup', reports: 'Status Report & GIS Map'
};
const $ = id => document.getElementById(id);
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const money = n => '₱' + Number(n || 0).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});
const fmt = (n, d = 2) => Number(n || 0).toLocaleString(undefined, {minimumFractionDigits: d, maximumFractionDigits: d});

function toggleMobileSidebar(show) {
  $('sidebar').classList.toggle('-translate-x-full', !show);
  $('sidebarBackdrop').classList.toggle('hidden', !show);
}
function switchTab(key) {
  document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
  document.querySelectorAll('.nav-btn').forEach(b => b.classList.toggle('active', b.dataset.tab === key));
  const el = $('tab-' + key); if (el) el.classList.add('active');
  $('pageTitle').textContent = tabTitles[key] || 'Agriculturist Console';
  toggleMobileSidebar(false);
  if (key === 'reports' && window.agriMap) setTimeout(() => { window.agriMap.invalidateSize(); if (window.agriBounds.length) window.agriMap.fitBounds(window.agriBounds, {padding: [25, 25]}); }, 150);
  window.scrollTo({top: 0});
}

/* ---------- generic table helpers ---------- */
function filterRows(tableId, inputId) {
  const q = ($(inputId).value || '').trim().toLowerCase();
  document.querySelectorAll('#' + tableId + ' tbody tr').forEach(tr => { tr.style.display = !q || tr.textContent.toLowerCase().includes(q) ? '' : 'none'; });
}
function csvCell(v) { return '"' + String(v ?? '').replace(/"/g, '""') + '"'; }
function exportTableCsv(tableId, name) {
  const table = $(tableId); if (!table) return;
  const ths = Array.from(table.querySelectorAll('thead th'));
  const skip = new Set(); ths.forEach((th, i) => { if (th.classList.contains('no-csv')) skip.add(i); });
  const lines = [ths.filter((_, i) => !skip.has(i)).map(th => csvCell(th.textContent.replace(/\s+/g, ' ').trim())).join(',')];
  table.querySelectorAll('tbody tr').forEach(tr => {
    if (tr.style.display === 'none') return;
    const tds = Array.from(tr.children); if (tds.length !== ths.length) return;
    lines.push(tds.filter((_, i) => !skip.has(i)).map(td => csvCell(td.textContent.replace(/\s+/g, ' ').trim())).join(','));
  });
  const blob = new Blob(['\uFEFF' + lines.join('\n')], {type: 'text/csv;charset=utf-8;'});
  const a = document.createElement('a'); a.href = URL.createObjectURL(blob);
  a.download = 'omag_labo_' + name + '_' + new Date().toISOString().slice(0, 10) + '.csv';
  document.body.appendChild(a); a.click(); a.remove(); URL.revokeObjectURL(a.href);
}

/* ---------- viability tab ---------- */
function previewGerm() {
  const v = parseFloat($('germInput').value), el = $('germPreview');
  if (isNaN(v)) { el.classList.add('hidden'); return; }
  const ok = v >= PASS;
  el.className = 'text-xs font-semibold rounded-lg px-3 py-2 ' + (ok ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : 'bg-red-50 text-red-800 border border-red-200');
  el.textContent = ok ? 'PASS — the lot will be marked Viable.' : 'FAIL — the lot will be Quarantined and an alert raised.';
}
function jumpToLogTest(lotId) {
  switchTab('viability');
  const sel = $('testLotSelect');
  if (sel && Array.from(sel.options).some(o => o.value === String(lotId))) sel.value = String(lotId);
  $('logTestCard').scrollIntoView({behavior: 'smooth', block: 'center'});
  setTimeout(() => $('germInput').focus(), 300);
}
function filterLogs() {
  const q = $('logSearch').value.trim().toLowerCase(), r = $('logResult').value;
  document.querySelectorAll('#logTable .log-row').forEach(tr => {
    tr.style.display = (!q || tr.textContent.toLowerCase().includes(q)) && (r === 'ALL' || tr.dataset.result === r) ? '' : 'none';
  });
}
function filterLots() {
  const q = $('lotSearch').value.trim().toLowerCase(), s = $('lotStatus').value; let n = 0;
  document.querySelectorAll('#lotTable .lot-row').forEach(tr => {
    let ok = !q || tr.dataset.search.includes(q);
    if (ok && s !== 'ALL') ok = s === 'DUE' ? tr.dataset.due === '1' : s === 'LOW' ? tr.dataset.low === '1' : tr.dataset.status === s;
    tr.style.display = ok ? '' : 'none'; if (ok) n++;
  });
  $('lotCount').textContent = n;
}
function setLotStatusFilter(v) { $('lotStatus').value = v; filterLots(); }

/* ---------- lot detail modal ---------- */
function openLotModal(id) {
  const l = lotData[id]; if (!l) return;
  $('lotModalTitle').textContent = 'Lot ' + l.lot;
  const tests = (testsByLot[id] || []).map(t => `<li class="flex justify-between gap-3 py-1.5 border-b border-slate-100 last:border-0"><span>${esc(t.date)} &bull; ${esc(t.tester)}${t.notes ? '<br><span class="text-slate-400">' + esc(t.notes) + '</span>' : ''}</span><strong class="${t.rate >= PASS ? 'text-emerald-700' : 'text-red-600'}">${fmt(t.rate)}%</strong></li>`).join('');
  const cell = (k, v) => `<div><span class="text-slate-400 block text-[10px] uppercase">${k}</span><strong>${v}</strong></div>`;
  $('lotModalBody').innerHTML = `
    <div class="grid grid-cols-2 gap-2.5 bg-slate-50 p-3.5 rounded-xl border border-slate-200/80">
      ${cell('Variety', esc(l.variety) + ' (' + esc(l.type) + ')')}${cell('Status', esc(l.status) + ' (' + fmt(l.viab) + '%)')}
      ${cell('Source / Supplier', esc(l.supplier || '—'))}${cell('Date Received', esc(l.received || '—'))}
      ${cell('Stock', l.avail + ' of ' + l.total + ' bags')}${cell('Bag / Unit Cost', fmt(l.weight) + ' kg • ' + money(l.cost))}
      ${cell('Last Tested', esc(l.last || '—'))}${cell('Next Test Due', esc(l.next || '—'))}
      ${cell('Downstream Releases', l.rel_n + ' tx • ' + l.rel_bags + ' bags')}${cell('Value • Barangays', money(l.rel_value) + ' • ' + l.rel_brgys)}
    </div>
    <div><p class="font-bold text-slate-900 mb-1">Germination test history</p>
      ${tests ? '<ul>' + tests + '</ul>' : '<p class="text-slate-400">No tests logged for this lot yet.</p>'}</div>`;
  $('lmTest').style.display = l.status === 'Expired' ? 'none' : '';
  $('lmTest').onclick = () => { closeLotModal(); jumpToLogTest(id); };
  $('lmTrace').onclick = () => { closeLotModal(); switchTab('traceability'); $('traceSearch').value = l.lot; filterTrace(); };
  $('lotModal').style.display = 'flex';
}
function closeLotModal() { $('lotModal').style.display = 'none'; }

/* ---------- alerts ---------- */
function filterAlerts() {
  const q = $('alertSearch').value.trim().toLowerCase(), t = $('alertType').value, s = $('alertStatus').value;
  document.querySelectorAll('#alertsList .alert-item').forEach(el => {
    const st = el.dataset.status;
    let okS = true; if (s === 'UNRESOLVED') okS = st === 'UNRESOLVED'; else if (s === 'RESOLVED') okS = st === 'RESOLVED'; else if (s === 'OVERDUE') okS = el.dataset.overdue === '1';
    el.style.display = (!q || el.dataset.search.includes(q)) && (t === 'ALL' || el.dataset.type === t) && okS ? '' : 'none';
  });
  syncBulk();
}
function resetAlertFilters() { $('alertSearch').value = ''; $('alertType').value = 'ALL'; $('alertStatus').value = 'ALL'; filterAlerts(); }
function toggleAllAlerts(c) { document.querySelectorAll('#alertsList .alert-item').forEach(i => { if (i.style.display === 'none') return; const cb = i.querySelector('.alert-checkbox'); if (cb) cb.checked = c; }); syncBulk(); }
function syncBulk() {
  const n = document.querySelectorAll('#alertsList .alert-checkbox:checked').length;
  const c = $('selectedAlertCount'), b = $('bulkResolveBtn'), a = $('selectAllAlerts');
  if (c) c.textContent = n; if (b) b.disabled = n === 0;
  if (a) { const vis = Array.from(document.querySelectorAll('#alertsList .alert-item')).filter(i => i.style.display !== 'none' && i.querySelector('.alert-checkbox')).map(i => i.querySelector('.alert-checkbox')); a.checked = vis.length > 0 && vis.every(cb => cb.checked); }
}
function resolveSingle(id, overdue) {
  if (overdue && !confirm('This alert is OVERDUE. Resolve it without logging a new test first?')) return;
  $('singleResolveId').value = id; $('singleResolveForm').submit();
}
function confirmBulkResolve() { const n = document.querySelectorAll('#alertsList .alert-checkbox:checked').length; return n > 0 && confirm('Mark ' + n + ' selected alert(s) as resolved?'); }

/* ---------- recommendation & release ---------- */
function suitableFor(eco) {
  const key = {'Irrigated': 'suitable_irrigated', 'Rainfed-Lowland': 'suitable_rainfed_lowland', 'Rainfed-Upland': 'suitable_rainfed_upland'}[eco];
  return key ? varietiesData.filter(v => parseInt(v[key]) === 1) : [];
}
let suggestedBags = 2, capBags = 10;
function renderRecommendation(synced, farmerEco) {
  const sel = $('recBrgy'), o = sel.options[sel.selectedIndex], dom = o.dataset.dom || 'None', eco = farmerEco || dom;
  $('syncPill').classList.toggle('hidden', !synced);
  const suit = suitableFor(eco), unsuit = varietiesData.filter(v => !suit.includes(v));
  let html = `<div class="flex flex-wrap justify-between items-center gap-2 border-b border-slate-200 pb-2"><div><span class="font-bold text-slate-900">${esc(o.dataset.name)}</span>${farmerEco && farmerEco !== dom ? `<span class="block text-[11px] text-slate-500">Barangay dominant: ${esc(dom)} • Farmer parcel: <b>${esc(farmerEco)}</b></span>` : ''}</div><span class="px-2 py-0.5 rounded bg-emerald-100 text-emerald-800 font-semibold">${esc(eco)}</span></div>
  <div class="grid grid-cols-3 gap-2 text-center py-1">
    <div class="bg-white p-2 rounded-lg border border-slate-200"><span class="block text-[10px] text-slate-400">Irrigated</span><b>${fmt(o.dataset.irr)} ha</b></div>
    <div class="bg-white p-2 rounded-lg border border-slate-200"><span class="block text-[10px] text-slate-400">Rainfed-Low</span><b>${fmt(o.dataset.low)} ha</b></div>
    <div class="bg-white p-2 rounded-lg border border-slate-200"><span class="block text-[10px] text-slate-400">Rainfed-Up</span><b>${fmt(o.dataset.upl)} ha</b></div></div>
  <div><p class="font-semibold text-emerald-800 mb-1.5">Recommended varieties for ${esc(eco)}:</p><div class="flex flex-wrap gap-1.5">${suit.length ? suit.map(v => `<button type="button" data-v="${esc(v.variety_name)}" onclick="selectLotByVariety(this.dataset.v)" title="Select a viable lot of this variety" class="px-2.5 py-1 rounded-md bg-emerald-800 hover:bg-emerald-900 text-white font-medium cursor-pointer">${esc(v.variety_name)} (${esc(v.seed_type)})</button>`).join('') : '<span class="text-slate-400">No rice area recorded</span>'}</div></div>`;
  if (unsuit.length && eco !== 'None') html += `<div class="pt-1"><p class="font-semibold text-red-700 mb-1">Not recommended for ${esc(eco)}:</p><p class="text-slate-500">${unsuit.map(v => esc(v.variety_name)).join(', ')}</p></div>`;
  $('recBox').innerHTML = html;
}
function selectLotByVariety(name) {
  const m = Array.from($('relLot').options).find(o => !o.hidden && (o.dataset.variety || '').toLowerCase() === name.toLowerCase());
  if (m) { $('relLot').value = m.value; refreshRelease(); } else alert('No releasable stock is currently available for ' + name + '.');
}
function activeEco() {
  const f = $('relFarmer'), fo = f.options[f.selectedIndex];
  if (fo && fo.value) return fo.dataset.eco || '';
  const b = $('recBrgy'); return b.options[b.selectedIndex]?.dataset.dom || '';
}
function onFarmerSelected() {
  const f = $('relFarmer'), fo = f.options[f.selectedIndex];
  if (fo && fo.value) {
    if (fo.dataset.brgyId) $('recBrgy').value = fo.dataset.brgyId;
    renderRecommendation(true, fo.dataset.eco || null);
    const area = parseFloat(fo.dataset.area || '1');
    suggestedBags = Math.max(1, Math.round(area * 2)); capBags = Math.max(2, Math.min(20, Math.ceil(area * 2) + 2));
    $('relBags').value = suggestedBags;
  } else { renderRecommendation(false, null); }
  filterLotOptions();
}
function applySuggestedBags() { $('relBags').value = suggestedBags; refreshRelease(); }
function filterFarmerOptions() {
  const q = $('farmerQuick').value.trim().toLowerCase();
  Array.from($('relFarmer').options).forEach((o, i) => { if (i > 0) o.hidden = q !== '' && !o.textContent.toLowerCase().includes(q); });
}
function filterLotOptions() {
  const q = $('lotQuick').value.trim().toLowerCase(), rec = $('recOnly').checked, sel = $('relLot');
  const names = new Set(suitableFor(activeEco()).map(v => v.variety_name.toLowerCase())); let first = null;
  Array.from(sel.options).forEach(o => {
    if (!o.value) return;
    const vis = (q === '' || o.textContent.toLowerCase().includes(q)) && (!rec || names.size === 0 || names.has((o.dataset.variety || '').toLowerCase()));
    o.hidden = !vis; if (vis && !first) first = o;
  });
  if (sel.selectedOptions[0]?.hidden && first) sel.value = first.value;
  refreshRelease();
}
function autoSeason() {
  const d = $('relDate').value; if (!d) return;
  const m = parseInt(d.slice(5, 7), 10); $('relSeason').value = (m >= 5 && m <= 10) ? 'Wet Season' : 'Dry Season';
  $('relYear').value = d.slice(0, 4); refreshRelease();
}
function refreshRelease() {
  const fo = $('relFarmer').options[$('relFarmer').selectedIndex], lo = $('relLot').options[$('relLot').selectedIndex];
  const bags = Math.max(0, parseInt($('relBags').value || '0', 10) || 0);
  const avail = lo ? parseInt(lo.dataset.avail || '0', 10) : 0, w = lo ? parseFloat(lo.dataset.weight || '0') : 0, c = lo ? parseFloat(lo.dataset.cost || '0') : 0;
  $('estWeight').textContent = fmt(bags * w) + ' kg'; $('estValue').textContent = money(bags * c);
  const rem = avail - bags; $('estRemain').textContent = (lo && lo.value) ? rem + ' bags' : '—'; $('estRemain').className = 'text-sm ' + (rem < 0 ? 'text-red-600 font-bold' : '');

  const meta = $('lotMeta');
  meta.innerHTML = (lo && lo.value) ? `<span>${lo.dataset.fifo === '1' ? '<strong class="text-emerald-700">FIFO recommended lot</strong> • ' : ''}Germination: <strong>${esc(lo.dataset.viab)}%</strong> • Next test due: <strong>${esc(lo.dataset.due)}</strong></span><span>Unit cost: <strong>${money(c)}</strong> / ${w} kg bag</span>` : '';

  let needsAck = false;
  const bn = $('farmerBanner');
  if (fo && fo.value) {
    const area = parseFloat(fo.dataset.area || '0'), key = fo.value + '|' + $('relSeason').value + '|' + $('relYear').value, already = farmerSeasonBags[key] || 0;
    $('farmerBannerText').innerHTML = `<strong>${esc(fo.dataset.brgyName)}</strong> • Ecosystem: <strong>${esc(fo.dataset.eco)}</strong> • Area: <strong>${fmt(area)} ha</strong>`;
    $('capGuide').innerHTML = `Allocation guide (2 bags/ha): <strong>${suggestedBags}</strong> suggested • Seasonal cap: <strong>${capBags}</strong> • Already released this season: <strong>${already}</strong> bag(s)`;
    bn.classList.remove('hidden');
    const over = already + bags > capBags;
    $('warnCap').textContent = over ? `Allocation warning: ${already + bags} bag(s) for ${$('relSeason').value} ${$('relYear').value} exceeds the ${capBags}-bag guidance cap for ${fmt(area)} ha.` : '';
    $('warnCap').classList.toggle('hidden', !over); needsAck = needsAck || over;
  } else { bn.classList.add('hidden'); $('warnCap').classList.add('hidden'); }

  const eco = activeEco(), ws = $('warnSuit');
  if (lo && lo.value && eco && eco !== 'None') {
    const ok = suitableFor(eco).some(v => v.variety_name.toLowerCase() === (lo.dataset.variety || '').toLowerCase());
    ws.textContent = ok ? '' : `Ecosystem alert: "${lo.dataset.variety}" is not listed as suitable for ${eco} farms.`;
    ws.classList.toggle('hidden', ok); needsAck = needsAck || !ok;
  } else ws.classList.add('hidden');

  const wrap = $('ackWrap'); wrap.classList.toggle('hidden', !needsAck); wrap.classList.toggle('flex', needsAck);
  if (!needsAck) $('ackOverride').checked = false;
  $('releaseBtn').disabled = !(lo && lo.value) || bags <= 0 || bags > avail || !(fo && fo.value) || (needsAck && !$('ackOverride').checked);
}
function jumpToRelease(lotId) {
  switchTab('recommendation'); $('lotQuick').value = ''; $('recOnly').checked = false;
  Array.from($('relLot').options).forEach(o => o.hidden = false);
  $('relLot').value = String(lotId); refreshRelease(); $('releaseForm').scrollIntoView({behavior: 'smooth', block: 'start'});
}
function jumpToReleaseFarmer(farmerId) {
  switchTab('recommendation'); $('farmerQuick').value = ''; filterFarmerOptions();
  $('relFarmer').value = String(farmerId); onFarmerSelected(); $('releaseForm').scrollIntoView({behavior: 'smooth', block: 'start'});
}

/* ---------- printing ---------- */
function openPrint(title, bodyHtml) {
  const win = window.open('', '_blank', 'width=800,height=640');
  if (!win) { alert('Please allow pop-ups to print.'); return; }
  const logo = new URL(OMAG_LOGO, location.href).href;
  const lguLogo = new URL(LGU_LOGO, location.href).href;
  win.document.write(`<!DOCTYPE html><html><head><title>${esc(title)}</title><style>
    body{font-family:Arial,sans-serif;padding:28px;color:#0f172a}.header{border-bottom:2px solid #064e3b;padding-bottom:12px;margin-bottom:18px;overflow:hidden}
    .header h1{margin:0;font-size:17px;color:#064e3b}.header p{margin:4px 0 0;font-size:12px;color:#475569}
    .meta{display:flex;justify-content:space-between;font-size:12px;margin-bottom:14px;background:#f8fafc;padding:10px 14px;border-radius:8px;border:1px solid #e2e8f0}
    .grid{display:grid;grid-template-columns:1fr 1fr;gap:14px;font-size:13px}.box{border:1px solid #cbd5e1;border-radius:8px;padding:12px}
    .box h3{margin:0 0 8px;font-size:11px;text-transform:uppercase;color:#64748b}.row{margin:5px 0}
    .sign{margin-top:44px;display:flex;justify-content:space-between;font-size:12px}.line{border-top:1px solid #334155;width:220px;padding-top:4px;text-align:center}
  </style></head><body>
    <div class="header"><img src="${lguLogo}" alt="" style="height:56px;float:left;margin-right:8px" onerror="this.remove()"><img src="${logo}" alt="" style="height:56px;float:left;margin-right:12px" onerror="this.remove()">
      <h1>OFFICE OF THE MUNICIPAL AGRICULTURIST — LABO, CAMARINES NORTE</h1><p>Palay Seed Distribution &amp; Traceability System • Release Acknowledgment Slip</p></div>
    ${bodyHtml}
    <div class="sign"><div class="line">Farmer / Representative Signature</div><div class="line">OMAg Releasing Officer Signature</div></div>
    <script>window.onload=function(){window.print();};<\/script></body></html>`);
  win.document.close();
}
function slipHtml(i) {
  return `<div class="meta"><div><strong>Release Code:</strong> ${esc(i.code)}</div><div><strong>Date:</strong> ${esc(i.date)}</div><div><strong>Status:</strong> ${esc(i.status)}</div></div>
  <div class="grid"><div class="box"><h3>Beneficiary &amp; Location</h3><div class="row"><strong>Farmer:</strong> ${esc(i.farmer)}</div><div class="row"><strong>RSBSA No.:</strong> ${esc(i.rsbsa)}</div><div class="row"><strong>Barangay:</strong> ${esc(i.barangay)}</div><div class="row"><strong>Season:</strong> ${esc(i.season)}</div></div>
  <div class="box"><h3>Seed Lot &amp; Allocation</h3><div class="row"><strong>Lot Number:</strong> ${esc(i.lot)}</div><div class="row"><strong>Variety:</strong> ${esc(i.variety)} ${i.type ? '(' + esc(i.type) + ')' : ''}</div><div class="row"><strong>Quantity:</strong> ${i.bags} bags (${fmt(i.kg)} kg)</div><div class="row"><strong>Subsidy Value:</strong> ${money(i.php)}</div></div></div>`;
}
function printSlip(i) { if (i) openPrint('Release Slip — ' + i.code, slipHtml(i)); }
function printReleaseReceipt() {
  const card = $('releaseReceiptCard'); if (!card) return;
  const code = card.querySelector('strong').textContent.trim();
  openPrint('Release Slip — ' + code, '<div class="meta"><div><strong>Release Code:</strong> ' + esc(code) + '</div></div><div class="grid" style="grid-template-columns:1fr 1fr 1fr">' + card.querySelector('.grid').innerHTML + '</div>');
}

/* ---------- traceability ---------- */
function filterTrace() {
  const q = $('traceSearch').value.trim().toLowerCase(), b = $('traceBrgy').value, v = $('traceVar').value, c = $('traceCluster').value, s = $('traceSeason').value, st = $('traceStatus').value;
  let n = 0, bags = 0, wt = 0, cost = 0;
  document.querySelectorAll('#traceTable tbody tr.trace-row').forEach(tr => {
    const d = tr.dataset;
    const show = (!q || tr.textContent.toLowerCase().includes(q)) && (b === 'ALL' || d.barangay === b) && (v === 'ALL' || d.variety === v) && (c === 'ALL' || d.cluster === c) && (s === 'ALL' || d.season === s) && (st === 'ALL' || d.status === st);
    tr.style.display = show ? '' : 'none';
    if (show) { n++; if (d.status !== 'Cancelled') { bags += parseInt(d.bags || '0', 10); wt += parseFloat(d.weight || '0'); cost += parseFloat(d.cost || '0'); } }
  });
  $('trCount').textContent = n; $('trBags').textContent = bags.toLocaleString() + ' bags'; $('trWeight').textContent = fmt(wt) + ' kg'; $('trValue').textContent = money(cost);
}
function resetTraceFilters() { ['traceSearch'].forEach(i => $(i).value = ''); ['traceBrgy', 'traceVar', 'traceCluster', 'traceSeason', 'traceStatus'].forEach(i => $(i).value = 'ALL'); filterTrace(); }

/* ---------- feedback / lookup ---------- */
function filterFeedback() {
  const q = $('fbSearch').value.trim().toLowerCase(), r = $('fbRating').value, f = $('fbFlagged').checked; let n = 0;
  document.querySelectorAll('#fbTable tr.fb-row').forEach(tr => {
    const ok = (!q || tr.textContent.toLowerCase().includes(q)) && (r === 'ALL' || tr.dataset.rating === r) && (!f || tr.dataset.flag === '1');
    tr.style.display = ok ? '' : 'none'; if (ok) n++;
  });
  $('fbCount').textContent = n;
}
function filterFarmers() {
  const q = $('farmerSearch').value.trim().toLowerCase(), b = $('farmerBrgy').value, e = $('farmerEco').value, s = $('farmerStatus').value; let n = 0;
  document.querySelectorAll('#farmerTable tr.farmer-row').forEach(tr => {
    const d = tr.dataset, ok = (!q || tr.textContent.toLowerCase().includes(q)) && (b === 'ALL' || d.brgy === b) && (e === 'ALL' || d.eco === e) && (s === 'ALL' || d.status === s);
    tr.style.display = ok ? '' : 'none'; if (ok) n++;
  });
  $('farmerCount').textContent = n;
}

/* ---------- report ---------- */
function filterReport() {
  const q = $('reportSearch').value.trim().toLowerCase(), eco = $('reportEco').value, act = $('reportAct').value;
  let c = 0, irr = 0, low = 0, upl = 0, tot = 0, srv = 0, bags = 0, wt = 0, cost = 0;
  document.querySelectorAll('#financialReportTable tr.rep-row').forEach(tr => {
    const d = tr.dataset, rb = parseInt(d.bags || '0', 10);
    const show = (!q || d.name.includes(q) || d.num === q.replace('#', '')) && (eco === 'ALL' || d.eco === eco) && (act === 'ALL' || (act === 'WITH' ? rb > 0 : rb === 0));
    tr.style.display = show ? '' : 'none';
    if (show) { c++; irr += +d.irr; low += +d.low; upl += +d.upl; tot += +d.tot; srv += +d.srv; bags += rb; wt += +d.wt; cost += +d.cost; }
  });
  const set = (id, t) => { $(id).textContent = t; };
  set('ftCount', c); set('ftIrr', fmt(irr)); set('ftLow', fmt(low)); set('ftUpl', fmt(upl)); set('ftTot', fmt(tot)); set('ftSrv', fmt(srv, 0)); set('ftBags', fmt(bags, 0)); set('ftWt', fmt(wt)); set('ftCost', money(cost));
  set('sumArea', fmt(tot) + ' ha'); set('sumEco', `Irr: ${fmt(irr, 1)} • RL: ${fmt(low, 1)} • RU: ${fmt(upl, 1)}`); set('sumServed', fmt(srv, 0) + ' farmers'); set('sumBrgy', c);
  set('sumBags', fmt(bags, 0) + ' bags'); set('sumWt', fmt(wt) + ' kg'); set('sumCost', money(cost)); set('sumAvg', 'Avg. ' + money(bags > 0 ? cost / bags : 0) + ' / bag');
}
function resetReportFilters() { $('reportSearch').value = ''; $('reportEco').value = 'ALL'; $('reportAct').value = 'ALL'; filterReport(); }

/* ---------- map (uses latitude/longitude columns if present; otherwise schematic ring) ---------- */
const LABO_COORDS = {1:[14.1511,122.8355],2:[14.1626,122.5965],3:[14.2162,122.8332],4:[14.0841,122.7368],5:[14.2018,122.8308],6:[14.1759,122.6269],7:[14.2047,122.5956],8:[14.1893,122.6262],9:[14.1697,122.8458],10:[14.1452,122.8445],11:[14.1884,122.462],12:[14.1064,122.7589],13:[14.1369,122.7881],14:[14.169,122.8301],15:[14.1476,122.5332],16:[14.1842,122.8401],17:[14.1528,122.7595],18:[14.1682,122.5621],19:[14.1933,122.7189],20:[14.1466,122.824],21:[14.1076,122.6264],22:[14.1532,122.6503],23:[14.1897,122.8421],24:[14.1569,122.8616],25:[14.1906,122.4904],26:[14.1568,122.8312],27:[14.1382,122.8597],28:[14.1562,122.8295],29:[14.0607,122.8121],30:[14.1203,122.8161],31:[14.136,122.8315],32:[14.1722,122.6653],33:[14.1989,122.8002],34:[14.125,122.745],35:[14.1517,122.8459],36:[14.1637,122.6169],37:[14.1098,122.5786],38:[14.1415,122.5805],39:[14.1617,122.7282],40:[14.1672,122.8119],41:[14.1372,122.7668],42:[14.1127,122.7847],43:[14.0998,122.6889],44:[14.1631,122.7837],45:[14.1534,122.8286],46:[14.1104,122.8256],47:[14.1529,122.83],48:[14.183,122.8576],49:[14.1626,122.6912],50:[14.1824,122.7842],51:[14.1876,122.5077],52:[14.0929,122.7844]}; // real barangay centroids (Malangcao-Basud #34 is approximate)
window.agriBounds = [];
window.agriMap = L.map('agriMap').setView([14.1558, 122.8300], 11);
L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {attribution: '&copy; OpenStreetMap contributors'}).addTo(window.agriMap);
reportBarangays.forEach((b, idx) => {
  let lat = parseFloat(b.latitude), lng = parseFloat(b.longitude);
  const gc = LABO_COORDS[b.brgy_number];
  if ((isNaN(lat) || isNaN(lng)) && gc) { lat = gc[0]; lng = gc[1]; }
  if (isNaN(lat) || isNaN(lng)) {
    const a = (idx / reportBarangays.length) * Math.PI * 2, r = 0.015 + ((idx % 5) * 0.016);
    lat = 14.1558 + Math.sin(a) * r; lng = 122.8300 + Math.cos(a) * r;
  }
  window.agriBounds.push([lat, lng]);
  const color = {'Irrigated': '#059669', 'Rainfed-Lowland': '#d97706', 'Rainfed-Upland': '#0284c7'}[b.dominant_ecosystem] || '#64748b';
  L.circleMarker([lat, lng], {radius: Math.max(6, Math.min(16, Math.sqrt(parseFloat(b.total_ha) || 1) * 1.1)), fillColor: color, color: '#fff', weight: 1.5, fillOpacity: .88})
    .addTo(window.agriMap).bindPopup(`<div style="font-family:Inter,sans-serif;font-size:12px;min-width:170px"><strong>#${esc(b.brgy_number)} ${esc(b.barangay_name)}</strong><br><span style="color:${color};font-weight:600">${esc(b.dominant_ecosystem)}</span><hr style="margin:4px 0">Total area: <b>${fmt(b.total_ha)} ha</b><br>Released: <b>${esc(b.total_bags_distributed)} bags</b> (${money(b.total_cost_php)})<br>Farmers served: <b>${esc(b.total_farmers_served)}</b></div>`);
});

if (window.agriBounds.length) window.agriMap.fitBounds(window.agriBounds, {padding: [25, 25]});

/* ---------- init ---------- */
renderRecommendation(false, null);
refreshRelease(); filterTrace(); filterLots(); syncBulk();
switchTab(initialTab);
['lotModal'].forEach(id => $(id).addEventListener('click', e => { if (e.target.id === id) closeLotModal(); }));
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeLotModal(); });

/* ---------- logout confirmation ---------- */
(function () {
  const modal = $('logoutConfirmModal'), confirmBtn = $('confirmLogoutBtn'), cancelBtn = $('cancelLogoutBtn');
  const close = () => { modal.style.display = 'none'; };
  document.addEventListener('click', e => {
    const t = e.target.closest('.js-logout-trigger');
    if (t) { e.preventDefault(); e.stopPropagation(); confirmBtn.setAttribute('href', t.getAttribute('data-logout-url') || 'login.php?action=logout'); modal.style.display = 'flex'; cancelBtn.focus(); return; }
    if (e.target === modal) close();
  }, true);
  cancelBtn.addEventListener('click', close);
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && modal.style.display === 'flex') close(); });
})();
</script>
<script>
/* Export the official report sheet straight to a PDF file (landscape A4). */
function exportReportPdf() {
  const el = document.getElementById('officialReportSheet');
  if (!window.html2pdf) { alert('The PDF library could not be loaded. Please check your internet connection and try again.'); return; }
  const wrap = el.querySelector('.overflow-x-auto');
  const prevW = el.style.width, prevO = wrap ? wrap.style.overflow : '';
  const w = Math.max(el.scrollWidth, wrap ? wrap.scrollWidth : 0, 1100);
  el.style.width = w + 'px'; if (wrap) wrap.style.overflow = 'visible';
  html2pdf().set({
    margin: [8, 8, 8, 8],
    filename: 'OMAg_Status_Report_' + new Date().toISOString().slice(0, 10) + '.pdf',
    image: { type: 'jpeg', quality: 0.98 },
    html2canvas: { scale: 2, useCORS: true, scrollX: 0, scrollY: 0, windowWidth: w + 40 },
    jsPDF: { unit: 'mm', format: 'a4', orientation: 'landscape' },
    pagebreak: { mode: ['css', 'legacy'], avoid: ['tr'] }
  }).from(el).save().finally(() => { el.style.width = prevW; if (wrap) wrap.style.overflow = prevO; });
}
</script>
</body>
</html>