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
$OMAG_LOGO = 'omag_logo.jpg';         // drop your OMAg logo here
$LGU_LOGO  = 'lgu_labo.jpg';         // drop the Municipality of Labo seal here

function logo_slot(string $src, string $alt, string $cls = 'w-9 h-9', string $fallback = 'LOGO'): string {
    $s = htmlspecialchars($src, ENT_QUOTES); $a = htmlspecialchars($alt, ENT_QUOTES); $f = htmlspecialchars($fallback);
    return '<span class="relative inline-flex ' . $cls . ' shrink-0 items-center justify-center rounded-lg border border-dashed border-slate-400/70 bg-white/80 text-[8px] font-bold leading-tight text-slate-500 text-center overflow-hidden">'
         . $f . '<img src="' . $s . '" alt="' . $a . '" class="absolute inset-0 h-full w-full bg-white object-contain" onerror="this.remove()"></span>';
}

if (empty($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    if ($ALLOW_DEMO_SESSION) {
        $_SESSION['logged_in'] = true;
        $_SESSION['user_id']   = 1;
        $_SESSION['full_name'] = 'Fermin V. Loredo';
        $_SESSION['position']  = 'Acting Municipal Agriculturist';
        $_SESSION['role']      = 'admin';
    } else {
        header("Location: login.php");
        exit;
    }
}

if (($_SESSION['role'] ?? '') !== 'admin') {
    header("Location: login.php?error=unauthorized");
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

// Database connection to seeds_labo
$host    = 'localhost';
$dbname  = 'seeds_labo';
$dbuser  = 'root';
$dbpass  = '';
$charset = 'utf8mb4';

try {
    $pdo = new PDO("mysql:host={$host};dbname={$dbname};charset={$charset}", $dbuser, $dbpass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
} catch (PDOException $e) {
    error_log("Database connection failed: " . $e->getMessage());
    die("Unable to connect to the database. Please contact the system administrator.");
}

// ---------------------------------------------------------------------------
// ONE-TIME FLASH DATA (Post/Redirect/Get): read once, then clear immediately
// ---------------------------------------------------------------------------
$allowedTabs = ['overview','inventory','distribution','traceability','feedback',
                'farmers','reports','notifications','masterdata','users'];
$allowedEcosystems = ['Irrigated', 'Rainfed-Lowland', 'Rainfed-Upland'];

$flash_success        = $_SESSION['flash_success'] ?? '';
$flash_error          = $_SESSION['flash_error'] ?? '';
$last_release_receipt = $_SESSION['last_release_receipt'] ?? null;
$active_tab           = $_SESSION['flash_tab'] ?? 'overview';
unset(
    $_SESSION['flash_success'],
    $_SESSION['flash_error'],
    $_SESSION['last_release_receipt'],
    $_SESSION['flash_tab']
);
if (isset($_GET['tab']) && in_array($_GET['tab'], $allowedTabs, true)) {
    $active_tab = $_GET['tab'];
}
if (!in_array($active_tab, $allowedTabs, true)) {
    $active_tab = 'overview';
}

// ============================================================================
// HANDLE POST ACTIONS (CRUD & WORKFLOWS ACROSS ALL ADMIN MODULES)
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    verify_csrf();
    $action = $_POST['action'];

    // Fresh state for this request (the redirect below carries it to the next page load)
    $flash_success        = '';
    $flash_error          = '';
    $last_release_receipt = null;

    // Default tab to return to, per action (the individual handlers can still override it)
    $tabMap = [
        'add_user' => 'users', 'toggle_user_status' => 'users', 'reset_user_password' => 'users',
        'update_barangay' => 'masterdata', 'add_variety' => 'masterdata', 'update_association' => 'masterdata',
        'add_farmer' => 'farmers', 'update_farmer' => 'farmers', 'delete_farmer' => 'farmers',
        'toggle_farmer_status' => 'farmers',
        'add_seed_lot' => 'inventory', 'log_viability_test' => 'inventory', 'override_lot_status' => 'inventory',
        'create_distribution' => 'distribution', 'add_feedback' => 'feedback',
        'mark_notification_read' => 'notifications', 'run_viability_scan' => 'notifications',
        'bulk_resolve_notifications' => 'notifications',
        'cancel_distribution' => 'traceability', 'delete_feedback' => 'feedback',
        'update_variety' => 'masterdata', 'delete_variety' => 'masterdata', 'update_user' => 'users',
    ];
    $active_tab = $_POST['active_tab'] ?? ($tabMap[$action] ?? 'overview');
    if (!in_array($active_tab, $allowedTabs, true)) {
        $active_tab = 'overview';
    }

    try {
        // 1. USER & ACCESS MANAGEMENT
        if ($action === 'add_user') {
            $uRole = (string)($_POST['role'] ?? '');
            $uName = trim((string)($_POST['username'] ?? ''));
            if (!in_array($uRole, ['admin', 'agriculturist', 'encoder'], true)) throw new Exception("Invalid system role.");
            if ($uName === '' || trim((string)($_POST['full_name'] ?? '')) === '') throw new Exception("Full name and username are required.");
            if (strlen((string)($_POST['password'] ?? '')) < 8) throw new Exception("Password must be at least 8 characters.");
            $dupU = $pdo->prepare("SELECT 1 FROM users WHERE username = ? LIMIT 1");
            $dupU->execute([$uName]);
            if ($dupU->fetch()) throw new Exception("Username '{$uName}' is already taken.");
            $hash = password_hash($_POST['password'], PASSWORD_BCRYPT);
            $stmt = $pdo->prepare("INSERT INTO users (full_name, position, role, username, password_hash, contact_number, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)");
            $stmt->execute([
                trim($_POST['full_name']),
                trim($_POST['position']),
                $_POST['role'],
                trim($_POST['username']),
                $hash,
                trim($_POST['contact_number'])
            ]);
            $flash_success = "Staff account created.";
        } elseif ($action === 'toggle_user_status') {
            $stmt = $pdo->prepare("UPDATE users SET is_active = IF(is_active = 1, 0, 1) WHERE id = ? AND id != ?");
            $stmt->execute([(int)$_POST['user_id'], (int)$_SESSION['user_id']]);
            $flash_success = "Account status updated.";
        } elseif ($action === 'reset_user_password') {
            if (strlen((string)($_POST['new_password'] ?? '')) < 8) throw new Exception("New password must be at least 8 characters.");
            $hash = password_hash($_POST['new_password'], PASSWORD_BCRYPT);
            $stmt = $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
            $stmt->execute([$hash, (int)$_POST['user_id']]);
            $flash_success = "Password reset successfully.";
        }

        // 2. MASTER DATA & REFERENCE CONFIGURATION
        elseif ($action === 'update_barangay') {
            $irr = (float)$_POST['irrigated_ha'];
            $low = (float)$_POST['rainfed_lowland_ha'];
            $upl = (float)$_POST['rainfed_upland_ha'];
            if ($irr < 0 || $low < 0 || $upl < 0) throw new Exception("Hectares cannot be negative.");
            $tot = $irr + $low + $upl;
            $dom = 'None';
            if ($tot > 0) {
                if ($irr >= $low && $irr >= $upl) $dom = 'Irrigated';
                elseif ($low >= $irr && $low >= $upl) $dom = 'Rainfed-Lowland';
                else $dom = 'Rainfed-Upland';
            }
            $stmt = $pdo->prepare("UPDATE barangays SET irrigated_ha=?, rainfed_lowland_ha=?, rainfed_upland_ha=?, total_ha=?, dominant_ecosystem=? WHERE id=?");
            $stmt->execute([$irr, $low, $upl, $tot, $dom, (int)$_POST['barangay_id']]);
            $flash_success = "Barangay ecosystem data updated.";
        } elseif ($action === 'add_variety') {
            $vName = trim((string)($_POST['variety_name'] ?? ''));
            if ($vName === '') throw new Exception("Variety name is required.");
            if (!in_array($_POST['seed_type'] ?? '', ['Inbred', 'Hybrid'], true)) throw new Exception("Invalid seed type.");
            if ((float)$_POST['bag_weight_kg'] <= 0 || (float)$_POST['unit_cost_php'] < 0) throw new Exception("Bag weight must be above 0 and cost cannot be negative.");
            $dupV = $pdo->prepare("SELECT 1 FROM seed_varieties WHERE variety_name = ? LIMIT 1");
            $dupV->execute([$vName]);
            if ($dupV->fetch()) throw new Exception("Variety '{$vName}' already exists.");
            $stmt = $pdo->prepare("INSERT INTO seed_varieties (variety_name, seed_type, bag_weight_kg, unit_cost_php, suitable_irrigated, suitable_rainfed_lowland, suitable_rainfed_upland, maturity_days, characteristics) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                trim($_POST['variety_name']),
                $_POST['seed_type'],
                (float)$_POST['bag_weight_kg'],
                (float)$_POST['unit_cost_php'],
                isset($_POST['suitable_irrigated']) ? 1 : 0,
                isset($_POST['suitable_rainfed_lowland']) ? 1 : 0,
                isset($_POST['suitable_rainfed_upland']) ? 1 : 0,
                trim($_POST['maturity_days']),
                trim($_POST['characteristics'])
            ]);
            $flash_success = "Seed variety added.";
        } elseif ($action === 'update_association') {
            $stmt = $pdo->prepare("UPDATE associations SET president_name=?, registered_farmers_count=?, total_area_ha=? WHERE id=?");
            $stmt->execute([
                trim($_POST['president_name']),
                (int)$_POST['registered_farmers_count'],
                (float)$_POST['total_area_ha'],
                (int)$_POST['association_id']
            ]);
            $flash_success = "Association record updated.";
        }

        // 3. RSBSA FARMER REGISTRY (FULL CRUD)
        elseif ($action === 'add_farmer') {
            $active_tab  = 'farmers';
            $rsbsa       = strtoupper(trim((string)($_POST['rsbsa_number'] ?? '')));
            $first_name  = trim((string)($_POST['first_name'] ?? ''));
            $middle_name = trim((string)($_POST['middle_name'] ?? ''));
            $last_name   = trim((string)($_POST['last_name'] ?? ''));
            $brgy_id     = (int)($_POST['barangay_id'] ?? 0);
            $assoc_id    = !empty($_POST['association_id']) ? (int)$_POST['association_id'] : null;
            $area_ha     = (float)($_POST['farm_area_ha'] ?? 0);
            $eco_type    = trim((string)($_POST['ecosystem_type'] ?? 'Irrigated'));
            $contact     = trim((string)($_POST['contact_number'] ?? ''));

            if ($rsbsa === '' || $first_name === '' || $last_name === '' || $brgy_id <= 0) {
                throw new Exception("Please complete all required farmer fields (RSBSA number, name, and barangay).");
            }
            if (!in_array($eco_type, $allowedEcosystems, true)) {
                throw new Exception("Invalid ecosystem type selected.");
            }
            if ($area_ha < 0) {
                throw new Exception("Farm area cannot be negative.");
            }

            $chkStmt = $pdo->prepare("
                SELECT id, CONCAT(last_name, ', ', first_name) AS existing_name, is_active
                FROM farmers
                WHERE rsbsa_number = ?
                LIMIT 1
            ");
            $chkStmt->execute([$rsbsa]);
            $existingFarmer = $chkStmt->fetch();

            if ($existingFarmer) {
                $statusLabel = ((int)$existingFarmer['is_active'] === 1) ? 'Active' : 'Inactive';
                throw new Exception("RSBSA Number '{$rsbsa}' is already registered to {$existingFarmer['existing_name']} ({$statusLabel}). Please verify the RSBSA number or edit the existing farmer record.");
            }

            $stmt = $pdo->prepare("
                INSERT INTO farmers
                    (rsbsa_number, first_name, middle_name, last_name, barangay_id, association_id, farm_area_ha, ecosystem_type, contact_number)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $rsbsa, $first_name, $middle_name, $last_name,
                $brgy_id, $assoc_id, $area_ha, $eco_type, $contact
            ]);
            $flash_success = "RSBSA farmer ({$rsbsa}) registered successfully.";
        }

        elseif ($action === 'update_farmer') {
            $active_tab  = 'farmers';
            $farmer_id   = (int)($_POST['farmer_id'] ?? 0);
            $rsbsa       = strtoupper(trim((string)($_POST['rsbsa_number'] ?? '')));
            $first_name  = trim((string)($_POST['first_name'] ?? ''));
            $middle_name = trim((string)($_POST['middle_name'] ?? ''));
            $last_name   = trim((string)($_POST['last_name'] ?? ''));
            $brgy_id     = (int)($_POST['barangay_id'] ?? 0);
            $assoc_id    = !empty($_POST['association_id']) ? (int)$_POST['association_id'] : null;
            $area_ha     = (float)($_POST['farm_area_ha'] ?? 0);
            $eco_type    = trim((string)($_POST['ecosystem_type'] ?? 'Irrigated'));
            $contact     = trim((string)($_POST['contact_number'] ?? ''));

            if ($farmer_id <= 0 || $rsbsa === '' || $first_name === '' || $last_name === '' || $brgy_id <= 0) {
                throw new Exception("Please fill out all required farmer details before saving.");
            }
            if (!in_array($eco_type, $allowedEcosystems, true)) {
                throw new Exception("Invalid ecosystem type selected.");
            }
            if ($area_ha < 0) {
                throw new Exception("Farm area cannot be negative.");
            }

            $dupStmt = $pdo->prepare("SELECT id FROM farmers WHERE rsbsa_number = ? AND id != ? LIMIT 1");
            $dupStmt->execute([$rsbsa, $farmer_id]);
            if ($dupStmt->fetch()) {
                throw new Exception("RSBSA Number '{$rsbsa}' is already used by another farmer record.");
            }

            $stmt = $pdo->prepare("
                UPDATE farmers
                SET rsbsa_number = ?, first_name = ?, middle_name = ?, last_name = ?,
                    barangay_id = ?, association_id = ?, farm_area_ha = ?,
                    ecosystem_type = ?, contact_number = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $rsbsa, $first_name, $middle_name, $last_name,
                $brgy_id, $assoc_id, $area_ha, $eco_type, $contact, $farmer_id
            ]);
            $flash_success = "Farmer record ({$rsbsa}) updated and saved.";
        }

        elseif ($action === 'toggle_farmer_status') {
            $active_tab = 'farmers';
            $farmer_id  = (int)($_POST['farmer_id'] ?? 0);
            if ($farmer_id <= 0) {
                throw new Exception("Invalid farmer selected.");
            }
            $stmt = $pdo->prepare("UPDATE farmers SET is_active = IF(is_active = 1, 0, 1) WHERE id = ?");
            $stmt->execute([$farmer_id]);
            $flash_success = "Farmer status updated.";
        }

        elseif ($action === 'delete_farmer') {
            $active_tab = 'farmers';
            $farmer_id  = (int)($_POST['farmer_id'] ?? 0);
            if ($farmer_id <= 0) {
                throw new Exception("Invalid farmer selected for deletion.");
            }

            $checkDist = $pdo->prepare("SELECT COUNT(*) FROM distributions WHERE farmer_id = ?");
            $checkDist->execute([$farmer_id]);
            if ((int)$checkDist->fetchColumn() > 0) {
                throw new Exception("Cannot delete this farmer because they already have seed distribution history. Use Deactivate instead to keep the record for traceability.");
            }

            $stmt = $pdo->prepare("DELETE FROM farmers WHERE id = ?");
            $stmt->execute([$farmer_id]);
            $flash_success = "Farmer record deleted.";
        }

        // 4. SEED INVENTORY, LOT TRACEABILITY & VIABILITY CONTROL
        elseif ($action === 'add_seed_lot') {
            $varStmt = $pdo->prepare("SELECT bag_weight_kg, unit_cost_php, variety_name FROM seed_varieties WHERE id = ?");
            $varStmt->execute([(int)$_POST['variety_id']]);
            $var = $varStmt->fetch();
            if (!$var) {
                throw new Exception("Selected seed variety was not found.");
            }

            $dateRec  = (string)($_POST['date_received'] ?? '');
            $lastTest = (string)($_POST['last_tested_date'] ?? '');
            $lotNo    = strtoupper(trim((string)($_POST['lot_number'] ?? '')));
            $bagsIn   = (int)($_POST['total_bags_received'] ?? 0);
            $viabIn   = (float)($_POST['viability_percentage'] ?? -1);
            if ($lotNo === '') throw new Exception("Lot number is required.");
            if ($bagsIn <= 0) throw new Exception("Bags received must be at least 1.");
            if ($viabIn < 0 || $viabIn > 100) throw new Exception("Viability must be between 0 and 100%.");
            if (!strtotime($dateRec) || !strtotime($lastTest)) throw new Exception("Please provide valid dates.");
            if (strtotime($lastTest) > strtotime('today')) throw new Exception("Last tested date cannot be in the future.");
            $dupL = $pdo->prepare("SELECT 1 FROM seed_lots WHERE lot_number = ? LIMIT 1");
            $dupL->execute([$lotNo]);
            if ($dupL->fetch()) throw new Exception("Lot number {$lotNo} is already in inventory.");
            $nextDue  = date('Y-m-d', strtotime($lastTest . ' +6 months'));
            $viab     = (float)$_POST['viability_percentage'];
            $status   = ($viab >= 85.0) ? 'Viable' : 'Quarantined';

            $stmt = $pdo->prepare("INSERT INTO seed_lots (variety_id, lot_number, source_supplier, bag_weight_kg, unit_cost_php, total_bags_received, available_bags, date_received, last_tested_date, next_test_due_date, viability_percentage, viability_status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                (int)$_POST['variety_id'],
                strtoupper(trim($_POST['lot_number'])),
                trim($_POST['source_supplier']),
                $var['bag_weight_kg'],
                $var['unit_cost_php'],
                (int)$_POST['total_bags_received'],
                (int)$_POST['total_bags_received'],
                $dateRec,
                $lastTest,
                $nextDue,
                $viab,
                $status
            ]);
            $flash_success = "Seed lot logged into inventory.";
        } elseif ($action === 'log_viability_test') {
            $lot_id     = (int)$_POST['seed_lot_id'];
            $germ       = (float)$_POST['germination_rate'];
            $test_date  = $_POST['test_date'];
            if ($lot_id <= 0 || $germ < 0 || $germ > 100) throw new Exception("Select a lot and enter germination between 0 and 100%.");
            if (!strtotime($test_date) || strtotime($test_date) > strtotime('today')) throw new Exception("Test date must be valid and not in the future.");
            $chkLot = $pdo->prepare("SELECT 1 FROM seed_lots WHERE id = ?");
            $chkLot->execute([$lot_id]);
            if (!$chkLot->fetch()) throw new Exception("Seed lot not found.");
            $next_test  = date('Y-m-d', strtotime($test_date . ' +6 months'));
            $res_status = ($germ >= 85.0) ? 'Passed (>=85%)' : 'Failed (<85%)';
            $lot_status = ($germ >= 85.0) ? 'Viable' : 'Quarantined';

            $pdo->beginTransaction();
            $stmt1 = $pdo->prepare("INSERT INTO viability_tests (seed_lot_id, test_date, germination_rate, result_status, tested_by, next_scheduled_test, notes) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt1->execute([$lot_id, $test_date, $germ, $res_status, (int)$_SESSION['user_id'], $next_test, trim($_POST['notes'])]);

            $stmt2 = $pdo->prepare("UPDATE seed_lots SET last_tested_date=?, next_test_due_date=?, viability_percentage=?, viability_status=? WHERE id=?");
            $stmt2->execute([$test_date, $next_test, $germ, $lot_status, $lot_id]);

            if ($germ < 85.0) {
                $stmt3 = $pdo->prepare("INSERT INTO notifications (seed_lot_id, notification_type, title, message, due_date) VALUES (?, 'Low Viability Alert', ?, ?, ?)");
                $stmt3->execute([$lot_id, "Quarantined Lot ID #{$lot_id}", "Germination rate fell to {$germ}% (<85%). Lot automatically quarantined.", $test_date]);
            }
            // A new test satisfies any open 'Viability Test Due' alert for this lot
            $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE seed_lot_id = ? AND notification_type = 'Viability Test Due' AND is_read = 0")->execute([$lot_id]);
            $pdo->commit();
            $flash_success = "Viability test recorded and lot status updated.";
        } elseif ($action === 'override_lot_status') {
            $newStatus = (string)($_POST['viability_status'] ?? '');
            if (!in_array($newStatus, ['Viable', 'Needs Retesting', 'Quarantined', 'Expired'], true)) {
                throw new Exception("Invalid lot status.");
            }
            $stmt = $pdo->prepare("UPDATE seed_lots SET viability_status = ? WHERE id = ?");
            $stmt->execute([$newStatus, (int)$_POST['seed_lot_id']]);
            $flash_success = "Seed lot status overridden.";
        }

        // 5. DISTRIBUTION MANAGEMENT
        elseif ($action === 'create_distribution') {
            $active_tab = 'distribution';
            $farmer_id  = (int)($_POST['farmer_id'] ?? 0);
            $lot_id     = (int)($_POST['seed_lot_id'] ?? 0);
            $bags       = (int)($_POST['bags_released'] ?? 0);
            $season     = trim((string)($_POST['cropping_season'] ?? 'Wet Season'));
            $year       = (int)($_POST['cropping_year'] ?? date('Y'));
            $dist_date  = trim((string)($_POST['date_distributed'] ?? date('Y-m-d')));

            if ($farmer_id <= 0 || $lot_id <= 0) {
                throw new Exception("Please select both a registered farmer and a viable seed lot.");
            }

            $fStmt = $pdo->prepare("
                SELECT f.id, f.rsbsa_number, f.first_name, f.last_name, f.barangay_id,
                       f.farm_area_ha, f.ecosystem_type, b.name AS barangay_name
                FROM farmers f
                JOIN barangays b ON f.barangay_id = b.id
                WHERE f.id = ? AND f.is_active = 1
            ");
            $fStmt->execute([$farmer_id]);
            $farmer = $fStmt->fetch();
            if (!$farmer) {
                throw new Exception("Selected farmer record was not found or is inactive.");
            }

            $lStmt = $pdo->prepare("
                SELECT sl.id, sl.lot_number, sl.available_bags, sl.bag_weight_kg,
                       sl.unit_cost_php, sl.viability_status, sl.viability_percentage,
                       sl.next_test_due_date, sv.variety_name, sv.seed_type
                FROM seed_lots sl
                JOIN seed_varieties sv ON sl.variety_id = sv.id
                WHERE sl.id = ?
            ");
            $lStmt->execute([$lot_id]);
            $lot = $lStmt->fetch();

            if (!$lot || $lot['viability_status'] !== 'Viable') {
                throw new Exception("Selected seed lot is not marked Viable.");
            }
            if ($bags <= 0 || $bags > (int)$lot['available_bags']) {
                throw new Exception("Invalid bag quantity. Available stock for {$lot['lot_number']}: {$lot['available_bags']} bag(s).");
            }

            if (!in_array($season, ['Wet Season', 'Dry Season'], true)) throw new Exception("Invalid cropping season.");
            if ($year < 2000 || $year > (int)date('Y') + 1) throw new Exception("Invalid cropping year.");
            if (!strtotime($dist_date) || $dist_date > date('Y-m-d')) throw new Exception("Distribution date must be valid and not in the future.");
            if (!empty($lot['next_test_due_date']) && $lot['next_test_due_date'] < date('Y-m-d')) {
                throw new Exception("Lot {$lot['lot_number']} is past its retest due date ({$lot['next_test_due_date']}). Log a new germination test before releasing.");
            }
            $total_wt   = $bags * (float)$lot['bag_weight_kg'];
            $total_cost = $bags * (float)$lot['unit_cost_php'];
            $dist_code  = 'DIST-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3))); // collision-safe

            $pdo->beginTransaction();
            $ins = $pdo->prepare("
                INSERT INTO distributions
                    (distribution_code, farmer_id, barangay_id, seed_lot_id, bags_released,
                     total_weight_kg, total_financial_value_php, cropping_season, cropping_year,
                     date_distributed, released_by, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Released')
            ");
            $ins->execute([
                $dist_code,
                $farmer_id,
                (int)$farmer['barangay_id'],
                $lot_id,
                $bags,
                $total_wt,
                $total_cost,
                $season,
                $year,
                $dist_date,
                (int)$_SESSION['user_id']
            ]);

            $upd = $pdo->prepare("UPDATE seed_lots SET available_bags = available_bags - ? WHERE id = ? AND available_bags >= ?");
            $upd->execute([$bags, $lot_id, $bags]);
            if ($upd->rowCount() === 0) {
                throw new Exception("Concurrent stock update detected. Please verify remaining bags and retry.");
            }
            $pdo->commit();

            $last_release_receipt = [
                'distribution_code' => $dist_code,
                'date_distributed'  => $dist_date,
                'cropping_season'   => $season,
                'cropping_year'     => $year,
                'farmer_name'       => $farmer['last_name'] . ', ' . $farmer['first_name'],
                'rsbsa_number'      => $farmer['rsbsa_number'],
                'barangay_name'     => $farmer['barangay_name'],
                'ecosystem_type'    => $farmer['ecosystem_type'],
                'farm_area_ha'      => (float)$farmer['farm_area_ha'],
                'lot_number'        => $lot['lot_number'],
                'variety_name'      => $lot['variety_name'],
                'seed_type'         => $lot['seed_type'],
                'viability_pct'     => (float)$lot['viability_percentage'],
                'bags_released'     => $bags,
                'bag_weight_kg'     => (float)$lot['bag_weight_kg'],
                'total_weight_kg'   => $total_wt,
                'unit_cost_php'     => (float)$lot['unit_cost_php'],
                'total_value_php'   => $total_cost,
                'released_by'       => $_SESSION['full_name'] ?? 'OMAg Staff',
                'released_position' => $_SESSION['position'] ?? 'Municipal Agriculturist Office',
            ];

            $flash_success = "Distribution {$dist_code} recorded and deducted from {$lot['lot_number']}.";
        }

        // 6. NOTIFICATIONS & TESTING ALERTS
        elseif ($action === 'mark_notification_read') {
            $notifId = (int)($_POST['notification_id'] ?? 0);
            if ($notifId <= 0) {
                throw new Exception("Invalid alert ID.");
            }
            $stmt = $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = ?");
            $stmt->execute([$notifId]);
            $flash_success = "Alert marked as resolved.";
        } elseif ($action === 'run_viability_scan') {
            $dueLots = $pdo->query("
                SELECT sl.id, sl.lot_number, sv.variety_name, sl.next_test_due_date
                FROM seed_lots sl
                JOIN seed_varieties sv ON sl.variety_id = sv.id
                WHERE sl.available_bags > 0
                  AND sl.next_test_due_date IS NOT NULL
                  AND sl.next_test_due_date <= DATE_ADD(CURDATE(), INTERVAL 15 DAY)
                  AND sl.viability_status IN ('Viable', 'Needs Retesting')
                  AND NOT EXISTS (
                      SELECT 1
                      FROM notifications n
                      WHERE n.seed_lot_id = sl.id
                        AND n.notification_type = 'Viability Test Due'
                        AND n.is_read = 0
                  )
            ")->fetchAll();

            $pdo->beginTransaction();
            $updLot = $pdo->prepare("UPDATE seed_lots SET viability_status = 'Needs Retesting' WHERE id = ?");
            $insNotif = $pdo->prepare("
                INSERT INTO notifications (seed_lot_id, notification_type, title, message, due_date)
                VALUES (?, 'Viability Test Due', ?, ?, ?)
            ");

            $count = 0;
            foreach ($dueLots as $dl) {
                $updLot->execute([(int)$dl['id']]);
                $insNotif->execute([
                    (int)$dl['id'],
                    "Retesting Due: {$dl['lot_number']}",
                    "Lot {$dl['lot_number']} ({$dl['variety_name']}) requires Ragdoll germination testing (Due: {$dl['next_test_due_date']}).",
                    $dl['next_test_due_date']
                ]);
                $count++;
            }
            $pdo->commit();
            $flash_success = "Viability scan completed ({$count} new alert(s) generated).";
        } elseif ($action === 'bulk_resolve_notifications') {
            $ids = $_POST['notification_ids'] ?? [];
            if (!is_array($ids) || empty($ids)) {
                throw new Exception("Please select at least one alert to resolve.");
            }
            $cleanIds = array_values(array_unique(array_filter(
                array_map('intval', $ids),
                fn($id) => $id > 0
            )));
            if (empty($cleanIds)) {
                throw new Exception("No valid alert IDs were selected.");
            }

            $placeholders = implode(',', array_fill(0, count($cleanIds), '?'));
            $stmt = $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id IN ($placeholders) AND is_read = 0");
            $stmt->execute($cleanIds);
            $updated = $stmt->rowCount();
            $flash_success = "{$updated} alert(s) marked as resolved.";
        }

        // 7. FARMER FEEDBACK & FIELD MONITORING
        elseif ($action === 'add_feedback') {
            $active_tab      = 'feedback';
            $distribution_id = (int)($_POST['distribution_id'] ?? 0);
            $germination     = trim((string)($_POST['field_germination_rating'] ?? 'Good'));
            $pest_disease    = trim((string)($_POST['pest_disease_observed'] ?? 'None'));
            $yield_raw       = trim((string)($_POST['harvest_yield_cavans'] ?? ''));
            $yield_cavans    = ($yield_raw !== '') ? (float)$yield_raw : null;
            $crop_stage      = trim((string)($_POST['crop_stage'] ?? 'Harvest'));
            $obs_date        = trim((string)($_POST['observation_date'] ?? date('Y-m-d')));
            $notes_raw       = trim((string)($_POST['feedback_notes'] ?? ''));

            if ($distribution_id <= 0) {
                throw new Exception("Please select a valid distribution reference.");
            }
            if ($pest_disease === '') {
                $pest_disease = 'None';
            }

            $dStmt = $pdo->prepare("
                SELECT d.id, d.status, d.distribution_code, d.farmer_id, sl.lot_number, b.name AS barangay_name
                FROM distributions d
                JOIN seed_lots sl ON d.seed_lot_id = sl.id
                JOIN barangays b ON d.barangay_id = b.id
                WHERE d.id = ?
            ");
            $dStmt->execute([$distribution_id]);
            $dist = $dStmt->fetch();

            if (!$dist) {
                throw new Exception("Selected distribution record was not found.");
            }

            if (($dist['status'] ?? '') === 'Cancelled') throw new Exception("Cannot log feedback on a cancelled release.");
            if (!in_array($germination, ['Excellent', 'Good', 'Fair', 'Poor'], true)) throw new Exception("Invalid germination rating.");
            if (!in_array($crop_stage, ['Seedling', 'Vegetative', 'Reproductive', 'Ripening', 'Harvest'], true)) $crop_stage = 'Harvest';
            if ($yield_cavans !== null && $yield_cavans < 0) throw new Exception("Yield cannot be negative.");
            if (!strtotime($obs_date)) $obs_date = date('Y-m-d');
            $hasPest      = (strtolower($pest_disease) !== 'none');
            $isPoorGerm   = (strtolower($germination) === 'poor');
            $needsReview  = ($isPoorGerm || $hasPest);
            $metaPrefix   = "[{$crop_stage} | {$obs_date}]";
            $finalNotes   = trim($metaPrefix . ($notes_raw !== '' ? " {$notes_raw}" : ''));

            if ($needsReview && stripos($finalNotes, 'Flagged for agronomist') === false) {
                $finalNotes .= " — Flagged for agronomist/technologist review";
            }

            $stmt = $pdo->prepare("
                INSERT INTO farmer_feedbacks
                    (distribution_id, farmer_id, field_germination_rating, pest_disease_observed, harvest_yield_cavans, feedback_notes)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $distribution_id,
                (int)$dist['farmer_id'],
                $germination,
                $pest_disease,
                $yield_cavans,
                $finalNotes
            ]);

            if ($isPoorGerm) {
                $pdo->prepare("INSERT INTO notifications (notification_type, title, message) VALUES ('Farmer Feedback Alert', 'Poor Germination Reported', ?)")
                    ->execute(["Poor field germination on {$dist['distribution_code']} ({$dist['lot_number']} in {$dist['barangay_name']})."]);
            } elseif ($hasPest) {
                $pdo->prepare("INSERT INTO notifications (notification_type, title, message) VALUES ('Farmer Feedback Alert', 'Pest / Disease Observed', ?)")
                    ->execute(["{$pest_disease} reported on {$dist['distribution_code']} ({$dist['lot_number']} in {$dist['barangay_name']})."]);
            }

            $flash_success = $needsReview
                ? "Field monitoring feedback recorded and flagged for agronomist review."
                : "Field monitoring feedback recorded.";
        }

        // 8. NEW: CANCEL RELEASE (returns bags to stock)
        elseif ($action === 'cancel_distribution') {
            $did = (int)($_POST['distribution_id'] ?? 0);
            if ($did <= 0) throw new Exception("Invalid release selected.");
            $pdo->beginTransaction();
            $q = $pdo->prepare("SELECT id, distribution_code, seed_lot_id, bags_released, status FROM distributions WHERE id = ? FOR UPDATE");
            $q->execute([$did]);
            $row = $q->fetch();
            if (!$row) throw new Exception("Release record not found.");
            if ($row['status'] === 'Cancelled') throw new Exception("This release is already cancelled.");
            $pdo->prepare("UPDATE distributions SET status = 'Cancelled' WHERE id = ?")->execute([$did]);
            $pdo->prepare("UPDATE seed_lots SET available_bags = LEAST(total_bags_received, available_bags + ?) WHERE id = ?")
                ->execute([(int)$row['bags_released'], (int)$row['seed_lot_id']]);
            $pdo->commit();
            $flash_success = "Release {$row['distribution_code']} cancelled; {$row['bags_released']} bag(s) returned to stock.";
        }

        elseif ($action === 'delete_feedback') {
            $fid = (int)($_POST['feedback_id'] ?? 0);
            if ($fid <= 0) throw new Exception("Invalid feedback record.");
            $pdo->prepare("DELETE FROM farmer_feedbacks WHERE id = ?")->execute([$fid]);
            $flash_success = "Feedback record deleted.";
        }

        elseif ($action === 'update_variety') {
            $vid = (int)($_POST['variety_id'] ?? 0);
            $vn  = trim((string)($_POST['variety_name'] ?? ''));
            if ($vid <= 0 || $vn === '') throw new Exception("Variety name is required.");
            if (!in_array($_POST['seed_type'] ?? '', ['Inbred', 'Hybrid'], true)) throw new Exception("Invalid seed type.");
            if ((float)$_POST['bag_weight_kg'] <= 0 || (float)$_POST['unit_cost_php'] < 0) throw new Exception("Bag weight must be above 0 and cost cannot be negative.");
            $dv = $pdo->prepare("SELECT 1 FROM seed_varieties WHERE variety_name = ? AND id != ? LIMIT 1");
            $dv->execute([$vn, $vid]);
            if ($dv->fetch()) throw new Exception("Another variety already uses the name '{$vn}'.");
            $pdo->prepare("UPDATE seed_varieties SET variety_name=?, seed_type=?, bag_weight_kg=?, unit_cost_php=?, maturity_days=?, suitable_irrigated=?, suitable_rainfed_lowland=?, suitable_rainfed_upland=? WHERE id=?")
                ->execute([$vn, $_POST['seed_type'], (float)$_POST['bag_weight_kg'], (float)$_POST['unit_cost_php'], trim((string)($_POST['maturity_days'] ?? '')),
                           isset($_POST['suitable_irrigated']) ? 1 : 0, isset($_POST['suitable_rainfed_lowland']) ? 1 : 0, isset($_POST['suitable_rainfed_upland']) ? 1 : 0, $vid]);
            $flash_success = "Variety updated. (Existing lots keep the price/weight they were received at.)";
        }

        elseif ($action === 'delete_variety') {
            $vid = (int)($_POST['variety_id'] ?? 0);
            $cv = $pdo->prepare("SELECT COUNT(*) FROM seed_lots WHERE variety_id = ?");
            $cv->execute([$vid]);
            if ((int)$cv->fetchColumn() > 0) throw new Exception("Cannot delete a variety that already has seed lots on record.");
            $pdo->prepare("DELETE FROM seed_varieties WHERE id = ?")->execute([$vid]);
            $flash_success = "Seed variety deleted.";
        }

        elseif ($action === 'update_user') {
            $uid  = (int)($_POST['user_id'] ?? 0);
            $role = (string)($_POST['role'] ?? '');
            if (!in_array($role, ['admin', 'agriculturist', 'encoder'], true)) throw new Exception("Invalid system role.");
            if (trim((string)($_POST['full_name'] ?? '')) === '') throw new Exception("Full name is required.");
            if ($uid === (int)$_SESSION['user_id'] && $role !== 'admin') throw new Exception("You cannot remove your own admin role.");
            $pdo->prepare("UPDATE users SET full_name=?, position=?, role=? WHERE id=?")
                ->execute([trim($_POST['full_name']), trim((string)($_POST['position'] ?? '')), $role, $uid]);
            $flash_success = "Staff account updated.";
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $flash_error = ($e instanceof PDOException)
            ? 'A database error occurred. Please check your input and try again.'
            : $e->getMessage();
        if ($e instanceof PDOException) {
            error_log('DB error in admin_dashboard: ' . $e->getMessage());
        }
    }

    // Post/Redirect/Get: store results, then redirect so a refresh can't re-submit the form
    $_SESSION['flash_success']        = $flash_success;
    $_SESSION['flash_error']          = $flash_error;
    $_SESSION['last_release_receipt'] = $last_release_receipt;
    $_SESSION['flash_tab']            = $active_tab;

    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}

// ============================================================================
// FETCH DATA FOR DASHBOARD KPIS, TABLES, RECOMMENDATION ENGINE & GIS MAP
// ============================================================================
$kpi_area       = $pdo->query("SELECT COALESCE(SUM(total_ha), 0) FROM barangays")->fetchColumn();
$kpi_farmers    = $pdo->query("SELECT COUNT(*) FROM farmers WHERE is_active = 1")->fetchColumn();
$kpi_assoc_frm  = $pdo->query("SELECT COALESCE(SUM(registered_farmers_count), 0) FROM associations")->fetchColumn();
$kpi_avail_bags = $pdo->query("SELECT COALESCE(SUM(available_bags), 0) FROM seed_lots WHERE viability_status = 'Viable'")->fetchColumn();
$kpi_stock_val  = $pdo->query("SELECT COALESCE(SUM(available_bags * unit_cost_php), 0) FROM seed_lots WHERE viability_status != 'Expired'")->fetchColumn();
$kpi_dist_val   = $pdo->query("SELECT COALESCE(SUM(total_financial_value_php), 0) FROM distributions WHERE status != 'Cancelled'")->fetchColumn();
$kpi_alerts     = $pdo->query("SELECT COUNT(*) FROM notifications WHERE is_read = 0")->fetchColumn();

$users_list        = $pdo->query("SELECT * FROM users ORDER BY id ASC")->fetchAll();
$barangays_list    = $pdo->query("SELECT * FROM barangays ORDER BY brgy_number ASC")->fetchAll();
$clusters_list     = $pdo->query("SELECT * FROM clusters ORDER BY cluster_number ASC")->fetchAll();
$associations_list = $pdo->query("
    SELECT a.*, c.cluster_number, c.cluster_name
    FROM associations a
    JOIN clusters c ON a.cluster_id = c.id
    ORDER BY c.cluster_number ASC, a.id ASC
")->fetchAll();
$varieties_list    = $pdo->query("SELECT * FROM seed_varieties ORDER BY seed_type ASC, id ASC")->fetchAll();
$farmers_list      = $pdo->query("
    SELECT f.*, b.name AS barangay_name, a.name AS association_name
    FROM farmers f
    JOIN barangays b ON f.barangay_id = b.id
    LEFT JOIN associations a ON f.association_id = a.id
    ORDER BY f.id DESC
")->fetchAll();
$active_farmers_list = array_values(array_filter($farmers_list, fn($f) => (int)$f['is_active'] === 1));
$seed_lots_list    = $pdo->query("
    SELECT sl.*, sv.variety_name, sv.seed_type
    FROM seed_lots sl
    JOIN seed_varieties sv ON sl.variety_id = sv.id
    ORDER BY
      CASE WHEN sl.viability_status = 'Viable' AND sl.available_bags > 0 THEN 0 ELSE 1 END ASC,
      sl.next_test_due_date ASC,
      sl.date_received ASC,
      sl.id DESC
")->fetchAll();
$distributions_list = $pdo->query("
    SELECT d.*, sl.lot_number, sv.variety_name, sv.seed_type, b.name AS barangay_name,
           CONCAT(f.last_name, ', ', f.first_name) AS farmer_name, f.rsbsa_number
    FROM distributions d
    JOIN seed_lots sl ON d.seed_lot_id = sl.id
    JOIN seed_varieties sv ON sl.variety_id = sv.id
    JOIN barangays b ON d.barangay_id = b.id
    JOIN farmers f ON d.farmer_id = f.id
    ORDER BY d.id DESC
")->fetchAll();
$notifications_list = $pdo->query("
    SELECT n.*,
           sl.lot_number,
           sl.viability_status,
           sl.viability_percentage,
           sl.available_bags,
           sv.variety_name,
           sv.seed_type
    FROM notifications n
    LEFT JOIN seed_lots sl ON n.seed_lot_id = sl.id
    LEFT JOIN seed_varieties sv ON sl.variety_id = sv.id
    ORDER BY n.is_read ASC,
             CASE WHEN n.due_date IS NOT NULL AND n.due_date < CURDATE() THEN 0 ELSE 1 END ASC,
             n.created_at DESC
")->fetchAll();
$feedbacks_list     = $pdo->query("
    SELECT fb.*, d.distribution_code, sl.lot_number, sv.variety_name, b.name AS barangay_name,
           CONCAT(f.last_name, ', ', f.first_name) AS farmer_name
    FROM farmer_feedbacks fb
    JOIN distributions d ON fb.distribution_id = d.id
    JOIN seed_lots sl ON d.seed_lot_id = sl.id
    JOIN seed_varieties sv ON sl.variety_id = sv.id
    JOIN farmers f ON fb.farmer_id = f.id
    JOIN barangays b ON f.barangay_id = b.id
    ORDER BY fb.submitted_at DESC
")->fetchAll();
// Report period filter (GET). Distribution figures exclude Cancelled releases.
$rep_year   = (isset($_GET['rep_year']) && ctype_digit((string)$_GET['rep_year'])) ? (int)$_GET['rep_year'] : 0;
$rep_season = in_array($_GET['rep_season'] ?? '', ['Wet Season', 'Dry Season'], true) ? $_GET['rep_season'] : '';

function report_period_sql(int $year, string $season, array &$params): string {
    $c = '';
    if ($year > 0)      { $c .= ' AND d.cropping_year = ?';   $params[] = $year; }
    if ($season !== '') { $c .= ' AND d.cropping_season = ?'; $params[] = $season; }
    return $c;
}
function build_barangay_report(PDO $pdo, int $year, string $season): array {
    $p = [];
    $cond = report_period_sql($year, $season, $p);
    $st = $pdo->prepare("
        SELECT b.id, b.brgy_number, b.name AS barangay_name, b.irrigated_ha, b.rainfed_lowland_ha, b.rainfed_upland_ha,
               b.total_ha, b.dominant_ecosystem,
               COUNT(DISTINCT d.farmer_id)                    AS total_farmers_served,
               COALESCE(SUM(d.bags_released), 0)              AS total_bags_distributed,
               COALESCE(SUM(d.total_weight_kg), 0)            AS total_weight_kg,
               COALESCE(SUM(d.total_financial_value_php), 0)  AS total_cost_php
        FROM barangays b
        LEFT JOIN distributions d ON d.barangay_id = b.id AND d.status <> 'Cancelled' $cond
        GROUP BY b.id
        ORDER BY b.brgy_number ASC");
    $st->execute($p);
    return $st->fetchAll();
}
$financial_report = build_barangay_report($pdo, 0, '');                    // all-time (map)
$report_rows      = build_barangay_report($pdo, $rep_year, $rep_season);   // period-filtered (report)
$rep_years        = $pdo->query("SELECT DISTINCT cropping_year FROM distributions ORDER BY cropping_year DESC")->fetchAll(PDO::FETCH_COLUMN);

$vp = [];
$vcond = report_period_sql($rep_year, $rep_season, $vp);
$vst = $pdo->prepare("
    SELECT sv.variety_name, sv.seed_type, COUNT(DISTINCT d.farmer_id) AS farmers, SUM(d.bags_released) AS bags,
           SUM(d.total_weight_kg) AS wt, SUM(d.total_financial_value_php) AS val
    FROM distributions d
    JOIN seed_lots sl ON d.seed_lot_id = sl.id
    JOIN seed_varieties sv ON sl.variety_id = sv.id
    WHERE d.status <> 'Cancelled' $vcond
    GROUP BY sv.id ORDER BY bags DESC");
$vst->execute($vp);
$rep_variety   = $vst->fetchAll();
$rep_inventory = $pdo->query("SELECT viability_status, COUNT(*) AS lots, COALESCE(SUM(available_bags),0) AS bags, COALESCE(SUM(available_bags * unit_cost_php),0) AS val FROM seed_lots GROUP BY viability_status")->fetchAll();

// Municipal ecosystem totals (computed, no longer hard-coded)
$eco_irr = $eco_low = $eco_upl = 0.0;
foreach ($barangays_list as $bb) {
    $eco_irr += (float)$bb['irrigated_ha']; $eco_low += (float)$bb['rainfed_lowland_ha']; $eco_upl += (float)$bb['rainfed_upland_ha'];
}
$eco_total = $eco_irr + $eco_low + $eco_upl;
$pct = fn($v) => $eco_total > 0 ? round($v / $eco_total * 100, 1) : 0;
$viability_logs     = $pdo->query("
    SELECT vt.*, sl.lot_number, sv.variety_name, u.full_name AS tester_name
    FROM viability_tests vt
    JOIN seed_lots sl ON vt.seed_lot_id = sl.id
    JOIN seed_varieties sv ON sl.variety_id = sv.id
    JOIN users u ON vt.tested_by = u.id
    ORDER BY vt.test_date DESC, vt.id DESC
")->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Admin Console | OMAg Labo — Palay Seed System</title>
  <link rel="icon" type="image/jpeg" href="omag_logo.jpg">
  <link rel="shortcut icon" href="omag_logo.jpg">
  <script src="https://cdn.tailwindcss.com"></script>
  <script src="https://unpkg.com/lucide@latest"></script>
  <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
  <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
  <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    body {
      font-family: 'Inter', sans-serif;
      font-variant-numeric: tabular-nums;
    }
    .tab-panel { display: none; }
    .tab-panel.active { display: block; animation: fadeIn 0.16s ease-out; }
    @keyframes fadeIn {
      from { opacity: 0; transform: translateY(3px); }
      to { opacity: 1; transform: translateY(0); }
    }
    .nav-btn {
      color: #d1fae5;
      border-left: 3px solid transparent;
    }
    .nav-btn:hover {
      background-color: rgba(255, 255, 255, 0.07);
      color: #ffffff;
    }
    .nav-btn.active {
      background-color: rgba(16, 185, 129, 0.16);
      color: #ffffff;
      border-left-color: #fbbf24;
      font-weight: 600;
    }
    .nav-btn.active i {
      color: #fbbf24;
    }
    /* Custom subtle scrollbars */
    ::-webkit-scrollbar { width: 6px; height: 6px; }
    ::-webkit-scrollbar-track { background: transparent; }
    ::-webkit-scrollbar-thumb { background: rgba(100, 116, 139, 0.28); border-radius: 9999px; }
    ::-webkit-scrollbar-thumb:hover { background: rgba(100, 116, 139, 0.45); }
    @page { size: A4 landscape; margin: 10mm; }
    @media print {
      .no-print { display: none !important; }
      #officialReportSheet { border: 0 !important; box-shadow: none !important; }
      #officialReportSheet table { font-size: 9px; }
      #officialReportSheet tr { page-break-inside: avoid; }
      thead { display: table-header-group; }
      tfoot { display: table-footer-group; }
      .print-full { margin-left: 0 !important; width: 100% !important; }
      body { background: #ffffff !important; }
    }
  </style>
</head>
<body class="bg-[#f4f7f5] text-slate-800 antialiased selection:bg-emerald-100 selection:text-emerald-900">

<!-- Mobile Sidebar Backdrop -->
<div id="sidebarBackdrop" onclick="toggleMobileSidebar(false)" class="no-print fixed inset-0 z-30 hidden bg-slate-950/50 backdrop-blur-[1px] lg:hidden"></div>

<div class="min-h-screen flex">

  <!-- SIDEBAR NAVIGATION -->
  <aside id="sidebar" class="no-print w-64 bg-[#052e23] text-emerald-100 flex flex-col shrink-0 fixed inset-y-0 left-0 z-40 -translate-x-full lg:translate-x-0 transition-transform duration-200 border-r border-emerald-900/80 shadow-xl">
    <!-- Brand Header -->
    <div class="px-4 py-4 border-b border-emerald-900/90 flex items-center justify-between bg-[#04241b]">
      <div class="flex items-center gap-3 min-w-0">
        <?= logo_slot($OMAG_LOGO, 'OMAg logo', 'w-10 h-10', 'OMAg') ?>
        <div class="min-w-0">
          <div class="flex items-center gap-1.5">
            <p class="text-xs font-bold uppercase tracking-wider text-white truncate">OMAg Labo</p>
            <span class="px-1.5 py-0.5 text-[9px] font-bold uppercase rounded bg-amber-400/20 text-amber-300 border border-amber-400/30">Admin</span>
          </div>
          <p class="text-[11px] text-emerald-300/75 truncate">Seed Traceability System</p>
        </div>
      </div>
      <button type="button" onclick="toggleMobileSidebar(false)" class="lg:hidden p-1.5 rounded-lg text-emerald-300 hover:bg-white/10">
        <i data-lucide="x" class="w-4 h-4"></i>
      </button>
    </div>

    <!-- Navigation Links -->
    <nav class="flex-1 overflow-y-auto py-3.5 px-2.5 space-y-0.5 text-[13px]">
      <button onclick="switchTab('overview', this)" class="nav-btn active w-full flex items-center gap-2.5 px-3 py-2 rounded-lg text-left font-medium transition cursor-pointer">
        <i data-lucide="layout-dashboard" class="w-4 h-4 shrink-0 text-emerald-300/80"></i>
        <span class="truncate">Overview &amp; GIS Map</span>
      </button>

      <div class="pt-3.5 pb-1 px-3 text-[10px] font-semibold uppercase tracking-widest text-emerald-400/65">Seed Operations</div>

      <button onclick="switchTab('inventory', this)" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2 rounded-lg text-left font-medium transition cursor-pointer">
        <i data-lucide="package-check" class="w-4 h-4 shrink-0 text-emerald-300/80"></i>
        <span class="truncate">Inventory &amp; Viability</span>
      </button>

      <button onclick="switchTab('distribution', this)" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2 rounded-lg text-left font-medium transition cursor-pointer">
        <i data-lucide="git-branch" class="w-4 h-4 shrink-0 text-emerald-300/80"></i>
        <span class="truncate">Recommendation &amp; Release</span>
      </button>

      <button onclick="switchTab('traceability', this)" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2 rounded-lg text-left font-medium transition cursor-pointer">
        <i data-lucide="qr-code" class="w-4 h-4 shrink-0 text-emerald-300/80"></i>
        <span class="truncate">Lot Traceability</span>
      </button>

      <button onclick="switchTab('feedback', this)" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2 rounded-lg text-left font-medium transition cursor-pointer">
        <i data-lucide="message-square-plus" class="w-4 h-4 shrink-0 text-emerald-300/80"></i>
        <span class="truncate">Farmer Feedback</span>
      </button>

      <div class="pt-3.5 pb-1 px-3 text-[10px] font-semibold uppercase tracking-widest text-emerald-400/65">Registry &amp; Reports</div>

      <button onclick="switchTab('farmers', this)" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2 rounded-lg text-left font-medium transition cursor-pointer">
        <i data-lucide="users" class="w-4 h-4 shrink-0 text-emerald-300/80"></i>
        <span class="truncate">RSBSA Farmers</span>
      </button>

      <button onclick="switchTab('reports', this)" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2 rounded-lg text-left font-medium transition cursor-pointer">
        <i data-lucide="file-spreadsheet" class="w-4 h-4 shrink-0 text-emerald-300/80"></i>
        <span class="truncate">Financial &amp; Status Reports</span>
      </button>

      <button onclick="switchTab('notifications', this)" class="nav-btn w-full flex items-center justify-between px-3 py-2 rounded-lg text-left font-medium transition cursor-pointer">
        <span class="flex items-center gap-2.5 min-w-0">
          <i data-lucide="bell-ring" class="w-4 h-4 shrink-0 text-emerald-300/80"></i>
          <span class="truncate">Testing Alerts</span>
        </span>
        <?php if ($kpi_alerts > 0): ?>
          <span class="px-1.5 py-0.5 text-[10px] font-bold rounded-full bg-amber-400 text-emerald-950 shrink-0"><?= (int)$kpi_alerts ?></span>
        <?php endif; ?>
      </button>

      <div class="pt-3.5 pb-1 px-3 text-[10px] font-semibold uppercase tracking-widest text-emerald-400/65">Administration</div>

      <button onclick="switchTab('masterdata', this)" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2 rounded-lg text-left font-medium transition cursor-pointer">
        <i data-lucide="database" class="w-4 h-4 shrink-0 text-emerald-300/80"></i>
        <span class="truncate">Master Data Config</span>
      </button>

      <button onclick="switchTab('users', this)" class="nav-btn w-full flex items-center gap-2.5 px-3 py-2 rounded-lg text-left font-medium transition cursor-pointer">
        <i data-lucide="shield-check" class="w-4 h-4 shrink-0 text-emerald-300/80"></i>
        <span class="truncate">User &amp; Access Control</span>
      </button>
    </nav>

    <!-- Sidebar User Footer -->
    <div class="p-3.5 border-t border-emerald-900/90 bg-[#04241b]">
      <div class="flex items-center justify-between gap-2">
        <div class="flex items-center gap-2.5 min-w-0">
          <div class="w-8 h-8 rounded-full bg-emerald-800/90 border border-emerald-700/70 flex items-center justify-center text-xs font-bold text-amber-300 shrink-0">
            <?= strtoupper(substr((string)$_SESSION['full_name'], 0, 1)) ?>
          </div>
          <div class="min-w-0">
            <p class="text-xs font-semibold text-white truncate"><?= htmlspecialchars($_SESSION['full_name']) ?></p>
            <p class="text-[11px] text-emerald-300/75 truncate"><?= htmlspecialchars($_SESSION['position']) ?></p>
          </div>
        </div>
        <a href="login.php?action=logout"
           data-logout-url="login.php?action=logout"
           title="Sign Out"
           class="js-logout-trigger p-2 rounded-lg text-emerald-300 hover:text-white hover:bg-red-500/20 hover:text-red-200 transition shrink-0">
          <i data-lucide="log-out" class="w-4 h-4"></i>
        </a>
      </div>
    </div>
  </aside>

  <!-- MAIN WORKSPACE -->
  <main class="print-full flex-1 lg:ml-64 min-w-0 flex flex-col">

    <!-- STICKY TOP BAR -->
    <header class="no-print sticky top-0 z-20 bg-white/95 backdrop-blur-md border-b border-slate-200/90 px-4 sm:px-6 py-3 flex items-center justify-between gap-3">
      <div class="flex items-center gap-3 min-w-0">
        <button type="button" onclick="toggleMobileSidebar(true)" aria-label="Open menu" class="lg:hidden p-2 rounded-lg border border-slate-200 text-slate-700 hover:bg-slate-50">
          <i data-lucide="menu" class="w-4 h-4"></i>
        </button>
        <div class="min-w-0">
          <div class="flex items-center gap-2">
            <h1 id="pageTitle" class="text-base sm:text-lg font-bold text-slate-900 tracking-tight truncate">Executive Overview &amp; GIS Map</h1>
            <span class="hidden md:inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-medium bg-emerald-50 text-emerald-800 border border-emerald-200/80">
              <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
              <?= htmlspecialchars(strtoupper((string)($_SESSION['role'] ?? 'admin'))) ?>
            </span>
          </div>
          <p class="text-xs text-slate-500 truncate">Municipality of Labo, Camarines Norte &bull; Office of the Municipal Agriculturist</p>
        </div>
      </div>

      <div class="flex items-center gap-2 sm:gap-2.5 shrink-0">
        <form method="POST" class="inline">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
          <input type="hidden" name="action" value="run_viability_scan">
          <button type="submit" class="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-lg border border-slate-300 bg-white hover:bg-slate-50 hover:border-slate-400 text-slate-700 shadow-2xs transition cursor-pointer">
            <i data-lucide="refresh-cw" class="w-3.5 h-3.5 text-emerald-700"></i>
            <span class="hidden sm:inline">Scan Viability Due</span>
            <span class="sm:hidden">Scan</span>
          </button>
        </form>

        <button type="button" onclick="switchTab('notifications', document.querySelectorAll('.nav-btn')[7])" title="View Testing Alerts" class="relative p-2 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-600 transition cursor-pointer">
          <i data-lucide="bell" class="w-4 h-4"></i>
          <?php if ($kpi_alerts > 0): ?>
            <span class="absolute -top-1 -right-1 min-w-[16px] h-4 px-1 rounded-full bg-amber-500 text-[10px] font-bold text-slate-950 flex items-center justify-center shadow-xs"><?= (int)$kpi_alerts ?></span>
          <?php endif; ?>
        </button>
      </div>
    </header>

    <div class="p-4 sm:p-6 max-w-[1440px] w-full mx-auto space-y-6 flex-1">

      <!-- FLASH MESSAGES -->
      <?php if ($flash_success): ?>
        <div class="no-print p-3.5 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-900 text-sm flex items-center justify-between gap-3 shadow-2xs">
          <span class="flex items-center gap-2.5 font-medium">
            <i data-lucide="check-circle-2" class="w-4 h-4 text-emerald-600 shrink-0"></i>
            <?= htmlspecialchars($flash_success) ?>
          </span>
          <button type="button" onclick="this.parentElement.remove()" class="text-emerald-700 hover:text-emerald-950 text-xs font-semibold px-2 py-1 rounded hover:bg-emerald-100/70 transition cursor-pointer">Dismiss</button>
        </div>
      <?php endif; ?>
      <?php if ($flash_error): ?>
        <div class="no-print p-3.5 rounded-xl bg-red-50 border border-red-200 text-red-900 text-sm flex items-center justify-between gap-3 shadow-2xs">
          <span class="flex items-center gap-2.5 font-medium">
            <i data-lucide="alert-triangle" class="w-4 h-4 text-red-600 shrink-0"></i>
            <?= htmlspecialchars($flash_error) ?>
          </span>
          <button type="button" onclick="this.parentElement.remove()" class="text-red-700 hover:text-red-950 text-xs font-semibold px-2 py-1 rounded hover:bg-red-100/70 transition cursor-pointer">Dismiss</button>
        </div>
      <?php endif; ?>

      <!-- =====================================================================
           TAB 1: OVERVIEW & 52-BARANGAY GIS MAP
      ====================================================================== -->
      <section id="tab-overview" class="tab-panel active space-y-6">
        <!-- KPI Cards -->
        <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
          <div class="bg-white p-5 rounded-2xl border border-slate-200/90 shadow-xs hover:shadow-sm transition border-t-4 border-t-emerald-600">
            <div class="flex items-center justify-between">
              <span class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Total Rice Area</span>
              <span class="w-9 h-9 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center border border-emerald-100">
                <i data-lucide="map" class="w-4 h-4"></i>
              </span>
            </div>
            <p class="text-2xl sm:text-[26px] font-bold text-slate-900 mt-2.5 tracking-tight">
              <?= number_format((float)$kpi_area, 2) ?> <span class="text-sm font-medium text-slate-500">ha</span>
            </p>
            <p class="text-xs text-slate-500 mt-1.5 flex items-center gap-1">
              <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
              Across <?= count($barangays_list) ?> Barangays of Labo
            </p>
          </div>

          <div class="bg-white p-5 rounded-2xl border border-slate-200/90 shadow-xs hover:shadow-sm transition border-t-4 border-t-amber-500">
            <div class="flex items-center justify-between">
              <span class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Viable Seed Stock</span>
              <span class="w-9 h-9 rounded-xl bg-amber-50 text-amber-700 flex items-center justify-center border border-amber-100">
                <i data-lucide="package" class="w-4 h-4"></i>
              </span>
            </div>
            <p class="text-2xl sm:text-[26px] font-bold text-slate-900 mt-2.5 tracking-tight">
              <?= number_format((int)$kpi_avail_bags) ?> <span class="text-sm font-medium text-slate-500">bags</span>
            </p>
            <p class="text-xs text-slate-500 mt-1.5">
              Stock Value: <span class="font-semibold text-slate-700">₱<?= number_format((float)$kpi_stock_val, 2) ?></span>
            </p>
          </div>

          <div class="bg-white p-5 rounded-2xl border border-slate-200/90 shadow-xs hover:shadow-sm transition border-t-4 border-t-sky-600">
            <div class="flex items-center justify-between">
              <span class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Distributed Value</span>
              <span class="w-9 h-9 rounded-xl bg-sky-50 text-sky-700 flex items-center justify-center border border-sky-100">
                <i data-lucide="banknote" class="w-4 h-4"></i>
              </span>
            </div>
            <p class="text-2xl sm:text-[26px] font-bold text-slate-900 mt-2.5 tracking-tight">
              ₱<?= number_format((float)$kpi_dist_val, 2) ?>
            </p>
            <p class="text-xs text-slate-500 mt-1.5 truncate">
              <span class="font-semibold text-slate-700"><?= number_format((int)$kpi_assoc_frm) ?></span> Assoc. Farmers &bull; <span class="font-semibold text-slate-700"><?= number_format((int)$kpi_farmers) ?></span> RSBSA
            </p>
          </div>

          <div class="bg-white p-5 rounded-2xl border border-slate-200/90 shadow-xs hover:shadow-sm transition border-t-4 border-t-rose-500">
            <div class="flex items-center justify-between">
              <span class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Testing Alerts</span>
              <span class="w-9 h-9 rounded-xl bg-rose-50 text-rose-700 flex items-center justify-center border border-rose-100">
                <i data-lucide="bell-ring" class="w-4 h-4"></i>
              </span>
            </div>
            <p class="text-2xl sm:text-[26px] font-bold text-slate-900 mt-2.5 tracking-tight">
              <?= (int)$kpi_alerts ?>
            </p>
            <p class="text-xs text-slate-500 mt-1.5">
              Pending viability / field actions
            </p>
          </div>
        </div>

        <!-- GIS Map & Ecosystem Chart -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
          <div class="lg:col-span-8 bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden flex flex-col">
            <div class="px-5 py-4 border-b border-slate-100 flex flex-wrap items-center justify-between gap-3">
              <div>
                <h2 class="text-sm font-bold text-slate-900">Labo 52-Barangay Rice Ecosystem Map</h2>
                <p class="text-xs text-slate-500 mt-0.5">Click any barangay marker to inspect irrigated/rainfed hectares and seed releases</p>
              </div>
              <div class="flex flex-wrap items-center gap-3 text-xs font-medium text-slate-600 bg-slate-50 px-3 py-1.5 rounded-lg border border-slate-200/70">
                <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-full bg-emerald-600"></span> Irrigated</span>
                <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-full bg-amber-500"></span> Rainfed-Lowland</span>
                <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-full bg-sky-600"></span> Rainfed-Upland</span>
              </div>
            </div>
            <div id="laboMap" class="h-[480px] w-full z-10 flex-1"></div>
          </div>

          <div class="lg:col-span-4 bg-white rounded-2xl border border-slate-200/90 shadow-xs p-5 flex flex-col justify-between">
            <div>
              <div class="flex items-center justify-between mb-1">
                <h2 class="text-sm font-bold text-slate-900">Municipal Ecosystem Breakdown</h2>
                <span class="text-[11px] font-semibold text-emerald-700 bg-emerald-50 px-2 py-0.5 rounded-md border border-emerald-200/70"><?= number_format($eco_total, 2) ?> ha</span>
              </div>
              <p class="text-xs text-slate-500 mb-4">Distribution of rice land by water regime</p>
              <div class="h-52 relative">
                <canvas id="ecosystemChart"></canvas>
              </div>
            </div>

            <div class="mt-5 pt-4 border-t border-slate-100 space-y-3 text-xs">
              <div>
                <div class="flex justify-between mb-1">
                  <span class="font-medium text-slate-600 flex items-center gap-1.5"><span class="w-2 h-2 rounded-full bg-emerald-600"></span>Irrigated Area</span>
                  <span class="font-bold text-slate-900"><?= number_format($eco_irr, 2) ?> ha <span class="text-emerald-700 font-semibold">(<?= $pct($eco_irr) ?>%)</span></span>
                </div>
                <div class="w-full h-1.5 bg-slate-100 rounded-full overflow-hidden">
                  <div class="h-full bg-emerald-600 rounded-full" style="width: <?= $pct($eco_irr) ?>%"></div>
                </div>
              </div>

              <div>
                <div class="flex justify-between mb-1">
                  <span class="font-medium text-slate-600 flex items-center gap-1.5"><span class="w-2 h-2 rounded-full bg-sky-600"></span>Rainfed-Upland Area</span>
                  <span class="font-bold text-slate-900"><?= number_format($eco_upl, 2) ?> ha <span class="text-sky-700 font-semibold">(<?= $pct($eco_upl) ?>%)</span></span>
                </div>
                <div class="w-full h-1.5 bg-slate-100 rounded-full overflow-hidden">
                  <div class="h-full bg-sky-600 rounded-full" style="width: <?= $pct($eco_upl) ?>%"></div>
                </div>
              </div>

              <div>
                <div class="flex justify-between mb-1">
                  <span class="font-medium text-slate-600 flex items-center gap-1.5"><span class="w-2 h-2 rounded-full bg-amber-500"></span>Rainfed-Lowland Area</span>
                  <span class="font-bold text-slate-900"><?= number_format($eco_low, 2) ?> ha <span class="text-amber-700 font-semibold">(<?= $pct($eco_low) ?>%)</span></span>
                </div>
                <div class="w-full h-1.5 bg-slate-100 rounded-full overflow-hidden">
                  <div class="h-full bg-amber-500 rounded-full" style="width: <?= $pct($eco_low) ?>%"></div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </section>

      <!-- =====================================================================
           TAB 2: SEED INVENTORY, LOT TRACEABILITY & VIABILITY CONTROL
      ====================================================================== -->
      <section id="tab-inventory" class="tab-panel space-y-6">
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
          <!-- Receive Seed Lot Form -->
          <div class="lg:col-span-4 bg-white p-5 rounded-2xl border border-slate-200/90 shadow-xs">
            <h2 class="text-sm font-bold text-slate-900 mb-4 flex items-center gap-2">
              <i data-lucide="package-plus" class="w-4 h-4 text-emerald-700"></i>
              <span>Log Incoming Seed Lot</span>
            </h2>
            <form method="POST" class="space-y-3 text-sm">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="action" value="add_seed_lot">
              <div>
                <label class="block text-xs font-semibold text-slate-600 mb-1">Palay Variety</label>
                <select name="variety_id" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                  <?php foreach ($varieties_list as $v): ?>
                    <option value="<?= (int)$v['id'] ?>"><?= htmlspecialchars($v['variety_name']) ?> (<?= htmlspecialchars($v['seed_type']) ?> - ₱<?= number_format((float)$v['unit_cost_php'], 0) ?>)</option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-600 mb-1">Official Lot Number</label>
                <input type="text" name="lot_number" required placeholder="e.g., LOT-S6003-2026-099" class="w-full px-3 py-2 border border-slate-300 rounded-lg uppercase bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-600 mb-1">Source / Supplier</label>
                <input type="text" name="source_supplier" required value="DA-RFO V Bicol" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
              </div>
              <div class="grid grid-cols-2 gap-3">
                <div>
                  <label class="block text-xs font-semibold text-slate-600 mb-1">Bags Received</label>
                  <input type="number" name="total_bags_received" min="1" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-600 mb-1">Initial Viability (%)</label>
                  <input type="number" step="0.01" min="0" max="100" name="viability_percentage" value="92.00" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                </div>
              </div>
              <div class="grid grid-cols-2 gap-3">
                <div>
                  <label class="block text-xs font-semibold text-slate-600 mb-1">Date Received</label>
                  <input type="date" name="date_received" value="<?= date('Y-m-d') ?>" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-600 mb-1">Last Tested Date</label>
                  <input type="date" name="last_tested_date" value="<?= date('Y-m-d') ?>" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                </div>
              </div>
              <button type="submit" class="w-full py-2.5 bg-emerald-800 hover:bg-emerald-900 text-white font-semibold rounded-lg shadow-2xs transition cursor-pointer">Save Seed Lot</button>
            </form>
          </div>

          <!-- Log Ragdoll Germination Test Form -->
          <div class="lg:col-span-4 bg-white p-5 rounded-2xl border border-slate-200/90 shadow-xs">
            <h2 class="text-sm font-bold text-slate-900 mb-4 flex items-center gap-2">
              <i data-lucide="flask-conical" class="w-4 h-4 text-amber-600"></i>
              <span>Record Viability / Germination Test</span>
            </h2>
            <form method="POST" class="space-y-3 text-sm">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="action" value="log_viability_test">
              <div>
                <label class="block text-xs font-semibold text-slate-600 mb-1">Select Seed Lot</label>
                <select name="seed_lot_id" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                  <?php foreach ($seed_lots_list as $sl): ?>
                    <option value="<?= (int)$sl['id'] ?>"><?= htmlspecialchars($sl['lot_number']) ?> — <?= htmlspecialchars($sl['variety_name']) ?> (<?= htmlspecialchars($sl['viability_status']) ?>)</option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="grid grid-cols-2 gap-3">
                <div>
                  <label class="block text-xs font-semibold text-slate-600 mb-1">Test Date</label>
                  <input type="date" name="test_date" value="<?= date('Y-m-d') ?>" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-600 mb-1">Germination (%)</label>
                  <input type="number" step="0.01" min="0" max="100" name="germination_rate" required placeholder=">= 85% Pass" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                </div>
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-600 mb-1">Test Remarks</label>
                <textarea name="notes" rows="3" placeholder="Ragdoll test result notes..." class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700"></textarea>
              </div>
              <button type="submit" class="w-full py-2.5 bg-amber-600 hover:bg-amber-700 text-white font-semibold rounded-lg shadow-2xs transition cursor-pointer">Submit Test Result</button>
            </form>
          </div>

          <!-- Recent Viability Test History -->
          <div class="lg:col-span-4 bg-white p-5 rounded-2xl border border-slate-200/90 shadow-xs flex flex-col">
            <h2 class="text-sm font-bold text-slate-900 mb-3 flex items-center gap-2">
              <i data-lucide="history" class="w-4 h-4 text-slate-600"></i>
              <span>Recent Viability Test Logs</span>
            </h2>
            <div class="flex-1 overflow-y-auto space-y-2.5 max-h-[340px] pr-1">
              <?php if (empty($viability_logs)): ?>
                <p class="text-xs text-slate-400 py-8 text-center">No retesting logs recorded yet.</p>
              <?php else: foreach ($viability_logs as $vl): ?>
                <div class="p-3 rounded-xl border border-slate-200/80 bg-slate-50/70 text-xs space-y-1">
                  <div class="flex justify-between font-bold text-slate-800">
                    <span><?= htmlspecialchars($vl['lot_number']) ?></span>
                    <span class="<?= str_contains($vl['result_status'], 'Passed') ? 'text-emerald-700' : 'text-red-600' ?>"><?= htmlspecialchars((string)$vl['germination_rate']) ?>%</span>
                  </div>
                  <p class="text-slate-600"><?= htmlspecialchars($vl['variety_name']) ?> &bull; <?= htmlspecialchars((string)$vl['test_date']) ?></p>
                  <p class="text-slate-400">Tested by: <?= htmlspecialchars($vl['tester_name']) ?></p>
                </div>
              <?php endforeach; endif; ?>
            </div>
          </div>
        </div>

        <!-- Seed Lots Inventory & Admin Override Table -->
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
          <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
            <h2 class="text-sm font-bold text-slate-900">Seed Lot Inventory &amp; Viability Control</h2>
            <span class="text-xs font-medium text-emerald-800 bg-emerald-50 px-2.5 py-1 rounded-full border border-emerald-200/70">Threshold: &ge;85% Viable</span>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
              <thead class="bg-slate-50/90 text-slate-600 uppercase border-b border-slate-200/80 text-[11px] tracking-wider">
                <tr>
                  <th class="py-3 px-4">Lot Number</th>
                  <th class="py-3 px-4">Variety</th>
                  <th class="py-3 px-4">Available / Total</th>
                  <th class="py-3 px-4">Unit Cost</th>
                  <th class="py-3 px-4">Next Test Due</th>
                  <th class="py-3 px-4">Viability</th>
                  <th class="py-3 px-4">Status</th>
                  <th class="py-3 px-4">Admin Override</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <?php foreach ($seed_lots_list as $sl):
                  $badge = match($sl['viability_status']) {
                    'Viable' => 'bg-emerald-100 text-emerald-800 border border-emerald-200',
                    'Needs Retesting' => 'bg-amber-100 text-amber-800 border border-amber-200',
                    default => 'bg-red-100 text-red-800 border border-red-200'
                  };
                ?>
                <tr class="hover:bg-slate-50/80 transition">
                  <td class="py-3 px-4 font-bold text-slate-900"><?= htmlspecialchars($sl['lot_number']) ?></td>
                  <td class="py-3 px-4"><?= htmlspecialchars($sl['variety_name']) ?> <span class="text-slate-400">(<?= htmlspecialchars($sl['seed_type']) ?>)</span></td>
                  <td class="py-3 px-4 font-semibold"><?= (int)$sl['available_bags'] ?> / <?= (int)$sl['total_bags_received'] ?> bags</td>
                  <td class="py-3 px-4">₱<?= number_format((float)$sl['unit_cost_php'], 2) ?></td>
                  <td class="py-3 px-4"><?= htmlspecialchars((string)$sl['next_test_due_date']) ?></td>
                  <td class="py-3 px-4 font-bold"><?= htmlspecialchars((string)$sl['viability_percentage']) ?>%</td>
                  <td class="py-3 px-4"><span class="px-2 py-0.5 rounded-full font-semibold <?= $badge ?>"><?= htmlspecialchars($sl['viability_status']) ?></span></td>
                  <td class="py-3 px-4">
                    <form method="POST" class="flex items-center gap-1.5">
                      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                      <input type="hidden" name="action" value="override_lot_status">
                      <input type="hidden" name="seed_lot_id" value="<?= (int)$sl['id'] ?>">
                      <select name="viability_status" class="border border-slate-300 rounded-lg px-2 py-1 text-xs bg-white">
                        <option value="Viable" <?= $sl['viability_status']==='Viable'?'selected':'' ?>>Viable</option>
                        <option value="Needs Retesting" <?= $sl['viability_status']==='Needs Retesting'?'selected':'' ?>>Needs Retesting</option>
                        <option value="Quarantined" <?= $sl['viability_status']==='Quarantined'?'selected':'' ?>>Quarantined</option>
                        <option value="Expired" <?= $sl['viability_status']==='Expired'?'selected':'' ?>>Expired</option>
                      </select>
                      <button type="submit" class="px-2.5 py-1 bg-slate-800 text-white font-medium rounded-lg hover:bg-slate-900 transition cursor-pointer">Set</button>
                    </form>
                  </td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- =====================================================================
           TAB 3: ECOSYSTEM-BASED RECOMMENDATION & DISTRIBUTION MANAGEMENT
      ====================================================================== -->
      <section id="tab-distribution" class="tab-panel space-y-6">
        <?php
          $defaultSeason = ((int)date('n') >= 5 && (int)date('n') <= 10) ? 'Wet Season' : 'Dry Season';
          $viableLotsOnly = array_values(array_filter(
              $seed_lots_list,
              fn($sl) => $sl['viability_status'] === 'Viable' && (int)$sl['available_bags'] > 0
          ));
        ?>

        <!-- OFFICIAL RELEASE ACKNOWLEDGMENT / RECEIPT SUMMARY (SHOWN RIGHT AFTER RELEASE) -->
        <?php if ($last_release_receipt): ?>
          <div id="releaseReceiptCard" class="bg-white rounded-2xl border-2 border-emerald-600 shadow-md overflow-hidden">
            <div class="bg-[#052e23] text-white px-5 py-3.5 flex flex-wrap items-center justify-between gap-3">
              <div class="flex items-center gap-2.5">
                <span class="w-8 h-8 rounded-lg bg-emerald-500/20 border border-emerald-400/30 flex items-center justify-center text-amber-300">
                  <i data-lucide="receipt" class="w-4 h-4"></i>
                </span>
                <div>
                  <p class="text-xs font-bold uppercase tracking-wider text-amber-300">Official Seed Release Acknowledgment Slip</p>
                  <p class="text-[11px] text-emerald-200/85">OMAg Labo, Camarines Norte &bull; Reference: <strong><?= htmlspecialchars($last_release_receipt['distribution_code']) ?></strong></p>
                </div>
              </div>
              <div class="no-print flex items-center gap-2">
                <button type="button" onclick="printReleaseReceipt()" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-amber-400 hover:bg-amber-300 text-emerald-950 text-xs font-bold transition cursor-pointer">
                  <i data-lucide="printer" class="w-3.5 h-3.5"></i>
                  <span>Print Release Slip</span>
                </button>
                <button type="button" onclick="document.getElementById('releaseReceiptCard').remove()" class="px-2.5 py-1.5 rounded-lg bg-white/10 hover:bg-white/20 text-white text-xs font-medium transition cursor-pointer">
                  Close
                </button>
              </div>
            </div>

            <div class="p-5 grid grid-cols-1 md:grid-cols-3 gap-4 text-xs bg-emerald-50/30">
              <div class="bg-white p-3.5 rounded-xl border border-slate-200/80 space-y-1">
                <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Beneficiary Farmer</p>
                <p class="text-sm font-bold text-slate-900"><?= htmlspecialchars($last_release_receipt['farmer_name']) ?></p>
                <p class="text-slate-600">RSBSA: <strong><?= htmlspecialchars($last_release_receipt['rsbsa_number']) ?></strong></p>
                <p class="text-slate-600">Barangay: <strong><?= htmlspecialchars($last_release_receipt['barangay_name']) ?></strong> (<?= htmlspecialchars($last_release_receipt['ecosystem_type']) ?> &bull; <?= number_format($last_release_receipt['farm_area_ha'], 2) ?> ha)</p>
              </div>

              <div class="bg-white p-3.5 rounded-xl border border-slate-200/80 space-y-1">
                <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Seed Lot &amp; Traceability</p>
                <p class="text-sm font-bold text-emerald-800"><?= htmlspecialchars($last_release_receipt['lot_number']) ?></p>
                <p class="text-slate-600">Variety: <strong><?= htmlspecialchars($last_release_receipt['variety_name']) ?></strong> (<?= htmlspecialchars($last_release_receipt['seed_type']) ?>)</p>
                <p class="text-slate-600">Verified Viability: <strong><?= number_format($last_release_receipt['viability_pct'], 2) ?>%</strong> &bull; <?= htmlspecialchars($last_release_receipt['cropping_season']) ?> <?= (int)$last_release_receipt['cropping_year'] ?></p>
              </div>

              <div class="bg-white p-3.5 rounded-xl border border-slate-200/80 space-y-1">
                <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Allocation &amp; Valuation</p>
                <p class="text-sm font-bold text-slate-900"><?= (int)$last_release_receipt['bags_released'] ?> Bags (<?= number_format($last_release_receipt['total_weight_kg'], 2) ?> kg)</p>
                <p class="text-slate-600">Subsidy Value: <strong class="text-emerald-800">₱<?= number_format($last_release_receipt['total_value_php'], 2) ?></strong></p>
                <p class="text-slate-500">Released by: <?= htmlspecialchars($last_release_receipt['released_by']) ?> on <?= htmlspecialchars($last_release_receipt['date_distributed']) ?></p>
              </div>
            </div>
          </div>
        <?php endif; ?>

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
          <!-- LEFT: SMART ECOSYSTEM RECOMMENDATION ENGINE -->
          <div class="lg:col-span-5 bg-white p-5 rounded-2xl border border-slate-200/90 shadow-xs space-y-4">
            <div class="flex items-center justify-between gap-2">
              <div class="flex items-center gap-2.5">
                <span class="w-9 h-9 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center border border-emerald-100">
                  <i data-lucide="sparkles" class="w-4 h-4"></i>
                </span>
                <div>
                  <h2 class="text-sm font-bold text-slate-900">Ecosystem Seed Recommendation Engine</h2>
                  <p class="text-xs text-slate-500">Synced with farmer parcel &amp; barangay profile</p>
                </div>
              </div>
              <span id="syncStatusPill" class="hidden px-2 py-0.5 text-[10px] font-bold uppercase rounded-full bg-emerald-100 text-emerald-800 border border-emerald-200">
                Synced to Farmer
              </span>
            </div>

            <div>
              <label for="recBarangaySelect" class="block text-xs font-semibold text-slate-600 mb-1">Target Barangay (52 Barangays)</label>
              <select id="recBarangaySelect" onchange="updateRecommendation(false); onFarmerOrLotChange();" class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                <?php foreach ($barangays_list as $b): ?>
                  <option value="<?= (int)$b['id'] ?>"
                    data-name="<?= htmlspecialchars($b['name']) ?>"
                    data-irr="<?= (float)$b['irrigated_ha'] ?>"
                    data-low="<?= (float)$b['rainfed_lowland_ha'] ?>"
                    data-upl="<?= (float)$b['rainfed_upland_ha'] ?>"
                    data-dom="<?= htmlspecialchars($b['dominant_ecosystem']) ?>">
                    #<?= (int)$b['brgy_number'] ?> — <?= htmlspecialchars($b['name']) ?> (<?= htmlspecialchars($b['dominant_ecosystem']) ?>)
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div id="recResultBox" class="p-4 rounded-xl bg-slate-50/80 border border-slate-200/80 space-y-3 text-xs">
              <!-- Populated dynamically by JS -->
            </div>
          </div>

          <!-- RIGHT: RELEASE SEED DISTRIBUTION FORM -->
          <div class="lg:col-span-7 bg-white p-5 rounded-2xl border border-slate-200/90 shadow-xs space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                <i data-lucide="send" class="w-4 h-4 text-emerald-700"></i>
                <span>Record Seed Distribution Release</span>
              </h2>
              <div class="flex items-center gap-1.5">
                <span class="px-2 py-0.5 text-[11px] font-semibold rounded-md bg-emerald-50 text-emerald-800 border border-emerald-200/80">
                  FIFO Priority Active
                </span>
                <span class="px-2 py-0.5 text-[11px] font-medium rounded-md bg-slate-100 text-slate-600">
                  &ge;85% Viable Only
                </span>
              </div>
            </div>

            <form method="POST" id="distributionForm" class="grid grid-cols-1 sm:grid-cols-2 gap-3.5 text-sm">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="action" value="create_distribution">
              <input type="hidden" name="active_tab" value="distribution">

              <!-- Farmer Selection + Quick Search -->
              <div class="sm:col-span-2 space-y-1.5">
                <div class="flex items-center justify-between">
                  <label for="distFarmerSelect" class="block text-xs font-semibold text-slate-600">RSBSA Registered Farmer (Active)</label>
                  <input type="text"
                         id="farmerQuickFilter"
                         oninput="filterFarmerOptions()"
                         placeholder="Quick filter farmer name or RSBSA..."
                         class="w-56 px-2.5 py-1 text-xs border border-slate-200 rounded-md bg-slate-50/70 focus:bg-white focus:outline-none focus:border-emerald-700">
                </div>
                <select name="farmer_id" id="distFarmerSelect" onchange="onFarmerSelected()" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                  <option value="">-- Select Registered Farmer --</option>
                  <?php foreach ($active_farmers_list as $f): ?>
                    <option value="<?= (int)$f['id'] ?>"
                            data-brgy-id="<?= (int)$f['barangay_id'] ?>"
                            data-brgy-name="<?= htmlspecialchars($f['barangay_name']) ?>"
                            data-eco="<?= htmlspecialchars($f['ecosystem_type']) ?>"
                            data-area="<?= (float)$f['farm_area_ha'] ?>">
                      <?= htmlspecialchars($f['rsbsa_number']) ?> — <?= htmlspecialchars($f['last_name'] . ', ' . $f['first_name']) ?> (<?= htmlspecialchars($f['barangay_name']) ?> | <?= htmlspecialchars($f['ecosystem_type']) ?> | <?= number_format((float)$f['farm_area_ha'], 2) ?> ha)
                    </option>
                  <?php endforeach; ?>
                </select>

                <!-- Synced Farmer Allocation & Cap Guidance Banner -->
                <div id="farmerContextBanner" class="hidden p-3 rounded-xl bg-emerald-50/70 border border-emerald-200/90 text-xs text-emerald-950 space-y-1.5">
                  <div class="flex flex-wrap items-center justify-between gap-2">
                    <span id="farmerContextText"></span>
                    <button type="button" onclick="applyRecommendedBagCap()" class="px-2.5 py-1 rounded-md bg-emerald-800 hover:bg-emerald-900 text-white text-[11px] font-semibold transition cursor-pointer">
                      Apply Suggested Bags
                    </button>
                  </div>
                  <p id="bagCapGuidanceText" class="text-[11px] text-emerald-800"></p>
                </div>
              </div>

              <!-- Viable Seed Lot Selection + Quick Lot Filter -->
              <div class="sm:col-span-2 space-y-1.5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <label for="distLotSelect" class="block text-xs font-semibold text-slate-600">Viable Seed Lot (Ordered by Earliest Retest Due / FIFO)</label>
                  <div class="flex items-center gap-2 text-[11px]">
                    <label class="inline-flex items-center gap-1.5 text-slate-600 font-medium cursor-pointer select-none">
                      <input type="checkbox" id="recommendedLotsOnlyToggle" onchange="filterLotOptions()" class="rounded border-slate-300 text-emerald-700 focus:ring-emerald-600/30">
                      <span>Recommended varieties only</span>
                    </label>
                    <input type="text"
                           id="lotQuickFilter"
                           oninput="filterLotOptions()"
                           placeholder="Filter lot or variety..."
                           class="w-40 px-2 py-1 text-xs border border-slate-200 rounded-md bg-slate-50/70 focus:bg-white focus:outline-none focus:border-emerald-700">
                  </div>
                </div>

                <select name="seed_lot_id" id="distLotSelect" onchange="onFarmerOrLotChange()" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                  <?php if (empty($viableLotsOnly)): ?>
                    <option value="">No viable seed lots currently in stock</option>
                  <?php else: foreach ($viableLotsOnly as $idx => $sl):
                    $fifoTag = ($idx === 0) ? '[FIFO FIRST] ' : '';
                  ?>
                    <option value="<?= (int)$sl['id'] ?>"
                            data-avail="<?= (int)$sl['available_bags'] ?>"
                            data-weight="<?= (float)$sl['bag_weight_kg'] ?>"
                            data-cost="<?= (float)$sl['unit_cost_php'] ?>"
                            data-variety="<?= htmlspecialchars($sl['variety_name']) ?>"
                            data-seed-type="<?= htmlspecialchars($sl['seed_type']) ?>"
                            data-viab="<?= (float)$sl['viability_percentage'] ?>"
                            data-due="<?= htmlspecialchars((string)$sl['next_test_due_date']) ?>"
                            data-fifo="<?= $idx === 0 ? '1' : '0' ?>">
                      <?= $fifoTag ?><?= htmlspecialchars($sl['lot_number']) ?> — <?= htmlspecialchars($sl['variety_name']) ?> (<?= (int)$sl['available_bags'] ?> bags &bull; <?= (float)$sl['bag_weight_kg'] ?>kg &bull; <?= number_format((float)$sl['viability_percentage'], 1) ?>% germ. &bull; Due <?= htmlspecialchars((string)$sl['next_test_due_date']) ?>)
                    </option>
                  <?php endforeach; endif; ?>
                </select>

                <!-- Lot FIFO / Viability & Ecosystem Suitability Feedback -->
                <div id="lotMetaStrip" class="flex flex-wrap items-center justify-between gap-2 text-[11px] text-slate-500 px-1"></div>
                <p id="suitabilityWarning" class="hidden text-xs font-medium text-amber-900 bg-amber-50 border border-amber-300 rounded-lg px-3 py-2"></p>
                <p id="capOverWarning" class="hidden text-xs font-medium text-rose-800 bg-rose-50 border border-rose-200 rounded-lg px-3 py-2"></p>
              </div>

              <div>
                <label for="bagsReleasedInput" class="block text-xs font-semibold text-slate-600 mb-1">Bags to Release</label>
                <input type="number" name="bags_released" id="bagsReleasedInput" oninput="onFarmerOrLotChange()" min="1" value="2" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
              </div>

              <div>
                <label for="dateDistributedInput" class="block text-xs font-semibold text-slate-600 mb-1">Date Distributed</label>
                <input type="date" name="date_distributed" id="dateDistributedInput" value="<?= date('Y-m-d') ?>" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
              </div>

              <div>
                <label for="croppingSeasonSelect" class="block text-xs font-semibold text-slate-600 mb-1">
                  Cropping Season <span class="text-[10px] font-normal text-emerald-700">(Auto-detected)</span>
                </label>
                <select name="cropping_season" id="croppingSeasonSelect" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                  <option value="Wet Season" <?= $defaultSeason === 'Wet Season' ? 'selected' : '' ?>>Wet Season (May – Oct)</option>
                  <option value="Dry Season" <?= $defaultSeason === 'Dry Season' ? 'selected' : '' ?>>Dry Season (Nov – Apr)</option>
                </select>
              </div>

              <div>
                <label for="croppingYearInput" class="block text-xs font-semibold text-slate-600 mb-1">Cropping Year</label>
                <input type="number" name="cropping_year" id="croppingYearInput" value="<?= date('Y') ?>" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
              </div>

              <!-- Live Release Valuation & Stock Summary Strip -->
              <div class="sm:col-span-2 p-3.5 rounded-xl bg-slate-50 border border-slate-200/90 grid grid-cols-3 gap-2 text-xs">
                <div>
                  <span class="block text-[10px] uppercase tracking-wider text-slate-400 font-semibold">Total Weight</span>
                  <strong id="estWeightText" class="text-sm text-slate-900">0.00 kg</strong>
                </div>
                <div>
                  <span class="block text-[10px] uppercase tracking-wider text-slate-400 font-semibold">Subsidy Value</span>
                  <strong id="estValueText" class="text-sm text-emerald-800">₱0.00</strong>
                </div>
                <div>
                  <span class="block text-[10px] uppercase tracking-wider text-slate-400 font-semibold">Remaining Stock</span>
                  <strong id="remStockText" class="text-sm text-slate-900">—</strong>
                </div>
              </div>

              <div class="sm:col-span-2 pt-1">
                <button type="submit" id="releaseSubmitBtn" class="w-full py-2.5 bg-emerald-800 hover:bg-emerald-900 disabled:opacity-45 disabled:cursor-not-allowed text-white font-semibold rounded-lg shadow-2xs transition cursor-pointer">
                  Confirm &amp; Release Seeds
                </button>
              </div>
            </form>
          </div>
        </div>
      </section>

      <!-- =====================================================================
           TAB 4: LOT NUMBER & BARANGAY TRACEABILITY
      ====================================================================== -->
      <section id="tab-traceability" class="tab-panel space-y-4">
        <?php
          $traceBarangays = array_values(array_unique(array_filter(array_map(
              fn($d) => $d['barangay_name'] ?? '',
              $distributions_list
          ))));
          sort($traceBarangays);

          $traceVarieties = array_values(array_unique(array_filter(array_map(
              fn($d) => $d['variety_name'] ?? '',
              $distributions_list
          ))));
          sort($traceVarieties);

          $lotLookupMap = [];
          foreach ($seed_lots_list as $sl) {
              $lotLookupMap[$sl['lot_number']] = [
                  'lot_number'           => $sl['lot_number'],
                  'variety_name'         => $sl['variety_name'],
                  'seed_type'            => $sl['seed_type'],
                  'source_supplier'      => $sl['source_supplier'] ?? 'DA-RFO V',
                  'total_bags_received'  => (int)($sl['total_bags_received'] ?? 0),
                  'available_bags'       => (int)($sl['available_bags'] ?? 0),
                  'bag_weight_kg'        => (float)($sl['bag_weight_kg'] ?? 20),
                  'unit_cost_php'        => (float)($sl['unit_cost_php'] ?? 0),
                  'viability_percentage' => (float)($sl['viability_percentage'] ?? 0),
                  'viability_status'     => $sl['viability_status'] ?? 'Viable',
                  'date_received'        => $sl['date_received'] ?? '',
                  'last_tested_date'     => $sl['last_tested_date'] ?? '',
                  'next_test_due_date'   => $sl['next_test_due_date'] ?? '',
              ];
          }
        ?>

        <!-- Header & Multi-Facet Filter Bar -->
        <div class="bg-white p-4 rounded-2xl border border-slate-200/90 shadow-xs space-y-3">
          <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
              <h2 class="text-sm font-bold text-slate-900">End-to-End Seed Lot Traceability</h2>
              <p class="text-xs text-slate-500">Trace seed lots from source &amp; viability status to RSBSA farmer releases across Labo's 52 barangays</p>
            </div>
            <div class="flex items-center gap-2">
              <button type="button"
                      onclick="exportTraceabilityCsv()"
                      class="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-lg border border-slate-300 bg-white hover:bg-slate-50 text-slate-700 transition cursor-pointer">
                <i data-lucide="download" class="w-3.5 h-3.5 text-emerald-700"></i>
                <span>Export CSV</span>
              </button>
              <button type="button"
                      onclick="resetTraceFilters()"
                      class="px-3 py-1.5 text-xs font-medium rounded-lg border border-slate-200 text-slate-600 hover:bg-slate-50 transition cursor-pointer">
                Reset
              </button>
            </div>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-12 gap-2.5 pt-2 border-t border-slate-100 text-xs">
            <div class="sm:col-span-5">
              <input type="text"
                     id="traceSearch"
                     oninput="filterTraceTable()"
                     placeholder="Search Release Code, Lot #, Barangay, Farmer, or RSBSA..."
                     class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/70 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
            </div>
            <div class="sm:col-span-3">
              <select id="traceBarangayFilter"
                      onchange="filterTraceTable()"
                      class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/70 text-slate-700 font-medium focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                <option value="ALL">All Barangays</option>
                <?php foreach ($traceBarangays as $tb): ?>
                  <option value="<?= htmlspecialchars(strtolower($tb)) ?>"><?= htmlspecialchars($tb) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="sm:col-span-2">
              <select id="traceVarietyFilter"
                      onchange="filterTraceTable()"
                      class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/70 text-slate-700 font-medium focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                <option value="ALL">All Varieties</option>
                <?php foreach ($traceVarieties as $tv): ?>
                  <option value="<?= htmlspecialchars(strtolower($tv)) ?>"><?= htmlspecialchars($tv) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="sm:col-span-2">
              <select id="traceSeasonFilter"
                      onchange="filterTraceTable()"
                      class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/70 text-slate-700 font-medium focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                <option value="ALL">All Seasons</option>
                <option value="wet season">Wet Season</option>
                <option value="dry season">Dry Season</option>
              </select>
            </div>
          </div>
        </div>

        <!-- Live Totals Strip for Filtered Rows -->
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
          <div class="bg-white px-4 py-3 rounded-xl border border-slate-200/90 shadow-2xs">
            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Matching Releases</span>
            <p id="traceCountSummary" class="text-base font-bold text-slate-900 mt-0.5">0</p>
          </div>
          <div class="bg-white px-4 py-3 rounded-xl border border-slate-200/90 shadow-2xs">
            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Total Bags Released</span>
            <p id="traceBagsSummary" class="text-base font-bold text-emerald-800 mt-0.5">0 bags</p>
          </div>
          <div class="bg-white px-4 py-3 rounded-xl border border-slate-200/90 shadow-2xs">
            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Total Seed Weight</span>
            <p id="traceWeightSummary" class="text-base font-bold text-slate-900 mt-0.5">0.00 kg</p>
          </div>
          <div class="bg-white px-4 py-3 rounded-xl border border-slate-200/90 shadow-2xs">
            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Total Subsidy Value</span>
            <p id="traceValueSummary" class="text-base font-bold text-emerald-800 mt-0.5">₱0.00</p>
          </div>
        </div>

        <!-- Traceability Table -->
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
          <div class="overflow-x-auto">
            <table id="traceTable" class="w-full text-left text-xs">
              <thead class="bg-slate-50/90 text-slate-600 uppercase border-b border-slate-200/80 text-[11px] tracking-wider">
                <tr>
                  <th class="py-3 px-4">Release &amp; Season</th>
                  <th class="py-3 px-4">Lot Number</th>
                  <th class="py-3 px-4">Variety</th>
                  <th class="py-3 px-4">Barangay</th>
                  <th class="py-3 px-4">RSBSA Farmer</th>
                  <th class="py-3 px-4">Bags / Weight</th>
                  <th class="py-3 px-4 text-right">Value (PHP)</th>
                  <th class="py-3 px-4">Date &amp; Status</th>
                  <th class="py-3 px-4 text-right">Slip</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <?php if (empty($distributions_list)): ?>
                  <tr id="traceEmptyRow"><td colspan="9" class="py-8 text-center text-slate-400">No seed distributions recorded yet.</td></tr>
                <?php else: foreach ($distributions_list as $d):
                  $bagsVal    = (int)($d['bags_released'] ?? 0);
                  $weightVal  = (float)($d['total_weight_kg'] ?? 0);
                  $costVal    = (float)($d['total_financial_value_php'] ?? 0);
                  $seasonRaw  = (string)($d['cropping_season'] ?? '');
                  $seasonVal  = strtolower($seasonRaw);
                  $yearRaw    = (string)($d['cropping_year'] ?? '');
                  $statusRaw  = (string)($d['status'] ?? 'Released');
                  $brgyRaw    = (string)($d['barangay_name'] ?? '');
                  $brgyVal    = strtolower($brgyRaw);
                  $varRaw     = (string)($d['variety_name'] ?? '');
                  $varVal     = strtolower($varRaw);
                  $seedType   = (string)($d['seed_type'] ?? '');
                  $lotNumRaw  = (string)($d['lot_number'] ?? '');
                  $relCodeRaw = (string)($d['distribution_code'] ?? '');
                  $farmerRaw  = (string)($d['farmer_name'] ?? '');
                  $rsbsaRaw   = (string)($d['rsbsa_number'] ?? '');
                  $dateRaw    = (string)($d['date_distributed'] ?? '');

                  $statusBadge = match($statusRaw) {
                    'Released'  => 'bg-emerald-100 text-emerald-800 border border-emerald-200',
                    'Cancelled' => 'bg-rose-100 text-rose-800 border border-rose-200',
                    default     => 'bg-slate-100 text-slate-700 border border-slate-200'
                  };

                  $rowPayloadJson = htmlspecialchars(json_encode([
                    'release_code' => $relCodeRaw,
                    'lot_number'   => $lotNumRaw,
                    'variety'      => $varRaw,
                    'seed_type'    => $seedType,
                    'barangay'     => $brgyRaw,
                    'farmer'       => $farmerRaw,
                    'rsbsa'        => $rsbsaRaw,
                    'bags'         => $bagsVal,
                    'weight_kg'    => $weightVal,
                    'value_php'    => $costVal,
                    'season'       => trim($seasonRaw . ' ' . $yearRaw),
                    'date'         => $dateRaw,
                    'status'       => $statusRaw,
                  ]), ENT_QUOTES, 'UTF-8');
                ?>
                  <tr class="trace-row hover:bg-slate-50/80 transition"
                      data-bags="<?= $bagsVal ?>"
                      data-weight="<?= $weightVal ?>"
                      data-cost="<?= $costVal ?>"
                      data-barangay="<?= htmlspecialchars($brgyVal, ENT_QUOTES, 'UTF-8') ?>"
                      data-variety="<?= htmlspecialchars($varVal, ENT_QUOTES, 'UTF-8') ?>"
                      data-season="<?= htmlspecialchars($seasonVal, ENT_QUOTES, 'UTF-8') ?>"
                      data-release-code="<?= htmlspecialchars($relCodeRaw, ENT_QUOTES, 'UTF-8') ?>"
                      data-lot-number="<?= htmlspecialchars($lotNumRaw, ENT_QUOTES, 'UTF-8') ?>"
                      data-farmer="<?= htmlspecialchars($farmerRaw, ENT_QUOTES, 'UTF-8') ?>"
                      data-rsbsa="<?= htmlspecialchars($rsbsaRaw, ENT_QUOTES, 'UTF-8') ?>"
                      data-season-label="<?= htmlspecialchars(trim($seasonRaw . ' ' . $yearRaw), ENT_QUOTES, 'UTF-8') ?>"
                      data-status="<?= htmlspecialchars($statusRaw, ENT_QUOTES, 'UTF-8') ?>"
                      data-date="<?= htmlspecialchars($dateRaw, ENT_QUOTES, 'UTF-8') ?>">
                    <td class="py-3 px-4 font-bold text-emerald-800 whitespace-nowrap">
                      <?= htmlspecialchars($relCodeRaw) ?>
                      <?php if ($seasonRaw !== '' || $yearRaw !== ''): ?>
                        <span class="block text-[10px] font-semibold text-slate-500"><?= htmlspecialchars(trim($seasonRaw . ' ' . $yearRaw)) ?></span>
                      <?php endif; ?>
                    </td>
                    <td class="py-3 px-4 font-semibold whitespace-nowrap">
                      <button type="button"
                              data-lot="<?= htmlspecialchars($lotNumRaw, ENT_QUOTES, 'UTF-8') ?>"
                              onclick="openLotTraceModal(this.dataset.lot)"
                              title="Inspect Lot Chain-of-Custody & Viability"
                              class="inline-flex items-center gap-1 text-slate-900 hover:text-emerald-800 underline decoration-slate-300 hover:decoration-emerald-700 cursor-pointer">
                        <span><?= htmlspecialchars($lotNumRaw) ?></span>
                        <i data-lucide="arrow-up-right" class="w-3 h-3 text-slate-400"></i>
                      </button>
                    </td>
                    <td class="py-3 px-4">
                      <span class="font-medium text-slate-800"><?= htmlspecialchars($varRaw) ?></span>
                      <?php if ($seedType !== ''): ?>
                        <span class="block text-[10px] text-slate-400"><?= htmlspecialchars($seedType) ?></span>
                      <?php endif; ?>
                    </td>
                    <td class="py-3 px-4 whitespace-nowrap font-medium text-slate-700"><?= htmlspecialchars($brgyRaw) ?></td>
                    <td class="py-3 px-4">
                      <span class="font-medium text-slate-800"><?= htmlspecialchars($farmerRaw) ?></span>
                      <span class="block text-[11px] text-slate-400"><?= htmlspecialchars($rsbsaRaw) ?></span>
                    </td>
                    <td class="py-3 px-4 whitespace-nowrap font-medium"><?= $bagsVal ?> bags <span class="text-slate-400">(<?= number_format($weightVal, 0) ?> kg)</span></td>
                    <td class="py-3 px-4 text-right font-semibold text-slate-900 whitespace-nowrap">₱<?= number_format($costVal, 2) ?></td>
                    <td class="py-3 px-4 whitespace-nowrap">
                      <span class="text-slate-700 block"><?= htmlspecialchars($dateRaw) ?></span>
                      <span class="inline-block mt-0.5 px-2 py-0.5 text-[10px] font-bold rounded-full <?= $statusBadge ?>"><?= htmlspecialchars($statusRaw) ?></span>
                    </td>
                    <td class="py-3 px-4 text-right whitespace-nowrap">
                      <button type="button"
                              onclick='printTraceRowSlip(<?= $rowPayloadJson ?>)'
                              title="Print Release Acknowledgment Slip"
                              class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-slate-300 bg-white hover:bg-emerald-50 hover:border-emerald-700 hover:text-emerald-900 text-slate-700 font-semibold transition cursor-pointer">
                        <i data-lucide="printer" class="w-3 h-3"></i>
                        <span>Slip</span>
                      </button>
                      <?php if ($statusRaw === 'Released'): ?>
                      <form method="POST" class="inline" onsubmit="return confirm('Cancel release <?= htmlspecialchars($relCodeRaw, ENT_QUOTES) ?>? The bags will be returned to the lot stock.')">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                        <input type="hidden" name="action" value="cancel_distribution">
                        <input type="hidden" name="distribution_id" value="<?= (int)$d['id'] ?>">
                        <button type="submit" title="Cancel release" class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-red-200 bg-white hover:bg-red-50 hover:border-red-500 text-red-700 font-semibold transition cursor-pointer">
                          <i data-lucide="undo-2" class="w-3 h-3"></i><span>Cancel</span>
                        </button>
                      </form>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- =====================================================================
           TAB 5: FARMER FEEDBACK & FIELD MONITORING REVIEW
      ====================================================================== -->
      <section id="tab-feedback" class="tab-panel space-y-6">
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
          <div class="lg:col-span-4 bg-white p-5 rounded-2xl border border-slate-200/90 shadow-xs">
            <h2 class="text-sm font-bold text-slate-900 mb-4">Log Farmer Field Feedback</h2>
            <form method="POST" class="space-y-3 text-sm">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="action" value="add_feedback">
              <div>
                <label class="block text-xs font-semibold text-slate-600 mb-1">Distribution Reference</label>
                <select name="distribution_id" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                  <?php foreach ($distributions_list as $d): if ($d['status'] === 'Cancelled') continue; ?>
                    <option value="<?= (int)$d['id'] ?>"><?= htmlspecialchars($d['distribution_code']) ?> — <?= htmlspecialchars($d['farmer_name']) ?> (<?= htmlspecialchars($d['lot_number']) ?>)</option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-600 mb-1">Field Germination Performance</label>
                <select name="field_germination_rating" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                  <option value="Excellent">Excellent</option>
                  <option value="Good" selected>Good</option>
                  <option value="Fair">Fair</option>
                  <option value="Poor">Poor (Triggers Alert)</option>
                </select>
              </div>
              <div class="grid grid-cols-2 gap-3">
                <div>
                  <label class="block text-xs font-semibold text-slate-600 mb-1">Crop Stage</label>
                  <select name="crop_stage" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50">
                    <option>Seedling</option><option>Vegetative</option><option>Reproductive</option><option>Ripening</option><option selected>Harvest</option>
                  </select>
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-600 mb-1">Observation Date</label>
                  <input type="date" name="observation_date" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50">
                </div>
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-600 mb-1">Harvest Yield (Cavans)</label>
                <input type="number" step="0.01" name="harvest_yield_cavans" placeholder="Optional" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-600 mb-1">Pest / Disease Observed</label>
                <input type="text" name="pest_disease_observed" placeholder="None / Tungro / Stem borer..." class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-600 mb-1">Field Notes</label>
                <textarea name="feedback_notes" rows="2" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700"></textarea>
              </div>
              <button type="submit" class="w-full py-2.5 bg-emerald-800 hover:bg-emerald-900 text-white font-semibold rounded-lg shadow-2xs transition cursor-pointer">Save Feedback</button>
            </form>
          </div>

          <div class="lg:col-span-8 bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
            <div class="px-5 py-4 border-b border-slate-100">
              <h2 class="text-sm font-bold text-slate-900">Field Monitoring &amp; Farmer Feedback Logs</h2>
            </div>
            <div class="overflow-x-auto">
              <table class="w-full text-left text-xs">
                <thead class="bg-slate-50/90 text-slate-600 uppercase border-b border-slate-200/80 text-[11px] tracking-wider">
                  <tr>
                    <th class="py-3 px-4">Farmer / Barangay</th>
                    <th class="py-3 px-4">Lot &amp; Variety</th>
                    <th class="py-3 px-4">Germination</th>
                    <th class="py-3 px-4">Yield (Cavans)</th>
                    <th class="py-3 px-4">Pest / Remarks</th>
                    <th class="py-3 px-4 text-right">Action</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                  <?php if (empty($feedbacks_list)): ?>
                    <tr><td colspan="6" class="py-8 text-center text-slate-400">No farmer feedback submitted yet.</td></tr>
                  <?php else: foreach ($feedbacks_list as $fb): ?>
                    <tr class="hover:bg-slate-50/80 transition">
                      <td class="py-3 px-4 font-semibold"><?= htmlspecialchars($fb['farmer_name']) ?><br><span class="text-slate-400 font-normal"><?= htmlspecialchars($fb['barangay_name']) ?></span></td>
                      <td class="py-3 px-4"><?= htmlspecialchars($fb['lot_number']) ?><br><span class="text-slate-500"><?= htmlspecialchars($fb['variety_name']) ?></span></td>
                      <td class="py-3 px-4"><span class="px-2 py-0.5 rounded-full font-semibold <?= $fb['field_germination_rating']==='Poor'?'bg-red-100 text-red-700':'bg-emerald-100 text-emerald-800' ?>"><?= htmlspecialchars($fb['field_germination_rating']) ?></span></td>
                      <td class="py-3 px-4 font-bold"><?= htmlspecialchars((string)($fb['harvest_yield_cavans'] ?? '—')) ?></td>
                      <td class="py-3 px-4"><?= htmlspecialchars($fb['pest_disease_observed'] ?: 'None') ?> — <?= htmlspecialchars((string)$fb['feedback_notes']) ?></td>
                      <td class="py-3 px-4 text-right">
                        <form method="POST" onsubmit="return confirm('Delete this feedback record?')">
                          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                          <input type="hidden" name="action" value="delete_feedback">
                          <input type="hidden" name="feedback_id" value="<?= (int)$fb['id'] ?>">
                          <button type="submit" class="px-2.5 py-1 rounded-lg border border-red-200 text-red-700 hover:bg-red-50 font-semibold cursor-pointer">Delete</button>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </section>

      <!-- =====================================================================
           TAB 6: RSBSA FARMER REGISTRY (FULL CRUD)
      ====================================================================== -->
      <section id="tab-farmers" class="tab-panel space-y-6">
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
          <!-- CREATE -->
          <div class="lg:col-span-4 bg-white p-5 rounded-2xl border border-slate-200/90 shadow-xs self-start">
            <h2 class="text-sm font-bold text-slate-900 mb-4">Register RSBSA Farmer</h2>
            <form method="POST" class="space-y-3 text-sm">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="action" value="add_farmer">
              <input type="hidden" name="active_tab" value="farmers">
              <div>
                <label class="block text-xs font-semibold text-slate-600 mb-1">RSBSA Reference Number</label>
                <input type="text" name="rsbsa_number" required placeholder="05-16-06-XXX-XXXXXX" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
              </div>
              <div class="grid grid-cols-2 gap-2">
                <div>
                  <label class="block text-xs font-semibold text-slate-600 mb-1">First Name</label>
                  <input type="text" name="first_name" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-600 mb-1">Last Name</label>
                  <input type="text" name="last_name" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                </div>
              </div>
              <input type="hidden" name="middle_name" value="">
              <div>
                <label class="block text-xs font-semibold text-slate-600 mb-1">Barangay</label>
                <select name="barangay_id" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                  <?php foreach ($barangays_list as $b): ?>
                    <option value="<?= (int)$b['id'] ?>">#<?= (int)$b['brgy_number'] ?> — <?= htmlspecialchars($b['name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-600 mb-1">Farmer Association</label>
                <select name="association_id" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                  <option value="">Independent / Unaffiliated</option>
                  <?php foreach ($associations_list as $a): ?>
                    <option value="<?= (int)$a['id'] ?>">Cluster <?= (int)$a['cluster_number'] ?> — <?= htmlspecialchars($a['name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="grid grid-cols-2 gap-2">
                <div>
                  <label class="block text-xs font-semibold text-slate-600 mb-1">Farm Area (ha)</label>
                  <input type="number" step="0.01" min="0" name="farm_area_ha" required value="1.00" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-600 mb-1">Ecosystem</label>
                  <select name="ecosystem_type" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                    <option value="Irrigated">Irrigated</option>
                    <option value="Rainfed-Lowland">Rainfed-Lowland</option>
                    <option value="Rainfed-Upland">Rainfed-Upland</option>
                  </select>
                </div>
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-600 mb-1">Contact Number</label>
                <input type="text" name="contact_number" placeholder="09XXXXXXXXX" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
              </div>
              <button type="submit" class="w-full py-2.5 bg-emerald-800 hover:bg-emerald-900 text-white font-semibold rounded-lg shadow-2xs transition cursor-pointer">Add RSBSA Farmer</button>
            </form>
          </div>

          <!-- READ / UPDATE / DELETE -->
          <div class="lg:col-span-8 bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
            <div class="px-5 py-4 border-b border-slate-100 flex flex-wrap items-center justify-between gap-3">
              <div>
                <h2 class="text-sm font-bold text-slate-900">RSBSA Farmer Directory</h2>
                <p class="text-xs text-slate-500 mt-0.5"><span id="farmerDirCount"><?= count($farmers_list) ?></span> of <?= count($farmers_list) ?> farmer(s) shown</p>
              </div>
              <div class="flex flex-wrap items-center gap-2 w-full sm:w-auto">
                <input type="text"
                       id="farmerDirSearch"
                       oninput="filterFarmerDirectory()"
                       placeholder="Search name, RSBSA, barangay..."
                       class="flex-1 sm:w-60 px-3 py-2 text-xs border border-slate-300 rounded-lg bg-slate-50/70 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                <select id="farmerDirStatus"
                        onchange="filterFarmerDirectory()"
                        class="px-3 py-2 text-xs border border-slate-300 rounded-lg bg-slate-50/70 text-slate-700 font-medium focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                  <option value="ALL">All Status</option>
                  <option value="active">Active</option>
                  <option value="inactive">Inactive</option>
                </select>
              </div>
            </div>
            <div class="overflow-x-auto">
              <table id="farmerDirTable" class="w-full text-left text-xs">
                <thead class="bg-slate-50/90 text-slate-600 uppercase border-b border-slate-200/80 text-[11px] tracking-wider">
                  <tr>
                    <th class="py-3 px-4">RSBSA No.</th>
                    <th class="py-3 px-4">Farmer Name</th>
                    <th class="py-3 px-4">Barangay</th>
                    <th class="py-3 px-4">Association</th>
                    <th class="py-3 px-4">Area / Ecosystem</th>
                    <th class="py-3 px-4">Status</th>
                    <th class="py-3 px-4 text-right">Actions</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                  <?php if (empty($farmers_list)): ?>
                    <tr><td colspan="7" class="py-8 text-center text-slate-400">No individual RSBSA farmers encoded yet.</td></tr>
                  <?php else: foreach ($farmers_list as $f):
                    $isActiveFarmer = ((int)$f['is_active'] === 1);
                  ?>
                    <tr class="farmer-row hover:bg-slate-50/80 transition" data-status="<?= $isActiveFarmer ? 'active' : 'inactive' ?>">
                      <td class="py-3 px-4 font-bold text-slate-900"><?= htmlspecialchars($f['rsbsa_number']) ?></td>
                      <td class="py-3 px-4">
                        <?= htmlspecialchars($f['last_name'] . ', ' . $f['first_name']) ?>
                        <?php if (!empty($f['contact_number'])): ?>
                          <span class="block text-[11px] text-slate-400"><?= htmlspecialchars($f['contact_number']) ?></span>
                        <?php endif; ?>
                      </td>
                      <td class="py-3 px-4"><?= htmlspecialchars($f['barangay_name']) ?></td>
                      <td class="py-3 px-4"><?= htmlspecialchars($f['association_name'] ?? 'Independent') ?></td>
                      <td class="py-3 px-4"><?= htmlspecialchars((string)$f['farm_area_ha']) ?> ha &bull; <?= htmlspecialchars($f['ecosystem_type']) ?></td>
                      <td class="py-3 px-4">
                        <span class="px-2 py-0.5 rounded-full font-semibold <?= $isActiveFarmer ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-600' ?>">
                          <?= $isActiveFarmer ? 'Active' : 'Inactive' ?>
                        </span>
                      </td>
                      <td class="py-3 px-4 text-right whitespace-nowrap">
                        <button type="button"
                                onclick="openEditFarmer(this)"
                                data-id="<?= (int)$f['id'] ?>"
                                data-rsbsa="<?= htmlspecialchars($f['rsbsa_number'], ENT_QUOTES) ?>"
                                data-first="<?= htmlspecialchars($f['first_name'], ENT_QUOTES) ?>"
                                data-middle="<?= htmlspecialchars((string)($f['middle_name'] ?? ''), ENT_QUOTES) ?>"
                                data-last="<?= htmlspecialchars($f['last_name'], ENT_QUOTES) ?>"
                                data-brgy="<?= (int)$f['barangay_id'] ?>"
                                data-assoc="<?= (int)($f['association_id'] ?? 0) ?>"
                                data-area="<?= htmlspecialchars((string)$f['farm_area_ha'], ENT_QUOTES) ?>"
                                data-eco="<?= htmlspecialchars($f['ecosystem_type'], ENT_QUOTES) ?>"
                                data-contact="<?= htmlspecialchars((string)($f['contact_number'] ?? ''), ENT_QUOTES) ?>"
                                title="Edit farmer"
                                class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-slate-300 bg-white hover:bg-emerald-50 hover:border-emerald-700 hover:text-emerald-900 text-slate-700 font-semibold transition cursor-pointer">
                          <i data-lucide="pencil" class="w-3 h-3"></i><span>Edit</span>
                        </button>
                        <form method="POST" class="inline">
                          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                          <input type="hidden" name="action" value="toggle_farmer_status">
                          <input type="hidden" name="active_tab" value="farmers">
                          <input type="hidden" name="farmer_id" value="<?= (int)$f['id'] ?>">
                          <button type="submit"
                                  title="<?= $isActiveFarmer ? 'Deactivate farmer' : 'Activate farmer' ?>"
                                  class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-slate-300 bg-white hover:bg-amber-50 hover:border-amber-500 hover:text-amber-800 text-slate-700 font-semibold transition cursor-pointer">
                            <i data-lucide="<?= $isActiveFarmer ? 'user-x' : 'user-check' ?>" class="w-3 h-3"></i>
                            <span><?= $isActiveFarmer ? 'Deactivate' : 'Activate' ?></span>
                          </button>
                        </form>
                        <button type="button"
                                onclick="openDeleteFarmer(this)"
                                data-id="<?= (int)$f['id'] ?>"
                                data-name="<?= htmlspecialchars($f['last_name'] . ', ' . $f['first_name'], ENT_QUOTES) ?>"
                                data-rsbsa="<?= htmlspecialchars($f['rsbsa_number'], ENT_QUOTES) ?>"
                                title="Delete farmer"
                                class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-red-200 bg-white hover:bg-red-50 hover:border-red-500 text-red-700 font-semibold transition cursor-pointer">
                          <i data-lucide="trash-2" class="w-3 h-3"></i><span>Delete</span>
                        </button>
                      </td>
                    </tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </section>

      <!-- =====================================================================
           TAB 7: FINANCIAL & STATUS REPORTS
      ====================================================================== -->
      <section id="tab-reports" class="tab-panel space-y-5">
        <?php
          $rep_total_irr = $rep_total_low = $rep_total_upl = $rep_total_ha = $rep_total_wt = $rep_total_cost = 0.0;
          $rep_total_srv = $rep_total_bags = 0;
          foreach ($report_rows as $r) {
              $rep_total_irr  += (float)$r['irrigated_ha'];
              $rep_total_low  += (float)$r['rainfed_lowland_ha'];
              $rep_total_upl  += (float)$r['rainfed_upland_ha'];
              $rep_total_ha   += (float)$r['total_ha'];
              $rep_total_srv  += (int)$r['total_farmers_served'];
              $rep_total_bags += (int)$r['total_bags_distributed'];
              $rep_total_wt   += (float)$r['total_weight_kg'];
              $rep_total_cost += (float)$r['total_cost_php'];
          }
          $rep_avg_cost_per_bag = $rep_total_bags > 0 ? $rep_total_cost / $rep_total_bags : 0.0;
          $periodLabel = ($rep_season !== '' ? $rep_season : 'All Seasons') . ' / ' . ($rep_year > 0 ? 'CY ' . $rep_year : 'All Years');
          $repCode = 'RPT-OMAG-FIN-' . date('Ymd-His');
        ?>

        <!-- Screen-only controls -->
        <div class="no-print bg-white p-4 rounded-2xl border border-slate-200/90 shadow-xs space-y-3">
          <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
              <h2 class="text-sm font-bold text-slate-900">Financial &amp; Distribution Status Report</h2>
              <p class="text-xs text-slate-500">Choose a reporting period, filter rows, then print or export.</p>
            </div>
            <div class="flex items-center gap-2">
              <button type="button" onclick="exportFinancialReportCsv()" class="inline-flex items-center gap-1.5 px-3 py-2 border border-slate-300 bg-white hover:bg-slate-50 text-slate-700 text-xs font-semibold rounded-lg cursor-pointer"><i data-lucide="download" class="w-3.5 h-3.5 text-emerald-700"></i><span>Export CSV</span></button>
              <button type="button" onclick="exportReportPdf()" class="inline-flex items-center gap-1.5 px-3 py-2 border border-slate-300 bg-white hover:bg-slate-50 text-slate-700 text-xs font-semibold rounded-lg cursor-pointer"><i data-lucide="file-down" class="w-3.5 h-3.5 text-emerald-700"></i><span>Export PDF</span></button>
              <button type="button" onclick="window.print()" class="inline-flex items-center gap-1.5 px-3.5 py-2 bg-emerald-800 hover:bg-emerald-900 text-white text-xs font-semibold rounded-lg cursor-pointer"><i data-lucide="printer" class="w-3.5 h-3.5"></i><span>Print / Save as PDF</span></button>
            </div>
          </div>

          <form method="GET" class="flex flex-wrap items-end gap-2.5 pt-2.5 border-t border-slate-100 text-xs">
            <input type="hidden" name="tab" value="reports">
            <div>
              <label class="block font-semibold text-slate-600 mb-1">Cropping Year</label>
              <select name="rep_year" class="px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/70">
                <option value="0">All Years</option>
                <?php foreach ($rep_years as $y): ?><option value="<?= (int)$y ?>" <?= $rep_year === (int)$y ? 'selected' : '' ?>><?= (int)$y ?></option><?php endforeach; ?>
              </select>
            </div>
            <div>
              <label class="block font-semibold text-slate-600 mb-1">Season</label>
              <select name="rep_season" class="px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/70">
                <option value="">All Seasons</option>
                <option value="Wet Season" <?= $rep_season === 'Wet Season' ? 'selected' : '' ?>>Wet Season</option>
                <option value="Dry Season" <?= $rep_season === 'Dry Season' ? 'selected' : '' ?>>Dry Season</option>
              </select>
            </div>
            <button type="submit" class="px-3.5 py-2 bg-slate-800 hover:bg-slate-900 text-white font-semibold rounded-lg cursor-pointer">Apply Period</button>
          </form>

          <div class="grid grid-cols-1 sm:grid-cols-12 gap-2.5 pt-2.5 border-t border-slate-100 text-xs">
            <div class="sm:col-span-5"><input type="text" id="reportSearchInput" oninput="filterFinancialReport()" placeholder="Search barangay name or #..." class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/70"></div>
            <div class="sm:col-span-3">
              <select id="reportEcoFilter" onchange="filterFinancialReport()" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/70">
                <option value="ALL">All Dominant Ecosystems</option><option value="Irrigated">Irrigated</option><option value="Rainfed-Lowland">Rainfed-Lowland</option><option value="Rainfed-Upland">Rainfed-Upland</option>
              </select>
            </div>
            <div class="sm:col-span-2">
              <select id="reportActivityFilter" onchange="filterFinancialReport()" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/70">
                <option value="ALL">All Barangays</option><option value="WITH_DIST">With Releases</option><option value="ZERO_DIST">No Releases</option>
              </select>
            </div>
            <div class="sm:col-span-2"><button type="button" onclick="resetFinancialReportFilters()" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-white hover:bg-slate-50 text-slate-600 font-medium cursor-pointer">Reset Filters</button></div>
          </div>
        </div>

        <!-- OFFICIAL REPORT SHEET -->
        <div id="officialReportSheet" class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
          <!-- Letterhead with logo slots -->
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
            <div class="mt-4 text-center">
              <h3 class="text-base font-bold uppercase tracking-wide text-slate-950">Palay Seed Distribution &amp; Financial Status Report</h3>
              <p class="text-xs text-slate-600 mt-0.5">Reporting Period: <strong><?= htmlspecialchars($periodLabel) ?></strong></p>
            </div>
            <div class="mt-4 grid grid-cols-2 sm:grid-cols-4 gap-x-6 gap-y-1 text-[11px] text-slate-600 border border-slate-300 rounded-lg px-4 py-2.5">
              <p><span class="font-semibold text-slate-800">Report No.:</span> <?= $repCode ?></p>
              <p><span class="font-semibold text-slate-800">Date Generated:</span> <?= date('F d, Y h:i A') ?></p>
              <p><span class="font-semibold text-slate-800">Prepared By:</span> Fermin V. Loredo</p>
              <p><span class="font-semibold text-slate-800">Cancelled releases:</span> excluded</p>
            </div>
          </div>

          <!-- Executive summary -->
          <div class="px-6 py-4 grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs bg-slate-50/60 border-b border-slate-200">
            <div class="bg-white px-3.5 py-2.5 rounded-xl border border-slate-200/90">
              <span class="block text-[10px] font-bold uppercase tracking-wider text-slate-400">Total Rice Area</span>
              <strong id="repSummaryArea" class="text-sm text-slate-950"><?= number_format($rep_total_ha, 2) ?> ha</strong>
              <span id="repSummaryEco" class="block text-[10px] text-slate-500">Irr: <?= number_format($rep_total_irr, 1) ?> &bull; RL: <?= number_format($rep_total_low, 1) ?> &bull; RU: <?= number_format($rep_total_upl, 1) ?></span>
            </div>
            <div class="bg-white px-3.5 py-2.5 rounded-xl border border-slate-200/90">
              <span class="block text-[10px] font-bold uppercase tracking-wider text-slate-400">Beneficiaries Served</span>
              <strong id="repSummaryServed" class="text-sm text-slate-950"><?= number_format($rep_total_srv) ?> farmers</strong>
              <span class="block text-[10px] text-slate-500">Across <span id="repSummaryBrgyCount"><?= count($report_rows) ?></span> barangay(s)</span>
            </div>
            <div class="bg-white px-3.5 py-2.5 rounded-xl border border-slate-200/90">
              <span class="block text-[10px] font-bold uppercase tracking-wider text-slate-400">Seeds Released</span>
              <strong id="repSummaryBags" class="text-sm text-emerald-900"><?= number_format($rep_total_bags) ?> bags</strong>
              <span id="repSummaryWeight" class="block text-[10px] text-slate-500"><?= number_format($rep_total_wt, 2) ?> kg total weight</span>
            </div>
            <div class="bg-white px-3.5 py-2.5 rounded-xl border border-slate-200/90">
              <span class="block text-[10px] font-bold uppercase tracking-wider text-slate-400">Total Financial Value</span>
              <strong id="repSummaryCost" class="text-sm text-emerald-900">&#8369;<?= number_format($rep_total_cost, 2) ?></strong>
              <span id="repSummaryAvg" class="block text-[10px] text-slate-500">Avg. &#8369;<?= number_format($rep_avg_cost_per_bag, 2) ?> / bag</span>
            </div>
          </div>

          <!-- I. Barangay table -->
          <div class="px-6 pt-4 pb-1"><h4 class="text-xs font-bold uppercase tracking-wider text-emerald-900">I. Distribution Summary by Barangay</h4></div>
          <div class="overflow-x-auto">
            <table id="financialReportTable" class="w-full text-left text-xs border-collapse">
              <thead>
                <tr class="bg-slate-100 text-slate-800 uppercase border-y-2 border-slate-300 text-[10.5px] tracking-wider">
                  <th class="py-2.5 px-2.5 w-10">#</th><th class="py-2.5 px-3">Barangay</th>
                  <th class="py-2.5 px-2.5 text-right">Irrigated (ha)</th><th class="py-2.5 px-2.5 text-right">Rainfed-Low (ha)</th><th class="py-2.5 px-2.5 text-right">Rainfed-Up (ha)</th><th class="py-2.5 px-2.5 text-right">Total (ha)</th>
                  <th class="py-2.5 px-2.5 text-right">Served</th><th class="py-2.5 px-2.5 text-right">Bags</th><th class="py-2.5 px-2.5 text-right">Weight (kg)</th><th class="py-2.5 px-3 text-right">Value (&#8369;)</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-200/80">
                <?php foreach ($report_rows as $r):
                  $rIrr = (float)$r['irrigated_ha']; $rLow = (float)$r['rainfed_lowland_ha']; $rUpl = (float)$r['rainfed_upland_ha']; $rTot = (float)$r['total_ha'];
                  $rSrv = (int)$r['total_farmers_served']; $rBags = (int)$r['total_bags_distributed']; $rWt = (float)$r['total_weight_kg']; $rCost = (float)$r['total_cost_php'];
                  $rName = (string)$r['barangay_name']; $rNum = (int)$r['brgy_number']; $rDom = (string)$r['dominant_ecosystem'];
                ?>
                  <tr class="rep-row even:bg-slate-50/50 hover:bg-emerald-50/40 transition"
                      data-brgy-num="<?= $rNum ?>" data-brgy-name="<?= htmlspecialchars($rName, ENT_QUOTES, 'UTF-8') ?>" data-eco="<?= htmlspecialchars($rDom, ENT_QUOTES, 'UTF-8') ?>"
                      data-irr="<?= $rIrr ?>" data-low="<?= $rLow ?>" data-upl="<?= $rUpl ?>" data-tot="<?= $rTot ?>"
                      data-srv="<?= $rSrv ?>" data-bags="<?= $rBags ?>" data-wt="<?= $rWt ?>" data-cost="<?= $rCost ?>">
                    <td class="py-2 px-2.5 text-slate-500"><?= $rNum ?></td>
                    <td class="py-2 px-3 font-semibold text-slate-900 whitespace-nowrap"><?= htmlspecialchars($rName) ?></td>
                    <td class="py-2 px-2.5 text-right"><?= number_format($rIrr, 2) ?></td>
                    <td class="py-2 px-2.5 text-right"><?= number_format($rLow, 2) ?></td>
                    <td class="py-2 px-2.5 text-right"><?= number_format($rUpl, 2) ?></td>
                    <td class="py-2 px-2.5 text-right font-bold"><?= number_format($rTot, 2) ?></td>
                    <td class="py-2 px-2.5 text-right"><?= number_format($rSrv) ?></td>
                    <td class="py-2 px-2.5 text-right font-medium"><?= number_format($rBags) ?></td>
                    <td class="py-2 px-2.5 text-right"><?= number_format($rWt, 2) ?></td>
                    <td class="py-2 px-3 text-right font-semibold <?= $rCost > 0 ? 'text-emerald-900' : 'text-slate-400' ?>">&#8369;<?= number_format($rCost, 2) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
              <tfoot>
                <tr class="bg-emerald-50/90 text-slate-950 font-bold border-t-2 border-b-2 border-emerald-900 text-xs">
                  <td colspan="2" class="py-2.5 px-3 uppercase tracking-wide">Municipal Total (<span id="repFootCount"><?= count($report_rows) ?></span>)</td>
                  <td id="repFootIrr" class="py-2.5 px-2.5 text-right"><?= number_format($rep_total_irr, 2) ?></td>
                  <td id="repFootLow" class="py-2.5 px-2.5 text-right"><?= number_format($rep_total_low, 2) ?></td>
                  <td id="repFootUpl" class="py-2.5 px-2.5 text-right"><?= number_format($rep_total_upl, 2) ?></td>
                  <td id="repFootTot" class="py-2.5 px-2.5 text-right"><?= number_format($rep_total_ha, 2) ?></td>
                  <td id="repFootSrv" class="py-2.5 px-2.5 text-right"><?= number_format($rep_total_srv) ?></td>
                  <td id="repFootBags" class="py-2.5 px-2.5 text-right"><?= number_format($rep_total_bags) ?></td>
                  <td id="repFootWt" class="py-2.5 px-2.5 text-right"><?= number_format($rep_total_wt, 2) ?></td>
                  <td id="repFootCost" class="py-2.5 px-3 text-right text-emerald-950">&#8369;<?= number_format($rep_total_cost, 2) ?></td>
                </tr>
              </tfoot>
            </table>
          </div>

          <!-- II. By variety + III. Inventory snapshot -->
          <div class="px-6 py-4 grid grid-cols-1 lg:grid-cols-2 gap-6">
            <div>
              <h4 class="text-xs font-bold uppercase tracking-wider text-emerald-900 mb-2">II. Releases by Variety</h4>
              <table class="w-full text-left text-xs border-collapse">
                <thead><tr class="bg-slate-100 uppercase text-[10.5px] tracking-wider border-y-2 border-slate-300"><th class="py-2 px-2">Variety</th><th class="py-2 px-2 text-right">Farmers</th><th class="py-2 px-2 text-right">Bags</th><th class="py-2 px-2 text-right">Weight (kg)</th><th class="py-2 px-2 text-right">Value (&#8369;)</th></tr></thead>
                <tbody class="divide-y divide-slate-200/80">
                  <?php if (empty($rep_variety)): ?><tr><td colspan="5" class="py-4 text-center text-slate-400">No releases in this period.</td></tr>
                  <?php else: foreach ($rep_variety as $rv): ?>
                    <tr><td class="py-1.5 px-2 font-medium"><?= htmlspecialchars($rv['variety_name']) ?> <span class="text-slate-400">(<?= htmlspecialchars($rv['seed_type']) ?>)</span></td>
                        <td class="py-1.5 px-2 text-right"><?= number_format((int)$rv['farmers']) ?></td><td class="py-1.5 px-2 text-right"><?= number_format((int)$rv['bags']) ?></td>
                        <td class="py-1.5 px-2 text-right"><?= number_format((float)$rv['wt'], 2) ?></td><td class="py-1.5 px-2 text-right">&#8369;<?= number_format((float)$rv['val'], 2) ?></td></tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>
            <div>
              <h4 class="text-xs font-bold uppercase tracking-wider text-emerald-900 mb-2">III. Seed Stock Position (as of <?= date('F d, Y') ?>)</h4>
              <table class="w-full text-left text-xs border-collapse">
                <thead><tr class="bg-slate-100 uppercase text-[10.5px] tracking-wider border-y-2 border-slate-300"><th class="py-2 px-2">Lot Status</th><th class="py-2 px-2 text-right">Lots</th><th class="py-2 px-2 text-right">Bags on Hand</th><th class="py-2 px-2 text-right">Stock Value (&#8369;)</th></tr></thead>
                <tbody class="divide-y divide-slate-200/80">
                  <?php if (empty($rep_inventory)): ?><tr><td colspan="4" class="py-4 text-center text-slate-400">No seed lots on record.</td></tr>
                  <?php else: foreach ($rep_inventory as $ri): ?>
                    <tr><td class="py-1.5 px-2 font-medium"><?= htmlspecialchars($ri['viability_status']) ?></td><td class="py-1.5 px-2 text-right"><?= (int)$ri['lots'] ?></td>
                        <td class="py-1.5 px-2 text-right"><?= number_format((int)$ri['bags']) ?></td><td class="py-1.5 px-2 text-right">&#8369;<?= number_format((float)$ri['val'], 2) ?></td></tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
              <p class="text-[10px] text-slate-400 mt-1.5">Stock position is a current snapshot and is not affected by the reporting period.</p>
            </div>
          </div>

          <!-- Certification & signatories -->
          <div class="px-6 py-6 border-t border-slate-200 text-xs">
            <p class="text-[11px] text-slate-500 mb-8"><em>Certification:</em> I certify that this report is a true and correct summary of the rice area registry and seed distribution transactions recorded in the OMAg Labo Palay Seed System as of <?= date('F d, Y') ?>.</p>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-8">
              <?php foreach ([
                ['Prepared by:', 'Fermin V. Loredo', 'Acting Municipal Agriculturist'],
              ] as $sig): ?>
                <div>
                  <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400 mb-8"><?= $sig[0] ?></p>
                  <div class="border-t border-slate-700 pt-1.5 text-center">
                    <p class="font-bold text-slate-900"><?= htmlspecialchars($sig[1]) ?></p>
                    <p class="text-[11px] text-slate-500"><?= htmlspecialchars($sig[2]) ?></p>
                    <p class="text-[10px] text-slate-400">Signature over printed name / Date</p>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
            <p class="mt-6 pt-3 border-t border-dashed border-slate-300 text-[10px] text-slate-400 text-center"><?= $repCode ?> &bull; System-generated by OMAg Labo Palay Seed Traceability System &bull; Period: <?= htmlspecialchars($periodLabel) ?></p>
          </div>
        </div>
      </section>

      <!-- =====================================================================
           TAB 8: AUTOMATED NOTIFICATIONS & TESTING ALERTS
      ====================================================================== -->
      <section id="tab-notifications" class="tab-panel space-y-4">
        <?php
          $todayStr = date('Y-m-d');
          $totalAlertsCount = count($notifications_list);
          $unresolvedCount = 0;
          $overdueCount = 0;
          foreach ($notifications_list as $chk) {
              if ((int)$chk['is_read'] === 0) {
                  $unresolvedCount++;
                  if (!empty($chk['due_date']) && $chk['due_date'] < $todayStr) {
                      $overdueCount++;
                  }
              }
          }
        ?>

        <!-- Filter & Search Header -->
        <div class="bg-white p-4 rounded-2xl border border-slate-200/90 shadow-xs space-y-3">
          <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
              <div class="flex items-center gap-2">
                <h2 class="text-sm font-bold text-slate-900">Seed Viability &amp; Operational Alerts</h2>
                <span class="px-2 py-0.5 text-[11px] font-semibold rounded-full bg-slate-100 text-slate-700">
                  <?= $unresolvedCount ?> Unresolved
                </span>
                <?php if ($overdueCount > 0): ?>
                  <span class="px-2 py-0.5 text-[11px] font-bold rounded-full bg-rose-100 text-rose-800 border border-rose-200">
                    <?= $overdueCount ?> Overdue
                  </span>
                <?php endif; ?>
              </div>
              <p class="text-xs text-slate-500 mt-0.5">Automated notifications for 6-month germination retesting, security logs, and field anomalies</p>
            </div>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-12 gap-2.5 pt-1 border-t border-slate-100 text-xs">
            <div class="sm:col-span-5 relative">
              <input type="text"
                     id="alertSearchInput"
                     oninput="filterAlerts()"
                     placeholder="Search lot number, variety, title, or message..."
                     class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/70 text-slate-800 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
            </div>

            <div class="sm:col-span-3">
              <select id="alertTypeFilter"
                      onchange="filterAlerts()"
                      class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/70 text-slate-700 font-medium focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                <option value="ALL">All Alert Types</option>
                <option value="Viability Test Due">Viability Test Due</option>
                <option value="Low Viability Alert">Low Viability Alert</option>
                <option value="Farmer Feedback Alert">Farmer Feedback Alert</option>
                <option value="Security Audit">Security Audit</option>
              </select>
            </div>

            <div class="sm:col-span-2">
              <select id="alertStatusFilter"
                      onchange="filterAlerts()"
                      class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/70 text-slate-700 font-medium focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                <option value="ALL">All Statuses</option>
                <option value="UNRESOLVED">Unresolved</option>
                <option value="OVERDUE">Overdue Only</option>
                <option value="RESOLVED">Resolved</option>
              </select>
            </div>

            <div class="sm:col-span-2 flex items-center justify-end">
              <button type="button"
                      onclick="resetAlertFilters()"
                      class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-white hover:bg-slate-50 text-slate-600 font-medium transition cursor-pointer">
                Reset Filters
              </button>
            </div>
          </div>
        </div>

        <!-- Bulk Actions Form Wrapping Alert Cards -->
        <form id="bulkAlertsForm" method="POST" onsubmit="return confirmBulkResolve()">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
          <input type="hidden" name="action" value="bulk_resolve_notifications">

          <?php if ($unresolvedCount > 0): ?>
            <div class="mb-3 px-4 py-2.5 rounded-xl bg-slate-100/90 border border-slate-200/80 flex flex-wrap items-center justify-between gap-2 text-xs">
              <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer select-none">
                <input type="checkbox"
                       id="selectAllAlerts"
                       onchange="toggleAllAlertCheckboxes(this.checked)"
                       class="w-4 h-4 rounded border-slate-300 text-emerald-700 focus:ring-emerald-600/30 cursor-pointer">
                <span>Select All Visible Unresolved (<span id="selectedAlertCount">0</span> selected)</span>
              </label>

              <button type="submit"
                      id="bulkResolveBtn"
                      disabled
                      class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg bg-emerald-800 hover:bg-emerald-900 disabled:opacity-45 disabled:cursor-not-allowed text-white font-semibold transition cursor-pointer">
                <i data-lucide="check-check" class="w-3.5 h-3.5"></i>
                <span>Resolve Selected</span>
              </button>
            </div>
          <?php endif; ?>

          <div id="alertsList" class="space-y-3">
            <?php if (empty($notifications_list)): ?>
              <div class="bg-white p-8 rounded-2xl border border-slate-200/90 text-center text-xs text-slate-400">No system alerts.</div>
            <?php else:
              foreach ($notifications_list as $n):
                $isRead = (int)$n['is_read'] === 1;
                $dueDate = $n['due_date'] ?? null;
                $isOverdue = (!$isRead && !empty($dueDate) && $dueDate < $todayStr);
                $isDueSoon = (!$isRead && !empty($dueDate) && !$isOverdue && (strtotime($dueDate) <= strtotime('+15 days', strtotime($todayStr))));
                $daysOverdue = $isOverdue ? (int)floor((strtotime($todayStr) - strtotime($dueDate)) / 86400) : 0;

                if ($isRead) {
                    $cardStyle = 'border-slate-200/80 opacity-65 bg-white';
                    $badgeStyle = 'bg-slate-100 text-slate-700';
                } elseif ($isOverdue) {
                    $cardStyle = 'border-rose-300 bg-rose-50/25 shadow-2xs';
                    $badgeStyle = 'bg-rose-100 text-rose-800 border border-rose-200';
                } elseif ($isDueSoon || $n['notification_type'] === 'Low Viability Alert') {
                    $cardStyle = 'border-amber-300 bg-white shadow-2xs';
                    $badgeStyle = 'bg-amber-100 text-amber-800 border border-amber-200';
                } else {
                    $cardStyle = 'border-slate-200 bg-white shadow-2xs';
                    $badgeStyle = 'bg-sky-100 text-sky-800 border border-sky-200';
                }

                $searchBlob = strtolower(
                    ($n['notification_type'] ?? '') . ' ' .
                    ($n['title'] ?? '') . ' ' .
                    ($n['message'] ?? '') . ' ' .
                    ($n['lot_number'] ?? '') . ' ' .
                    ($n['variety_name'] ?? '')
                );
            ?>
              <div class="alert-item p-4 rounded-2xl border <?= $cardStyle ?> flex flex-col sm:flex-row sm:items-start justify-between gap-4 transition"
                   data-type="<?= htmlspecialchars($n['notification_type']) ?>"
                   data-status="<?= $isRead ? 'RESOLVED' : 'UNRESOLVED' ?>"
                   data-overdue="<?= $isOverdue ? '1' : '0' ?>"
                   data-search="<?= htmlspecialchars($searchBlob) ?>">

                <div class="flex items-start gap-3 min-w-0">
                  <?php if (!$isRead): ?>
                    <input type="checkbox"
                           name="notification_ids[]"
                           value="<?= (int)$n['id'] ?>"
                           onchange="syncBulkAlertState()"
                           class="alert-checkbox mt-1 w-4 h-4 rounded border-slate-300 text-emerald-700 focus:ring-emerald-600/30 cursor-pointer shrink-0">
                  <?php endif; ?>

                  <div class="space-y-1.5 min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                      <span class="px-2 py-0.5 text-[10px] font-bold uppercase rounded-md <?= $badgeStyle ?>">
                        <?= htmlspecialchars($n['notification_type']) ?>
                      </span>

                      <?php if ($isOverdue): ?>
                        <span class="px-2 py-0.5 text-[10px] font-bold uppercase rounded-md bg-red-600 text-white">
                          Overdue by <?= $daysOverdue ?> <?= $daysOverdue === 1 ? 'day' : 'days' ?>
                        </span>
                      <?php elseif ($isDueSoon): ?>
                        <span class="px-2 py-0.5 text-[10px] font-bold uppercase rounded-md bg-amber-500 text-slate-950">
                          Due Within 15d
                        </span>
                      <?php endif; ?>

                      <h3 class="text-sm font-bold text-slate-900"><?= htmlspecialchars($n['title']) ?></h3>
                    </div>

                    <?php if (!empty($n['lot_number']) || !empty($n['variety_name'])): ?>
                      <div class="flex flex-wrap items-center gap-2 text-[11px] text-slate-600 bg-slate-50/90 border border-slate-200/70 rounded-lg px-2.5 py-1">
                        <?php if (!empty($n['lot_number'])): ?>
                          <span>Lot: <strong class="text-slate-800"><?= htmlspecialchars($n['lot_number']) ?></strong></span>
                        <?php endif; ?>
                        <?php if (!empty($n['variety_name'])): ?>
                          <span>&bull; Variety: <strong class="text-slate-800"><?= htmlspecialchars($n['variety_name']) ?></strong><?= !empty($n['seed_type']) ? ' (' . htmlspecialchars($n['seed_type']) . ')' : '' ?></span>
                        <?php endif; ?>
                        <?php if (isset($n['available_bags'])): ?>
                          <span>&bull; Stock: <strong class="text-slate-800"><?= (int)$n['available_bags'] ?> bags</strong></span>
                        <?php endif; ?>
                        <?php if (!empty($n['viability_status'])): ?>
                          <span>&bull; Lot Status: <strong class="text-slate-800"><?= htmlspecialchars($n['viability_status']) ?></strong></span>
                        <?php endif; ?>
                      </div>
                    <?php endif; ?>

                    <p class="text-xs text-slate-600 leading-relaxed"><?= htmlspecialchars((string)$n['message']) ?></p>

                    <p class="text-[11px] text-slate-400">
                      Created: <?= htmlspecialchars((string)$n['created_at']) ?>
                      <?php if (!empty($dueDate)): ?>
                        &bull; Due: <span class="<?= $isOverdue ? 'text-rose-700 font-bold' : 'text-slate-600 font-medium' ?>"><?= htmlspecialchars($dueDate) ?></span>
                      <?php endif; ?>
                    </p>
                  </div>
                </div>

                <!-- Right Action Buttons -->
                <div class="flex items-center gap-2 shrink-0 sm:pt-0.5">
                  <?php if (!empty($n['seed_lot_id']) && !$isRead): ?>
                    <button type="button"
                            onclick="jumpToViabilityTest(<?= (int)$n['seed_lot_id'] ?>)"
                            class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-semibold border border-emerald-700 text-emerald-800 bg-emerald-50/70 hover:bg-emerald-100 rounded-lg transition cursor-pointer">
                      <i data-lucide="flask-conical" class="w-3.5 h-3.5"></i>
                      <span>Log Test</span>
                    </button>
                  <?php endif; ?>

                  <?php if (!$isRead): ?>
                    <button type="button"
                            onclick="resolveSingleAlert(<?= (int)$n['id'] ?>, <?= $isOverdue ? 'true' : 'false' ?>)"
                            class="px-3 py-1.5 text-xs font-semibold bg-emerald-800 text-white rounded-lg hover:bg-emerald-900 transition cursor-pointer">
                      Resolve
                    </button>
                  <?php else: ?>
                    <span class="inline-flex items-center gap-1 text-xs font-medium text-slate-400 px-2 py-1">
                      <i data-lucide="check-circle-2" class="w-3.5 h-3.5 text-emerald-600"></i>
                      Resolved
                    </span>
                  <?php endif; ?>
                </div>
              </div>
            <?php endforeach; endif; ?>
          </div>
        </form>

        <!-- Hidden Single-Alert Resolve Form (avoids nested forms) -->
        <form id="singleAlertResolveForm" method="POST" class="hidden">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
          <input type="hidden" name="action" value="mark_notification_read">
          <input type="hidden" name="notification_id" id="singleAlertIdInput" value="">
        </form>
      </section>

      <!-- =====================================================================
           TAB 9: MASTER DATA & REFERENCE CONFIGURATION
      ====================================================================== -->
      <section id="tab-masterdata" class="tab-panel space-y-6">
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
          <div class="lg:col-span-4 bg-white p-5 rounded-2xl border border-slate-200/90 shadow-xs self-start">
            <h2 class="text-sm font-bold text-slate-900 mb-4">Add Palay Seed Variety</h2>
            <form method="POST" class="space-y-3 text-sm">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="action" value="add_variety">
              <div>
                <label class="block text-xs font-semibold text-slate-600 mb-1">Variety Name</label>
                <input type="text" name="variety_name" required placeholder="e.g., NSIC Rc 506" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
              </div>
              <div class="grid grid-cols-2 gap-2">
                <div>
                  <label class="block text-xs font-semibold text-slate-600 mb-1">Seed Type</label>
                  <select name="seed_type" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                    <option value="Inbred">Inbred</option>
                    <option value="Hybrid">Hybrid</option>
                  </select>
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-600 mb-1">Maturity</label>
                  <input type="text" name="maturity_days" placeholder="112 days" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                </div>
              </div>
              <div class="grid grid-cols-2 gap-2">
                <div>
                  <label class="block text-xs font-semibold text-slate-600 mb-1">Bag Weight (kg)</label>
                  <input type="number" step="0.01" name="bag_weight_kg" value="20.00" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-600 mb-1">Unit Cost (PHP)</label>
                  <input type="number" step="0.01" name="unit_cost_php" value="1280.00" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                </div>
              </div>
              <div class="pt-1 space-y-1.5 text-xs">
                <p class="font-semibold text-slate-700">Ecosystem Suitability Rules:</p>
                <label class="flex items-center gap-2"><input type="checkbox" name="suitable_irrigated" checked> Suitable for Irrigated</label>
                <label class="flex items-center gap-2"><input type="checkbox" name="suitable_rainfed_lowland"> Suitable for Rainfed-Lowland</label>
                <label class="flex items-center gap-2"><input type="checkbox" name="suitable_rainfed_upland"> Suitable for Rainfed-Upland</label>
              </div>
              <input type="hidden" name="characteristics" value="Configured via Admin Console">
              <button type="submit" class="w-full py-2.5 bg-emerald-800 hover:bg-emerald-900 text-white font-semibold rounded-lg shadow-2xs transition cursor-pointer">Add Variety</button>
            </form>
          </div>

          <div class="lg:col-span-8 bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
            <div class="px-5 py-4 border-b border-slate-100">
              <h2 class="text-sm font-bold text-slate-900">Registered Palay Seed Varieties &amp; Suitability Rules</h2>
            </div>
            <div class="overflow-x-auto">
              <table class="w-full text-left text-xs">
                <thead class="bg-slate-50/90 text-slate-600 uppercase border-b border-slate-200/80 text-[11px] tracking-wider">
                  <tr><th class="py-3 px-3">Variety</th><th class="py-3 px-3">Type</th><th class="py-3 px-3">Bag kg</th><th class="py-3 px-3">Cost ₱</th><th class="py-3 px-3">Maturity</th><th class="py-3 px-3">Irr</th><th class="py-3 px-3">RL</th><th class="py-3 px-3">RU</th><th class="py-3 px-3">Actions</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                  <?php foreach ($varieties_list as $v): $vid = (int)$v['id']; ?>
                    <tr class="hover:bg-slate-50/80 transition">
                      <td class="py-2 px-3"><input form="varForm<?= $vid ?>" name="variety_name" required value="<?= htmlspecialchars($v['variety_name']) ?>" class="border border-slate-300 rounded-lg px-2 py-1 w-32 bg-white font-semibold"></td>
                      <td class="py-2 px-3"><select form="varForm<?= $vid ?>" name="seed_type" class="border border-slate-300 rounded-lg px-1 py-1 bg-white"><option <?= $v['seed_type']==='Inbred'?'selected':'' ?>>Inbred</option><option <?= $v['seed_type']==='Hybrid'?'selected':'' ?>>Hybrid</option></select></td>
                      <td class="py-2 px-3"><input form="varForm<?= $vid ?>" type="number" step="0.01" min="0.01" name="bag_weight_kg" value="<?= htmlspecialchars((string)$v['bag_weight_kg']) ?>" class="border border-slate-300 rounded-lg px-2 py-1 w-16 bg-white"></td>
                      <td class="py-2 px-3"><input form="varForm<?= $vid ?>" type="number" step="0.01" min="0" name="unit_cost_php" value="<?= htmlspecialchars((string)$v['unit_cost_php']) ?>" class="border border-slate-300 rounded-lg px-2 py-1 w-20 bg-white"></td>
                      <td class="py-2 px-3"><input form="varForm<?= $vid ?>" name="maturity_days" value="<?= htmlspecialchars((string)($v['maturity_days'] ?? '')) ?>" class="border border-slate-300 rounded-lg px-2 py-1 w-20 bg-white"></td>
                      <td class="py-2 px-3"><input form="varForm<?= $vid ?>" type="checkbox" name="suitable_irrigated" <?= $v['suitable_irrigated'] ? 'checked' : '' ?>></td>
                      <td class="py-2 px-3"><input form="varForm<?= $vid ?>" type="checkbox" name="suitable_rainfed_lowland" <?= $v['suitable_rainfed_lowland'] ? 'checked' : '' ?>></td>
                      <td class="py-2 px-3"><input form="varForm<?= $vid ?>" type="checkbox" name="suitable_rainfed_upland" <?= $v['suitable_rainfed_upland'] ? 'checked' : '' ?>></td>
                      <td class="py-2 px-3 whitespace-nowrap">
                        <form id="varForm<?= $vid ?>" method="POST" class="inline">
                          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                          <input type="hidden" name="action" value="update_variety">
                          <input type="hidden" name="variety_id" value="<?= $vid ?>">
                          <button type="submit" class="px-2.5 py-1 bg-emerald-800 text-white font-medium rounded-lg hover:bg-emerald-900 cursor-pointer">Save</button>
                        </form>
                        <form method="POST" class="inline" onsubmit="return confirm('Delete this variety? Only possible if it has no seed lots.')">
                          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                          <input type="hidden" name="action" value="delete_variety">
                          <input type="hidden" name="variety_id" value="<?= $vid ?>">
                          <button type="submit" class="px-2.5 py-1 border border-red-200 text-red-700 rounded-lg hover:bg-red-50 cursor-pointer">Delete</button>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>

        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
          <div class="px-5 py-4 border-b border-slate-100">
            <h2 class="text-sm font-bold text-slate-900">7 Agricultural Clusters &amp; 13 Farmer Associations</h2>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
              <thead class="bg-slate-50/90 text-slate-600 uppercase border-b border-slate-200/80 text-[11px] tracking-wider">
                <tr>
                  <th class="py-2.5 px-3">Cluster</th>
                  <th class="py-2.5 px-3">Association Name</th>
                  <th class="py-2.5 px-3">President</th>
                  <th class="py-2.5 px-3">Farmers</th>
                  <th class="py-2.5 px-3">Area (ha)</th>
                  <th class="py-2.5 px-3">Update</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <?php foreach ($associations_list as $a): $aid = (int)$a['id']; ?>
                  <tr class="hover:bg-slate-50/80 transition">
                    <td class="py-2.5 px-3 font-bold">Cluster <?= (int)$a['cluster_number'] ?></td>
                    <td class="py-2.5 px-3 font-semibold text-slate-900"><?= htmlspecialchars($a['name']) ?></td>
                    <td class="py-2 px-3"><input form="assocForm<?= $aid ?>" type="text" name="president_name" value="<?= htmlspecialchars((string)$a['president_name']) ?>" class="border border-slate-300 rounded-lg px-2 py-1 w-40 bg-white"></td>
                    <td class="py-2 px-3"><input form="assocForm<?= $aid ?>" type="number" min="0" name="registered_farmers_count" value="<?= (int)$a['registered_farmers_count'] ?>" class="border border-slate-300 rounded-lg px-2 py-1 w-16 bg-white"></td>
                    <td class="py-2 px-3"><input form="assocForm<?= $aid ?>" type="number" step="0.0001" min="0" name="total_area_ha" value="<?= htmlspecialchars((string)$a['total_area_ha']) ?>" class="border border-slate-300 rounded-lg px-2 py-1 w-24 bg-white"></td>
                    <td class="py-2 px-3">
                      <form id="assocForm<?= $aid ?>" method="POST">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                        <input type="hidden" name="action" value="update_association">
                        <input type="hidden" name="association_id" value="<?= $aid ?>">
                        <button type="submit" class="px-2.5 py-1 bg-emerald-800 text-white font-medium rounded-lg hover:bg-emerald-900 transition cursor-pointer">Save</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
          <div class="px-5 py-4 border-b border-slate-100">
            <h2 class="text-sm font-bold text-slate-900">Barangay Rice Area by Ecosystem</h2>
            <p class="text-xs text-slate-500 mt-0.5">Edit hectares; total and dominant ecosystem are recomputed on save.</p>
          </div>
          <div class="overflow-auto max-h-[420px]">
            <table class="w-full text-left text-xs">
              <thead class="bg-slate-50 text-slate-600 uppercase text-[11px] tracking-wider sticky top-0">
                <tr><th class="py-2.5 px-3">#</th><th class="py-2.5 px-3">Barangay</th><th class="py-2.5 px-3">Irrigated</th><th class="py-2.5 px-3">Rainfed-Low</th><th class="py-2.5 px-3">Rainfed-Up</th><th class="py-2.5 px-3">Total</th><th class="py-2.5 px-3">Dominant</th><th class="py-2.5 px-3">Save</th></tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <?php foreach ($barangays_list as $b): $bid = (int)$b['id']; ?>
                  <tr class="hover:bg-slate-50/80">
                    <td class="py-2 px-3 text-slate-500"><?= (int)$b['brgy_number'] ?></td>
                    <td class="py-2 px-3 font-semibold text-slate-900"><?= htmlspecialchars($b['name']) ?></td>
                    <td class="py-2 px-3"><input form="brgyForm<?= $bid ?>" type="number" step="0.01" min="0" name="irrigated_ha" value="<?= (float)$b['irrigated_ha'] ?>" class="border border-slate-300 rounded-lg px-2 py-1 w-24"></td>
                    <td class="py-2 px-3"><input form="brgyForm<?= $bid ?>" type="number" step="0.01" min="0" name="rainfed_lowland_ha" value="<?= (float)$b['rainfed_lowland_ha'] ?>" class="border border-slate-300 rounded-lg px-2 py-1 w-24"></td>
                    <td class="py-2 px-3"><input form="brgyForm<?= $bid ?>" type="number" step="0.01" min="0" name="rainfed_upland_ha" value="<?= (float)$b['rainfed_upland_ha'] ?>" class="border border-slate-300 rounded-lg px-2 py-1 w-24"></td>
                    <td class="py-2 px-3 font-bold"><?= number_format((float)$b['total_ha'], 2) ?></td>
                    <td class="py-2 px-3"><?= htmlspecialchars($b['dominant_ecosystem']) ?></td>
                    <td class="py-2 px-3">
                      <form id="brgyForm<?= $bid ?>" method="POST">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                        <input type="hidden" name="action" value="update_barangay">
                        <input type="hidden" name="barangay_id" value="<?= $bid ?>">
                        <button type="submit" class="px-2.5 py-1 bg-emerald-800 text-white rounded-lg hover:bg-emerald-900 cursor-pointer">Save</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- =====================================================================
           TAB 10: USER & ACCESS MANAGEMENT
      ====================================================================== -->
      <section id="tab-users" class="tab-panel space-y-6">
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
          <div class="lg:col-span-4 bg-white p-5 rounded-2xl border border-slate-200/90 shadow-xs self-start">
            <h2 class="text-sm font-bold text-slate-900 mb-4">Create OMAg Staff Account</h2>
            <form method="POST" class="space-y-3 text-sm">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="action" value="add_user">
              <div>
                <label class="block text-xs font-semibold text-slate-600 mb-1">Full Name</label>
                <input type="text" name="full_name" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-600 mb-1">Official Position</label>
                <input type="text" name="position" required placeholder="e.g., Agricultural Technologist" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
              </div>
              <div class="grid grid-cols-2 gap-2">
                <div>
                  <label class="block text-xs font-semibold text-slate-600 mb-1">System Role</label>
                  <select name="role" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                    <option value="agriculturist">Agriculturist</option>
                    <option value="encoder">Encoder</option>
                    <option value="admin">Admin</option>
                  </select>
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-600 mb-1">Contact No.</label>
                  <input type="text" name="contact_number" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
                </div>
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-600 mb-1">Username</label>
                <input type="text" name="username" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-600 mb-1">Initial Password</label>
                <input type="password" name="password" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
              </div>
              <button type="submit" class="w-full py-2.5 bg-emerald-800 hover:bg-emerald-900 text-white font-semibold rounded-lg shadow-2xs transition cursor-pointer">Create Account</button>
            </form>
          </div>

          <div class="lg:col-span-8 bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
            <div class="px-5 py-4 border-b border-slate-100">
              <h2 class="text-sm font-bold text-slate-900">Authorized Personnel Accounts</h2>
            </div>
            <div class="overflow-x-auto">
              <table class="w-full text-left text-xs">
                <thead class="bg-slate-50/90 text-slate-600 uppercase border-b border-slate-200/80 text-[11px] tracking-wider">
                  <tr>
                    <th class="py-3 px-4">Staff Name</th>
                    <th class="py-3 px-4">Role / Position</th>
                    <th class="py-3 px-4">Username</th>
                    <th class="py-3 px-4">Status</th>
                    <th class="py-3 px-4">Access Controls</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                  <?php foreach ($users_list as $u): ?>
                    <?php $uid = (int)$u['id']; $isSelf = ($uid === (int)$_SESSION['user_id']); ?>
                    <tr class="hover:bg-slate-50/80 transition align-top">
                      <td class="py-3 px-4"><input form="userEdit<?= $uid ?>" name="full_name" required value="<?= htmlspecialchars($u['full_name']) ?>" class="border border-slate-300 rounded-lg px-2 py-1 w-40 bg-white font-semibold"></td>
                      <td class="py-3 px-4 space-y-1">
                        <select form="userEdit<?= $uid ?>" name="role" class="border border-slate-300 rounded-lg px-2 py-1 bg-white uppercase font-semibold text-emerald-800">
                          <?php foreach (['admin', 'agriculturist', 'encoder'] as $rl): ?><option value="<?= $rl ?>" <?= $u['role'] === $rl ? 'selected' : '' ?>><?= $rl ?></option><?php endforeach; ?>
                        </select>
                        <input form="userEdit<?= $uid ?>" name="position" value="<?= htmlspecialchars((string)$u['position']) ?>" class="border border-slate-300 rounded-lg px-2 py-1 w-44 bg-white block">
                      </td>
                      <td class="py-3 px-4"><?= htmlspecialchars($u['username']) ?></td>
                      <td class="py-3 px-4"><span class="px-2 py-0.5 rounded-full font-semibold <?= $u['is_active'] ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-600' ?>"><?= $u['is_active'] ? 'Active' : 'Inactive' ?></span></td>
                      <td class="py-3 px-4">
                        <div class="flex flex-wrap items-center gap-2">
                          <form id="userEdit<?= $uid ?>" method="POST">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                            <input type="hidden" name="action" value="update_user">
                            <input type="hidden" name="user_id" value="<?= $uid ?>">
                            <button type="submit" class="px-2.5 py-1 bg-emerald-800 text-white font-medium rounded-lg hover:bg-emerald-900 cursor-pointer">Save</button>
                          </form>
                          <?php if (!$isSelf): ?>
                            <form method="POST" onsubmit="return confirm('Change this account\'s status?')">
                              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                              <input type="hidden" name="action" value="toggle_user_status">
                              <input type="hidden" name="user_id" value="<?= $uid ?>">
                              <button type="submit" class="px-2.5 py-1 border border-slate-300 rounded-lg hover:bg-slate-100 cursor-pointer"><?= $u['is_active'] ? 'Deactivate' : 'Activate' ?></button>
                            </form>
                          <?php endif; ?>
                          <form method="POST" class="flex items-center gap-1">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                            <input type="hidden" name="action" value="reset_user_password">
                            <input type="hidden" name="user_id" value="<?= $uid ?>">
                            <input type="password" name="new_password" required minlength="8" placeholder="New pass (8+)" class="border border-slate-300 rounded-lg px-2 py-1 w-28 bg-white">
                            <button type="submit" class="px-2 py-1 bg-slate-800 text-white font-medium rounded-lg hover:bg-slate-900 cursor-pointer">Reset</button>
                          </form>
                        </div>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </section>

    </div>
  </main>
</div>

<!-- =====================================================================
     GLOBAL MODALS (placed outside tab panels so they always overlay correctly)
====================================================================== -->

<!-- Lot Chain-of-Custody Modal -->
<div id="lotTraceModal"
     style="display: none;"
     class="fixed inset-0 z-50 items-center justify-center bg-slate-950/60 p-4"
     role="dialog"
     aria-modal="true"
     aria-labelledby="lotTraceModalTitle">
  <div class="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl border border-slate-200 space-y-4">
    <div class="flex items-start justify-between gap-3 border-b border-slate-100 pb-3">
      <div>
        <p class="text-[10px] font-bold uppercase tracking-wider text-emerald-700">Seed Lot Chain-of-Custody</p>
        <h3 id="lotTraceModalTitle" class="text-base font-bold text-slate-900 mt-0.5">Lot Trace</h3>
      </div>
      <button type="button" onclick="closeLotTraceModal()" class="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100 cursor-pointer">
        <i data-lucide="x" class="w-4 h-4"></i>
      </button>
    </div>
    <div id="lotTraceModalBody" class="text-xs space-y-3 text-slate-700"></div>
    <div class="flex items-center justify-between gap-2 pt-2 border-t border-slate-100">
      <button type="button"
              id="filterByModalLotBtn"
              class="px-3.5 py-2 rounded-xl border border-emerald-700 text-emerald-800 bg-emerald-50/70 hover:bg-emerald-100 text-xs font-semibold cursor-pointer">
        Filter Table by This Lot
      </button>
      <button type="button" onclick="closeLotTraceModal()" class="px-4 py-2 rounded-xl bg-emerald-800 hover:bg-emerald-900 text-white text-xs font-semibold cursor-pointer">
        Close
      </button>
    </div>
  </div>
</div>

<!-- Edit Farmer Modal -->
<div id="editFarmerModal"
     style="display: none;"
     class="fixed inset-0 z-50 items-center justify-center bg-slate-950/60 p-4"
     role="dialog"
     aria-modal="true"
     aria-labelledby="editFarmerTitle">
  <div class="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl border border-slate-200 max-h-[90vh] overflow-y-auto">
    <div class="flex items-start justify-between gap-3 border-b border-slate-100 pb-3 mb-4">
      <div>
        <p class="text-[10px] font-bold uppercase tracking-wider text-emerald-700">RSBSA Registry</p>
        <h3 id="editFarmerTitle" class="text-base font-bold text-slate-900 mt-0.5">Edit Farmer Record</h3>
      </div>
      <button type="button" onclick="closeEditFarmer()" class="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100 cursor-pointer">
        <i data-lucide="x" class="w-4 h-4"></i>
      </button>
    </div>

    <form method="POST" class="space-y-3 text-sm">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
      <input type="hidden" name="action" value="update_farmer">
      <input type="hidden" name="active_tab" value="farmers">
      <input type="hidden" name="farmer_id" id="editFarmerId">

      <div>
        <label class="block text-xs font-semibold text-slate-600 mb-1">RSBSA Reference Number</label>
        <input type="text" name="rsbsa_number" id="editRsbsa" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
      </div>

      <div class="grid grid-cols-3 gap-2">
        <div>
          <label class="block text-xs font-semibold text-slate-600 mb-1">First Name</label>
          <input type="text" name="first_name" id="editFirst" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-600 mb-1">Middle</label>
          <input type="text" name="middle_name" id="editMiddle" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-600 mb-1">Last Name</label>
          <input type="text" name="last_name" id="editLast" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
        </div>
      </div>

      <div>
        <label class="block text-xs font-semibold text-slate-600 mb-1">Barangay</label>
        <select name="barangay_id" id="editBrgy" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
          <?php foreach ($barangays_list as $b): ?>
            <option value="<?= (int)$b['id'] ?>">#<?= (int)$b['brgy_number'] ?> — <?= htmlspecialchars($b['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div>
        <label class="block text-xs font-semibold text-slate-600 mb-1">Farmer Association</label>
        <select name="association_id" id="editAssoc" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
          <option value="">Independent / Unaffiliated</option>
          <?php foreach ($associations_list as $a): ?>
            <option value="<?= (int)$a['id'] ?>">Cluster <?= (int)$a['cluster_number'] ?> — <?= htmlspecialchars($a['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="grid grid-cols-2 gap-2">
        <div>
          <label class="block text-xs font-semibold text-slate-600 mb-1">Farm Area (ha)</label>
          <input type="number" step="0.01" min="0" name="farm_area_ha" id="editArea" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-600 mb-1">Ecosystem</label>
          <select name="ecosystem_type" id="editEco" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
            <option value="Irrigated">Irrigated</option>
            <option value="Rainfed-Lowland">Rainfed-Lowland</option>
            <option value="Rainfed-Upland">Rainfed-Upland</option>
          </select>
        </div>
      </div>

      <div>
        <label class="block text-xs font-semibold text-slate-600 mb-1">Contact Number</label>
        <input type="text" name="contact_number" id="editContact" placeholder="09XXXXXXXXX" class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700">
      </div>

      <div class="flex items-center justify-end gap-2 pt-3 border-t border-slate-100">
        <button type="button" onclick="closeEditFarmer()" class="px-4 py-2 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 text-sm font-medium text-slate-700 cursor-pointer">Cancel</button>
        <button type="submit" class="px-4 py-2 rounded-xl bg-emerald-800 hover:bg-emerald-900 text-white text-sm font-semibold cursor-pointer">Save Changes</button>
      </div>
    </form>
  </div>
</div>

<!-- Delete Farmer Confirmation Modal -->
<div id="deleteFarmerModal"
     style="display: none;"
     class="fixed inset-0 z-50 items-center justify-center bg-slate-950/60 p-4"
     role="dialog"
     aria-modal="true"
     aria-labelledby="deleteFarmerTitle">
  <div class="w-full max-w-sm rounded-2xl bg-white p-6 shadow-xl border border-slate-200">
    <div class="flex items-start gap-3.5">
      <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-red-100 text-red-700">
        <i data-lucide="trash-2" class="w-5 h-5"></i>
      </div>
      <div>
        <h3 id="deleteFarmerTitle" class="text-base font-semibold text-slate-900">Delete Farmer Record?</h3>
        <p class="mt-1 text-sm text-slate-600">
          You are about to delete <strong id="deleteFarmerName"></strong>
          (<span id="deleteFarmerRsbsa" class="font-mono text-xs"></span>). This cannot be undone.
          Farmers with seed distribution history cannot be deleted &mdash; use Deactivate for those.
        </p>
      </div>
    </div>
    <form method="POST" class="mt-6 flex items-center justify-end gap-2.5">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
      <input type="hidden" name="action" value="delete_farmer">
      <input type="hidden" name="active_tab" value="farmers">
      <input type="hidden" name="farmer_id" id="deleteFarmerId">
      <button type="button" onclick="closeDeleteFarmer()" class="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 cursor-pointer">Cancel</button>
      <button type="submit" class="rounded-xl bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700 cursor-pointer">Yes, Delete</button>
    </form>
  </div>
</div>

<!-- Logout Confirmation Modal -->
<div id="logoutConfirmModal"
     style="display: none;"
     class="fixed inset-0 z-50 items-center justify-center bg-slate-950/60 p-4"
     role="dialog"
     aria-modal="true"
     aria-labelledby="logoutModalTitle">
  <div class="w-full max-w-sm rounded-2xl bg-white p-6 shadow-xl border border-slate-200">
    <div class="flex items-start gap-3.5">
      <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-amber-100 text-amber-700">
        <i data-lucide="log-out" class="w-5 h-5"></i>
      </div>
      <div>
        <h3 id="logoutModalTitle" class="text-base font-semibold text-slate-900">
          Confirm Sign Out
        </h3>
        <p class="mt-1 text-sm text-slate-600">
          Are you sure you want to log out of your current OMAg Labo session? Any unsaved form changes will be lost.
        </p>
      </div>
    </div>

    <div class="mt-6 flex items-center justify-end gap-2.5">
      <button type="button"
              id="cancelLogoutBtn"
              class="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 transition cursor-pointer">
        Cancel
      </button>
      <a id="confirmLogoutBtn"
         href="login.php?action=logout"
         class="rounded-xl bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700 transition">
        Yes, Log Out
      </a>
    </div>
  </div>
</div>

<script>
  lucide.createIcons();

  const tabTitles = {
    overview: 'Executive Overview & GIS Map',
    inventory: 'Seed Inventory & Viability Control',
    distribution: 'Ecosystem Seed Recommendation & Release',
    traceability: 'End-to-End Lot Number Traceability',
    feedback: 'Farmer Feedback & Field Monitoring',
    farmers: 'RSBSA Farmer Registry Oversight',
    reports: 'Municipal Financial & Status Reports',
    notifications: 'Automated Viability & Testing Alerts',
    masterdata: 'Master Data & Reference Configuration',
    users: 'User & Access Management'
  };

  function toggleMobileSidebar(show) {
    const sidebar = document.getElementById('sidebar');
    const backdrop = document.getElementById('sidebarBackdrop');
    if (!sidebar || !backdrop) return;
    if (show) {
      sidebar.classList.remove('-translate-x-full');
      backdrop.classList.remove('hidden');
    } else {
      sidebar.classList.add('-translate-x-full');
      backdrop.classList.add('hidden');
    }
  }

  function switchTab(tabKey, btnEl) {
    document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
    document.querySelectorAll('.nav-btn').forEach(b => b.classList.remove('active'));
    const target = document.getElementById('tab-' + tabKey);
    if (target) target.classList.add('active');
    if (btnEl) btnEl.classList.add('active');
    document.getElementById('pageTitle').textContent = tabTitles[tabKey] || 'Admin Console';
    toggleMobileSidebar(false);
    if (tabKey === 'overview' && window.laboMapInstance) {
      setTimeout(() => { window.laboMapInstance.invalidateSize(); if (window.laboBounds && window.laboBounds.length) window.laboMapInstance.fitBounds(window.laboBounds, { padding: [25, 25] }); }, 150);
    }
  }

  // Ecosystem Doughnut Chart
  const ctx = document.getElementById('ecosystemChart').getContext('2d');
  new Chart(ctx, {
    type: 'doughnut',
    data: {
      labels: ['Irrigated', 'Rainfed-Upland', 'Rainfed-Lowland'],
      datasets: [{
        data: [<?= round($eco_irr, 2) ?>, <?= round($eco_upl, 2) ?>, <?= round($eco_low, 2) ?>],
        backgroundColor: ['#059669', '#0284c7', '#d97706'],
        borderWidth: 2,
        borderColor: '#ffffff'
      }]
    },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      plugins: {
        legend: {
          position: 'bottom',
          labels: { boxWidth: 10, padding: 14, font: { size: 11, family: 'Inter' } }
        }
      },
      cutout: '68%'
    }
  });

  // Leaflet GIS Map of Labo, Camarines Norte (Centered at 14.1558° N, 122.8300° E)
  const barangaysData = <?= json_encode($financial_report) ?>;
  const varietiesData = <?= json_encode($varieties_list) ?>;

  const LABO_COORDS = {1:[14.1511,122.8355],2:[14.1626,122.5965],3:[14.2162,122.8332],4:[14.0841,122.7368],5:[14.2018,122.8308],6:[14.1759,122.6269],7:[14.2047,122.5956],8:[14.1893,122.6262],9:[14.1697,122.8458],10:[14.1452,122.8445],11:[14.1884,122.462],12:[14.1064,122.7589],13:[14.1369,122.7881],14:[14.169,122.8301],15:[14.1476,122.5332],16:[14.1842,122.8401],17:[14.1528,122.7595],18:[14.1682,122.5621],19:[14.1933,122.7189],20:[14.1466,122.824],21:[14.1076,122.6264],22:[14.1532,122.6503],23:[14.1897,122.8421],24:[14.1569,122.8616],25:[14.1906,122.4904],26:[14.1568,122.8312],27:[14.1382,122.8597],28:[14.1562,122.8295],29:[14.0607,122.8121],30:[14.1203,122.8161],31:[14.136,122.8315],32:[14.1722,122.6653],33:[14.1989,122.8002],34:[14.125,122.745],35:[14.1517,122.8459],36:[14.1637,122.6169],37:[14.1098,122.5786],38:[14.1415,122.5805],39:[14.1617,122.7282],40:[14.1672,122.8119],41:[14.1372,122.7668],42:[14.1127,122.7847],43:[14.0998,122.6889],44:[14.1631,122.7837],45:[14.1534,122.8286],46:[14.1104,122.8256],47:[14.1529,122.83],48:[14.183,122.8576],49:[14.1626,122.6912],50:[14.1824,122.7842],51:[14.1876,122.5077],52:[14.0929,122.7844]}; // real barangay centroids (Malangcao-Basud #34 is approximate)
  window.laboBounds = [];
  window.laboMapInstance = L.map('laboMap').setView([14.1558, 122.8300], 11);
  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: '&copy; OpenStreetMap contributors'
  }).addTo(window.laboMapInstance);

  barangaysData.forEach((b, idx) => {
    const angle = (idx / barangaysData.length) * Math.PI * 2;
    const radius = 0.015 + ((idx % 5) * 0.016);
    const gc = LABO_COORDS[b.brgy_number];
    const lat = gc ? gc[0] : 14.1558 + Math.sin(angle) * radius;
    const lng = gc ? gc[1] : 122.8300 + Math.cos(angle) * radius;
    window.laboBounds.push([lat, lng]);

    let color = '#64748b';
    if (b.dominant_ecosystem === 'Irrigated') color = '#059669';
    else if (b.dominant_ecosystem === 'Rainfed-Lowland') color = '#d97706';
    else if (b.dominant_ecosystem === 'Rainfed-Upland') color = '#0284c7';

    L.circleMarker([lat, lng], {
      radius: Math.max(6, Math.min(16, Math.sqrt(parseFloat(b.total_ha) || 1) * 1.1)),
      fillColor: color,
      color: '#ffffff',
      weight: 1.5,
      fillOpacity: 0.88
    }).addTo(window.laboMapInstance).bindPopup(`
      <div style="font-family:Inter,sans-serif;font-size:12px;min-width:185px;">
        <strong>#${b.brgy_number} ${b.barangay_name}</strong><br>
        <span style="color:${color};font-weight:600;">${b.dominant_ecosystem}</span><br><hr style="margin:4px 0;">
        Irrigated: <b>${parseFloat(b.irrigated_ha).toFixed(2)} ha</b><br>
        Rainfed-Low: <b>${parseFloat(b.rainfed_lowland_ha).toFixed(2)} ha</b><br>
        Rainfed-Up: <b>${parseFloat(b.rainfed_upland_ha).toFixed(2)} ha</b><br>
        Distributed: <b>${b.total_bags_distributed} bags</b> (₱${parseFloat(b.total_cost_php).toLocaleString()})
      </div>
    `);
  });

  if (window.laboBounds.length) window.laboMapInstance.fitBounds(window.laboBounds, { padding: [25, 25] });

  // ----------------------------------------------------------------------
  // ALERTS TAB
  // ----------------------------------------------------------------------
  function filterAlerts() {
    const query = (document.getElementById('alertSearchInput')?.value || '').trim().toLowerCase();
    const typeVal = document.getElementById('alertTypeFilter')?.value || 'ALL';
    const statusVal = document.getElementById('alertStatusFilter')?.value || 'ALL';

    document.querySelectorAll('#alertsList .alert-item').forEach(el => {
      const matchesQuery = !query || (el.dataset.search || '').includes(query);
      const matchesType = typeVal === 'ALL' || el.dataset.type === typeVal;
      const isOverdue = el.dataset.overdue === '1';
      const status = el.dataset.status;

      let matchesStatus = true;
      if (statusVal === 'UNRESOLVED') matchesStatus = status === 'UNRESOLVED';
      else if (statusVal === 'OVERDUE') matchesStatus = isOverdue;
      else if (statusVal === 'RESOLVED') matchesStatus = status === 'RESOLVED';

      el.style.display = (matchesQuery && matchesType && matchesStatus) ? '' : 'none';
    });

    syncBulkAlertState();
  }

  function resetAlertFilters() {
    const searchEl = document.getElementById('alertSearchInput');
    const typeEl = document.getElementById('alertTypeFilter');
    const statusEl = document.getElementById('alertStatusFilter');
    if (searchEl) searchEl.value = '';
    if (typeEl) typeEl.value = 'ALL';
    if (statusEl) statusEl.value = 'ALL';
    filterAlerts();
  }

  function toggleAllAlertCheckboxes(checked) {
    document.querySelectorAll('#alertsList .alert-item').forEach(item => {
      if (item.style.display === 'none') return;
      const cb = item.querySelector('.alert-checkbox');
      if (cb) cb.checked = checked;
    });
    syncBulkAlertState();
  }

  function syncBulkAlertState() {
    const checkedBoxes = Array.from(document.querySelectorAll('#alertsList .alert-checkbox:checked'));
    const countEl = document.getElementById('selectedAlertCount');
    const btnEl = document.getElementById('bulkResolveBtn');
    const selectAllEl = document.getElementById('selectAllAlerts');

    if (countEl) countEl.textContent = String(checkedBoxes.length);
    if (btnEl) btnEl.disabled = checkedBoxes.length === 0;

    if (selectAllEl) {
      const visibleUnresolved = Array.from(document.querySelectorAll('#alertsList .alert-item'))
        .filter(item => item.style.display !== 'none' && item.querySelector('.alert-checkbox'))
        .map(item => item.querySelector('.alert-checkbox'));
      selectAllEl.checked = visibleUnresolved.length > 0 && visibleUnresolved.every(cb => cb.checked);
    }
  }

  function resolveSingleAlert(alertId, isOverdue) {
    if (isOverdue) {
      const ok = confirm('This alert is marked OVERDUE. Are you sure you want to mark it as resolved without logging a new test first?');
      if (!ok) return;
    }
    const form = document.getElementById('singleAlertResolveForm');
    const idInput = document.getElementById('singleAlertIdInput');
    if (form && idInput) {
      idInput.value = String(alertId);
      form.submit();
    }
  }

  function confirmBulkResolve() {
    const checkedCount = document.querySelectorAll('#alertsList .alert-checkbox:checked').length;
    if (checkedCount === 0) return false;
    return confirm(`Mark ${checkedCount} selected alert(s) as resolved?`);
  }

  function jumpToViabilityTest(lotId) {
    const invBtn = Array.from(document.querySelectorAll('.nav-btn'))
      .find(btn => btn.getAttribute('onclick')?.includes("'inventory'"));
    switchTab('inventory', invBtn || null);

    const lotSelect = document.querySelector('#tab-inventory select[name="seed_lot_id"]');
    if (lotSelect) {
      lotSelect.value = String(lotId);
      lotSelect.scrollIntoView({ behavior: 'smooth', block: 'center' });
      lotSelect.focus();
    }
  }

  syncBulkAlertState();

  // Open active tab on page load if returned from a POST action
  const initialActiveTab = <?= json_encode($active_tab) ?>;
  if (initialActiveTab && initialActiveTab !== 'overview') {
    const matchingNavBtn = Array.from(document.querySelectorAll('.nav-btn'))
      .find(btn => btn.getAttribute('onclick')?.includes(`'${initialActiveTab}'`));
    switchTab(initialActiveTab, matchingNavBtn || null);
  }

  // ----------------------------------------------------------------------
  // RECOMMENDATION & RELEASE
  // ----------------------------------------------------------------------
  function getSuitableVarietiesForEcosystem(eco) {
    return varietiesData.filter(v => {
      if (eco === 'Irrigated') return parseInt(v.suitable_irrigated) === 1;
      if (eco === 'Rainfed-Lowland') return parseInt(v.suitable_rainfed_lowland) === 1;
      if (eco === 'Rainfed-Upland') return parseInt(v.suitable_rainfed_upland) === 1;
      return false;
    });
  }

  function updateRecommendation(syncedFromFarmer = false, farmerEcosystem = null) {
    const sel = document.getElementById('recBarangaySelect');
    if (!sel) return;
    const opt = sel.options[sel.selectedIndex];
    const irr = parseFloat(opt.dataset.irr || '0');
    const low = parseFloat(opt.dataset.low || '0');
    const upl = parseFloat(opt.dataset.upl || '0');
    const brgyDom = opt.dataset.dom || 'None';
    const activeEco = farmerEcosystem || brgyDom;

    const syncPill = document.getElementById('syncStatusPill');
    if (syncPill) {
      syncPill.classList.toggle('hidden', !syncedFromFarmer);
    }

    const suitable = getSuitableVarietiesForEcosystem(activeEco);
    const unsuitable = varietiesData.filter(v => !suitable.includes(v));

    let html = `
      <div class="flex flex-wrap justify-between items-center gap-2 border-b border-slate-200 pb-2">
        <div>
          <span class="font-bold text-slate-900">${opt.dataset.name}</span>
          ${farmerEcosystem && farmerEcosystem !== brgyDom
            ? `<span class="block text-[11px] text-slate-500">Barangay Dominant: ${brgyDom} &bull; Farmer Parcel: <b>${farmerEcosystem}</b></span>`
            : ''}
        </div>
        <span class="px-2 py-0.5 rounded bg-emerald-100 text-emerald-800 font-semibold">${activeEco}</span>
      </div>
      <div class="grid grid-cols-3 gap-2 text-center py-1">
        <div class="bg-white p-2 rounded-lg border border-slate-200"><span class="block text-[10px] text-slate-400">Irrigated</span><b>${irr.toFixed(2)} ha</b></div>
        <div class="bg-white p-2 rounded-lg border border-slate-200"><span class="block text-[10px] text-slate-400">Rainfed-Low</span><b>${low.toFixed(2)} ha</b></div>
        <div class="bg-white p-2 rounded-lg border border-slate-200"><span class="block text-[10px] text-slate-400">Rainfed-Up</span><b>${upl.toFixed(2)} ha</b></div>
      </div>
      <div>
        <p class="font-semibold text-emerald-800 mb-1.5">Recommended Varieties for ${activeEco}:</p>
        <div class="flex flex-wrap gap-1.5">
          ${suitable.length
            ? suitable.map(v => `<button type="button" data-variety="${String(v.variety_name).replace(/"/g, '&quot;')}" onclick="selectLotByVariety(this.dataset.variety)" title="Click to select a viable lot of ${String(v.variety_name).replace(/"/g, '&quot;')}" class="px-2.5 py-1 rounded-md bg-emerald-800 hover:bg-emerald-900 text-white font-medium transition cursor-pointer">${v.variety_name} (${v.seed_type})</button>`).join('')
            : '<span class="text-slate-400">No active rice area recorded</span>'}
        </div>
      </div>
    `;

    if (unsuitable.length && activeEco !== 'None') {
      html += `
        <div class="pt-1">
          <p class="font-semibold text-red-700 mb-1">Not Recommended for ${activeEco}:</p>
          <p class="text-slate-500">${unsuitable.map(v => v.variety_name).join(', ')}</p>
        </div>
      `;
    }
    document.getElementById('recResultBox').innerHTML = html;
  }

  function selectLotByVariety(varietyName) {
    const lotSel = document.getElementById('distLotSelect');
    if (!lotSel) return;
    const match = Array.from(lotSel.options).find(
      opt => !opt.hidden && (opt.dataset.variety || '').toLowerCase() === varietyName.toLowerCase()
    );
    if (match) {
      lotSel.value = match.value;
      onFarmerOrLotChange();
    } else {
      alert(`No viable stock currently available for ${varietyName}.`);
    }
  }

  let currentSuggestedBags = 2;
  let currentMaxCapBags = 10;

  function onFarmerSelected() {
    const farmerSel = document.getElementById('distFarmerSelect');
    const brgySel = document.getElementById('recBarangaySelect');
    const bagsInput = document.getElementById('bagsReleasedInput');
    if (!farmerSel || !brgySel) return;

    const fOpt = farmerSel.options[farmerSel.selectedIndex];
    if (fOpt && fOpt.value) {
      if (fOpt.dataset.brgyId) {
        brgySel.value = fOpt.dataset.brgyId;
      }
      const eco = fOpt.dataset.eco || null;
      updateRecommendation(true, eco);

      // Smart allocation (2 bags/ha standard seeding rate) & seasonal cap
      const area = parseFloat(fOpt.dataset.area || '1');
      currentSuggestedBags = Math.max(1, Math.round(area * 2));
      currentMaxCapBags = Math.max(2, Math.min(20, Math.ceil(area * 2) + 2));

      if (bagsInput) {
        bagsInput.value = String(currentSuggestedBags);
      }
    } else {
      updateRecommendation(false, null);
    }

    filterLotOptions();
    onFarmerOrLotChange();
  }

  function applyRecommendedBagCap() {
    const bagsInput = document.getElementById('bagsReleasedInput');
    if (bagsInput) {
      bagsInput.value = String(currentSuggestedBags);
      onFarmerOrLotChange();
    }
  }

  function filterFarmerOptions() {
    const q = (document.getElementById('farmerQuickFilter')?.value || '').trim().toLowerCase();
    const farmerSel = document.getElementById('distFarmerSelect');
    if (!farmerSel) return;

    Array.from(farmerSel.options).forEach((opt, idx) => {
      if (idx === 0) return; // keep placeholder
      opt.hidden = q !== '' && !opt.textContent.toLowerCase().includes(q);
    });
  }

  function filterLotOptions() {
    const q = (document.getElementById('lotQuickFilter')?.value || '').trim().toLowerCase();
    const recOnly = document.getElementById('recommendedLotsOnlyToggle')?.checked || false;
    const lotSel = document.getElementById('distLotSelect');
    const farmerSel = document.getElementById('distFarmerSelect');
    const brgySel = document.getElementById('recBarangaySelect');
    if (!lotSel) return;

    const fOpt = farmerSel?.options[farmerSel.selectedIndex];
    const bOpt = brgySel?.options[brgySel.selectedIndex];
    const activeEco = (fOpt && fOpt.value) ? (fOpt.dataset.eco || '') : (bOpt?.dataset.dom || '');
    const suitableNames = new Set(
      getSuitableVarietiesForEcosystem(activeEco).map(v => (v.variety_name || '').toLowerCase())
    );

    let firstVisible = null;
    Array.from(lotSel.options).forEach(opt => {
      if (!opt.value) return;
      const matchesText = q === '' || opt.textContent.toLowerCase().includes(q);
      const matchesRec = !recOnly || suitableNames.size === 0 || suitableNames.has((opt.dataset.variety || '').toLowerCase());
      const visible = matchesText && matchesRec;
      opt.hidden = !visible;
      if (visible && !firstVisible) firstVisible = opt;
    });

    if (lotSel.selectedOptions[0]?.hidden && firstVisible) {
      lotSel.value = firstVisible.value;
    }
    onFarmerOrLotChange();
  }

  function onFarmerOrLotChange() {
    const farmerSel = document.getElementById('distFarmerSelect');
    const lotSel = document.getElementById('distLotSelect');
    const bagsInput = document.getElementById('bagsReleasedInput');
    const brgySel = document.getElementById('recBarangaySelect');

    const bannerEl = document.getElementById('farmerContextBanner');
    const bannerTextEl = document.getElementById('farmerContextText');
    const capTextEl = document.getElementById('bagCapGuidanceText');
    const lotMetaEl = document.getElementById('lotMetaStrip');
    const warnEl = document.getElementById('suitabilityWarning');
    const capWarnEl = document.getElementById('capOverWarning');
    const weightEl = document.getElementById('estWeightText');
    const valueEl = document.getElementById('estValueText');
    const remEl = document.getElementById('remStockText');
    const submitBtn = document.getElementById('releaseSubmitBtn');

    const fOpt = farmerSel?.options[farmerSel.selectedIndex];
    const lOpt = lotSel?.options[lotSel.selectedIndex];
    const bOpt = brgySel?.options[brgySel.selectedIndex];

    const bags = Math.max(0, parseInt(bagsInput?.value || '0', 10) || 0);
    const avail = lOpt ? parseInt(lOpt.dataset.avail || '0', 10) : 0;
    const weightPerBag = lOpt ? parseFloat(lOpt.dataset.weight || '0') : 0;
    const costPerBag = lOpt ? parseFloat(lOpt.dataset.cost || '0') : 0;

    if (weightEl) weightEl.textContent = `${(bags * weightPerBag).toFixed(2)} kg`;
    if (valueEl) valueEl.textContent = `₱${(bags * costPerBag).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
    if (remEl) {
      const remaining = avail - bags;
      remEl.textContent = (lOpt && lOpt.value) ? `${remaining} bags` : '—';
      remEl.className = remaining < 0 ? 'text-sm text-red-600 font-bold' : 'text-sm text-slate-900 font-bold';
    }
    if (submitBtn) {
      submitBtn.disabled = (!lOpt || !lOpt.value || bags <= 0 || bags > avail);
    }

    // Lot FIFO & Viability Strip
    if (lotMetaEl && lOpt && lOpt.value) {
      const isFifo = lOpt.dataset.fifo === '1';
      lotMetaEl.innerHTML = `
        <span>${isFifo ? '<strong class="text-emerald-700">FIFO Recommended Lot</strong> &bull; ' : ''}Germination: <strong>${lOpt.dataset.viab}%</strong> &bull; Next Test Due: <strong>${lOpt.dataset.due}</strong></span>
        <span>Unit Cost: <strong>₱${costPerBag.toLocaleString()}</strong> / ${weightPerBag}kg bag</span>
      `;
    } else if (lotMetaEl) {
      lotMetaEl.innerHTML = '';
    }

    // Farmer Guidance Banner & Cap Check
    if (fOpt && fOpt.value && bannerEl && bannerTextEl && capTextEl) {
      const area = parseFloat(fOpt.dataset.area || '0');
      const eco = fOpt.dataset.eco || '';
      const fBrgy = fOpt.dataset.brgyName || '';
      bannerTextEl.innerHTML = `<strong>${fBrgy}</strong> &bull; Ecosystem: <strong>${eco}</strong> &bull; Registered Area: <strong>${area.toFixed(2)} ha</strong>`;
      capTextEl.innerHTML = `OMAg Allocation Guide (2 bags/ha): <strong>${currentSuggestedBags} bag(s)</strong> suggested &bull; Seasonal Cap Threshold: <strong>${currentMaxCapBags} bag(s)</strong>`;
      bannerEl.classList.remove('hidden');

      if (capWarnEl) {
        if (bags > currentMaxCapBags) {
          capWarnEl.textContent = `Allocation Warning: ${bags} bags exceeds the ${currentMaxCapBags}-bag seasonal guidance cap for ${area.toFixed(2)} ha.`;
          capWarnEl.classList.remove('hidden');
        } else {
          capWarnEl.classList.add('hidden');
        }
      }
    } else {
      if (bannerEl) bannerEl.classList.add('hidden');
      if (capWarnEl) capWarnEl.classList.add('hidden');
    }

    // Ecosystem Suitability Warning
    const activeEco = (fOpt && fOpt.value) ? (fOpt.dataset.eco || '') : (bOpt?.dataset.dom || '');
    if (warnEl && lOpt && lOpt.value && activeEco && activeEco !== 'None') {
      const lotVarietyName = (lOpt.dataset.variety || '').toLowerCase();
      const suitable = getSuitableVarietiesForEcosystem(activeEco);
      const isSuitable = suitable.some(v => (v.variety_name || '').toLowerCase() === lotVarietyName);

      if (!isSuitable) {
        warnEl.textContent = `Ecosystem Alert: "${lOpt.dataset.variety}" is not listed as suitable for ${activeEco} farms. Verify before confirming release.`;
        warnEl.classList.remove('hidden');
      } else {
        warnEl.classList.add('hidden');
      }
    } else if (warnEl) {
      warnEl.classList.add('hidden');
    }
  }

  function printReleaseReceipt() {
    const receipt = document.getElementById('releaseReceiptCard');
    if (!receipt) return;
    const win = window.open('', '_blank', 'width=760,height=620');
    if (!win) { alert('Please allow pop-ups to print the release slip.'); return; }
    win.document.write(`
      <!DOCTYPE html>
      <html>
      <head>
        <title>OMAg Labo Seed Release Receipt</title>
        <style>
          body { font-family: Arial, sans-serif; padding: 28px; color: #0f172a; }
          .header { border-bottom: 2px solid #064e3b; padding-bottom: 12px; margin-bottom: 18px; }
          .header h1 { margin: 0; font-size: 18px; color: #064e3b; }
          .header p { margin: 4px 0 0; font-size: 12px; color: #475569; }
          .grid { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 14px; font-size: 13px; }
          .grid > div { border: 1px solid #cbd5e1; border-radius: 8px; padding: 12px; }
          .grid p { margin: 4px 0; }
          .sign { margin-top: 42px; display: flex; justify-content: space-between; font-size: 12px; }
          .line { border-top: 1px solid #334155; width: 220px; padding-top: 4px; text-align: center; }
        </style>
      </head>
      <body>
        <div class="header">
          <img src="${new URL(LGU_LOGO, location.href).href}" alt="" style="height:56px;float:left;margin-right:8px" onerror="this.remove()"><img src="${new URL(OMAG_LOGO, location.href).href}" alt="" style="height:56px;float:left;margin-right:12px" onerror="this.remove()">
          <h1>OFFICE OF THE MUNICIPAL AGRICULTURIST — LABO, CAMARINES NORTE</h1>
          <p>Palay Seed Distribution &amp; Traceability System &bull; Official Release Acknowledgment Slip</p>
        </div>
        ${receipt.querySelector('.grid').outerHTML}
        <div class="sign">
          <div class="line">Farmer / Representative Signature</div>
          <div class="line">OMAg Releasing Officer Signature</div>
        </div>
        <script>window.onload = function(){ window.print(); };<\/script>
      </body>
      </html>
    `);
    win.document.close();
  }

  updateRecommendation();
  onFarmerOrLotChange();

  // ----------------------------------------------------------------------
  // LOT TRACEABILITY
  // ----------------------------------------------------------------------
  const lotChainData = <?= json_encode($lotLookupMap) ?>;
  const OMAG_LOGO = <?= json_encode($OMAG_LOGO) ?>;
  const LGU_LOGO  = <?= json_encode($LGU_LOGO) ?>;

  function filterTraceTable() {
    const q = (document.getElementById('traceSearch')?.value || '').trim().toLowerCase();
    const brgyFilter = document.getElementById('traceBarangayFilter')?.value || 'ALL';
    const varFilter = document.getElementById('traceVarietyFilter')?.value || 'ALL';
    const seasonFilter = document.getElementById('traceSeasonFilter')?.value || 'ALL';

    let visibleCount = 0;
    let totalBags = 0;
    let totalWeight = 0;
    let totalCost = 0;

    document.querySelectorAll('#traceTable tbody tr.trace-row').forEach(tr => {
      const matchesText = !q || tr.textContent.toLowerCase().includes(q);
      const matchesBrgy = brgyFilter === 'ALL' || tr.dataset.barangay === brgyFilter;
      const matchesVar = varFilter === 'ALL' || tr.dataset.variety === varFilter;
      const matchesSeason = seasonFilter === 'ALL' || tr.dataset.season === seasonFilter;

      const show = matchesText && matchesBrgy && matchesVar && matchesSeason;
      tr.style.display = show ? '' : 'none';

      if (show) {
        visibleCount++;
        if (tr.dataset.status === 'Cancelled') return; // cancelled releases don't count toward totals
        totalBags += parseInt(tr.dataset.bags || '0', 10);
        totalWeight += parseFloat(tr.dataset.weight || '0');
        totalCost += parseFloat(tr.dataset.cost || '0');
      }
    });

    const countEl = document.getElementById('traceCountSummary');
    const bagsEl = document.getElementById('traceBagsSummary');
    const weightEl = document.getElementById('traceWeightSummary');
    const valueEl = document.getElementById('traceValueSummary');

    if (countEl) countEl.textContent = String(visibleCount);
    if (bagsEl) bagsEl.textContent = `${totalBags.toLocaleString()} bags`;
    if (weightEl) weightEl.textContent = `${totalWeight.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })} kg`;
    if (valueEl) valueEl.textContent = `₱${totalCost.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
  }

  function resetTraceFilters() {
    const searchEl = document.getElementById('traceSearch');
    const brgyEl = document.getElementById('traceBarangayFilter');
    const varEl = document.getElementById('traceVarietyFilter');
    const seasonEl = document.getElementById('traceSeasonFilter');
    if (searchEl) searchEl.value = '';
    if (brgyEl) brgyEl.value = 'ALL';
    if (varEl) varEl.value = 'ALL';
    if (seasonEl) seasonEl.value = 'ALL';
    filterTraceTable();
  }

  function openLotTraceModal(lotNumber) {
    const modal = document.getElementById('lotTraceModal');
    const titleEl = document.getElementById('lotTraceModalTitle');
    const bodyEl = document.getElementById('lotTraceModalBody');
    const filterBtn = document.getElementById('filterByModalLotBtn');
    if (!modal || !titleEl || !bodyEl) return;

    const lot = lotChainData[lotNumber];
    const matchingRows = Array.from(document.querySelectorAll('#traceTable tbody tr.trace-row'))
      .filter(tr => tr.dataset.lotNumber === lotNumber && tr.dataset.status !== 'Cancelled');

    const releasedBags = matchingRows.reduce((sum, tr) => sum + parseInt(tr.dataset.bags || '0', 10), 0);
    const releasedValue = matchingRows.reduce((sum, tr) => sum + parseFloat(tr.dataset.cost || '0'), 0);
    const distinctBarangays = new Set(matchingRows.map(tr => tr.dataset.barangay).filter(Boolean)).size;

    titleEl.textContent = `Lot Trace: ${lotNumber}`;

    if (!lot) {
      bodyEl.innerHTML = `<p class="text-slate-500">Lot metadata not found in current inventory. Releases recorded under this lot: <strong>${matchingRows.length}</strong> (${releasedBags} bags across ${distinctBarangays} barangay(s)).</p>`;
    } else {
      bodyEl.innerHTML = `
        <div class="grid grid-cols-2 gap-2.5 bg-slate-50 p-3.5 rounded-xl border border-slate-200/80">
          <div><span class="text-slate-400 block text-[10px] uppercase">Variety</span><strong>${lot.variety_name} (${lot.seed_type})</strong></div>
          <div><span class="text-slate-400 block text-[10px] uppercase">Viability Status</span><strong>${lot.viability_status} (${lot.viability_percentage}%)</strong></div>
          <div><span class="text-slate-400 block text-[10px] uppercase">Source / Supplier</span><strong>${lot.source_supplier}</strong></div>
          <div><span class="text-slate-400 block text-[10px] uppercase">Next Test Due</span><strong>${lot.next_test_due_date || '—'}</strong></div>
          <div><span class="text-slate-400 block text-[10px] uppercase">Received / Remaining</span><strong>${lot.total_bags_received} / ${lot.available_bags} bags</strong></div>
          <div><span class="text-slate-400 block text-[10px] uppercase">Downstream Releases</span><strong>${matchingRows.length} tx (${releasedBags} bags &bull; ₱${releasedValue.toLocaleString(undefined, { minimumFractionDigits: 2 })})</strong></div>
          <div class="col-span-2"><span class="text-slate-400 block text-[10px] uppercase">Received / Last Tested</span><strong>Received: ${lot.date_received || '—'} &bull; Last Tested: ${lot.last_tested_date || '—'} &bull; Barangays Reached: ${distinctBarangays}</strong></div>
        </div>
      `;
    }

    if (filterBtn) {
      filterBtn.onclick = function () {
        const searchEl = document.getElementById('traceSearch');
        if (searchEl) {
          searchEl.value = lotNumber;
          filterTraceTable();
        }
        closeLotTraceModal();
      };
    }

    modal.style.display = 'flex';
  }

  function closeLotTraceModal() {
    const modal = document.getElementById('lotTraceModal');
    if (modal) modal.style.display = 'none';
  }

  function printTraceRowSlip(item) {
    if (!item) return;
    const win = window.open('', '_blank', 'width=760,height=620');
    if (!win) { alert('Please allow pop-ups to print the release slip.'); return; }
    win.document.write(`
      <!DOCTYPE html>
      <html>
      <head>
        <title>OMAg Labo Release Slip — ${item.release_code}</title>
        <style>
          body { font-family: Arial, sans-serif; padding: 28px; color: #0f172a; }
          .header { border-bottom: 2px solid #064e3b; padding-bottom: 12px; margin-bottom: 18px; }
          .header h1 { margin: 0; font-size: 17px; color: #064e3b; }
          .header p { margin: 4px 0 0; font-size: 12px; color: #475569; }
          .meta { display: flex; justify-content: space-between; font-size: 12px; margin-bottom: 14px; background: #f8fafc; padding: 10px 14px; border-radius: 8px; border: 1px solid #e2e8f0; }
          .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; font-size: 13px; }
          .box { border: 1px solid #cbd5e1; border-radius: 8px; padding: 12px; }
          .box h3 { margin: 0 0 8px; font-size: 11px; text-transform: uppercase; color: #64748b; }
          .row { margin: 5px 0; }
          .sign { margin-top: 44px; display: flex; justify-content: space-between; font-size: 12px; }
          .line { border-top: 1px solid #334155; width: 220px; padding-top: 4px; text-align: center; }
        </style>
      </head>
      <body>
        <div class="header">
          <img src="${new URL(LGU_LOGO, location.href).href}" alt="" style="height:56px;float:left;margin-right:8px" onerror="this.remove()"><img src="${new URL(OMAG_LOGO, location.href).href}" alt="" style="height:56px;float:left;margin-right:12px" onerror="this.remove()">
          <h1>OFFICE OF THE MUNICIPAL AGRICULTURIST — LABO, CAMARINES NORTE</h1>
          <p>Palay Seed Distribution &amp; Traceability System &bull; Release Acknowledgment Slip</p>
        </div>
        <div class="meta">
          <div><strong>Release Code:</strong> ${item.release_code}</div>
          <div><strong>Date Distributed:</strong> ${item.date}</div>
          <div><strong>Status:</strong> ${item.status}</div>
        </div>
        <div class="grid">
          <div class="box">
            <h3>Beneficiary &amp; Location</h3>
            <div class="row"><strong>Farmer:</strong> ${item.farmer}</div>
            <div class="row"><strong>RSBSA No.:</strong> ${item.rsbsa}</div>
            <div class="row"><strong>Barangay:</strong> ${item.barangay}</div>
            <div class="row"><strong>Season:</strong> ${item.season || '—'}</div>
          </div>
          <div class="box">
            <h3>Seed Lot &amp; Allocation</h3>
            <div class="row"><strong>Lot Number:</strong> ${item.lot_number}</div>
            <div class="row"><strong>Variety:</strong> ${item.variety} ${item.seed_type ? '(' + item.seed_type + ')' : ''}</div>
            <div class="row"><strong>Quantity:</strong> ${item.bags} bags (${Number(item.weight_kg || 0).toFixed(2)} kg)</div>
            <div class="row"><strong>Subsidy Value:</strong> &#8369;${Number(item.value_php || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</div>
          </div>
        </div>
        <div class="sign">
          <div class="line">Farmer / Representative Signature</div>
          <div class="line">OMAg Releasing Officer Signature</div>
        </div>
        <script>window.onload = function(){ window.print(); };<\/script>
      </body>
      </html>
    `);
    win.document.close();
  }

  function csvCell(val) {
    return `"${String(val ?? '').replace(/"/g, '""')}"`;
  }

  function downloadCsv(filename, lines) {
    const blob = new Blob(['\uFEFF' + lines.join('\n')], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(url);
  }

  function exportTraceabilityCsv() {
    const headers = ['Release Code', 'Season', 'Lot Number', 'Variety', 'Seed Type', 'Barangay', 'RSBSA Farmer', 'RSBSA Number', 'Bags Released', 'Total Weight (kg)', 'Value (PHP)', 'Date Distributed', 'Status'];
    const lines = [headers.map(csvCell).join(',')];

    document.querySelectorAll('#traceTable tbody tr.trace-row').forEach(tr => {
      if (tr.style.display === 'none') return;
      const tds = tr.querySelectorAll('td');
      const seedType = tds[2]?.querySelector('span.block')?.textContent.trim() || '';
      const variety = tds[2]?.querySelector('span.font-medium')?.textContent.trim() || tr.dataset.variety || '';
      const barangay = tds[3]?.textContent.trim() || '';

      lines.push([
        tr.dataset.releaseCode, tr.dataset.seasonLabel, tr.dataset.lotNumber, variety, seedType,
        barangay, tr.dataset.farmer, tr.dataset.rsbsa, tr.dataset.bags, tr.dataset.weight,
        tr.dataset.cost, tr.dataset.date, tr.dataset.status
      ].map(csvCell).join(','));
    });

    downloadCsv(`omag_labo_lot_traceability_${new Date().toISOString().slice(0, 10)}.csv`, lines);
  }

  filterTraceTable();

  // ----------------------------------------------------------------------
  // FINANCIAL & STATUS REPORT (filters, live totals, CSV export)
  // ----------------------------------------------------------------------
  function fmtNum(n, d = 2) {
    return Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: d, maximumFractionDigits: d });
  }

  function filterFinancialReport() {
    const q = (document.getElementById('reportSearchInput')?.value || '').trim().toLowerCase();
    const eco = document.getElementById('reportEcoFilter')?.value || 'ALL';
    const act = document.getElementById('reportActivityFilter')?.value || 'ALL';

    let count = 0, irr = 0, low = 0, upl = 0, tot = 0, srv = 0, bags = 0, wt = 0, cost = 0;

    document.querySelectorAll('#financialReportTable tbody tr.rep-row').forEach(tr => {
      const d = tr.dataset;
      const name = (d.brgyName || '').toLowerCase();
      const num = String(d.brgyNum || '');
      const rowBags = parseInt(d.bags || '0', 10);

      const matchesQ = !q || name.includes(q) || num === q || ('#' + num) === q;
      const matchesEco = eco === 'ALL' || d.eco === eco;
      let matchesAct = true;
      if (act === 'WITH_DIST') matchesAct = rowBags > 0;
      else if (act === 'ZERO_DIST') matchesAct = rowBags === 0;

      const show = matchesQ && matchesEco && matchesAct;
      tr.style.display = show ? '' : 'none';

      if (show) {
        count++;
        irr += parseFloat(d.irr || '0');
        low += parseFloat(d.low || '0');
        upl += parseFloat(d.upl || '0');
        tot += parseFloat(d.tot || '0');
        srv += parseInt(d.srv || '0', 10);
        bags += rowBags;
        wt += parseFloat(d.wt || '0');
        cost += parseFloat(d.cost || '0');
      }
    });

    const set = (id, text) => { const el = document.getElementById(id); if (el) el.textContent = text; };
    set('repFootCount', String(count));
    set('repFootIrr', fmtNum(irr));
    set('repFootLow', fmtNum(low));
    set('repFootUpl', fmtNum(upl));
    set('repFootTot', fmtNum(tot));
    set('repFootSrv', fmtNum(srv, 0));
    set('repFootBags', fmtNum(bags, 0));
    set('repFootWt', fmtNum(wt));
    set('repFootCost', '₱' + fmtNum(cost));

    set('repSummaryArea', `${fmtNum(tot)} ha`);
    set('repSummaryEco', `Irr: ${fmtNum(irr, 1)} • RL: ${fmtNum(low, 1)} • RU: ${fmtNum(upl, 1)}`);
    set('repSummaryServed', `${fmtNum(srv, 0)} farmers`);
    set('repSummaryBrgyCount', String(count));
    set('repSummaryBags', `${fmtNum(bags, 0)} bags`);
    set('repSummaryWeight', `${fmtNum(wt)} kg total weight`);
    set('repSummaryCost', '₱' + fmtNum(cost));
    set('repSummaryAvg', `Avg. ₱${fmtNum(bags > 0 ? cost / bags : 0)} / bag`);
  }

  function resetFinancialReportFilters() {
    const s = document.getElementById('reportSearchInput');
    const e = document.getElementById('reportEcoFilter');
    const a = document.getElementById('reportActivityFilter');
    if (s) s.value = '';
    if (e) e.value = 'ALL';
    if (a) a.value = 'ALL';
    filterFinancialReport();
  }

  function exportFinancialReportCsv() {
    const headers = ['#', 'Barangay', 'Dominant Ecosystem', 'Irrigated (ha)', 'Rainfed-Lowland (ha)', 'Rainfed-Upland (ha)', 'Total Area (ha)', 'Farmers Served', 'Bags Distributed', 'Weight (kg)', 'Financial Value (PHP)'];
    const lines = [headers.map(csvCell).join(',')];

    document.querySelectorAll('#financialReportTable tbody tr.rep-row').forEach(tr => {
      if (tr.style.display === 'none') return;
      const d = tr.dataset;
      lines.push([
        d.brgyNum, d.brgyName, d.eco, d.irr, d.low, d.upl, d.tot, d.srv, d.bags, d.wt, d.cost
      ].map(csvCell).join(','));
    });

    downloadCsv(`omag_labo_financial_status_report_${new Date().toISOString().slice(0, 10)}.csv`, lines);
  }

  // ----------------------------------------------------------------------
  // RSBSA FARMER CRUD HELPERS
  // ----------------------------------------------------------------------
  function openEditFarmer(btn) {
    const d = btn.dataset;
    document.getElementById('editFarmerId').value = d.id;
    document.getElementById('editRsbsa').value    = d.rsbsa;
    document.getElementById('editFirst').value    = d.first;
    document.getElementById('editMiddle').value   = d.middle;
    document.getElementById('editLast').value     = d.last;
    document.getElementById('editBrgy').value     = d.brgy;
    document.getElementById('editAssoc').value    = (d.assoc && d.assoc !== '0') ? d.assoc : '';
    document.getElementById('editArea').value     = d.area;
    document.getElementById('editEco').value      = d.eco;
    document.getElementById('editContact').value  = d.contact;
    document.getElementById('editFarmerModal').style.display = 'flex';
  }

  function closeEditFarmer() {
    const m = document.getElementById('editFarmerModal');
    if (m) m.style.display = 'none';
  }

  function openDeleteFarmer(btn) {
    document.getElementById('deleteFarmerId').value = btn.dataset.id;
    document.getElementById('deleteFarmerName').textContent = btn.dataset.name;
    document.getElementById('deleteFarmerRsbsa').textContent = btn.dataset.rsbsa;
    document.getElementById('deleteFarmerModal').style.display = 'flex';
  }

  function closeDeleteFarmer() {
    const m = document.getElementById('deleteFarmerModal');
    if (m) m.style.display = 'none';
  }

  function filterFarmerDirectory() {
    const q = (document.getElementById('farmerDirSearch')?.value || '').trim().toLowerCase();
    const status = document.getElementById('farmerDirStatus')?.value || 'ALL';
    let shown = 0;

    document.querySelectorAll('#farmerDirTable tbody tr.farmer-row').forEach(tr => {
      const matchesText = !q || tr.textContent.toLowerCase().includes(q);
      const matchesStatus = status === 'ALL' || tr.dataset.status === status;
      const show = matchesText && matchesStatus;
      tr.style.display = show ? '' : 'none';
      if (show) shown++;
    });

    const c = document.getElementById('farmerDirCount');
    if (c) c.textContent = String(shown);
  }

  // Backdrop click closes the farmer modals
  ['editFarmerModal', 'deleteFarmerModal', 'lotTraceModal'].forEach(id => {
    const m = document.getElementById(id);
    if (m) m.addEventListener('click', e => { if (e.target === m) m.style.display = 'none'; });
  });

  document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
      closeEditFarmer();
      closeDeleteFarmer();
      closeLotTraceModal();
    }
  });
</script>

<script>
(function () {
  const modal = document.getElementById('logoutConfirmModal');
  const confirmBtn = document.getElementById('confirmLogoutBtn');
  const cancelBtn = document.getElementById('cancelLogoutBtn');
  if (!modal || !confirmBtn || !cancelBtn) return;

  function openLogoutModal(url) {
    confirmBtn.setAttribute('href', url || 'login.php?action=logout');
    modal.style.display = 'flex';
    cancelBtn.focus();
  }

  function closeLogoutModal() {
    modal.style.display = 'none';
  }

  document.addEventListener('click', function (e) {
    const trigger = e.target.closest('.js-logout-trigger');
    if (trigger) {
      e.preventDefault();
      e.stopPropagation();
      const targetUrl = trigger.getAttribute('data-logout-url') || trigger.getAttribute('href') || 'login.php?action=logout';
      openLogoutModal(targetUrl);
      return;
    }
    if (e.target === modal) {
      closeLogoutModal();
    }
  }, true);

  cancelBtn.addEventListener('click', closeLogoutModal);

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && modal.style.display === 'flex') {
      closeLogoutModal();
    }
  });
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