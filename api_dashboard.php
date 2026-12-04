<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/db.php';

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized session. Please log in again.']);
    exit;
}

$role = (string)($_SESSION['role'] ?? '');
$allowedRoles = ['field_technician', 'admin_agriculturist', 'seed_inspector'];
if (!in_array($role, $allowedRoles, true)) {
    http_response_code(403);
    echo json_encode(['error' => 'Access denied for role: ' . $role]);
    exit;
}

function getCols(PDO $pdo, string $table): array {
    $stmt = $pdo->prepare("
        SELECT COLUMN_NAME
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = :tbl
    ");
    $stmt->execute(['tbl' => $table]);
    return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function hasTbl(PDO $pdo, string $table): bool {
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = :tbl
    ");
    $stmt->execute(['tbl' => $table]);
    return (int)$stmt->fetchColumn() > 0;
}

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $action = trim((string)($_GET['action'] ?? ''));

    // Handle POST: Record Farmer Seed Distribution (Field Technician / Admin only)
    if ($method === 'POST') {
        if (!in_array($role, ['field_technician', 'admin_agriculturist'], true)) {
            http_response_code(403);
            echo json_encode(['error' => 'Access denied for role: ' . $role]);
            exit;
        }

        $raw = file_get_contents('php://input');
        $input = json_decode($raw ?: '[]', true);
        if (!is_array($input)) {
            $input = $_POST;
        }

        $farmerId     = (int)($input['farmer_id'] ?? 0);
        $batchId      = (int)($input['batch_id'] ?? 0);
        $bagsReleased = (int)($input['bags_released'] ?? 0);
        $areaCovered  = (float)($input['area_covered_ha'] ?? 0);
        $overrideJust = trim((string)($input['override_justification'] ?? ''));

        if ($farmerId <= 0 || $batchId <= 0 || $bagsReleased <= 0 || $areaCovered <= 0) {
            http_response_code(400);
            echo json_encode(['error' => 'Please select a valid farmer and seed lot, with positive bags and area.']);
            exit;
        }

        $fCols  = getCols($pdo, 'farmers');
        $bCols  = getCols($pdo, 'seed_batches');
        $vcCols = getCols($pdo, 'variety_catalog');
        $dCols  = getCols($pdo, 'seed_distributions');

        $fStmt = $pdo->prepare("SELECT * FROM farmers WHERE id = :id LIMIT 1");
        $fStmt->execute(['id' => $farmerId]);
        $farmer = $fStmt->fetch(PDO::FETCH_ASSOC);
        if (!$farmer) {
            http_response_code(404);
            echo json_encode(['error' => 'Selected RSBSA farmer not found.']);
            exit;
        }

        $batchStmt = $pdo->prepare("
            SELECT sb.*, vc.variety_code, vc.seed_class
                   " . (in_array('suitable_ecosystems', $vcCols, true) ? ", vc.suitable_ecosystems" : "") . "
                   " . (in_array('recommended_ecosystem', $vcCols, true) ? ", vc.recommended_ecosystem" : "") . "
            FROM seed_batches sb
            JOIN variety_catalog vc ON vc.id = sb.variety_id
            WHERE sb.id = :bid
            LIMIT 1
        ");
        $batchStmt->execute(['bid' => $batchId]);
        $batch = $batchStmt->fetch(PDO::FETCH_ASSOC);
        if (!$batch) {
            http_response_code(404);
            echo json_encode(['error' => 'Selected seed lot not found.']);
            exit;
        }

        $status = (string)($batch['viability_status'] ?? '');
        if (strcasecmp($status, 'Quarantined') === 0) {
            http_response_code(400);
            echo json_encode(['error' => 'BLOCKED: Seed lot is QUARANTINED and cannot be released.']);
            exit;
        }

        $bagsRemaining = (int)($batch['bags_remaining'] ?? 0);
        if ($bagsReleased > $bagsRemaining) {
            http_response_code(400);
            echo json_encode(['error' => "Insufficient stock: only {$bagsRemaining} bag(s) remaining in lot {$batch['lot_number']}."]);
            exit;
        }

        $farmerEco = (string)($farmer['ecosystem_type'] ?? 'Irrigated');
        $suitEco   = (string)($batch['suitable_ecosystems'] ?? $batch['recommended_ecosystem'] ?? '');
        $isMismatch = false;
        if ($suitEco !== '' && stripos($suitEco, $farmerEco) === false && stripos($suitEco, 'All') === false) {
            $isMismatch = true;
        }

        if ($isMismatch && $overrideJust === '') {
            http_response_code(400);
            echo json_encode([
                'error' => "Ecosystem mismatch: farmer plot is {$farmerEco} while {$batch['variety_code']} targets {$suitEco}. Provide an override justification."
            ]);
            exit;
        }

        $matchStatus = $isMismatch ? 'Override' : 'Matched';
        $distCode    = 'DIST-' . date('Ymd-His') . '-' . random_int(10, 99);

        $pdo->beginTransaction();
        try {
            $insertCols = [];
            $insertVals = [];
            $params     = [];

            $candidateData = [
                'distribution_code'      => $distCode,
                'trace_code'             => $distCode,
                'batch_id'               => $batchId,
                'farmer_id'              => $farmerId,
                'association_id'         => $farmer['association_id'] ?? null,
                'season_year'            => 'Wet Season 2026',
                'cropping_season'        => 'Wet Season',
                'bags_released'          => $bagsReleased,
                'area_covered_ha'        => $areaCovered,
                'plot_ecosystem'         => $farmerEco,
                'ecosystem_match_status' => $matchStatus,
                'override_justification' => $overrideJust !== '' ? $overrideJust : null,
                'release_date'           => date('Y-m-d'),
                'release_lat'            => $farmer['farm_lat'] ?? 14.156000,
                'release_lng'            => $farmer['farm_lng'] ?? 122.831000,
                'released_by'            => (int)$_SESSION['user_id'],
                'synced_from_offline'    => 0,
            ];

            foreach ($candidateData as $col => $val) {
                if (in_array($col, $dCols, true)) {
                    $insertCols[] = "`{$col}`";
                    $insertVals[] = ":{$col}";
                    $params[$col] = $val;
                }
            }

            $insSql = "INSERT INTO seed_distributions (" . implode(', ', $insertCols) . ") VALUES (" . implode(', ', $insertVals) . ")";
            $insStmt = $pdo->prepare($insSql);
            $insStmt->execute($params);

            $updBatch = $pdo->prepare("
                UPDATE seed_batches
                SET bags_remaining = GREATEST(0, bags_remaining - :bags)
                WHERE id = :bid
            ");
            $updBatch->execute(['bags' => $bagsReleased, 'bid' => $batchId]);

            $pdo->commit();

            echo json_encode([
                'success'           => true,
                'distribution_code' => $distCode,
                'match_status'      => $matchStatus,
                'message'           => "Distribution {$distCode} recorded ({$bagsReleased} bags of {$batch['lot_number']}).",
            ]);
            exit;
        } catch (Throwable $txErr) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            http_response_code(500);
            echo json_encode(['error' => 'Failed to save distribution: ' . $txErr->getMessage()]);
            exit;
        }
    }

    // Handle GET: Ecosystem Variety Recommendations
    if ($action === 'recommendations') {
        $eco = trim((string)($_GET['ecosystem'] ?? 'Irrigated'));
        $vcCols = getCols($pdo, 'variety_catalog');

        $traitsExpr = in_array('agronomic_traits', $vcCols, true)
            ? "COALESCE(agronomic_traits, '')"
            : (in_array('maturity_days', $vcCols, true) ? "CONCAT('Maturity: ', COALESCE(maturity_days, 0), ' days')" : "''");

        $ecoFilter = "";
        $params = [];
        if (in_array('suitable_ecosystems', $vcCols, true)) {
            $ecoFilter = "WHERE LOWER(COALESCE(suitable_ecosystems, '')) LIKE LOWER(:eco) OR LOWER(COALESCE(suitable_ecosystems, '')) LIKE '%all%'";
            $params['eco'] = '%' . $eco . '%';
        } elseif (in_array('recommended_ecosystem', $vcCols, true)) {
            $ecoFilter = "WHERE LOWER(COALESCE(recommended_ecosystem, '')) LIKE LOWER(:eco)";
            $params['eco'] = '%' . $eco . '%';
        }

        $sql = "
            SELECT
                id,
                variety_code,
                seed_class,
                {$traitsExpr} AS agronomic_traits
            FROM variety_catalog
            {$ecoFilter}
            ORDER BY variety_code ASC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        echo json_encode(['varieties' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        exit;
    }

    // Handle GET: Trace Lookup (Trace Code / Distribution Code / Lot # / RSBSA # / Surname)
    if ($action === 'trace') {
        $q = trim((string)($_GET['q'] ?? ''));
        if ($q === '') {
            echo json_encode(['results' => []]);
            exit;
        }

        $dCols = getCols($pdo, 'seed_distributions');
        $codeExpr = in_array('trace_code', $dCols, true)
            ? "COALESCE(sd.distribution_code, sd.trace_code)"
            : "sd.distribution_code";

        $like = '%' . $q . '%';
        $stmt = $pdo->prepare("
            SELECT
                {$codeExpr} AS distribution_code,
                sb.lot_number,
                vc.variety_code,
                f.rsbsa_number,
                TRIM(CONCAT_WS(' ', f.first_name, f.last_name)) AS farmer_name,
                sd.bags_released,
                sd.area_covered_ha,
                sd.release_date
            FROM seed_distributions sd
            JOIN seed_batches sb ON sb.id = sd.batch_id
            JOIN variety_catalog vc ON vc.id = sb.variety_id
            JOIN farmers f ON f.id = sd.farmer_id
            WHERE {$codeExpr} LIKE :q1
               OR sb.lot_number LIKE :q2
               OR f.rsbsa_number LIKE :q3
               OR f.last_name LIKE :q4
               OR f.first_name LIKE :q5
            ORDER BY sd.id DESC
            LIMIT 30
        ");
        $stmt->execute([
            'q1' => $like,
            'q2' => $like,
            'q3' => $like,
            'q4' => $like,
            'q5' => $like,
        ]);
        echo json_encode(['results' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        exit;
    }

    // Default GET: Registry (Farmers + Barangays + Seed Batches + Alerts)
    $fCols = getCols($pdo, 'farmers');
    $bCols = getCols($pdo, 'barangays');
    $sbCols = getCols($pdo, 'seed_batches');

    $nameExpr = in_array('full_name', $fCols, true)
        ? "COALESCE(NULLIF(TRIM(f.full_name), ''), TRIM(CONCAT_WS(' ', f.first_name, f.middle_name, f.last_name)))"
        : "TRIM(CONCAT_WS(' ', f.first_name, f.middle_name, f.last_name))";

    $ecoExpr = in_array('ecosystem_type', $fCols, true)
        ? "COALESCE(f.ecosystem_type, 'Irrigated')"
        : "'Irrigated'";

    $activeWhere = in_array('is_active', $fCols, true) ? "WHERE f.is_active = 1" : "";

    $farmersSql = "
        SELECT
            f.id,
            f.rsbsa_number,
            {$nameExpr} AS full_name,
            f.barangay_id,
            COALESCE(b.barangay_name, 'Unassigned') AS barangay_name,
            {$ecoExpr} AS ecosystem_type
        FROM farmers f
        LEFT JOIN barangays b ON b.id = f.barangay_id
        {$activeWhere}
        ORDER BY f.last_name ASC, f.first_name ASC
        LIMIT 1000
    ";
    $farmers = $pdo->query($farmersSql)->fetchAll(PDO::FETCH_ASSOC);

    $domEcoExpr = in_array('dominant_ecosystem', $bCols, true)
        ? "COALESCE(dominant_ecosystem, 'Irrigated')"
        : "'Irrigated'";
    $riceHaExpr = in_array('total_rice_ha', $bCols, true)
        ? "COALESCE(total_rice_ha, 0)"
        : "0";

    $barangays = $pdo->query("
        SELECT
            id,
            barangay_name,
            {$domEcoExpr} AS dominant_ecosystem,
            {$riceHaExpr} AS total_rice_ha
        FROM barangays
        ORDER BY id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $dueExpr = in_array('next_recommended_retest_date', $sbCols, true)
        ? "DATEDIFF(sb.next_recommended_retest_date, CURDATE())"
        : (in_array('next_retest_date', $sbCols, true) ? "DATEDIFF(sb.next_retest_date, CURDATE())" : "999");

    $batchesSql = "
        SELECT
            sb.id,
            sb.lot_number,
            vc.variety_code,
            vc.seed_class,
            sb.bags_remaining,
            sb.viability_status,
            COALESCE(latest_vt.germination_pct, sb.latest_germination_pct, 0) AS latest_germination_pct,
            COALESCE(latest_vt.moisture_content_pct, sb.latest_moisture_pct, 0) AS latest_moisture_pct,
            COALESCE({$dueExpr}, 999) AS days_until_due
        FROM seed_batches sb
        JOIN variety_catalog vc ON vc.id = sb.variety_id
        LEFT JOIN (
            SELECT t1.batch_id, t1.germination_pct, t1.moisture_content_pct
            FROM viability_tests t1
            INNER JOIN (
                SELECT batch_id, MAX(id) AS max_id
                FROM viability_tests
                GROUP BY batch_id
            ) t2 ON t1.batch_id = t2.batch_id AND t1.id = t2.max_id
        ) latest_vt ON latest_vt.batch_id = sb.id
        ORDER BY sb.lot_number ASC
    ";
    $batches = $pdo->query($batchesSql)->fetchAll(PDO::FETCH_ASSOC);

    $pendingAlerts = [];
    if (hasTbl($pdo, 'alerts') || hasTbl($pdo, 'viability_alerts')) {
        $alertTbl = hasTbl($pdo, 'alerts') ? 'alerts' : 'viability_alerts';
        $aCols = getCols($pdo, $alertTbl);
        $levelCol = in_array('alert_level', $aCols, true) ? 'alert_level' : (in_array('severity', $aCols, true) ? 'severity' : "'ALERT'");
        $msgCol   = in_array('message_body', $aCols, true) ? 'message_body' : (in_array('message', $aCols, true) ? 'message' : "''");
        $whereResolved = in_array('is_resolved', $aCols, true) ? "WHERE is_resolved = 0" : (in_array('status', $aCols, true) ? "WHERE status != 'Resolved'" : "");
        $pendingAlerts = $pdo->query("
            SELECT {$levelCol} AS alert_level, {$msgCol} AS message_body
            FROM {$alertTbl}
            {$whereResolved}
            ORDER BY id DESC
            LIMIT 25
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    echo json_encode([
        'farmers'        => $farmers,
        'barangays'      => $barangays,
        'batches'        => $batches,
        'pending_alerts' => $pendingAlerts,
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Failed to load technician data: ' . $e->getMessage()]);
}