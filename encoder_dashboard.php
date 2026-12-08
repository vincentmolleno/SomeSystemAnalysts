<?php
session_start();

/* ============================================================================
   CONFIG
   ============================================================================ */
const DEV_MODE        = true;                    // set to false in production (enforces login)
const APP_NAME        = 'OMAg Labo';
const APP_SUBTITLE    = 'Palay Seed Data Encoding Console';
const LOGO_PATH       = 'omag_logo.jpg';  // OMAg logo (PNG/SVG, square works best)
const LGU_LOGO_PATH   = 'lgu_labo.jpg';  // Municipality of Labo seal
const LOW_STOCK_BAGS  = 50;                      // lots at/below this are flagged "low stock"
const RETEST_WARN_DAYS = 30;                     // flag lots due for retesting within N days
const MIN_VIABILITY   = 80.0;                    // minimum % for a lot to be marked "Viable"
const SEASONS         = ['Wet Season', 'Dry Season'];
const ECOSYSTEMS      = ['Irrigated', 'Rainfed-Lowland', 'Rainfed-Upland'];
const LOT_STATUSES    = ['Viable', 'Needs Retesting', 'Quarantined', 'Expired'];
const RATINGS         = ['Excellent', 'Good', 'Fair', 'Poor'];
const INPUT = 'w-full px-3 py-2 border border-slate-300 rounded-lg text-sm bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/30 focus:border-emerald-600';
const INPUT_SM = 'px-3 py-1.5 border border-slate-300 rounded-lg text-xs bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/30 focus:border-emerald-600';

/* ============================================================================
   AUTH
   ============================================================================ */
if (empty($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    if (DEV_MODE) {
        $_SESSION['logged_in'] = true;
        $_SESSION['user_id']   = 3;
        $_SESSION['full_name'] = 'OMAg Data Encoder';
        $_SESSION['position']  = 'Data Encoder';
        $_SESSION['role']      = 'encoder';
    } else {
        header('Location: login.php');
        exit;
    }
}
if (!in_array($_SESSION['role'] ?? '', ['encoder', 'agriculturist', 'admin'], true)) {
    header('Location: login.php?error=unauthorized');
    exit;
}
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

/* ============================================================================
   DATABASE
   ============================================================================ */
try {
    $pdo = new PDO('mysql:host=localhost;dbname=seeds_labo;charset=utf8mb4', 'root', '', [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
} catch (PDOException $e) {
    error_log($e->getMessage());
    die('Database connection failed. Please contact the system administrator.');
}

/* ============================================================================
   HELPERS
   ============================================================================ */
function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function jattr(array $a): string { return e(json_encode($a, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP)); }
function csrf_field(string $tab): string {
    return '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">'
         . '<input type="hidden" name="tab" value="' . e($tab) . '">';
}
function valid_date(string $d): bool {
    $x = DateTime::createFromFormat('Y-m-d', $d);
    return $x && $x->format('Y-m-d') === $d;
}
function post_str(string $k, string $default = ''): string { return trim((string)($_POST[$k] ?? $default)); }
function flash(string $type, string $msg): void { $_SESSION['flash'] = ['type' => $type, 'msg' => $msg]; }
function badge(string $text): string {
    $map = [
        'Viable' => 'bg-emerald-100 text-emerald-800', 'Released' => 'bg-emerald-100 text-emerald-800',
        'Excellent' => 'bg-emerald-100 text-emerald-800', 'Good' => 'bg-lime-100 text-lime-800',
        'Needs Retesting' => 'bg-amber-100 text-amber-800', 'Fair' => 'bg-amber-100 text-amber-800',
        'Quarantined' => 'bg-red-100 text-red-700', 'Cancelled' => 'bg-red-100 text-red-700',
        'Poor' => 'bg-red-100 text-red-700', 'Expired' => 'bg-slate-200 text-slate-700',
    ];
    $cls = $map[$text] ?? 'bg-slate-100 text-slate-700';
    return '<span class="inline-block px-2 py-0.5 rounded-full text-[11px] font-semibold ' . $cls . '">' . e($text) . '</span>';
}
function next_dist_code(PDO $pdo, string $date): string {
    $prefix = 'DIST-' . date('Ymd', strtotime($date)) . '-';
    $c = $pdo->prepare('SELECT COUNT(*) FROM distributions WHERE distribution_code LIKE ?');
    $c->execute([$prefix . '%']);
    $n = (int)$c->fetchColumn() + 1;
    $chk = $pdo->prepare('SELECT 1 FROM distributions WHERE distribution_code = ?');
    for ($i = 0; $i < 500; $i++, $n++) {
        $code = $prefix . str_pad((string)$n, 3, '0', STR_PAD_LEFT);
        $chk->execute([$code]);
        if (!$chk->fetch()) return $code;
    }
    throw new RuntimeException('Could not generate a unique distribution code. Please try again.');
}
/** Renders the search / filter / export toolbar above a data table. */
function dt_toolbar(string $id, string $placeholder, array $filters = [], bool $dates = false, string $exportName = 'export'): void {
    echo '<div class="no-print flex flex-wrap items-center gap-2 p-3 border-b border-slate-200 bg-slate-50/70">';
    echo '<div class="relative flex-1 min-w-[190px]"><i data-lucide="search" class="w-3.5 h-3.5 text-slate-400 absolute left-2.5 top-2.5"></i>';
    echo '<input type="search" data-dt-search="' . e($id) . '" placeholder="' . e($placeholder) . '" class="' . INPUT_SM . ' w-full pl-8"></div>';
    foreach ($filters as $f) {
        echo '<select data-dt-filter="' . e($id) . '" data-key="' . e($f['key']) . '" class="' . INPUT_SM . '">';
        echo '<option value="">' . e($f['label']) . '</option>';
        foreach ($f['options'] as $o) echo '<option value="' . e($o) . '">' . e($o) . '</option>';
        echo '</select>';
    }
    if ($dates) {
        echo '<input type="date" data-dt-from="' . e($id) . '" title="From date" class="' . INPUT_SM . '">';
        echo '<input type="date" data-dt-to="' . e($id) . '" title="To date" class="' . INPUT_SM . '">';
    }
    echo '<button type="button" onclick="dtReset(\'' . e($id) . '\')" class="px-2.5 py-1.5 text-xs font-medium text-slate-600 border border-slate-300 rounded-lg bg-white hover:bg-slate-100">Reset</button>';
    echo '<button type="button" onclick="dtExport(\'' . e($id) . '\',\'' . e($exportName) . '\')" class="inline-flex items-center gap-1 px-2.5 py-1.5 text-xs font-medium text-emerald-800 border border-emerald-300 rounded-lg bg-emerald-50 hover:bg-emerald-100"><i data-lucide="download" class="w-3.5 h-3.5"></i>CSV</button>';
    echo '<span data-dt-summary="' . e($id) . '" class="text-[11px] text-slate-500 ml-auto"></span>';
    echo '</div>';
}

/* ============================================================================
   SCHEMA DETECTION (seed_lots uses total_bags OR initial_bags)
   ============================================================================ */
$lotCols = $pdo->query('SHOW COLUMNS FROM seed_lots')->fetchAll(PDO::FETCH_COLUMN);
$bagCol  = null; // column holding the ORIGINAL bag count (name differs between installs; may not exist)
foreach (['total_bags', 'initial_bags', 'bags_received', 'total_bags_received', 'quantity_bags', 'total_quantity', 'bags_total', 'initial_stock'] as $c) {
    if (in_array($c, $lotCols, true)) { $bagCol = $c; break; }
}
if ($bagCol === null) {
    foreach ($lotCols as $c) {
        if (stripos($c, 'bag') !== false && !in_array($c, ['available_bags', 'bag_weight_kg'], true)) { $bagCol = $c; break; }
    }
}
$bagSelect = $bagCol !== null ? "sl.`{$bagCol}`" : 'sl.available_bags';
$srcCol = null; // supplier/origin column (source_supplier in your DB)
foreach (['source_supplier', 'source_origin', 'supplier', 'source'] as $c) {
    if (in_array($c, $lotCols, true)) { $srcCol = $c; break; }
}
$srcSelect = $srcCol !== null ? "sl.`{$srcCol}`" : "''";
$hasEncodedBy = in_array('encoded_by', $lotCols, true);

$validTabs = ['overview', 'distribution', 'farmers', 'lots', 'trace', 'feedback', 'reference', 'daily'];

/* ============================================================================
   POST HANDLERS (Post/Redirect/Get + CSRF + transactions)
   ============================================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $tab = in_array($_POST['tab'] ?? '', $validTabs, true) ? $_POST['tab'] : 'overview';
    try {
        if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('Your session expired. Please reload the page and try again.');
        }
        $action = $_POST['action'] ?? '';
        $msg = '';

        switch ($action) {

            /* ---------- DISTRIBUTIONS ---------- */
            case 'encode_distribution':
                $farmer_id = (int)($_POST['farmer_id'] ?? 0);
                $lot_id    = (int)($_POST['seed_lot_id'] ?? 0);
                $bags      = (int)($_POST['bags_released'] ?? 0);
                $season    = post_str('cropping_season');
                $year      = (int)($_POST['cropping_year'] ?? 0);
                $date      = post_str('date_distributed');
                $remarks   = post_str('remarks');

                if ($farmer_id <= 0) throw new RuntimeException('Select a registered RSBSA farmer from the suggestions list.');
                if ($lot_id <= 0)    throw new RuntimeException('Select a viable seed lot.');
                if (!in_array($season, SEASONS, true)) throw new RuntimeException('Invalid cropping season.');
                if ($year < 2000 || $year > 2100)      throw new RuntimeException('Invalid cropping year.');
                if (!valid_date($date))                throw new RuntimeException('Invalid release date.');

                $pdo->beginTransaction();
                $fs = $pdo->prepare('SELECT barangay_id FROM farmers WHERE id = ?');
                $fs->execute([$farmer_id]);
                $farmer = $fs->fetch();
                if (!$farmer) throw new RuntimeException('RSBSA farmer record not found.');

                $ls = $pdo->prepare('SELECT available_bags, bag_weight_kg, unit_cost_php, viability_status, lot_number FROM seed_lots WHERE id = ? FOR UPDATE');
                $ls->execute([$lot_id]);
                $lot = $ls->fetch();
                if (!$lot || $lot['viability_status'] !== 'Viable') throw new RuntimeException('Cannot release from a non-viable, quarantined, or expired seed lot.');
                if ($bags <= 0 || $bags > (int)$lot['available_bags']) throw new RuntimeException("Requested bags ({$bags}) exceed available stock ({$lot['available_bags']}).");

                $code = next_dist_code($pdo, $date);
                $pdo->prepare('INSERT INTO distributions
                    (distribution_code, farmer_id, barangay_id, seed_lot_id, bags_released, total_weight_kg,
                     total_financial_value_php, cropping_season, cropping_year, date_distributed, released_by, status, remarks)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,\'Released\',?)')
                    ->execute([$code, $farmer_id, (int)$farmer['barangay_id'], $lot_id, $bags,
                        $bags * (float)$lot['bag_weight_kg'], $bags * (float)$lot['unit_cost_php'],
                        $season, $year, $date, (int)$_SESSION['user_id'], $remarks]);
                $pdo->prepare('UPDATE seed_lots SET available_bags = available_bags - ? WHERE id = ?')->execute([$bags, $lot_id]);
                $pdo->commit();
                $msg = "Distribution {$code} saved. {$bags} bag(s) deducted from {$lot['lot_number']}.";
                break;

            case 'update_distribution':
                $id      = (int)($_POST['distribution_id'] ?? 0);
                $season  = post_str('cropping_season');
                $year    = (int)($_POST['cropping_year'] ?? 0);
                $date    = post_str('date_distributed');
                $remarks = post_str('remarks');
                if ($id <= 0) throw new RuntimeException('Distribution record not found.');
                if (!in_array($season, SEASONS, true)) throw new RuntimeException('Invalid cropping season.');
                if ($year < 2000 || $year > 2100)      throw new RuntimeException('Invalid cropping year.');
                if (!valid_date($date))                throw new RuntimeException('Invalid release date.');
                $pdo->prepare('UPDATE distributions SET cropping_season=?, cropping_year=?, date_distributed=?, remarks=? WHERE id=?')
                    ->execute([$season, $year, $date, $remarks, $id]);
                $msg = 'Distribution details updated.';
                break;

            case 'cancel_distribution':
                $id     = (int)($_POST['distribution_id'] ?? 0);
                $reason = post_str('reason');
                $pdo->beginTransaction();
                $ds = $pdo->prepare('SELECT seed_lot_id, bags_released, status, distribution_code, remarks FROM distributions WHERE id = ? FOR UPDATE');
                $ds->execute([$id]);
                $dist = $ds->fetch();
                if (!$dist) throw new RuntimeException('Distribution record not found.');
                if ($dist['status'] === 'Cancelled') throw new RuntimeException('This distribution is already cancelled.');
                $newRemarks = trim(($dist['remarks'] ?? '') . ' [Cancelled' . ($reason !== '' ? ': ' . $reason : '') . ']');
                $pdo->prepare("UPDATE distributions SET status='Cancelled', remarks=? WHERE id=?")->execute([$newRemarks, $id]);
                $pdo->prepare('UPDATE seed_lots SET available_bags = available_bags + ? WHERE id = ?')
                    ->execute([(int)$dist['bags_released'], (int)$dist['seed_lot_id']]);
                $pdo->commit();
                $msg = "Distribution {$dist['distribution_code']} cancelled. {$dist['bags_released']} bag(s) returned to stock.";
                break;

            /* ---------- FARMERS ---------- */
            case 'save_farmer':
                $id      = (int)($_POST['farmer_id'] ?? 0);
                $rsbsa   = post_str('rsbsa_number');
                $first   = post_str('first_name');
                $middle  = post_str('middle_name');
                $last    = post_str('last_name');
                $sex     = post_str('sex', 'Male');
                $contact = post_str('contact_number');
                $brgy    = (int)($_POST['barangay_id'] ?? 0);
                $assoc   = !empty($_POST['association_id']) ? (int)$_POST['association_id'] : null;
                $area    = (float)($_POST['farm_area_ha'] ?? 0);
                $eco     = post_str('ecosystem_type');

                if ($rsbsa === '' || $first === '' || $last === '') throw new RuntimeException('RSBSA number, first name, and last name are required.');
                if (!in_array($sex, ['Male', 'Female'], true))      throw new RuntimeException('Invalid sex value.');
                if (!in_array($eco, ECOSYSTEMS, true))              throw new RuntimeException('Invalid ecosystem type.');
                if ($brgy <= 0)                                     throw new RuntimeException('Select a barangay.');
                if ($area <= 0 || $area > 1000)                     throw new RuntimeException('Farm area must be greater than 0 ha.');
                if ($contact !== '' && !preg_match('/^[0-9+\-\s()]{7,20}$/', $contact)) throw new RuntimeException('Contact number format is invalid.');

                $dup = $pdo->prepare('SELECT id FROM farmers WHERE rsbsa_number = ? AND id <> ?');
                $dup->execute([$rsbsa, $id]);
                if ($dup->fetch()) throw new RuntimeException("RSBSA number {$rsbsa} is already registered.");

                if ($id > 0) {
                    $pdo->prepare('UPDATE farmers SET rsbsa_number=?, first_name=?, middle_name=?, last_name=?, sex=?, contact_number=?,
                                   barangay_id=?, association_id=?, farm_area_ha=?, ecosystem_type=? WHERE id=?')
                        ->execute([$rsbsa, $first, $middle, $last, $sex, $contact, $brgy, $assoc, $area, $eco, $id]);
                    $msg = "Farmer profile {$rsbsa} updated.";
                } else {
                    $pdo->prepare('INSERT INTO farmers (rsbsa_number, first_name, middle_name, last_name, sex, contact_number,
                                   barangay_id, association_id, farm_area_ha, ecosystem_type) VALUES (?,?,?,?,?,?,?,?,?,?)')
                        ->execute([$rsbsa, $first, $middle, $last, $sex, $contact, $brgy, $assoc, $area, $eco]);
                    $msg = "Farmer {$rsbsa} registered.";
                }
                break;

            case 'delete_farmer':
                $id = (int)($_POST['farmer_id'] ?? 0);
                $c = $pdo->prepare('SELECT COUNT(*) FROM distributions WHERE farmer_id = ?');
                $c->execute([$id]);
                if ((int)$c->fetchColumn() > 0) throw new RuntimeException('This farmer has distribution records and cannot be deleted.');
                $pdo->prepare('DELETE FROM farmers WHERE id = ?')->execute([$id]);
                $msg = 'Farmer record deleted.';
                break;

            /* ---------- SEED LOTS ---------- */
            case 'save_lot':
                $id        = (int)($_POST['lot_id'] ?? 0);
                $lotNo     = post_str('lot_number');
                $variety   = (int)($_POST['variety_id'] ?? 0);
                $total     = (int)($_POST['total_bags'] ?? 0);
                $availRaw  = post_str('available_bags');
                $avail     = $availRaw === '' ? $total : (int)$availRaw;
                $weight    = (float)($_POST['bag_weight_kg'] ?? 0);
                $cost      = (float)($_POST['unit_cost_php'] ?? 0);
                $received  = post_str('date_received');
                $tested    = post_str('last_tested_date') ?: $received;
                $viabPct   = (float)($_POST['viability_percentage'] ?? 0);
                $status    = post_str('viability_status');
                $origin    = post_str('source_origin');

                if (!valid_date($received)) throw new RuntimeException('Invalid date received.');
                if (!valid_date($tested))   throw new RuntimeException('Invalid last tested date.');
                $nextDue = post_str('next_test_due_date') ?: date('Y-m-d', strtotime($tested . ' +6 months'));
                if (!valid_date($nextDue))  throw new RuntimeException('Invalid next test due date.');
                if ($nextDue < $tested)     throw new RuntimeException('Next test due date cannot be earlier than the last tested date.');
                if ($lotNo === '' || $variety <= 0) throw new RuntimeException('Lot number and variety are required.');
                if ($total <= 0)            throw new RuntimeException('Total bags must be greater than 0.');
                if ($avail < 0 || $avail > $total) throw new RuntimeException('Available bags must be between 0 and total bags.');
                if ($weight <= 0)           throw new RuntimeException('Bag weight must be greater than 0.');
                if ($cost < 0)              throw new RuntimeException('Cost per bag cannot be negative.');
                if ($viabPct < 0 || $viabPct > 100) throw new RuntimeException('Viability must be between 0 and 100%.');
                if (!in_array($status, LOT_STATUSES, true)) throw new RuntimeException('Invalid viability status.');
                if ($status === 'Viable' && $viabPct < MIN_VIABILITY) throw new RuntimeException('Viability is below ' . MIN_VIABILITY . '%. Mark the lot "Needs Retesting" or "Quarantined".');

                $dup = $pdo->prepare('SELECT id FROM seed_lots WHERE lot_number = ? AND id <> ?');
                $dup->execute([$lotNo, $id]);
                if ($dup->fetch()) throw new RuntimeException("Lot number {$lotNo} already exists.");

                $cols = [
                    'lot_number' => $lotNo, 'variety_id' => $variety, 'available_bags' => $avail,
                    'bag_weight_kg' => $weight, 'unit_cost_php' => $cost, 'date_received' => $received,
                    'last_tested_date' => $tested, 'next_test_due_date' => $nextDue,
                    'viability_percentage' => $viabPct, 'viability_status' => $status,
                ];
                if ($bagCol !== null) $cols[$bagCol] = $total;
                if ($srcCol !== null) $cols[$srcCol] = $origin;

                if ($id > 0) {
                    $set = implode(', ', array_map(fn($c) => "`{$c}` = ?", array_keys($cols)));
                    $pdo->prepare("UPDATE seed_lots SET {$set} WHERE id = ?")->execute([...array_values($cols), $id]);
                    $msg = "Seed lot {$lotNo} updated.";
                } else {
                    if ($hasEncodedBy) $cols['encoded_by'] = (int)$_SESSION['user_id'];
                    $names = implode(', ', array_map(fn($c) => "`{$c}`", array_keys($cols)));
                    $ph = implode(', ', array_fill(0, count($cols), '?'));
                    $pdo->prepare("INSERT INTO seed_lots ({$names}) VALUES ({$ph})")->execute(array_values($cols));
                    $msg = "Seed lot {$lotNo} added ({$avail} bags available).";
                }
                break;

            case 'delete_lot':
                $id = (int)($_POST['lot_id'] ?? 0);
                $c = $pdo->prepare('SELECT COUNT(*) FROM distributions WHERE seed_lot_id = ?');
                $c->execute([$id]);
                if ((int)$c->fetchColumn() > 0) throw new RuntimeException('This lot has distribution records. Mark it "Quarantined" instead of deleting it.');
                $pdo->beginTransaction();
                $pdo->prepare('DELETE FROM notifications WHERE seed_lot_id = ?')->execute([$id]);
                $pdo->prepare('DELETE FROM seed_lots WHERE id = ?')->execute([$id]);
                $pdo->commit();
                $msg = 'Seed lot deleted.';
                break;

            /* ---------- FIELD REPORTS ---------- */
            case 'save_feedback':
                $fbId   = (int)($_POST['feedback_id'] ?? 0);
                $distId = (int)($_POST['distribution_id'] ?? 0);
                $rating = post_str('field_germination_rating');
                $pest   = post_str('pest_disease_observed');
                $yield  = ($_POST['harvest_yield_cavans'] ?? '') !== '' ? (float)$_POST['harvest_yield_cavans'] : null;
                $notes  = post_str('feedback_notes');

                if (!in_array($rating, RATINGS, true)) throw new RuntimeException('Invalid germination rating.');
                if ($yield !== null && $yield < 0)     throw new RuntimeException('Yield cannot be negative.');

                if ($fbId > 0) {
                    $q = $pdo->prepare('SELECT d.seed_lot_id, d.distribution_code, fb.field_germination_rating AS old_rating
                                        FROM farmer_feedbacks fb JOIN distributions d ON fb.distribution_id = d.id WHERE fb.id = ?');
                    $q->execute([$fbId]);
                    $info = $q->fetch();
                    if (!$info) throw new RuntimeException('Field report not found.');
                    $pdo->prepare('UPDATE farmer_feedbacks SET field_germination_rating=?, pest_disease_observed=?, harvest_yield_cavans=?, feedback_notes=? WHERE id=?')
                        ->execute([$rating, $pest, $yield, $notes, $fbId]);
                    $notify = ($rating === 'Poor' && $info['old_rating'] !== 'Poor');
                    $msg = "Field report for {$info['distribution_code']} updated.";
                } else {
                    $q = $pdo->prepare('SELECT farmer_id, seed_lot_id, distribution_code FROM distributions WHERE id = ?');
                    $q->execute([$distId]);
                    $info = $q->fetch();
                    if (!$info) throw new RuntimeException('Selected distribution record not found.');
                    $pdo->prepare('INSERT INTO farmer_feedbacks (distribution_id, farmer_id, field_germination_rating, pest_disease_observed, harvest_yield_cavans, feedback_notes)
                                   VALUES (?,?,?,?,?,?)')
                        ->execute([$distId, (int)$info['farmer_id'], $rating, $pest, $yield, $notes]);
                    $notify = ($rating === 'Poor');
                    $msg = "Field report encoded for {$info['distribution_code']}.";
                }
                if ($notify) {
                    $pdo->prepare("INSERT INTO notifications (seed_lot_id, notification_type, title, message) VALUES (?, 'Farmer Feedback Alert', 'Poor Field Germination Encoded', ?)")
                        ->execute([(int)$info['seed_lot_id'], "Poor germination reported under {$info['distribution_code']}."]);
                }
                break;

            case 'delete_feedback':
                $pdo->prepare('DELETE FROM farmer_feedbacks WHERE id = ?')->execute([(int)($_POST['feedback_id'] ?? 0)]);
                $msg = 'Field report deleted.';
                break;

            default:
                throw new RuntimeException('Unknown action.');
        }
        flash('success', $msg);
    } catch (RuntimeException $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('error', $ex->getMessage());
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[Encoder] ' . $ex->getMessage());
        flash('error', ($ex instanceof PDOException && $ex->getCode() === '23000')
            ? 'Duplicate entry or linked record conflict. Please check your entries.'
            : 'A database error occurred. Please check your entries and try again.');
    }
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?') . '?tab=' . urlencode($tab));
    exit;
}

/* ============================================================================
   FETCH DATA
   ============================================================================ */
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$activeTab = in_array($_GET['tab'] ?? '', $validTabs, true) ? $_GET['tab'] : 'overview';
$today     = date('Y-m-d');
$dailyDate = (isset($_GET['date']) && valid_date($_GET['date'])) ? $_GET['date'] : $today;

$kpi = [
    'today_txn'  => (int)$pdo->query("SELECT COUNT(*) FROM distributions WHERE date_distributed = CURDATE() AND status <> 'Cancelled'")->fetchColumn(),
    'today_bags' => (int)$pdo->query("SELECT COALESCE(SUM(bags_released),0) FROM distributions WHERE date_distributed = CURDATE() AND status <> 'Cancelled'")->fetchColumn(),
    'today_val'  => (float)$pdo->query("SELECT COALESCE(SUM(total_financial_value_php),0) FROM distributions WHERE date_distributed = CURDATE() AND status <> 'Cancelled'")->fetchColumn(),
    'month_bags' => (int)$pdo->query("SELECT COALESCE(SUM(bags_released),0) FROM distributions WHERE date_distributed >= DATE_FORMAT(CURDATE(),'%Y-%m-01') AND status <> 'Cancelled'")->fetchColumn(),
    'farmers'    => (int)$pdo->query('SELECT COUNT(*) FROM farmers')->fetchColumn(),
    'viable'     => (int)$pdo->query("SELECT COALESCE(SUM(available_bags),0) FROM seed_lots WHERE viability_status = 'Viable' AND available_bags > 0")->fetchColumn(),
];

$barangays_list = $pdo->query('SELECT * FROM barangays ORDER BY brgy_number ASC')->fetchAll();
$clusters_list  = $pdo->query('SELECT * FROM clusters ORDER BY cluster_number ASC')->fetchAll();
$associations_list = $pdo->query('
    SELECT a.*, c.cluster_number, c.cluster_name,
           (SELECT COUNT(*) FROM farmers f WHERE f.association_id = a.id) AS members
    FROM associations a JOIN clusters c ON a.cluster_id = c.id
    ORDER BY c.cluster_number ASC, a.id ASC')->fetchAll();
$varieties_list = $pdo->query('SELECT * FROM seed_varieties ORDER BY seed_type ASC, id ASC')->fetchAll();
$seed_lots_list = $pdo->query("
    SELECT sl.*, {$bagSelect} AS total_bags_calc, {$srcSelect} AS source_origin, sv.variety_name, sv.seed_type,
           sv.suitable_irrigated, sv.suitable_rainfed_lowland, sv.suitable_rainfed_upland,
           (SELECT COUNT(*) FROM distributions d WHERE d.seed_lot_id = sl.id) AS dist_count
    FROM seed_lots sl JOIN seed_varieties sv ON sl.variety_id = sv.id
    ORDER BY sl.id DESC")->fetchAll();
$farmers_list = $pdo->query('
    SELECT f.*, b.name AS barangay_name, a.name AS association_name,
           (SELECT COUNT(*) FROM distributions d WHERE d.farmer_id = f.id) AS dist_count
    FROM farmers f JOIN barangays b ON f.barangay_id = b.id
    LEFT JOIN associations a ON f.association_id = a.id
    ORDER BY f.last_name ASC, f.first_name ASC')->fetchAll();
$distributions_list = $pdo->query("
    SELECT d.*, sl.lot_number, sv.variety_name, sv.seed_type, b.name AS barangay_name,
           c.cluster_number, a.name AS association_name,
           CONCAT(f.last_name, ', ', f.first_name) AS farmer_name, f.rsbsa_number,
           (SELECT COUNT(*) FROM farmer_feedbacks fb WHERE fb.distribution_id = d.id) AS report_count
    FROM distributions d
    JOIN seed_lots sl ON d.seed_lot_id = sl.id
    JOIN seed_varieties sv ON sl.variety_id = sv.id
    JOIN barangays b ON d.barangay_id = b.id
    JOIN farmers f ON d.farmer_id = f.id
    LEFT JOIN associations a ON f.association_id = a.id
    LEFT JOIN clusters c ON a.cluster_id = c.id
    ORDER BY d.id DESC")->fetchAll();
$feedbacks_list = $pdo->query('
    SELECT fb.*, d.distribution_code, sl.lot_number, sv.variety_name, b.name AS barangay_name,
           CONCAT(f.last_name, \', \', f.first_name) AS farmer_name
    FROM farmer_feedbacks fb
    JOIN distributions d ON fb.distribution_id = d.id
    JOIN seed_lots sl ON d.seed_lot_id = sl.id
    JOIN seed_varieties sv ON sl.variety_id = sv.id
    JOIN farmers f ON fb.farmer_id = f.id
    JOIN barangays b ON f.barangay_id = b.id
    ORDER BY fb.submitted_at DESC')->fetchAll();

$daily_releases = array_values(array_filter($distributions_list, fn($r) => substr((string)$r['date_distributed'], 0, 10) === $dailyDate && $r['status'] !== 'Cancelled'));
$daily_bags = array_sum(array_column($daily_releases, 'bags_released'));
$daily_wt   = array_sum(array_column($daily_releases, 'total_weight_kg'));
$daily_val  = array_sum(array_column($daily_releases, 'total_financial_value_php'));

// Alerts + stock summary (computed from lots already loaded)
$lowStock = []; $retestSoon = []; $stockByVariety = [];
$limitDate = date('Y-m-d', strtotime('+' . RETEST_WARN_DAYS . ' days'));
foreach ($seed_lots_list as $l) {
    if ($l['viability_status'] === 'Viable' && (int)$l['available_bags'] <= LOW_STOCK_BAGS) $lowStock[] = $l;
    $due = substr((string)$l['next_test_due_date'], 0, 10);
    if ($due !== '' && $due <= $limitDate && $l['viability_status'] !== 'Quarantined') $retestSoon[] = $l;
    if ($l['viability_status'] === 'Viable') {
        $stockByVariety[$l['variety_name']] = ($stockByVariety[$l['variety_name']] ?? 0) + (int)$l['available_bags'];
    }
}
arsort($stockByVariety);
$maxStock = $stockByVariety ? max($stockByVariety) : 1;
$alertCount = count($lowStock) + count($retestSoon);

$pageTitles = [
    'overview'     => 'Overview',
    'distribution' => 'Seed Distribution Entry',
    'farmers'      => 'RSBSA Farmer Registry',
    'lots'         => 'Seed Lot Inventory',
    'trace'        => 'Traceability Lookup',
    'feedback'     => 'Field Report Encoding',
    'reference'    => 'Barangay, Cluster & Variety Reference',
    'daily'        => 'Daily Release Summary',
];
$navItems = [
    'overview' => 'layout-dashboard', 'distribution' => 'package-check', 'farmers' => 'users',
    'lots' => 'boxes', 'trace' => 'git-branch', 'feedback' => 'clipboard-list',
    'reference' => 'book-open', 'daily' => 'printer',
];
$navLabels = [
    'overview' => 'Overview', 'distribution' => 'Seed Distribution', 'farmers' => 'RSBSA Farmers',
    'lots' => 'Seed Lot Inventory', 'trace' => 'Traceability', 'feedback' => 'Field Reports',
    'reference' => 'Barangay & Cluster Ref', 'daily' => 'Daily Release Summary',
];
$brgyNames   = array_column($barangays_list, 'name');
$lotNumbers  = array_column($seed_lots_list, 'lot_number');
$lotStatuses = array_values(array_unique(array_column($seed_lots_list, 'viability_status')));
$varNames    = array_values(array_unique(array_column($seed_lots_list, 'variety_name')));
$distStatus  = array_values(array_unique(array_column($distributions_list, 'status')));
$ecoDom      = array_values(array_unique(array_column($barangays_list, 'dominant_ecosystem')));
$seedTypes   = array_values(array_unique(array_column($varieties_list, 'seed_type')));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Encoder Console | <?= e(APP_NAME) ?> — Palay Seed System</title>
  <link rel="icon" type="image/jpeg" href="omag_logo.jpg">
  <link rel="shortcut icon" href="omag_logo.jpg">
  <script src="https://cdn.tailwindcss.com"></script>
  <script src="https://unpkg.com/lucide@latest"></script>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    body { font-family: 'Inter', sans-serif; }
    .tab-panel { display: none; }
    .tab-panel.active { display: block; }
    .nav-btn.active { background-color: rgba(255,255,255,.12); color: #fff; box-shadow: inset 3px 0 0 #fbbf24; }
    .modal { display: none; }
    .modal.open { display: flex; }
    table.dt th[data-sort]:hover { color: #065f46; }
    .print-only { display: none; }
    @media print {
      .no-print { display: none !important; }
      .print-only { display: block !important; }
      main { margin-left: 0 !important; }
      body { background: #fff; }
    }
  </style>
</head>
<body class="bg-slate-50 text-slate-800 antialiased">
<div class="min-h-screen flex">

  <!-- ===================== SIDEBAR ===================== -->
  <aside id="sidebar" class="no-print w-64 bg-emerald-950 text-emerald-100 flex flex-col shrink-0 fixed inset-y-0 left-0 z-40 -translate-x-full lg:translate-x-0 transition-transform">
    <!-- LOGO SPACE: replace assets/img/logo.png or change LOGO_PATH at the top of this file -->
    <div class="p-4 border-b border-emerald-900 flex items-center gap-3">
      <div class="w-12 h-12 rounded-xl bg-white/95 border border-emerald-800 flex items-center justify-center overflow-hidden shrink-0">
        <img src="<?= e(LOGO_PATH) ?>" alt="Office logo" class="w-full h-full object-contain p-0.5"
             onerror="this.style.display='none';this.nextElementSibling.style.display='flex'">
        <span style="display:none" class="w-full h-full items-center justify-center text-emerald-800"><i data-lucide="wheat" class="w-6 h-6"></i></span>
      </div>
      <div class="min-w-0">
        <p class="text-sm font-bold text-white truncate"><?= e(APP_NAME) ?></p>
        <p class="text-[11px] text-emerald-300/80 leading-tight">Municipal Agriculture Office<br>Camarines Norte</p>
      </div>
    </div>

    <nav class="flex-1 overflow-y-auto py-4 px-3 space-y-1 text-sm">
      <?php foreach ($navItems as $key => $icon): ?>
        <button type="button" data-tab-btn="<?= $key ?>" onclick="switchTab('<?= $key ?>')"
                class="nav-btn <?= $key === $activeTab ? 'active' : '' ?> w-full flex items-center gap-3 px-3 py-2.5 rounded-lg text-left font-medium hover:bg-white/10 transition">
          <i data-lucide="<?= $icon ?>" class="w-4 h-4 shrink-0"></i>
          <span class="flex-1"><?= e($navLabels[$key]) ?></span>
          <?php if ($key === 'overview' && $alertCount > 0): ?>
            <span class="text-[10px] font-bold bg-amber-400 text-emerald-950 rounded-full px-1.5 py-0.5"><?= $alertCount ?></span>
          <?php endif; ?>
        </button>
      <?php endforeach; ?>
    </nav>

    <div class="p-4 border-t border-emerald-900 bg-emerald-950/60">
      <div class="flex items-center justify-between gap-2">
        <div class="min-w-0">
          <p class="text-xs font-semibold text-white truncate"><?= e($_SESSION['full_name']) ?></p>
          <p class="text-[11px] text-emerald-300/75 truncate"><?= e($_SESSION['position']) ?></p>
        </div>
        <a href="login.php?action=logout" data-logout-url="login.php?action=logout" title="Sign out"
           class="js-logout-trigger p-2 rounded-lg text-emerald-300 hover:text-white hover:bg-white/10 transition">
          <i data-lucide="log-out" class="w-4 h-4"></i>
        </a>
      </div>
    </div>
  </aside>
  <div id="sidebarBackdrop" class="no-print fixed inset-0 bg-slate-950/50 z-30 hidden lg:hidden" onclick="toggleSidebar()"></div>

  <!-- ===================== MAIN ===================== -->
  <main class="flex-1 lg:ml-64 min-w-0">
    <header class="no-print sticky top-0 z-20 bg-white/95 backdrop-blur border-b border-slate-200 px-4 sm:px-6 py-3 flex items-center justify-between gap-3">
      <div class="flex items-center gap-3 min-w-0">
        <button type="button" onclick="toggleSidebar()" class="lg:hidden p-2 -ml-2 rounded-lg hover:bg-slate-100" aria-label="Open menu"><i data-lucide="menu" class="w-5 h-5"></i></button>
        <div class="min-w-0">
          <h1 id="pageTitle" class="text-base sm:text-lg font-bold text-slate-900 truncate"><?= e($pageTitles[$activeTab]) ?></h1>
          <p class="text-xs text-slate-500 truncate"><?= e(APP_SUBTITLE) ?></p>
        </div>
      </div>
      <div class="flex items-center gap-2 shrink-0">
        <button type="button" onclick="newDistribution()" class="hidden sm:inline-flex items-center gap-1.5 px-3 py-2 bg-emerald-800 hover:bg-emerald-900 text-white text-xs font-semibold rounded-lg">
          <i data-lucide="plus" class="w-3.5 h-3.5"></i> New release
        </button>
        <span class="text-xs font-medium px-3 py-1.5 rounded-full bg-emerald-50 text-emerald-800 border border-emerald-200"><?= date('M d, Y') ?></span>
      </div>
    </header>

    <div class="p-4 sm:p-6 max-w-7xl mx-auto space-y-6">

      <?php if ($flash): $ok = $flash['type'] === 'success'; ?>
        <div id="flashBox" class="no-print p-3.5 rounded-xl border text-sm flex items-center justify-between gap-3 <?= $ok ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-red-50 border-red-200 text-red-800' ?>">
          <span class="flex items-center gap-2"><i data-lucide="<?= $ok ? 'check-circle-2' : 'alert-triangle' ?>" class="w-4 h-4 shrink-0"></i><?= e($flash['msg']) ?></span>
          <button type="button" onclick="this.parentElement.remove()" class="text-xs font-semibold hover:underline">Dismiss</button>
        </div>
      <?php endif; ?>

      <!-- =================== OVERVIEW =================== -->
      <section id="tab-overview" class="tab-panel <?= $activeTab === 'overview' ? 'active' : '' ?> space-y-6">
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
          <div class="bg-white p-4 rounded-xl border border-slate-200">
            <p class="text-xs font-medium text-slate-500">Released today</p>
            <p class="text-2xl font-bold text-emerald-800 mt-1"><?= number_format($kpi['today_bags']) ?> <span class="text-sm font-medium text-slate-500">bags</span></p>
            <p class="text-xs text-slate-400 mt-0.5"><?= $kpi['today_txn'] ?> transaction(s) • ₱<?= number_format($kpi['today_val'], 2) ?></p>
          </div>
          <div class="bg-white p-4 rounded-xl border border-slate-200">
            <p class="text-xs font-medium text-slate-500">Released this month</p>
            <p class="text-2xl font-bold text-slate-900 mt-1"><?= number_format($kpi['month_bags']) ?> <span class="text-sm font-medium text-slate-500">bags</span></p>
            <p class="text-xs text-slate-400 mt-0.5"><?= date('F Y') ?></p>
          </div>
          <div class="bg-white p-4 rounded-xl border border-slate-200">
            <p class="text-xs font-medium text-slate-500">Viable stock on hand</p>
            <p class="text-2xl font-bold text-slate-900 mt-1"><?= number_format($kpi['viable']) ?> <span class="text-sm font-medium text-slate-500">bags</span></p>
            <p class="text-xs text-slate-400 mt-0.5">Ready for issuance</p>
          </div>
          <div class="bg-white p-4 rounded-xl border border-slate-200">
            <p class="text-xs font-medium text-slate-500">Farmers / field reports</p>
            <p class="text-2xl font-bold text-slate-900 mt-1"><?= number_format($kpi['farmers']) ?> <span class="text-sm font-medium text-slate-500">/ <?= count($feedbacks_list) ?></span></p>
            <p class="text-xs text-slate-400 mt-0.5">Registered / post-planting logs</p>
          </div>
        </div>

        <div class="no-print flex flex-wrap gap-2">
          <button type="button" onclick="newDistribution()" class="inline-flex items-center gap-1.5 px-3.5 py-2 bg-emerald-800 hover:bg-emerald-900 text-white text-xs font-semibold rounded-lg"><i data-lucide="package-plus" class="w-4 h-4"></i> Encode seed release</button>
          <button type="button" onclick="newFarmer()" class="inline-flex items-center gap-1.5 px-3.5 py-2 bg-white border border-slate-300 hover:bg-slate-50 text-xs font-semibold rounded-lg"><i data-lucide="user-plus" class="w-4 h-4"></i> Register farmer</button>
          <button type="button" onclick="newLot()" class="inline-flex items-center gap-1.5 px-3.5 py-2 bg-white border border-slate-300 hover:bg-slate-50 text-xs font-semibold rounded-lg"><i data-lucide="box" class="w-4 h-4"></i> Add seed lot</button>
          <button type="button" onclick="newFeedback()" class="inline-flex items-center gap-1.5 px-3.5 py-2 bg-white border border-slate-300 hover:bg-slate-50 text-xs font-semibold rounded-lg"><i data-lucide="clipboard-plus" class="w-4 h-4"></i> Add field report</button>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
          <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="p-4 border-b border-slate-200 flex items-center justify-between">
              <h2 class="text-sm font-bold text-slate-900">Stock alerts</h2>
              <span class="text-xs text-slate-500"><?= $alertCount ?> item(s)</span>
            </div>
            <div class="divide-y divide-slate-100 text-sm max-h-80 overflow-y-auto">
              <?php if (!$alertCount): ?>
                <p class="p-6 text-center text-xs text-slate-400">All lots are stocked and up to date on viability tests.</p>
              <?php endif; ?>
              <?php foreach ($lowStock as $l): ?>
                <div class="px-4 py-3 flex items-center justify-between gap-3">
                  <div class="min-w-0"><p class="font-semibold text-slate-900 truncate"><?= e($l['lot_number']) ?> <span class="font-normal text-slate-500">— <?= e($l['variety_name']) ?></span></p>
                  <p class="text-xs text-amber-700">Low stock: <?= (int)$l['available_bags'] ?> bag(s) left</p></div>
                  <button type="button" onclick="traceLot('<?= e($l['lot_number']) ?>')" class="text-xs text-emerald-700 hover:underline shrink-0">Trace</button>
                </div>
              <?php endforeach; ?>
              <?php foreach ($retestSoon as $l): $due = substr((string)$l['next_test_due_date'], 0, 10); $over = $due < $today; ?>
                <div class="px-4 py-3 flex items-center justify-between gap-3">
                  <div class="min-w-0"><p class="font-semibold text-slate-900 truncate"><?= e($l['lot_number']) ?> <span class="font-normal text-slate-500">— <?= e($l['variety_name']) ?></span></p>
                  <p class="text-xs <?= $over ? 'text-red-700' : 'text-amber-700' ?>"><?= $over ? 'Retest overdue since ' : 'Retest due ' ?><?= e($due) ?></p></div>
                  <button type="button" onclick='editLot(<?= jattr(['id'=>$l['id'],'lot_number'=>$l['lot_number'],'variety_id'=>$l['variety_id'],'total'=>$l['total_bags_calc'],'available_bags'=>$l['available_bags'],'bag_weight_kg'=>$l['bag_weight_kg'],'unit_cost_php'=>$l['unit_cost_php'],'date_received'=>$l['date_received'],'last_tested_date'=>$l['last_tested_date'],'next_test_due_date'=>$l['next_test_due_date'],'viability_percentage'=>$l['viability_percentage'],'viability_status'=>$l['viability_status'],'source_origin'=>$l['source_origin']]) ?>)' class="text-xs text-emerald-700 hover:underline shrink-0">Update test</button>
                </div>
              <?php endforeach; ?>
            </div>
          </div>

          <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="p-4 border-b border-slate-200"><h2 class="text-sm font-bold text-slate-900">Viable stock by variety</h2></div>
            <div class="p-4 space-y-3 max-h-80 overflow-y-auto">
              <?php if (!$stockByVariety): ?><p class="text-center text-xs text-slate-400 py-4">No viable stock recorded.</p><?php endif; ?>
              <?php foreach ($stockByVariety as $name => $qty): ?>
                <div>
                  <div class="flex justify-between text-xs mb-1"><span class="font-medium text-slate-700"><?= e($name) ?></span><span class="text-slate-500"><?= number_format($qty) ?> bags</span></div>
                  <div class="h-2 rounded-full bg-slate-100"><div class="h-2 rounded-full bg-emerald-700" style="width: <?= max(2, round($qty / $maxStock * 100)) ?>%"></div></div>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
          <div class="p-4 border-b border-slate-200 flex items-center justify-between">
            <h2 class="text-sm font-bold text-slate-900">Latest releases</h2>
            <button type="button" onclick="switchTab('distribution')" class="text-xs text-emerald-700 hover:underline font-medium">View all</button>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
              <tbody class="divide-y divide-slate-100">
                <?php if (!$distributions_list): ?><tr><td class="py-6 text-center text-slate-400">No releases yet. Use "Encode seed release" to add the first one.</td></tr><?php endif; ?>
                <?php foreach (array_slice($distributions_list, 0, 5) as $d): ?>
                  <tr>
                    <td class="py-2.5 px-4 font-bold"><?= e($d['distribution_code']) ?></td>
                    <td class="py-2.5 px-4"><?= e($d['farmer_name']) ?> <span class="text-slate-400">• <?= e($d['barangay_name']) ?></span></td>
                    <td class="py-2.5 px-4"><?= e($d['lot_number']) ?> • <?= (int)$d['bags_released'] ?> bags</td>
                    <td class="py-2.5 px-4"><?= badge($d['status']) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- =================== DISTRIBUTION =================== -->
      <section id="tab-distribution" class="tab-panel <?= $activeTab === 'distribution' ? 'active' : '' ?>">
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
          <div class="p-4 border-b border-slate-200 flex flex-wrap items-center justify-between gap-3">
            <div>
              <h2 class="text-sm font-bold text-slate-900">Seed releases</h2>
              <p class="text-xs text-slate-500">Saving a release deducts the bags from the selected lot automatically.</p>
            </div>
            <button type="button" onclick="newDistribution()" class="inline-flex items-center gap-1.5 px-3.5 py-2 bg-emerald-800 hover:bg-emerald-900 text-white text-xs font-semibold rounded-lg"><i data-lucide="plus" class="w-4 h-4"></i> New release</button>
          </div>
          <?php dt_toolbar('distTable', 'Search code, farmer, RSBSA, lot, barangay...', [
              ['key' => 'status', 'label' => 'All status', 'options' => $distStatus],
              ['key' => 'season', 'label' => 'All seasons', 'options' => SEASONS],
              ['key' => 'brgy', 'label' => 'All barangays', 'options' => $brgyNames],
          ], true, 'seed_releases'); ?>
          <div class="overflow-x-auto">
            <table id="distTable" class="dt w-full text-left text-xs" data-page-size="10">
              <thead class="bg-slate-50 text-slate-600 border-b border-slate-200">
                <tr>
                  <th data-sort class="py-2.5 px-3">Code / Date</th>
                  <th data-sort class="py-2.5 px-3">Farmer & Barangay</th>
                  <th data-sort class="py-2.5 px-3">Lot / Variety</th>
                  <th data-sort class="py-2.5 px-3">Bags</th>
                  <th data-sort class="py-2.5 px-3">Season</th>
                  <th data-sort class="py-2.5 px-3">Status</th>
                  <th class="py-2.5 px-3 no-export text-right">Actions</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <?php foreach ($distributions_list as $d): $dDate = substr((string)$d['date_distributed'], 0, 10); ?>
                  <tr class="hover:bg-slate-50" data-status="<?= e($d['status']) ?>" data-season="<?= e($d['cropping_season']) ?>" data-brgy="<?= e($d['barangay_name']) ?>" data-date="<?= e($dDate) ?>" data-bags="<?= $d['status'] === 'Cancelled' ? 0 : (int)$d['bags_released'] ?>">
                    <td class="py-2.5 px-3 font-bold"><?= e($d['distribution_code']) ?><br><span class="text-slate-400 font-normal"><?= e($dDate) ?></span></td>
                    <td class="py-2.5 px-3"><?= e($d['farmer_name']) ?> <span class="text-slate-400">(<?= e($d['rsbsa_number']) ?>)</span><br><span class="text-slate-400"><?= e($d['barangay_name']) ?></span></td>
                    <td class="py-2.5 px-3"><span class="font-semibold text-emerald-800"><?= e($d['lot_number']) ?></span><br><span class="text-slate-500"><?= e($d['variety_name']) ?></span></td>
                    <td class="py-2.5 px-3 font-semibold"><?= (int)$d['bags_released'] ?> <span class="text-slate-400 font-normal">(<?= number_format((float)$d['total_weight_kg'], 0) ?> kg)</span></td>
                    <td class="py-2.5 px-3"><?= e($d['cropping_season']) ?> <?= (int)$d['cropping_year'] ?></td>
                    <td class="py-2.5 px-3"><?= badge($d['status']) ?></td>
                    <td class="py-2.5 px-3 text-right whitespace-nowrap">
                      <button type="button" title="Edit details" onclick='editDist(<?= jattr(['id'=>$d['id'],'code'=>$d['distribution_code'],'cropping_season'=>$d['cropping_season'],'cropping_year'=>$d['cropping_year'],'date_distributed'=>$dDate,'remarks'=>$d['remarks'] ?? '']) ?>)' class="p-1.5 rounded hover:bg-slate-100 text-slate-600"><i data-lucide="pencil" class="w-3.5 h-3.5"></i></button>
                      <button type="button" title="Trace lot" onclick="traceLot('<?= e($d['lot_number']) ?>')" class="p-1.5 rounded hover:bg-slate-100 text-slate-600"><i data-lucide="git-branch" class="w-3.5 h-3.5"></i></button>
                      <?php if ($d['status'] !== 'Cancelled'): ?>
                        <button type="button" title="Cancel release" onclick="cancelDist(<?= (int)$d['id'] ?>, '<?= e($d['distribution_code']) ?>', <?= (int)$d['bags_released'] ?>)" class="p-1.5 rounded hover:bg-red-50 text-red-600"><i data-lucide="ban" class="w-3.5 h-3.5"></i></button>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- =================== FARMERS =================== -->
      <section id="tab-farmers" class="tab-panel <?= $activeTab === 'farmers' ? 'active' : '' ?>">
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
          <div class="p-4 border-b border-slate-200 flex flex-wrap items-center justify-between gap-3">
            <div>
              <h2 class="text-sm font-bold text-slate-900">Registered RSBSA farmers</h2>
              <p class="text-xs text-slate-500">Farmers with release records cannot be deleted.</p>
            </div>
            <button type="button" onclick="newFarmer()" class="inline-flex items-center gap-1.5 px-3.5 py-2 bg-emerald-800 hover:bg-emerald-900 text-white text-xs font-semibold rounded-lg"><i data-lucide="user-plus" class="w-4 h-4"></i> Register farmer</button>
          </div>
          <?php dt_toolbar('farmerTable', 'Search RSBSA, name, contact, barangay...', [
              ['key' => 'brgy', 'label' => 'All barangays', 'options' => $brgyNames],
              ['key' => 'eco', 'label' => 'All ecosystems', 'options' => ECOSYSTEMS],
              ['key' => 'sex', 'label' => 'Any sex', 'options' => ['Male', 'Female']],
          ], false, 'rsbsa_farmers'); ?>
          <div class="overflow-x-auto">
            <table id="farmerTable" class="dt w-full text-left text-xs" data-page-size="10">
              <thead class="bg-slate-50 text-slate-600 border-b border-slate-200">
                <tr>
                  <th data-sort class="py-2.5 px-3">Name</th>
                  <th data-sort class="py-2.5 px-3">RSBSA No.</th>
                  <th data-sort class="py-2.5 px-3">Barangay / Association</th>
                  <th data-sort class="py-2.5 px-3">Farm area / Ecosystem</th>
                  <th data-sort class="py-2.5 px-3">Contact</th>
                  <th data-sort class="py-2.5 px-3">Releases</th>
                  <th class="py-2.5 px-3 no-export text-right">Actions</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <?php foreach ($farmers_list as $f):
                  $fj = ['id'=>$f['id'],'rsbsa_number'=>$f['rsbsa_number'],'first_name'=>$f['first_name'],'middle_name'=>$f['middle_name'],'last_name'=>$f['last_name'],'sex'=>$f['sex'],'contact_number'=>$f['contact_number'],'barangay_id'=>$f['barangay_id'],'association_id'=>$f['association_id'],'farm_area_ha'=>$f['farm_area_ha'],'ecosystem_type'=>$f['ecosystem_type']]; ?>
                  <tr class="hover:bg-slate-50" data-brgy="<?= e($f['barangay_name']) ?>" data-eco="<?= e($f['ecosystem_type']) ?>" data-sex="<?= e($f['sex']) ?>">
                    <td class="py-2.5 px-3 font-semibold text-slate-900"><?= e($f['last_name'] . ', ' . $f['first_name'] . ($f['middle_name'] ? ' ' . mb_substr($f['middle_name'], 0, 1) . '.' : '')) ?></td>
                    <td class="py-2.5 px-3"><?= e($f['rsbsa_number']) ?></td>
                    <td class="py-2.5 px-3"><?= e($f['barangay_name']) ?><br><span class="text-slate-400"><?= e($f['association_name'] ?: 'Independent') ?></span></td>
                    <td class="py-2.5 px-3"><?= e($f['farm_area_ha']) ?> ha<br><span class="text-slate-400"><?= e($f['ecosystem_type']) ?></span></td>
                    <td class="py-2.5 px-3"><?= e($f['contact_number'] ?: '—') ?></td>
                    <td class="py-2.5 px-3"><?= (int)$f['dist_count'] ?></td>
                    <td class="py-2.5 px-3 text-right whitespace-nowrap">
                      <button type="button" title="Edit" onclick='editFarmer(<?= jattr($fj) ?>)' class="p-1.5 rounded hover:bg-slate-100 text-slate-600"><i data-lucide="pencil" class="w-3.5 h-3.5"></i></button>
                      <?php if ((int)$f['dist_count'] === 0): ?>
                        <button type="button" title="Delete" onclick="confirmDelete('delete_farmer','farmer_id',<?= (int)$f['id'] ?>,'farmer <?= e(addslashes($f['last_name'] . ', ' . $f['first_name'])) ?>','farmers')" class="p-1.5 rounded hover:bg-red-50 text-red-600"><i data-lucide="trash-2" class="w-3.5 h-3.5"></i></button>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- =================== SEED LOTS =================== -->
      <section id="tab-lots" class="tab-panel <?= $activeTab === 'lots' ? 'active' : '' ?>">
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
          <div class="p-4 border-b border-slate-200 flex flex-wrap items-center justify-between gap-3">
            <div>
              <h2 class="text-sm font-bold text-slate-900">Seed lot inventory</h2>
              <p class="text-xs text-slate-500">Lots with release records can be edited but not deleted.</p>
            </div>
            <button type="button" onclick="newLot()" class="inline-flex items-center gap-1.5 px-3.5 py-2 bg-emerald-800 hover:bg-emerald-900 text-white text-xs font-semibold rounded-lg"><i data-lucide="plus" class="w-4 h-4"></i> Add seed lot</button>
          </div>
          <?php dt_toolbar('lotTable', 'Search lot number, variety, source...', [
              ['key' => 'status', 'label' => 'All status', 'options' => $lotStatuses],
              ['key' => 'variety', 'label' => 'All varieties', 'options' => $varNames],
              ['key' => 'stock', 'label' => 'Any stock level', 'options' => ['In stock', 'Low stock', 'Depleted']],
          ], false, 'seed_lots'); ?>
          <div class="overflow-x-auto">
            <table id="lotTable" class="dt w-full text-left text-xs" data-page-size="10">
              <thead class="bg-slate-50 text-slate-600 border-b border-slate-200">
                <tr>
                  <th data-sort class="py-2.5 px-3">Lot number</th>
                  <th data-sort class="py-2.5 px-3">Variety</th>
                  <th data-sort class="py-2.5 px-3">Available / Total</th>
                  <th data-sort class="py-2.5 px-3">Viability</th>
                  <th data-sort class="py-2.5 px-3">Next test due</th>
                  <th data-sort class="py-2.5 px-3">Received</th>
                  <th class="py-2.5 px-3 no-export text-right">Actions</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <?php foreach ($seed_lots_list as $l):
                  $tot = max(1, (int)$l['total_bags_calc']); $av = (int)$l['available_bags'];
                  $stock = $av <= 0 ? 'Depleted' : ($av <= LOW_STOCK_BAGS ? 'Low stock' : 'In stock');
                  $due = substr((string)$l['next_test_due_date'], 0, 10);
                  $dueCls = $due && $due < $today ? 'text-red-700 font-semibold' : ($due && $due <= $limitDate ? 'text-amber-700 font-semibold' : 'text-slate-600');
                  $lj = ['id'=>$l['id'],'lot_number'=>$l['lot_number'],'variety_id'=>$l['variety_id'],'total'=>$l['total_bags_calc'],'available_bags'=>$l['available_bags'],'bag_weight_kg'=>$l['bag_weight_kg'],'unit_cost_php'=>$l['unit_cost_php'],'date_received'=>$l['date_received'],'last_tested_date'=>$l['last_tested_date'],'next_test_due_date'=>$l['next_test_due_date'],'viability_percentage'=>$l['viability_percentage'],'viability_status'=>$l['viability_status'],'source_origin'=>$l['source_origin']]; ?>
                  <tr class="hover:bg-slate-50" data-status="<?= e($l['viability_status']) ?>" data-variety="<?= e($l['variety_name']) ?>" data-stock="<?= e($stock) ?>" data-bags="<?= $av ?>">
                    <td class="py-2.5 px-3 font-bold"><?= e($l['lot_number']) ?><br><span class="text-slate-400 font-normal"><?= e($l['source_origin'] ?: '') ?></span></td>
                    <td class="py-2.5 px-3"><?= e($l['variety_name']) ?><br><span class="text-slate-400"><?= e($l['seed_type']) ?></span></td>
                    <td class="py-2.5 px-3 w-44">
                      <span class="font-semibold"><?= $av ?></span> <span class="text-slate-400">/ <?= (int)$l['total_bags_calc'] ?> bags</span>
                      <div class="h-1.5 rounded-full bg-slate-100 mt-1"><div class="h-1.5 rounded-full <?= $stock === 'In stock' ? 'bg-emerald-600' : 'bg-amber-500' ?>" style="width: <?= round($av / $tot * 100) ?>%"></div></div>
                    </td>
                    <td class="py-2.5 px-3"><?= e($l['viability_percentage']) ?>%<br><?= badge($l['viability_status']) ?></td>
                    <td class="py-2.5 px-3 <?= $dueCls ?>"><?= e($due ?: '—') ?></td>
                    <td class="py-2.5 px-3"><?= e(substr((string)$l['date_received'], 0, 10)) ?></td>
                    <td class="py-2.5 px-3 text-right whitespace-nowrap">
                      <button type="button" title="Trace distribution" onclick="traceLot('<?= e($l['lot_number']) ?>')" class="p-1.5 rounded hover:bg-slate-100 text-slate-600"><i data-lucide="git-branch" class="w-3.5 h-3.5"></i></button>
                      <button type="button" title="Edit" onclick='editLot(<?= jattr($lj) ?>)' class="p-1.5 rounded hover:bg-slate-100 text-slate-600"><i data-lucide="pencil" class="w-3.5 h-3.5"></i></button>
                      <?php if ((int)$l['dist_count'] === 0): ?>
                        <button type="button" title="Delete" onclick="confirmDelete('delete_lot','lot_id',<?= (int)$l['id'] ?>,'lot <?= e(addslashes($l['lot_number'])) ?>','lots')" class="p-1.5 rounded hover:bg-red-50 text-red-600"><i data-lucide="trash-2" class="w-3.5 h-3.5"></i></button>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- =================== TRACEABILITY =================== -->
      <section id="tab-trace" class="tab-panel <?= $activeTab === 'trace' ? 'active' : '' ?>">
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
          <div class="p-4 border-b border-slate-200">
            <h2 class="text-sm font-bold text-slate-900">Distribution and seed lot traceability</h2>
            <p class="text-xs text-slate-500">Find every farmer and barangay that received a lot. Cancelled releases are excluded from bag totals.</p>
          </div>
          <?php dt_toolbar('traceTable', 'Search code, lot, RSBSA, farmer, barangay...', [
              ['key' => 'lot', 'label' => 'All lots', 'options' => $lotNumbers],
              ['key' => 'brgy', 'label' => 'All barangays', 'options' => $brgyNames],
              ['key' => 'season', 'label' => 'All seasons', 'options' => SEASONS],
              ['key' => 'status', 'label' => 'All status', 'options' => $distStatus],
          ], true, 'traceability'); ?>
          <div class="overflow-x-auto">
            <table id="traceTable" class="dt w-full text-left text-xs" data-page-size="15">
              <thead class="bg-slate-50 text-slate-600 border-b border-slate-200">
                <tr>
                  <th data-sort class="py-2.5 px-3">Dist. code</th>
                  <th data-sort class="py-2.5 px-3">Date</th>
                  <th data-sort class="py-2.5 px-3">Lot / Variety</th>
                  <th data-sort class="py-2.5 px-3">Farmer (RSBSA)</th>
                  <th data-sort class="py-2.5 px-3">Barangay</th>
                  <th data-sort class="py-2.5 px-3">Cluster</th>
                  <th data-sort class="py-2.5 px-3">Bags</th>
                  <th data-sort class="py-2.5 px-3">Season</th>
                  <th data-sort class="py-2.5 px-3">Status</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <?php foreach ($distributions_list as $d): $dDate = substr((string)$d['date_distributed'], 0, 10); ?>
                  <tr class="hover:bg-slate-50" data-lot="<?= e($d['lot_number']) ?>" data-brgy="<?= e($d['barangay_name']) ?>" data-season="<?= e($d['cropping_season']) ?>" data-status="<?= e($d['status']) ?>" data-date="<?= e($dDate) ?>" data-bags="<?= $d['status'] === 'Cancelled' ? 0 : (int)$d['bags_released'] ?>" data-farmer="<?= $d['status'] === 'Cancelled' ? '' : (int)$d['farmer_id'] ?>">
                    <td class="py-2.5 px-3 font-bold"><?= e($d['distribution_code']) ?></td>
                    <td class="py-2.5 px-3"><?= e($dDate) ?></td>
                    <td class="py-2.5 px-3"><span class="font-semibold text-emerald-800"><?= e($d['lot_number']) ?></span> <span class="text-slate-500">— <?= e($d['variety_name']) ?></span></td>
                    <td class="py-2.5 px-3"><?= e($d['farmer_name']) ?> <span class="text-slate-400">(<?= e($d['rsbsa_number']) ?>)</span></td>
                    <td class="py-2.5 px-3"><?= e($d['barangay_name']) ?></td>
                    <td class="py-2.5 px-3"><?= $d['cluster_number'] ? 'Cluster ' . e($d['cluster_number']) : '—' ?></td>
                    <td class="py-2.5 px-3 font-semibold"><?= (int)$d['bags_released'] ?></td>
                    <td class="py-2.5 px-3"><?= e($d['cropping_season']) ?> <?= (int)$d['cropping_year'] ?></td>
                    <td class="py-2.5 px-3"><?= badge($d['status']) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- =================== FIELD REPORTS =================== -->
      <section id="tab-feedback" class="tab-panel <?= $activeTab === 'feedback' ? 'active' : '' ?>">
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
          <div class="p-4 border-b border-slate-200 flex flex-wrap items-center justify-between gap-3">
            <div>
              <h2 class="text-sm font-bold text-slate-900">Post-planting field reports</h2>
              <p class="text-xs text-slate-500">A "Poor" germination rating alerts the agriculturist about the lot.</p>
            </div>
            <button type="button" onclick="newFeedback()" class="inline-flex items-center gap-1.5 px-3.5 py-2 bg-emerald-800 hover:bg-emerald-900 text-white text-xs font-semibold rounded-lg"><i data-lucide="plus" class="w-4 h-4"></i> Add field report</button>
          </div>
          <?php dt_toolbar('fbTable', 'Search farmer, code, lot, pest, notes...', [
              ['key' => 'rating', 'label' => 'All ratings', 'options' => RATINGS],
              ['key' => 'brgy', 'label' => 'All barangays', 'options' => $brgyNames],
          ], true, 'field_reports'); ?>
          <div class="overflow-x-auto">
            <table id="fbTable" class="dt w-full text-left text-xs" data-page-size="10">
              <thead class="bg-slate-50 text-slate-600 border-b border-slate-200">
                <tr>
                  <th data-sort class="py-2.5 px-3">Farmer / Barangay</th>
                  <th data-sort class="py-2.5 px-3">Release</th>
                  <th data-sort class="py-2.5 px-3">Rating</th>
                  <th data-sort class="py-2.5 px-3">Yield</th>
                  <th data-sort class="py-2.5 px-3">Pest & notes</th>
                  <th data-sort class="py-2.5 px-3">Encoded</th>
                  <th class="py-2.5 px-3 no-export text-right">Actions</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <?php foreach ($feedbacks_list as $fb): $fDate = substr((string)$fb['submitted_at'], 0, 10);
                  $fj = ['id'=>$fb['id'],'distribution_id'=>$fb['distribution_id'],'label'=>$fb['distribution_code'] . ' — ' . $fb['farmer_name'],'field_germination_rating'=>$fb['field_germination_rating'],'pest_disease_observed'=>$fb['pest_disease_observed'],'harvest_yield_cavans'=>$fb['harvest_yield_cavans'],'feedback_notes'=>$fb['feedback_notes']]; ?>
                  <tr class="hover:bg-slate-50" data-rating="<?= e($fb['field_germination_rating']) ?>" data-brgy="<?= e($fb['barangay_name']) ?>" data-date="<?= e($fDate) ?>">
                    <td class="py-2.5 px-3 font-semibold"><?= e($fb['farmer_name']) ?><br><span class="text-slate-400 font-normal"><?= e($fb['barangay_name']) ?></span></td>
                    <td class="py-2.5 px-3"><?= e($fb['distribution_code']) ?><br><span class="text-slate-400"><?= e($fb['lot_number']) ?> • <?= e($fb['variety_name']) ?></span></td>
                    <td class="py-2.5 px-3"><?= badge($fb['field_germination_rating']) ?></td>
                    <td class="py-2.5 px-3"><?= $fb['harvest_yield_cavans'] !== null && $fb['harvest_yield_cavans'] !== '' ? e($fb['harvest_yield_cavans']) . ' cav' : '—' ?></td>
                    <td class="py-2.5 px-3 max-w-xs"><?= e($fb['pest_disease_observed'] ?: 'None observed') ?><br><span class="text-slate-400"><?= e($fb['feedback_notes']) ?></span></td>
                    <td class="py-2.5 px-3"><?= e($fDate) ?></td>
                    <td class="py-2.5 px-3 text-right whitespace-nowrap">
                      <button type="button" title="Edit" onclick='editFeedback(<?= jattr($fj) ?>)' class="p-1.5 rounded hover:bg-slate-100 text-slate-600"><i data-lucide="pencil" class="w-3.5 h-3.5"></i></button>
                      <button type="button" title="Delete" onclick="confirmDelete('delete_feedback','feedback_id',<?= (int)$fb['id'] ?>,'this field report','feedback')" class="p-1.5 rounded hover:bg-red-50 text-red-600"><i data-lucide="trash-2" class="w-3.5 h-3.5"></i></button>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- =================== REFERENCE =================== -->
      <section id="tab-reference" class="tab-panel <?= $activeTab === 'reference' ? 'active' : '' ?> space-y-6">
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
          <div class="p-4 border-b border-slate-200"><h2 class="text-sm font-bold text-slate-900">Seed varieties and ecosystem suitability</h2></div>
          <?php dt_toolbar('varTable', 'Search variety...', [['key' => 'type', 'label' => 'All types', 'options' => $seedTypes]], false, 'varieties'); ?>
          <div class="overflow-x-auto">
            <table id="varTable" class="dt w-full text-left text-xs" data-page-size="10">
              <thead class="bg-slate-50 text-slate-600 border-b border-slate-200">
                <tr><th data-sort class="py-2.5 px-4">Variety</th><th data-sort class="py-2.5 px-4">Type</th><th class="py-2.5 px-4">Irrigated</th><th class="py-2.5 px-4">Rainfed-Lowland</th><th class="py-2.5 px-4">Rainfed-Upland</th></tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <?php foreach ($varieties_list as $v): ?>
                  <tr data-type="<?= e($v['seed_type']) ?>">
                    <td class="py-2.5 px-4 font-bold"><?= e($v['variety_name']) ?></td>
                    <td class="py-2.5 px-4"><?= e($v['seed_type']) ?></td>
                    <td class="py-2.5 px-4"><?= $v['suitable_irrigated'] ? 'Yes' : 'No' ?></td>
                    <td class="py-2.5 px-4"><?= $v['suitable_rainfed_lowland'] ? 'Yes' : 'No' ?></td>
                    <td class="py-2.5 px-4"><?= $v['suitable_rainfed_upland'] ? 'Yes' : 'No' ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
          <div class="p-4 border-b border-slate-200"><h2 class="text-sm font-bold text-slate-900">Barangays (<?= count($barangays_list) ?>)</h2></div>
          <?php dt_toolbar('brgyTable', 'Search barangay...', [['key' => 'eco', 'label' => 'All ecosystems', 'options' => $ecoDom]], false, 'barangays'); ?>
          <div class="overflow-x-auto">
            <table id="brgyTable" class="dt w-full text-left text-xs" data-page-size="15">
              <thead class="bg-slate-50 text-slate-600 border-b border-slate-200">
                <tr><th data-sort class="py-2.5 px-3">#</th><th data-sort class="py-2.5 px-3">Barangay</th><th data-sort class="py-2.5 px-3">Dominant ecosystem</th><th data-sort class="py-2.5 px-3">Irrigated (ha)</th><th data-sort class="py-2.5 px-3">Rainfed-Low (ha)</th><th data-sort class="py-2.5 px-3">Rainfed-Up (ha)</th></tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <?php foreach ($barangays_list as $b): ?>
                  <tr data-eco="<?= e($b['dominant_ecosystem']) ?>">
                    <td class="py-2.5 px-3"><?= e($b['brgy_number']) ?></td>
                    <td class="py-2.5 px-3 font-semibold"><?= e($b['name']) ?></td>
                    <td class="py-2.5 px-3"><?= e($b['dominant_ecosystem']) ?></td>
                    <td class="py-2.5 px-3"><?= e($b['irrigated_ha']) ?></td>
                    <td class="py-2.5 px-3"><?= e($b['rainfed_lowland_ha']) ?></td>
                    <td class="py-2.5 px-3"><?= e($b['rainfed_upland_ha']) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
          <div class="p-4 border-b border-slate-200"><h2 class="text-sm font-bold text-slate-900">Clusters and associations</h2></div>
          <?php dt_toolbar('assocTable', 'Search association or cluster...', [['key' => 'cluster', 'label' => 'All clusters', 'options' => array_map(fn($c) => 'Cluster ' . $c['cluster_number'], $clusters_list)]], false, 'associations'); ?>
          <div class="overflow-x-auto">
            <table id="assocTable" class="dt w-full text-left text-xs" data-page-size="10">
              <thead class="bg-slate-50 text-slate-600 border-b border-slate-200">
                <tr><th data-sort class="py-2.5 px-4">Cluster</th><th data-sort class="py-2.5 px-4">Association</th><th data-sort class="py-2.5 px-4">Registered members</th></tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <?php foreach ($associations_list as $a): ?>
                  <tr data-cluster="Cluster <?= e($a['cluster_number']) ?>">
                    <td class="py-2.5 px-4">Cluster <?= e($a['cluster_number']) ?> <span class="text-slate-400">— <?= e($a['cluster_name']) ?></span></td>
                    <td class="py-2.5 px-4 font-semibold"><?= e($a['name']) ?></td>
                    <td class="py-2.5 px-4"><?= (int)$a['members'] ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- =================== DAILY SUMMARY =================== -->
      <section id="tab-daily" class="tab-panel <?= $activeTab === 'daily' ? 'active' : '' ?>">
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
          <div class="print-only p-6 border-b border-slate-300">
            <div class="flex items-center gap-4">
              <img src="<?= e(LGU_LOGO_PATH) ?>" alt="" class="w-16 h-16 object-contain" onerror="this.style.display='none'">
              <img src="<?= e(LOGO_PATH) ?>" alt="" class="w-16 h-16 object-contain" onerror="this.style.display='none'">
              <div>
                <p class="text-base font-bold"><?= e(APP_NAME) ?> — Municipal Agriculture Office, Camarines Norte</p>
                <p class="text-sm">Daily Seed Release Sheet • <?= e(date('F d, Y', strtotime($dailyDate))) ?></p>
              </div>
            </div>
          </div>
          <div class="p-4 border-b border-slate-200 flex flex-wrap items-center justify-between gap-3">
            <div>
              <h2 class="text-sm font-bold text-slate-900">Daily seed release sheet — <?= e(date('F d, Y', strtotime($dailyDate))) ?></h2>
              <p class="text-xs text-slate-500">Active releases only • <?= count($daily_releases) ?> transaction(s)</p>
            </div>
            <form method="GET" class="no-print flex items-center gap-2">
              <input type="hidden" name="tab" value="daily">
              <input type="date" name="date" value="<?= e($dailyDate) ?>" max="<?= e($today) ?>" onchange="this.form.submit()" class="<?= INPUT_SM ?>">
              <button type="button" onclick="dtExport('dailyTable','daily_release_<?= e($dailyDate) ?>')" class="inline-flex items-center gap-1 px-3 py-1.5 border border-emerald-300 bg-emerald-50 text-emerald-800 text-xs font-semibold rounded-lg"><i data-lucide="download" class="w-3.5 h-3.5"></i> CSV</button>
              <button type="button" onclick="window.print()" class="inline-flex items-center gap-1.5 px-3.5 py-1.5 bg-emerald-800 hover:bg-emerald-900 text-white text-xs font-semibold rounded-lg"><i data-lucide="printer" class="w-3.5 h-3.5"></i> Print</button>
            </form>
          </div>
          <div class="overflow-x-auto">
            <table id="dailyTable" class="dt w-full text-left text-xs" data-page-size="1000">
              <thead class="bg-slate-50 text-slate-600 border-b border-slate-200">
                <tr>
                  <th class="py-2.5 px-4">Dist. code</th><th class="py-2.5 px-4">Farmer (RSBSA)</th><th class="py-2.5 px-4">Barangay</th><th class="py-2.5 px-4">Lot & variety</th>
                  <th class="py-2.5 px-4 text-right">Bags</th><th class="py-2.5 px-4 text-right">Weight (kg)</th><th class="py-2.5 px-4 text-right">Value (PHP)</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <?php foreach ($daily_releases as $dr): ?>
                  <tr>
                    <td class="py-2.5 px-4 font-bold"><?= e($dr['distribution_code']) ?></td>
                    <td class="py-2.5 px-4"><?= e($dr['farmer_name']) ?> <span class="text-slate-400">(<?= e($dr['rsbsa_number']) ?>)</span></td>
                    <td class="py-2.5 px-4"><?= e($dr['barangay_name']) ?></td>
                    <td class="py-2.5 px-4"><?= e($dr['lot_number']) ?> — <?= e($dr['variety_name']) ?></td>
                    <td class="py-2.5 px-4 text-right font-bold"><?= (int)$dr['bags_released'] ?></td>
                    <td class="py-2.5 px-4 text-right"><?= number_format((float)$dr['total_weight_kg'], 2) ?></td>
                    <td class="py-2.5 px-4 text-right font-semibold text-emerald-800">₱<?= number_format((float)$dr['total_financial_value_php'], 2) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
              <?php if ($daily_releases): ?>
              <tfoot class="bg-slate-50 border-t-2 border-slate-300 font-bold">
                <tr><td colspan="4" class="py-2.5 px-4 text-right">Total</td><td class="py-2.5 px-4 text-right"><?= (int)$daily_bags ?></td><td class="py-2.5 px-4 text-right"><?= number_format((float)$daily_wt, 2) ?></td><td class="py-2.5 px-4 text-right">₱<?= number_format((float)$daily_val, 2) ?></td></tr>
              </tfoot>
              <?php endif; ?>
            </table>
          </div>
          <div class="print-only grid grid-cols-2 gap-10 p-8 text-sm">
            <div><div class="border-t border-slate-700 pt-1">Prepared by: <?= e($_SESSION['full_name']) ?></div></div>
            <div><div class="border-t border-slate-700 pt-1">Verified by (Agriculturist)</div></div>
          </div>
        </div>
      </section>

    </div>
  </main>
</div>

<!-- ============================================================================
     MODALS
     ============================================================================ -->

<!-- New seed release -->
<div id="distModal" class="modal no-print fixed inset-0 z-50 items-center justify-center bg-slate-950/60 p-4 overflow-y-auto" role="dialog" aria-modal="true">
  <div class="w-full max-w-lg rounded-2xl bg-white shadow-xl border border-slate-200 my-auto">
    <div class="flex items-center justify-between p-5 border-b border-slate-200">
      <h3 class="text-base font-semibold text-slate-900">Encode seed release</h3>
      <button type="button" data-close class="p-1.5 rounded-lg hover:bg-slate-100"><i data-lucide="x" class="w-4 h-4"></i></button>
    </div>
    <form method="POST" class="p-5 space-y-3 text-sm">
      <?= csrf_field('distribution') ?>
      <input type="hidden" name="action" value="encode_distribution">
      <input type="hidden" id="d_farmer_id" name="farmer_id" value="">
      <div>
        <label class="block text-xs font-medium text-slate-600 mb-1">RSBSA farmer</label>
        <input id="d_farmer_text" list="farmerList" autocomplete="off" required oninput="syncFarmer()" placeholder="Type RSBSA number or name, then pick from the list" class="<?= INPUT ?>">
        <datalist id="farmerList">
          <?php foreach ($farmers_list as $f): ?>
            <option value="<?= e($f['rsbsa_number'] . ' — ' . $f['last_name'] . ', ' . $f['first_name'] . ' (' . $f['barangay_name'] . ')') ?>" data-id="<?= (int)$f['id'] ?>" data-eco="<?= e($f['ecosystem_type']) ?>"></option>
          <?php endforeach; ?>
        </datalist>
        <p id="d_farmer_hint" class="text-[11px] text-slate-400 mt-1">Farmer not listed? <button type="button" class="text-emerald-700 hover:underline" onclick="closeAll();newFarmer()">Register a new farmer</button></p>
      </div>
      <div>
        <label class="block text-xs font-medium text-slate-600 mb-1">Viable seed lot</label>
        <select id="d_lot" name="seed_lot_id" required onchange="updateCalc()" class="<?= INPUT ?>">
          <option value="">-- Select viable lot --</option>
          <?php foreach ($seed_lots_list as $sl): if ($sl['viability_status'] === 'Viable' && (int)$sl['available_bags'] > 0): ?>
            <option value="<?= (int)$sl['id'] ?>" data-wt="<?= e($sl['bag_weight_kg']) ?>" data-cost="<?= e($sl['unit_cost_php']) ?>" data-avail="<?= (int)$sl['available_bags'] ?>"
                    data-irr="<?= (int)$sl['suitable_irrigated'] ?>" data-low="<?= (int)$sl['suitable_rainfed_lowland'] ?>" data-up="<?= (int)$sl['suitable_rainfed_upland'] ?>">
              <?= e($sl['lot_number']) ?> — <?= e($sl['variety_name']) ?> (<?= (int)$sl['available_bags'] ?> bags)
            </option>
          <?php endif; endforeach; ?>
        </select>
      </div>
      <div class="grid grid-cols-2 gap-3">
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Bags released</label>
          <input id="d_bags" type="number" name="bags_released" min="1" value="1" required oninput="updateCalc()" class="<?= INPUT ?>"></div>
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Date released</label>
          <input id="d_date" type="date" name="date_distributed" value="<?= e($today) ?>" required class="<?= INPUT ?>"></div>
      </div>
      <div class="grid grid-cols-2 gap-3">
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Cropping season</label>
          <select name="cropping_season" class="<?= INPUT ?>"><?php foreach (SEASONS as $s): ?><option value="<?= e($s) ?>" <?= ((int)date('n') >= 5 && (int)date('n') <= 10) === ($s === 'Wet Season') ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?></select></div>
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Cropping year</label>
          <input type="number" name="cropping_year" value="<?= date('Y') ?>" min="2000" max="2100" required class="<?= INPUT ?>"></div>
      </div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Remarks</label>
        <input type="text" name="remarks" maxlength="255" placeholder="Optional release note" class="<?= INPUT ?>"></div>
      <div id="d_preview" class="p-3 rounded-lg bg-slate-50 border border-slate-200 text-xs text-slate-700 space-y-1"></div>
      <div class="flex justify-end gap-2 pt-1">
        <button type="button" data-close class="px-4 py-2 text-sm font-medium border border-slate-300 rounded-xl hover:bg-slate-50">Cancel</button>
        <button type="submit" class="px-4 py-2 text-sm font-semibold bg-emerald-800 hover:bg-emerald-900 text-white rounded-xl">Save and deduct stock</button>
      </div>
    </form>
  </div>
</div>

<!-- Edit distribution -->
<div id="distEditModal" class="modal no-print fixed inset-0 z-50 items-center justify-center bg-slate-950/60 p-4 overflow-y-auto" role="dialog" aria-modal="true">
  <div class="w-full max-w-md rounded-2xl bg-white shadow-xl border border-slate-200 my-auto">
    <div class="flex items-center justify-between p-5 border-b border-slate-200">
      <h3 class="text-base font-semibold text-slate-900">Edit release <span id="de_code" class="text-emerald-800"></span></h3>
      <button type="button" data-close class="p-1.5 rounded-lg hover:bg-slate-100"><i data-lucide="x" class="w-4 h-4"></i></button>
    </div>
    <form method="POST" class="p-5 space-y-3 text-sm">
      <?= csrf_field('distribution') ?>
      <input type="hidden" name="action" value="update_distribution">
      <input type="hidden" id="de_id" name="distribution_id">
      <p class="text-[11px] text-slate-500">Farmer, lot, and bag quantity are locked so stock stays accurate. To change them, cancel this release and encode a new one.</p>
      <div class="grid grid-cols-2 gap-3">
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Date released</label><input id="de_date" type="date" name="date_distributed" required class="<?= INPUT ?>"></div>
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Cropping year</label><input id="de_year" type="number" name="cropping_year" min="2000" max="2100" required class="<?= INPUT ?>"></div>
      </div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Cropping season</label>
        <select id="de_season" name="cropping_season" class="<?= INPUT ?>"><?php foreach (SEASONS as $s): ?><option><?= e($s) ?></option><?php endforeach; ?></select></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Remarks</label><input id="de_remarks" type="text" name="remarks" maxlength="255" class="<?= INPUT ?>"></div>
      <div class="flex justify-end gap-2 pt-1">
        <button type="button" data-close class="px-4 py-2 text-sm font-medium border border-slate-300 rounded-xl hover:bg-slate-50">Cancel</button>
        <button type="submit" class="px-4 py-2 text-sm font-semibold bg-emerald-800 hover:bg-emerald-900 text-white rounded-xl">Save changes</button>
      </div>
    </form>
  </div>
</div>

<!-- Cancel distribution -->
<div id="cancelModal" class="modal no-print fixed inset-0 z-50 items-center justify-center bg-slate-950/60 p-4" role="dialog" aria-modal="true">
  <div class="w-full max-w-sm rounded-2xl bg-white p-6 shadow-xl border border-slate-200">
    <div class="flex items-start gap-3.5">
      <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-red-100 text-red-700"><i data-lucide="ban" class="w-5 h-5"></i></div>
      <div>
        <h3 class="text-base font-semibold text-slate-900">Cancel release?</h3>
        <p class="mt-1 text-sm text-slate-600"><span id="c_code" class="font-semibold"></span> will be marked cancelled and <span id="c_bags" class="font-semibold"></span> bag(s) returned to the lot.</p>
      </div>
    </div>
    <form method="POST" class="mt-4 space-y-3">
      <?= csrf_field('distribution') ?>
      <input type="hidden" name="action" value="cancel_distribution">
      <input type="hidden" id="c_id" name="distribution_id">
      <input type="text" name="reason" maxlength="120" placeholder="Reason (optional)" class="<?= INPUT ?>">
      <div class="flex justify-end gap-2.5">
        <button type="button" data-close class="px-4 py-2 text-sm font-medium border border-slate-300 rounded-xl hover:bg-slate-50">Keep release</button>
        <button type="submit" class="px-4 py-2 text-sm font-medium bg-red-600 hover:bg-red-700 text-white rounded-xl">Cancel release</button>
      </div>
    </form>
  </div>
</div>

<!-- Farmer -->
<div id="farmerModal" class="modal no-print fixed inset-0 z-50 items-center justify-center bg-slate-950/60 p-4 overflow-y-auto" role="dialog" aria-modal="true">
  <div class="w-full max-w-xl rounded-2xl bg-white shadow-xl border border-slate-200 my-auto">
    <div class="flex items-center justify-between p-5 border-b border-slate-200">
      <h3 id="farmerModalTitle" class="text-base font-semibold text-slate-900">Register RSBSA farmer</h3>
      <button type="button" data-close class="p-1.5 rounded-lg hover:bg-slate-100"><i data-lucide="x" class="w-4 h-4"></i></button>
    </div>
    <form id="farmerForm" method="POST" class="p-5 space-y-3 text-sm">
      <?= csrf_field('farmers') ?>
      <input type="hidden" name="action" value="save_farmer">
      <input type="hidden" id="f_id" name="farmer_id" value="">
      <div><label class="block text-xs font-medium text-slate-600 mb-1">RSBSA reference no.</label>
        <input id="f_rsbsa" type="text" name="rsbsa_number" required placeholder="05-16-06-XXX-XXXXXX" class="<?= INPUT ?>"></div>
      <div class="grid grid-cols-3 gap-3">
        <div><label class="block text-xs font-medium text-slate-600 mb-1">First name</label><input id="f_fname" type="text" name="first_name" required class="<?= INPUT ?>"></div>
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Middle name</label><input id="f_mname" type="text" name="middle_name" class="<?= INPUT ?>"></div>
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Last name</label><input id="f_lname" type="text" name="last_name" required class="<?= INPUT ?>"></div>
      </div>
      <div class="grid grid-cols-2 gap-3">
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Sex</label>
          <select id="f_sex" name="sex" class="<?= INPUT ?>"><option>Male</option><option>Female</option></select></div>
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Contact no.</label>
          <input id="f_contact" type="text" name="contact_number" placeholder="09XX-XXX-XXXX" class="<?= INPUT ?>"></div>
      </div>
      <div class="grid grid-cols-2 gap-3">
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Barangay</label>
          <select id="f_brgy" name="barangay_id" required class="<?= INPUT ?>"><?php foreach ($barangays_list as $b): ?><option value="<?= (int)$b['id'] ?>">#<?= e($b['brgy_number']) ?> — <?= e($b['name']) ?></option><?php endforeach; ?></select></div>
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Association</label>
          <select id="f_assoc" name="association_id" class="<?= INPUT ?>"><option value="">Independent / non-member</option><?php foreach ($associations_list as $a): ?><option value="<?= (int)$a['id'] ?>"><?= e($a['name']) ?> (Cluster <?= e($a['cluster_number']) ?>)</option><?php endforeach; ?></select></div>
      </div>
      <div class="grid grid-cols-2 gap-3">
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Farm area (ha)</label>
          <input id="f_area" type="number" step="0.01" min="0.01" name="farm_area_ha" value="1.00" required class="<?= INPUT ?>"></div>
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Ecosystem type</label>
          <select id="f_eco" name="ecosystem_type" class="<?= INPUT ?>"><?php foreach (ECOSYSTEMS as $x): ?><option><?= e($x) ?></option><?php endforeach; ?></select></div>
      </div>
      <div class="flex justify-end gap-2 pt-1">
        <button type="button" data-close class="px-4 py-2 text-sm font-medium border border-slate-300 rounded-xl hover:bg-slate-50">Cancel</button>
        <button type="submit" class="px-4 py-2 text-sm font-semibold bg-emerald-800 hover:bg-emerald-900 text-white rounded-xl">Save farmer</button>
      </div>
    </form>
  </div>
</div>

<!-- Seed lot -->
<div id="lotModal" class="modal no-print fixed inset-0 z-50 items-center justify-center bg-slate-950/60 p-4 overflow-y-auto" role="dialog" aria-modal="true">
  <div class="w-full max-w-xl rounded-2xl bg-white shadow-xl border border-slate-200 my-auto">
    <div class="flex items-center justify-between p-5 border-b border-slate-200">
      <h3 id="lotModalTitle" class="text-base font-semibold text-slate-900">Add seed lot</h3>
      <button type="button" data-close class="p-1.5 rounded-lg hover:bg-slate-100"><i data-lucide="x" class="w-4 h-4"></i></button>
    </div>
    <form id="lotForm" method="POST" class="p-5 space-y-3 text-sm">
      <?= csrf_field('lots') ?>
      <input type="hidden" name="action" value="save_lot">
      <input type="hidden" id="l_id" name="lot_id" value="">
      <div class="grid grid-cols-2 gap-3">
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Lot number</label><input id="l_no" type="text" name="lot_number" required placeholder="LOT-2026-010" class="<?= INPUT ?>"></div>
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Seed variety</label>
          <select id="l_var" name="variety_id" required class="<?= INPUT ?>"><?php foreach ($varieties_list as $v): ?><option value="<?= (int)$v['id'] ?>"><?= e($v['variety_name']) ?> (<?= e($v['seed_type']) ?>)</option><?php endforeach; ?></select></div>
      </div>
      <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Total bags</label><input id="l_total" type="number" name="total_bags" min="1" required class="<?= INPUT ?>"></div>
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Available</label><input id="l_avail" type="number" name="available_bags" min="0" placeholder="= total" class="<?= INPUT ?>"></div>
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Weight (kg)</label><input id="l_wt" type="number" step="0.01" min="0.01" name="bag_weight_kg" value="20.00" required class="<?= INPUT ?>"></div>
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Cost/bag (₱)</label><input id="l_cost" type="number" step="0.01" min="0" name="unit_cost_php" value="0.00" class="<?= INPUT ?>"></div>
      </div>
      <div class="grid grid-cols-3 gap-3">
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Date received</label><input id="l_recv" type="date" name="date_received" required class="<?= INPUT ?>"></div>
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Last tested</label><input id="l_tested" type="date" name="last_tested_date" class="<?= INPUT ?>"></div>
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Next test due</label><input id="l_due" type="date" name="next_test_due_date" class="<?= INPUT ?>"></div>
      </div>
      <div class="grid grid-cols-3 gap-3">
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Viability (%)</label><input id="l_pct" type="number" step="0.01" min="0" max="100" name="viability_percentage" value="90.00" required class="<?= INPUT ?>"></div>
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Status</label>
          <select id="l_status" name="viability_status" class="<?= INPUT ?>"><?php foreach (LOT_STATUSES as $s): ?><option><?= e($s) ?></option><?php endforeach; ?></select></div>
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Source / origin</label><input id="l_src" type="text" name="source_origin" placeholder="DA RFO 5 / PhilRice" class="<?= INPUT ?>"></div>
      </div>
      <p class="text-[11px] text-slate-400">Lots can only be marked "Viable" at <?= (int)MIN_VIABILITY ?>% viability or higher. Leave "Next test due" blank to set it 6 months after the last test.</p>
      <div class="flex justify-end gap-2 pt-1">
        <button type="button" data-close class="px-4 py-2 text-sm font-medium border border-slate-300 rounded-xl hover:bg-slate-50">Cancel</button>
        <button type="submit" class="px-4 py-2 text-sm font-semibold bg-emerald-800 hover:bg-emerald-900 text-white rounded-xl">Save seed lot</button>
      </div>
    </form>
  </div>
</div>

<!-- Field report -->
<div id="fbModal" class="modal no-print fixed inset-0 z-50 items-center justify-center bg-slate-950/60 p-4 overflow-y-auto" role="dialog" aria-modal="true">
  <div class="w-full max-w-lg rounded-2xl bg-white shadow-xl border border-slate-200 my-auto">
    <div class="flex items-center justify-between p-5 border-b border-slate-200">
      <h3 id="fbModalTitle" class="text-base font-semibold text-slate-900">Add field report</h3>
      <button type="button" data-close class="p-1.5 rounded-lg hover:bg-slate-100"><i data-lucide="x" class="w-4 h-4"></i></button>
    </div>
    <form id="fbForm" method="POST" class="p-5 space-y-3 text-sm">
      <?= csrf_field('feedback') ?>
      <input type="hidden" name="action" value="save_feedback">
      <input type="hidden" id="fb_id" name="feedback_id" value="">
      <div>
        <label class="block text-xs font-medium text-slate-600 mb-1">Release record</label>
        <select id="fb_dist" name="distribution_id" required class="<?= INPUT ?>">
          <?php foreach ($distributions_list as $d): if ($d['status'] !== 'Cancelled'): ?>
            <option value="<?= (int)$d['id'] ?>"><?= e($d['distribution_code']) ?> — <?= e($d['farmer_name']) ?> (<?= e($d['lot_number']) ?>)</option>
          <?php endif; endforeach; ?>
        </select>
        <p id="fb_dist_note" class="hidden text-[11px] text-slate-400 mt-1">The release record cannot be changed after encoding.</p>
      </div>
      <div class="grid grid-cols-2 gap-3">
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Germination rating</label>
          <select id="fb_rating" name="field_germination_rating" required class="<?= INPUT ?>"><?php foreach (RATINGS as $r): ?><option <?= $r === 'Good' ? 'selected' : '' ?>><?= e($r) ?></option><?php endforeach; ?></select></div>
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Yield (cavans)</label>
          <input id="fb_yield" type="number" step="0.01" min="0" name="harvest_yield_cavans" placeholder="Optional" class="<?= INPUT ?>"></div>
      </div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Pest / disease observed</label>
        <input id="fb_pest" type="text" name="pest_disease_observed" placeholder="None / Rat / Blast / Tungro..." class="<?= INPUT ?>"></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Notes</label>
        <textarea id="fb_notes" name="feedback_notes" rows="3" class="<?= INPUT ?>"></textarea></div>
      <div class="flex justify-end gap-2 pt-1">
        <button type="button" data-close class="px-4 py-2 text-sm font-medium border border-slate-300 rounded-xl hover:bg-slate-50">Cancel</button>
        <button type="submit" class="px-4 py-2 text-sm font-semibold bg-emerald-800 hover:bg-emerald-900 text-white rounded-xl">Save field report</button>
      </div>
    </form>
  </div>
</div>

<!-- Generic delete confirmation -->
<div id="deleteModal" class="modal no-print fixed inset-0 z-50 items-center justify-center bg-slate-950/60 p-4" role="dialog" aria-modal="true">
  <div class="w-full max-w-sm rounded-2xl bg-white p-6 shadow-xl border border-slate-200">
    <div class="flex items-start gap-3.5">
      <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-red-100 text-red-700"><i data-lucide="trash-2" class="w-5 h-5"></i></div>
      <div>
        <h3 class="text-base font-semibold text-slate-900">Delete record?</h3>
        <p class="mt-1 text-sm text-slate-600">You are about to permanently delete <span id="del_label" class="font-semibold"></span>. This cannot be undone.</p>
      </div>
    </div>
    <form id="deleteForm" method="POST" class="mt-6 flex justify-end gap-2.5">
      <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
      <input type="hidden" name="tab" id="del_tab" value="overview">
      <input type="hidden" name="action" id="del_action" value="">
      <input type="hidden" id="del_id" name="" value="">
      <button type="button" data-close class="px-4 py-2 text-sm font-medium border border-slate-300 rounded-xl hover:bg-slate-50">Keep it</button>
      <button type="submit" class="px-4 py-2 text-sm font-medium bg-red-600 hover:bg-red-700 text-white rounded-xl">Delete</button>
    </form>
  </div>
</div>

<!-- Logout confirmation -->
<div id="logoutConfirmModal" class="modal no-print fixed inset-0 z-50 items-center justify-center bg-slate-950/60 p-4" role="dialog" aria-modal="true" aria-labelledby="logoutModalTitle">
  <div class="w-full max-w-sm rounded-2xl bg-white p-6 shadow-xl border border-slate-200">
    <div class="flex items-start gap-3.5">
      <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-amber-100 text-amber-700"><i data-lucide="log-out" class="w-5 h-5"></i></div>
      <div>
        <h3 id="logoutModalTitle" class="text-base font-semibold text-slate-900">Sign out?</h3>
        <p class="mt-1 text-sm text-slate-600">Any unsaved form changes will be lost.</p>
      </div>
    </div>
    <div class="mt-6 flex items-center justify-end gap-2.5">
      <button type="button" data-close class="px-4 py-2 text-sm font-medium border border-slate-300 rounded-xl hover:bg-slate-50">Stay signed in</button>
      <a id="confirmLogoutBtn" href="login.php?action=logout" class="px-4 py-2 text-sm font-medium bg-red-600 hover:bg-red-700 text-white rounded-xl">Sign out</a>
    </div>
  </div>
</div>

<script>
lucide.createIcons();

/* ---------------- Tabs / sidebar ---------------- */
const PAGE_TITLES = <?= json_encode($pageTitles, JSON_UNESCAPED_UNICODE) ?>;

function switchTab(key) {
  document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
  document.querySelectorAll('.nav-btn').forEach(b => b.classList.toggle('active', b.dataset.tabBtn === key));
  const panel = document.getElementById('tab-' + key);
  if (panel) panel.classList.add('active');
  document.getElementById('pageTitle').textContent = PAGE_TITLES[key] || 'Encoder Console';
  const url = new URL(location.href);
  url.searchParams.set('tab', key);
  if (key !== 'daily') url.searchParams.delete('date');
  history.replaceState(null, '', url);
  document.getElementById('sidebar').classList.add('-translate-x-full');
  document.getElementById('sidebarBackdrop').classList.add('hidden');
  window.scrollTo({ top: 0 });
}
function toggleSidebar() {
  document.getElementById('sidebar').classList.toggle('-translate-x-full');
  document.getElementById('sidebarBackdrop').classList.toggle('hidden');
}

/* ---------------- Modals ---------------- */
function openModal(id) { closeAll(); document.getElementById(id).classList.add('open'); }
function closeAll() { document.querySelectorAll('.modal.open').forEach(m => m.classList.remove('open')); }
document.addEventListener('click', e => {
  const trigger = e.target.closest('.js-logout-trigger');
  if (trigger) { e.preventDefault(); openModal('logoutConfirmModal'); return; }
  if (e.target.closest('[data-close]') || (e.target.classList && e.target.classList.contains('modal'))) closeAll();
});
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeAll(); });

const setVal = (id, v) => { document.getElementById(id).value = (v === null || v === undefined) ? '' : v; };
const d10 = v => String(v || '').slice(0, 10);

/* ---------------- Distribution ---------------- */
let farmerEco = '';
function newDistribution() {
  setVal('d_farmer_id', ''); setVal('d_farmer_text', ''); setVal('d_lot', ''); setVal('d_bags', 1);
  farmerEco = ''; syncFarmer(); updateCalc(); openModal('distModal');
}
function syncFarmer() {
  const inp = document.getElementById('d_farmer_text');
  const opt = Array.from(document.querySelectorAll('#farmerList option')).find(o => o.value === inp.value);
  document.getElementById('d_farmer_id').value = opt ? opt.dataset.id : '';
  farmerEco = opt ? opt.dataset.eco : '';
  inp.setCustomValidity(opt ? '' : 'Pick a registered farmer from the suggestion list.');
  updateCalc();
}
function updateCalc() {
  const sel = document.getElementById('d_lot'), opt = sel.options[sel.selectedIndex];
  const bagsEl = document.getElementById('d_bags');
  const prev = document.getElementById('d_preview');
  if (!opt || !opt.value) { prev.innerHTML = '<span class="text-slate-400">Select a lot to see weight, value, and remaining stock.</span>'; return; }
  const wt = parseFloat(opt.dataset.wt || 20), cost = parseFloat(opt.dataset.cost || 0), avail = parseInt(opt.dataset.avail || 0, 10);
  bagsEl.max = avail;
  const bags = Math.max(0, parseInt(bagsEl.value || 0, 10));
  const peso = n => '₱' + n.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  let html = `<div class="flex justify-between"><span>Weight: <b>${(bags * wt).toFixed(2)} kg</b></span><span>Value: <b>${peso(bags * cost)}</b></span></div>`;
  const left = avail - bags;
  html += left < 0 ? `<div class="text-red-700 font-medium">Exceeds available stock (${avail} bags).</div>`
                   : `<div class="text-slate-500">Stock after release: <b>${left}</b> of ${avail} bags</div>`;
  const key = { 'Irrigated': 'irr', 'Rainfed-Lowland': 'low', 'Rainfed-Upland': 'up' }[farmerEco];
  if (key && opt.dataset[key] === '0') html += `<div class="text-amber-700 font-medium">Note: this variety is not listed as suited for the farmer's ${farmerEco} ecosystem.</div>`;
  prev.innerHTML = html;
}
function editDist(d) {
  setVal('de_id', d.id); document.getElementById('de_code').textContent = d.code;
  setVal('de_date', d.date_distributed); setVal('de_year', d.cropping_year);
  setVal('de_season', d.cropping_season); setVal('de_remarks', d.remarks);
  openModal('distEditModal');
}
function cancelDist(id, code, bags) {
  setVal('c_id', id); document.getElementById('c_code').textContent = code; document.getElementById('c_bags').textContent = bags;
  openModal('cancelModal');
}

/* ---------------- Farmers ---------------- */
function newFarmer() {
  document.getElementById('farmerForm').reset();
  setVal('f_id', ''); document.getElementById('farmerModalTitle').textContent = 'Register RSBSA farmer';
  openModal('farmerModal');
}
function editFarmer(f) {
  document.getElementById('farmerModalTitle').textContent = 'Edit RSBSA farmer';
  setVal('f_id', f.id); setVal('f_rsbsa', f.rsbsa_number); setVal('f_fname', f.first_name); setVal('f_mname', f.middle_name);
  setVal('f_lname', f.last_name); setVal('f_sex', f.sex || 'Male'); setVal('f_contact', f.contact_number);
  setVal('f_brgy', f.barangay_id); setVal('f_assoc', f.association_id || ''); setVal('f_area', f.farm_area_ha); setVal('f_eco', f.ecosystem_type);
  openModal('farmerModal');
}

/* ---------------- Seed lots ---------------- */
function newLot() {
  document.getElementById('lotForm').reset();
  setVal('l_id', ''); setVal('l_recv', new Date().toISOString().slice(0, 10));
  document.getElementById('lotModalTitle').textContent = 'Add seed lot';
  openModal('lotModal');
}
function editLot(l) {
  document.getElementById('lotModalTitle').textContent = 'Edit seed lot ' + l.lot_number;
  setVal('l_id', l.id); setVal('l_no', l.lot_number); setVal('l_var', l.variety_id); setVal('l_total', l.total); setVal('l_avail', l.available_bags);
  setVal('l_wt', l.bag_weight_kg); setVal('l_cost', l.unit_cost_php); setVal('l_recv', d10(l.date_received));
  setVal('l_tested', d10(l.last_tested_date)); setVal('l_due', d10(l.next_test_due_date));
  setVal('l_pct', l.viability_percentage); setVal('l_status', l.viability_status); setVal('l_src', l.source_origin);
  openModal('lotModal');
}
function traceLot(lotNo) {
  switchTab('trace');
  dtReset('traceTable');
  const f = document.querySelector('[data-dt-filter="traceTable"][data-key="lot"]');
  if (f) { f.value = lotNo; dtRender('traceTable'); }
}

/* ---------------- Field reports ---------------- */
function newFeedback() {
  document.getElementById('fbForm').reset();
  setVal('fb_id', ''); document.getElementById('fb_dist').disabled = false;
  document.getElementById('fb_dist_note').classList.add('hidden');
  document.getElementById('fbModalTitle').textContent = 'Add field report';
  openModal('fbModal');
}
function editFeedback(f) {
  const sel = document.getElementById('fb_dist');
  // make sure the record is selectable even if its release was cancelled afterwards
  if (!Array.from(sel.options).some(o => o.value == f.distribution_id)) {
    const o = document.createElement('option'); o.value = f.distribution_id; o.textContent = f.label; sel.appendChild(o);
  }
  document.getElementById('fbModalTitle').textContent = 'Edit field report';
  setVal('fb_id', f.id); sel.value = f.distribution_id; sel.disabled = true;
  document.getElementById('fb_dist_note').classList.remove('hidden');
  setVal('fb_rating', f.field_germination_rating); setVal('fb_yield', f.harvest_yield_cavans);
  setVal('fb_pest', f.pest_disease_observed); setVal('fb_notes', f.feedback_notes);
  openModal('fbModal');
}

/* ---------------- Delete confirmation ---------------- */
function confirmDelete(action, idField, id, label, tab) {
  document.getElementById('del_action').value = action;
  const idEl = document.getElementById('del_id'); idEl.name = idField; idEl.value = id;
  document.getElementById('del_tab').value = tab;
  document.getElementById('del_label').textContent = label;
  openModal('deleteModal');
}

/* ---------------- Data table engine (search, filter, sort, paginate, CSV) ---------------- */
const DT = {};
function dtInit() {
  document.querySelectorAll('table.dt').forEach(table => {
    const id = table.id, wrap = table.parentElement;
    const empty = document.createElement('div');
    empty.className = 'hidden py-10 text-center text-sm text-slate-400';
    empty.textContent = 'No records match your search or filters.';
    wrap.after(empty);
    const foot = document.createElement('div');
    foot.className = 'no-print flex items-center justify-between gap-3 px-4 py-2.5 border-t border-slate-200 text-xs text-slate-500';
    empty.after(foot);
    DT[id] = { table, rows: Array.from(table.tBodies[0].rows), page: 1, size: parseInt(table.dataset.pageSize || '10', 10), sort: null, dir: 1, empty, foot, filtered: [] };
    table.querySelectorAll('th[data-sort]').forEach(th => {
      th.classList.add('cursor-pointer', 'select-none');
      th.addEventListener('click', () => {
        const s = DT[id]; const i = th.cellIndex;
        s.dir = s.sort === i ? -s.dir : 1; s.sort = i; s.page = 1; dtRender(id);
      });
    });
    dtRender(id);
  });
  document.querySelectorAll('[data-dt-search]').forEach(el => el.addEventListener('input', () => { DT[el.dataset.dtSearch].page = 1; dtRender(el.dataset.dtSearch); }));
  document.querySelectorAll('[data-dt-filter],[data-dt-from],[data-dt-to]').forEach(el => el.addEventListener('change', () => {
    const id = el.dataset.dtFilter || el.dataset.dtFrom || el.dataset.dtTo; DT[id].page = 1; dtRender(id);
  }));
}
function dtMatch(id, tr) {
  const q = (document.querySelector(`[data-dt-search="${id}"]`)?.value || '').trim().toLowerCase();
  if (q && !tr.textContent.toLowerCase().includes(q)) return false;
  for (const f of document.querySelectorAll(`[data-dt-filter="${id}"]`)) {
    if (f.value && (tr.dataset[f.dataset.key] || '') !== f.value) return false;
  }
  const from = document.querySelector(`[data-dt-from="${id}"]`)?.value, to = document.querySelector(`[data-dt-to="${id}"]`)?.value;
  const d = tr.dataset.date || '';
  if (from && d < from) return false;
  if (to && d > to) return false;
  return true;
}
function dtRender(id) {
  const s = DT[id]; if (!s) return;
  const rows = s.rows.filter(tr => dtMatch(id, tr));
  if (s.sort !== null) {
    rows.sort((a, b) => s.dir * a.cells[s.sort].textContent.trim().localeCompare(b.cells[s.sort].textContent.trim(), undefined, { numeric: true }));
    const tbody = s.table.tBodies[0]; rows.forEach(r => tbody.appendChild(r));
  }
  const total = rows.length, pages = Math.max(1, Math.ceil(total / s.size));
  s.page = Math.min(s.page, pages);
  const start = (s.page - 1) * s.size, visible = new Set(rows.slice(start, start + s.size));
  s.rows.forEach(r => { r.style.display = visible.has(r) ? '' : 'none'; });
  s.filtered = rows;
  s.empty.classList.toggle('hidden', total > 0 || s.rows.length === 0);
  const from = total ? start + 1 : 0, to = Math.min(start + s.size, total);
  const btn = 'px-2.5 py-1 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 disabled:opacity-40 disabled:cursor-not-allowed';
  s.foot.style.display = s.size >= 1000 ? 'none' : '';
  s.foot.innerHTML = `<span>Showing ${from}–${to} of ${total}</span>
    <span class="flex items-center gap-2"><button type="button" class="${btn}" ${s.page <= 1 ? 'disabled' : ''} onclick="dtPage('${id}',-1)">Previous</button>
    <span>Page ${s.page} of ${pages}</span>
    <button type="button" class="${btn}" ${s.page >= pages ? 'disabled' : ''} onclick="dtPage('${id}',1)">Next</button></span>`;
  const sum = document.querySelector(`[data-dt-summary="${id}"]`);
  if (sum) {
    let txt = `${total} record${total === 1 ? '' : 's'}`;
    if (rows.some(r => r.dataset.bags !== undefined)) {
      txt += ` • ${rows.reduce((a, r) => a + (parseFloat(r.dataset.bags) || 0), 0).toLocaleString()} bags`;
      if (rows.some(r => r.dataset.farmer !== undefined)) txt += ` • ${new Set(rows.map(r => r.dataset.farmer).filter(Boolean)).size} farmer(s)`;
    }
    sum.textContent = txt;
  }
}
function dtPage(id, delta) { DT[id].page += delta; dtRender(id); }
function dtReset(id) {
  document.querySelectorAll(`[data-dt-search="${id}"],[data-dt-filter="${id}"],[data-dt-from="${id}"],[data-dt-to="${id}"]`).forEach(el => { el.value = ''; });
  if (DT[id]) { DT[id].page = 1; dtRender(id); }
}
function dtExport(id, name) {
  const s = DT[id]; if (!s) return;
  const heads = Array.from(s.table.tHead.rows[0].cells), keep = heads.map((h, i) => h.classList.contains('no-export') ? -1 : i).filter(i => i >= 0);
  const esc = v => '"' + String(v).replace(/\s+/g, ' ').trim().replace(/"/g, '""') + '"';
  const lines = [keep.map(i => esc(heads[i].textContent)).join(',')];
  s.filtered.forEach(r => lines.push(keep.map(i => esc(r.cells[i].textContent)).join(',')));
  const blob = new Blob(['\ufeff' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
  const a = document.createElement('a'); a.href = URL.createObjectURL(blob);
  a.download = (name || 'export') + '_' + new Date().toISOString().slice(0, 10) + '.csv';
  document.body.appendChild(a); a.click(); a.remove(); URL.revokeObjectURL(a.href);
}

dtInit();
updateCalc();
setTimeout(() => { const fb = document.getElementById('flashBox'); if (fb && fb.classList.contains('bg-emerald-50')) fb.remove(); }, 8000);
</script>
</body>
</html>