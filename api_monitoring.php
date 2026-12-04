<?php
declare(strict_types=1);

session_start();
header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized session. Please log in again.']);
    exit;
}

$role = (string)($_SESSION['role'] ?? '');
$allowedReaders = ['field_technician', 'seed_inspector', 'admin', 'municipal_agriculturist'];
if (!in_array($role, $allowedReaders, true)) {
    http_response_code(403);
    echo json_encode(['error' => 'Forbidden role for field monitoring operations.']);
    exit;
}

require_once __DIR__ . '/db.php';

function ensureMonitoringTable(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS field_monitoring_logs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            distribution_id BIGINT UNSIGNED NOT NULL,
            trace_code VARCHAR(64) NOT NULL,
            lot_number VARCHAR(64) NOT NULL,
            variety_code VARCHAR(64) NOT NULL,
            ecosystem_type ENUM('Irrigated', 'Rainfed-Lowland', 'Rainfed-Upland') NOT NULL,
            technician_user_id BIGINT UNSIGNED NOT NULL,

            check_in_date DATE NOT NULL,
            crop_stage ENUM(
                'Emergence / Seedling',
                'Tillering / Vegetative',
                'Panicle Initiation / Booting',
                'Flowering / Maturity',
                'Harvest'
            ) NOT NULL,

            emergence_rate_pct DECIMAL(5,2) NULL,
            pest_disease_type ENUM(
                'None Observed',
                'Stem Borers',
                'Blast',
                'Tungro',
                'Brown Planthopper / Leafhopper',
                'Bacterial Leaf Blight',
                'Sheath Blight',
                'Other'
            ) NOT NULL DEFAULT 'None Observed',
            pest_disease_severity ENUM('None', 'Low', 'Moderate', 'High', 'Severe') NOT NULL DEFAULT 'None',
            lodging_pct DECIMAL(5,2) NOT NULL DEFAULT 0.00,

            weather_damage_type ENUM(
                'None',
                'Typhoon / Strong Winds',
                'Heavy Rain / Flooding',
                'Drought / Dry Spell',
                'Other'
            ) NOT NULL DEFAULT 'None',
            weather_damage_pct DECIMAL(5,2) NOT NULL DEFAULT 0.00,

            yield_record_type ENUM('None', 'Estimated', 'Actual') NOT NULL DEFAULT 'None',
            harvest_area_ha DECIMAL(8,2) NULL,
            harvest_bags_or_cavans DECIMAL(10,2) NULL,
            total_yield_kg DECIMAL(12,2) NULL,
            yield_kg_per_ha DECIMAL(10,2) NULL,

            field_notes TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

            INDEX idx_fml_distribution (distribution_id),
            INDEX idx_fml_trace_code (trace_code),
            INDEX idx_fml_lot_number (lot_number),
            INDEX idx_fml_variety_eco (variety_code, ecosystem_type),
            INDEX idx_fml_check_in_date (check_in_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

function getTableColumns(PDO $pdo, string $table): array
{
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
        return [];
    }
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
        $cols = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!empty($row['Field'])) {
                $cols[(string)$row['Field']] = true;
            }
        }
        return $cols;
    } catch (Throwable $e) {
        return [];
    }
}

function pickCol(array $cols, array $candidates, string $alias, string $fallbackSql = 'NULL'): string
{
    foreach ($candidates as $col) {
        if (isset($cols[$col])) {
            return "`{$alias}`.`{$col}`";
        }
    }
    return $fallbackSql;
}

function normalizeEcosystem(string $raw): string
{
    $val = strtolower(trim($raw));
    if (str_contains($val, 'lowland')) {
        return 'Rainfed-Lowland';
    }
    if (str_contains($val, 'upland')) {
        return 'Rainfed-Upland';
    }
    if (str_contains($val, 'rainfed')) {
        return 'Rainfed-Lowland';
    }
    return 'Irrigated';
}

function fetchIssuances(PDO $pdo): array
{
    $dCols  = getTableColumns($pdo, 'distributions');
    if (empty($dCols)) {
        return [];
    }

    $bCols  = getTableColumns($pdo, 'seed_batches');
    $fCols  = getTableColumns($pdo, 'farmers');
    $brCols = getTableColumns($pdo, 'barangays');

    $dIdCol = isset($dCols['id']) ? '`d`.`id`' : '0';
    $traceExpr = pickCol($dCols, ['distribution_code', 'trace_code', 'qr_token'], 'd', "CONCAT('DIST-', {$dIdCol})");
    $lotExpr   = !empty($bCols)
        ? 'COALESCE(' . pickCol($bCols, ['lot_number', 'batch_code'], 'b', 'NULL') . ', ' . pickCol($dCols, ['lot_number'], 'd', "''") . ", '')"
        : pickCol($dCols, ['lot_number'], 'd', "''");
    $varExpr   = !empty($bCols)
        ? 'COALESCE(' . pickCol($bCols, ['variety_code', 'variety_name'], 'b', 'NULL') . ', ' . pickCol($dCols, ['variety_code', 'variety_name'], 'd', "''") . ", '')"
        : pickCol($dCols, ['variety_code', 'variety_name'], 'd', "''");

    $ecoParts = [];
    if (!empty($fCols)) {
        $ecoParts[] = pickCol($fCols, ['ecosystem_type', 'dominant_ecosystem', 'plot_ecosystem'], 'f', 'NULL');
    }
    if (!empty($brCols)) {
        $ecoParts[] = pickCol($brCols, ['dominant_ecosystem', 'ecosystem_type'], 'br', 'NULL');
    }
    $ecoParts[] = "'Irrigated'";
    $ecoExpr = 'COALESCE(' . implode(', ', $ecoParts) . ')';

    $farmerExpr = !empty($fCols)
        ? pickCol($fCols, ['full_name', 'farmer_name', 'name'], 'f', "'RSBSA Farmer'")
        : "'RSBSA Farmer'";
    $rsbsaExpr  = !empty($fCols)
        ? pickCol($fCols, ['rsbsa_number', 'rsbsa_id', 'rsbsa_no'], 'f', "''")
        : "''";
    $brgyExpr   = !empty($brCols)
        ? pickCol($brCols, ['barangay_name', 'name'], 'br', "''")
        : "''";

    $bagsExpr = pickCol($dCols, ['bags_released', 'bags_issued', 'bags'], 'd', '0');
    $areaExpr = pickCol($dCols, ['area_covered_ha', 'area_ha', 'parcel_area_ha'], 'd', '0');

    $joins = [];
    if (!empty($bCols) && isset($dCols['batch_id']) && isset($bCols['id'])) {
        $joins[] = "LEFT JOIN `seed_batches` `b` ON `b`.`id` = `d`.`batch_id`";
    }
    if (!empty($fCols) && isset($dCols['farmer_id']) && isset($fCols['id'])) {
        $joins[] = "LEFT JOIN `farmers` `f` ON `f`.`id` = `d`.`farmer_id`";
    }
    if (!empty($brCols) && !empty($fCols) && isset($fCols['barangay_id']) && isset($brCols['id'])) {
        $joins[] = "LEFT JOIN `barangays` `br` ON `br`.`id` = `f`.`barangay_id`";
    }

    $orderBy = isset($dCols['id']) ? "ORDER BY `d`.`id` DESC" : '';

    $sql = "
        SELECT
            {$dIdCol} AS distribution_id,
            {$traceExpr} AS trace_code,
            {$lotExpr} AS lot_number,
            {$varExpr} AS variety_code,
            {$ecoExpr} AS ecosystem_type,
            {$farmerExpr} AS farmer_name,
            {$rsbsaExpr} AS rsbsa_number,
            {$brgyExpr} AS barangay_name,
            {$bagsExpr} AS bags_released,
            {$areaExpr} AS area_covered_ha
        FROM `distributions` `d`
        " . implode("\n        ", $joins) . "
        {$orderBy}
        LIMIT 200
    ";

    $stmt = $pdo->query($sql);
    $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    foreach ($rows as &$row) {
        $row['ecosystem_type'] = normalizeEcosystem((string)($row['ecosystem_type'] ?? 'Irrigated'));
    }
    unset($row);
    return $rows;
}

function fetchMonitoringLogs(PDO $pdo, string $search = ''): array
{
    $dCols  = getTableColumns($pdo, 'distributions');
    $fCols  = getTableColumns($pdo, 'farmers');
    $brCols = getTableColumns($pdo, 'barangays');
    $uCols  = getTableColumns($pdo, 'users');

    $farmerExpr = !empty($fCols)
        ? pickCol($fCols, ['full_name', 'farmer_name', 'name'], 'f', "'RSBSA Farmer'")
        : "'RSBSA Farmer'";
    $rsbsaExpr  = !empty($fCols)
        ? pickCol($fCols, ['rsbsa_number', 'rsbsa_id', 'rsbsa_no'], 'f', "''")
        : "''";
    $brgyExpr   = !empty($brCols)
        ? pickCol($brCols, ['barangay_name', 'name'], 'br', "''")
        : "''";
    $techExpr   = !empty($uCols)
        ? pickCol($uCols, ['full_name', 'name', 'username'], 'u', "'Extension Worker'")
        : "'Extension Worker'";

    $joins = [];
    if (!empty($dCols) && isset($dCols['id'])) {
        $joins[] = "LEFT JOIN `distributions` `d` ON `d`.`id` = `m`.`distribution_id`";
        if (!empty($fCols) && isset($dCols['farmer_id']) && isset($fCols['id'])) {
            $joins[] = "LEFT JOIN `farmers` `f` ON `f`.`id` = `d`.`farmer_id`";
            if (!empty($brCols) && isset($fCols['barangay_id']) && isset($brCols['id'])) {
                $joins[] = "LEFT JOIN `barangays` `br` ON `br`.`id` = `f`.`barangay_id`";
            }
        }
    }
    if (!empty($uCols) && isset($uCols['id'])) {
        $joins[] = "LEFT JOIN `users` `u` ON `u`.`id` = `m`.`technician_user_id`";
    }

    $sql = "
        SELECT
            `m`.*,
            {$farmerExpr} AS farmer_name,
            {$rsbsaExpr} AS rsbsa_number,
            {$brgyExpr} AS barangay_name,
            {$techExpr} AS technician_name
        FROM `field_monitoring_logs` `m`
        " . implode("\n        ", $joins);

    $params = [];
    if ($search !== '') {
        $clauses = [
            "`m`.`trace_code` LIKE :q",
            "`m`.`lot_number` LIKE :q",
            "`m`.`variety_code` LIKE :q",
            "`m`.`pest_disease_type` LIKE :q",
            "`m`.`weather_damage_type` LIKE :q",
        ];
        if (!empty($fCols) && isset($dCols['farmer_id'])) {
            $clauses[] = pickCol($fCols, ['full_name', 'farmer_name', 'name'], 'f', "''") . " LIKE :q";
            $clauses[] = pickCol($fCols, ['rsbsa_number', 'rsbsa_id', 'rsbsa_no'], 'f', "''") . " LIKE :q";
        }
        if (!empty($brCols) && !empty($fCols) && isset($fCols['barangay_id'])) {
            $clauses[] = pickCol($brCols, ['barangay_name', 'name'], 'br', "''") . " LIKE :q";
        }
        $sql .= "\n        WHERE (" . implode(' OR ', $clauses) . ")";
        $params['q'] = '%' . $search . '%';
    }

    $sql .= "\n        ORDER BY `m`.`check_in_date` DESC, `m`.`id` DESC LIMIT 150";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function fetchPerformanceSummary(PDO $pdo): array
{
    $sql = "
        SELECT
            variety_code,
            ecosystem_type,
            COUNT(*) AS check_ins_count,
            COUNT(DISTINCT lot_number) AS lots_monitored,
            ROUND(AVG(emergence_rate_pct), 1) AS avg_emergence_pct,
            SUM(CASE WHEN pest_disease_type <> 'None Observed' AND pest_disease_severity IN ('Moderate', 'High', 'Severe') THEN 1 ELSE 0 END) AS pest_alerts,
            SUM(CASE WHEN weather_damage_type <> 'None' OR lodging_pct >= 25 THEN 1 ELSE 0 END) AS weather_lodging_cases,
            SUM(CASE WHEN yield_record_type <> 'None' AND yield_kg_per_ha IS NOT NULL THEN 1 ELSE 0 END) AS yield_reports_count,
            ROUND(AVG(CASE WHEN yield_record_type <> 'None' THEN yield_kg_per_ha END), 0) AS avg_yield_kg_ha,
            ROUND(MAX(CASE WHEN yield_record_type = 'Actual' THEN yield_kg_per_ha END), 0) AS peak_actual_yield_kg_ha
        FROM field_monitoring_logs
        GROUP BY variety_code, ecosystem_type
        ORDER BY (avg_yield_kg_ha IS NULL) ASC, avg_yield_kg_ha DESC, variety_code ASC
    ";
    $stmt = $pdo->query($sql);
    return $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
}

try {
    ensureMonitoringTable($pdo);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $q = trim((string)($_GET['q'] ?? ''));

        echo json_encode([
            'ok'          => true,
            'logs'        => fetchMonitoringLogs($pdo, $q),
            'issuances'   => fetchIssuances($pdo),
            'performance' => fetchPerformanceSummary($pdo),
        ]);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if ($role !== 'field_technician' && $role !== 'admin') {
            http_response_code(403);
            echo json_encode(['error' => 'Only field technicians or administrators can record field monitoring check-ins.']);
            exit;
        }

        $raw = file_get_contents('php://input');
        $input = json_decode($raw ?: '[]', true);
        if (!is_array($input)) {
            $input = $_POST;
        }

        $submittedToken = (string)($input['csrf_token'] ?? '');
        $sessionToken   = (string)($_SESSION['csrf_token'] ?? '');
        if ($sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
            http_response_code(419);
            echo json_encode(['error' => 'Invalid security token. Please refresh and try again.']);
            exit;
        }

        $distributionId = max(0, (int)($input['distribution_id'] ?? 0));
        $traceCode      = strtoupper(trim((string)($input['trace_code'] ?? '')));
        $lotNumber      = strtoupper(trim((string)($input['lot_number'] ?? '')));
        $varietyCode    = strtoupper(trim((string)($input['variety_code'] ?? '')));
        $rawEco         = (string)($input['ecosystem_type'] ?? 'Irrigated');
        $ecosystemType  = normalizeEcosystem($rawEco);
        $checkInDate    = trim((string)($input['check_in_date'] ?? date('Y-m-d')));
        $cropStage      = trim((string)($input['crop_stage'] ?? 'Emergence / Seedling'));

        $dt = DateTime::createFromFormat('Y-m-d', $checkInDate);
        if (!$dt || $dt->format('Y-m-d') !== $checkInDate) {
            $checkInDate = date('Y-m-d');
        }

        if ($distributionId > 0 && ($traceCode === '' || $lotNumber === '' || $varietyCode === '')) {
            foreach (fetchIssuances($pdo) as $iss) {
                if ((int)$iss['distribution_id'] === $distributionId) {
                    if ($traceCode === '')   $traceCode = strtoupper(trim((string)$iss['trace_code']));
                    if ($lotNumber === '')   $lotNumber = strtoupper(trim((string)$iss['lot_number']));
                    if ($varietyCode === '') $varietyCode = strtoupper(trim((string)$iss['variety_code']));
                    if (trim($rawEco) === '' && !empty($iss['ecosystem_type'])) {
                        $ecosystemType = normalizeEcosystem((string)$iss['ecosystem_type']);
                    }
                    break;
                }
            }
        }

        $allowedStages = [
            'Emergence / Seedling',
            'Tillering / Vegetative',
            'Panicle Initiation / Booting',
            'Flowering / Maturity',
            'Harvest',
        ];
        if (!in_array($cropStage, $allowedStages, true)) {
            http_response_code(422);
            echo json_encode(['error' => 'Invalid crop growth stage selected.']);
            exit;
        }

        if ($traceCode === '' || $lotNumber === '' || $varietyCode === '') {
            http_response_code(422);
            echo json_encode(['error' => 'Trace Code, Lot #, and Variety are required to link a field check-in.']);
            exit;
        }

        $emergenceRaw = $input['emergence_rate_pct'] ?? null;
        $emergencePct = ($emergenceRaw === '' || $emergenceRaw === null) ? null : (float)$emergenceRaw;
        if ($emergencePct !== null && ($emergencePct < 0 || $emergencePct > 100)) {
            http_response_code(422);
            echo json_encode(['error' => 'Emergence rate must be between 0% and 100%.']);
            exit;
        }

        $allowedPests = [
            'None Observed',
            'Stem Borers',
            'Blast',
            'Tungro',
            'Brown Planthopper / Leafhopper',
            'Bacterial Leaf Blight',
            'Sheath Blight',
            'Other',
        ];
        $pestType = trim((string)($input['pest_disease_type'] ?? 'None Observed'));
        if (!in_array($pestType, $allowedPests, true)) {
            $pestType = 'Other';
        }

        $allowedSeverities = ['None', 'Low', 'Moderate', 'High', 'Severe'];
        $pestSeverity = trim((string)($input['pest_disease_severity'] ?? 'None'));
        if (!in_array($pestSeverity, $allowedSeverities, true)) {
            $pestSeverity = 'None';
        }
        if ($pestType === 'None Observed') {
            $pestSeverity = 'None';
        }

        $lodgingPct = max(0.0, min(100.0, (float)($input['lodging_pct'] ?? 0)));

        $allowedWeather = [
            'None',
            'Typhoon / Strong Winds',
            'Heavy Rain / Flooding',
            'Drought / Dry Spell',
            'Other',
        ];
        $weatherType = trim((string)($input['weather_damage_type'] ?? 'None'));
        if (!in_array($weatherType, $allowedWeather, true)) {
            $weatherType = 'Other';
        }
        $weatherDamagePct = max(0.0, min(100.0, (float)($input['weather_damage_pct'] ?? 0)));
        if ($weatherType === 'None') {
            $weatherDamagePct = 0.0;
        }

        $allowedYieldTypes = ['None', 'Estimated', 'Actual'];
        $yieldType = trim((string)($input['yield_record_type'] ?? 'None'));
        if (!in_array($yieldType, $allowedYieldTypes, true)) {
            $yieldType = 'None';
        }

        $harvestAreaRaw = $input['harvest_area_ha'] ?? null;
        $harvestAreaHa  = ($harvestAreaRaw === '' || $harvestAreaRaw === null) ? null : max(0.01, (float)$harvestAreaRaw);

        $bagsRaw        = $input['harvest_bags_or_cavans'] ?? null;
        $harvestBags    = ($bagsRaw === '' || $bagsRaw === null) ? null : max(0.0, (float)$bagsRaw);

        $totalYieldRaw  = $input['total_yield_kg'] ?? null;
        $totalYieldKg   = ($totalYieldRaw === '' || $totalYieldRaw === null) ? null : max(0.0, (float)$totalYieldRaw);

        $yieldPerHaRaw  = $input['yield_kg_per_ha'] ?? null;
        $yieldKgPerHa   = ($yieldPerHaRaw === '' || $yieldPerHaRaw === null) ? null : max(0.0, (float)$yieldPerHaRaw);

        if ($yieldType !== 'None') {
            if ($yieldKgPerHa === null && $totalYieldKg !== null && $harvestAreaHa !== null && $harvestAreaHa > 0) {
                $yieldKgPerHa = round($totalYieldKg / $harvestAreaHa, 2);
            } elseif ($totalYieldKg === null && $yieldKgPerHa !== null && $harvestAreaHa !== null && $harvestAreaHa > 0) {
                $totalYieldKg = round($yieldKgPerHa * $harvestAreaHa, 2);
            }
            if ($totalYieldKg === null && $yieldKgPerHa === null) {
                http_response_code(422);
                echo json_encode(['error' => 'Provide Total Harvest (kg) or Yield (kg/ha) when logging Estimated or Actual yield.']);
                exit;
            }
        } else {
            $harvestAreaHa = null;
            $harvestBags   = null;
            $totalYieldKg  = null;
            $yieldKgPerHa  = null;
        }

        $fieldNotes = trim((string)($input['field_notes'] ?? ''));

        $ins = $pdo->prepare("
            INSERT INTO field_monitoring_logs (
                distribution_id, trace_code, lot_number, variety_code, ecosystem_type,
                technician_user_id, check_in_date, crop_stage, emergence_rate_pct,
                pest_disease_type, pest_disease_severity, lodging_pct,
                weather_damage_type, weather_damage_pct,
                yield_record_type, harvest_area_ha, harvest_bags_or_cavans,
                total_yield_kg, yield_kg_per_ha, field_notes
            ) VALUES (
                :distribution_id, :trace_code, :lot_number, :variety_code, :ecosystem_type,
                :technician_user_id, :check_in_date, :crop_stage, :emergence_rate_pct,
                :pest_disease_type, :pest_disease_severity, :lodging_pct,
                :weather_damage_type, :weather_damage_pct,
                :yield_record_type, :harvest_area_ha, :harvest_bags_or_cavans,
                :total_yield_kg, :yield_kg_per_ha, :field_notes
            )
        ");

        $ins->execute([
            'distribution_id'        => $distributionId,
            'trace_code'             => $traceCode,
            'lot_number'             => $lotNumber,
            'variety_code'           => $varietyCode,
            'ecosystem_type'         => $ecosystemType,
            'technician_user_id'     => (int)$_SESSION['user_id'],
            'check_in_date'          => $checkInDate,
            'crop_stage'             => $cropStage,
            'emergence_rate_pct'     => $emergencePct,
            'pest_disease_type'      => $pestType,
            'pest_disease_severity'  => $pestSeverity,
            'lodging_pct'            => $lodgingPct,
            'weather_damage_type'    => $weatherType,
            'weather_damage_pct'     => $weatherDamagePct,
            'yield_record_type'      => $yieldType,
            'harvest_area_ha'        => $harvestAreaHa,
            'harvest_bags_or_cavans' => $harvestBags,
            'total_yield_kg'         => $totalYieldKg,
            'yield_kg_per_ha'        => $yieldKgPerHa,
            'field_notes'            => $fieldNotes !== '' ? $fieldNotes : null,
        ]);

        echo json_encode([
            'ok'          => true,
            'id'          => (int)$pdo->lastInsertId(),
            'message'     => "Field check-in saved for Trace {$traceCode} (Lot {$lotNumber}).",
            'logs'        => fetchMonitoringLogs($pdo, ''),
            'performance' => fetchPerformanceSummary($pdo),
        ]);
        exit;
    }

    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed.']);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Database error while processing field monitoring record.']);
}
```[cite: 12]

If your frontend fetch calls use `api_monitoring.php`, save it under that exact filename (or update your `fetch(...)` URL in the dashboard to match)[cite: 12, 14].