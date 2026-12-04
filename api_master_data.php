<?php
declare(strict_types=1);

require_once __DIR__ . '/auth_guard.php';
if (is_file(__DIR__ . '/db.php')) {
    require_once __DIR__ . '/db.php';
}

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function jsonResponse(int $statusCode, bool $success, string $message, mixed $data = null, array $errors = []): never
{
    if (!headers_sent()) {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
    }

    $payload = [
        'success' => $success,
        'message' => $message,
    ];

    if ($data !== null) {
        $payload['data'] = $data;
    }
    if (!empty($errors)) {
        $payload['errors'] = $errors;
    }

    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$user      = requireRoleJson(['admin_agriculturist']);
$actorId   = (int)$user['id'];
$actorRole = (string)$user['role'];

if (!isset($pdo) || !($pdo instanceof PDO)) {
    $dbHost = getenv('DB_HOST') ?: '127.0.0.1';
    $dbPort = getenv('DB_PORT') ?: '3306';
    $dbName = getenv('DB_NAME') ?: 'labo_seeds';
    $dbUser = getenv('DB_USER') ?: 'root';
    $dbPass = getenv('DB_PASS') ?: '';

    try {
        $pdo = new PDO(
            "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4",
            $dbUser,
            $dbPass,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
    } catch (PDOException $e) {
        error_log('OMAg Master Data DB Connection Error: ' . $e->getMessage());
        jsonResponse(500, false, 'Database connection unavailable.');
    }
}

function getRequestPayload(): array
{
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($contentType, 'application/json') !== false) {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            jsonResponse(400, false, 'Invalid JSON request payload.');
        }
        return $decoded;
    }
    return $_POST;
}

function requireCsrf(array $payload): void
{
    $token        = (string)($payload['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $sessionToken = (string)($_SESSION['csrf_token'] ?? '');
    if ($sessionToken === '' || $token === '' || !hash_equals($sessionToken, $token)) {
        jsonResponse(403, false, 'Invalid or missing CSRF token. Please refresh and try again.');
    }
}

function writeAudit(
    PDO $pdo,
    int $userId,
    string $role,
    string $actionType,
    string $tableName,
    string $recordId,
    ?array $oldValues,
    ?array $newValues,
    string $reason
): void {
    $stmt = $pdo->prepare("
        INSERT INTO `audit_logs`
            (`user_id`, `actor_role`, `action_type`, `table_name`, `record_id`, `old_values`, `new_values`, `reason`, `ip_address`)
        VALUES
            (:user_id, :actor_role, :action_type, :table_name, :record_id, :old_values, :new_values, :reason, :ip_address)
    ");
    $stmt->execute([
        'user_id'     => $userId,
        'actor_role'  => $role,
        'action_type' => $actionType,
        'table_name'  => $tableName,
        'record_id'   => $recordId,
        'old_values'  => $oldValues !== null ? json_encode($oldValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
        'new_values'  => $newValues !== null ? json_encode($newValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
        'reason'      => $reason,
        'ip_address'  => substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45),
    ]);
}

function parseNullableFloat(mixed $value, string $field, array &$errors, ?float $min = null, ?float $max = null): ?float
{
    if ($value === null || (is_string($value) && trim($value) === '')) {
        return null;
    }
    if (!is_numeric($value)) {
        $errors[$field] = ucfirst(str_replace('_', ' ', $field)) . ' must be a valid number.';
        return null;
    }
    $num = (float)$value;
    if (!is_finite($num)) {
        $errors[$field] = ucfirst(str_replace('_', ' ', $field)) . ' must be finite.';
        return null;
    }
    if ($min !== null && $num < $min) {
        $errors[$field] = ucfirst(str_replace('_', ' ', $field)) . " must be at least {$min}.";
        return null;
    }
    if ($max !== null && $num > $max) {
        $errors[$field] = ucfirst(str_replace('_', ' ', $field)) . " must be at most {$max}.";
        return null;
    }
    return round($num, 4);
}

function parseNullableInt(mixed $value, string $field, array &$errors, ?int $min = null, ?int $max = null): ?int
{
    if ($value === null || (is_string($value) && trim($value) === '')) {
        return null;
    }
    if (filter_var($value, FILTER_VALIDATE_INT) === false) {
        $errors[$field] = ucfirst(str_replace('_', ' ', $field)) . ' must be a whole number.';
        return null;
    }
    $num = (int)$value;
    if ($min !== null && $num < $min) {
        $errors[$field] = ucfirst(str_replace('_', ' ', $field)) . " must be at least {$min}.";
        return null;
    }
    if ($max !== null && $num > $max) {
        $errors[$field] = ucfirst(str_replace('_', ' ', $field)) . " must be at most {$max}.";
        return null;
    }
    return $num;
}

function parseNullableDate(mixed $value, string $field, array &$errors): ?string
{
    if ($value === null || (is_string($value) && trim($value) === '')) {
        return null;
    }
    $str = trim((string)$value);
    $dt = DateTime::createFromFormat('Y-m-d', $str);
    if (!$dt || $dt->format('Y-m-d') !== $str) {
        $errors[$field] = ucfirst(str_replace('_', ' ', $field)) . ' must be in YYYY-MM-DD format.';
        return null;
    }
    return $str;
}

function handlePdoException(PDOException $e, string $fallbackMessage, bool $includeDebugDetail = true): never
{
    $sqlState   = (string)$e->getCode();
    $driverCode = $e->errorInfo[1] ?? null;
    $msg        = $e->getMessage();

    if ($sqlState === '23000' || $driverCode === 1062) {
        $fieldErrors = [];
        if (stripos($msg, 'lot_number') !== false) {
            $fieldErrors['lot_number'] = 'This Lot Number already exists in seed_batches.';
        } elseif (stripos($msg, 'qr_code_token') !== false) {
            $fieldErrors['qr_code_token'] = 'This QR Code Token is already assigned to another batch.';
        } elseif (stripos($msg, 'variety_code') !== false) {
            $fieldErrors['variety_code'] = 'This Variety Code already exists in variety_catalog.';
        } elseif (stripos($msg, 'barangay_name') !== false) {
            $fieldErrors['barangay_name'] = 'This Barangay Name already exists in barangays.';
        } elseif (stripos($msg, 'uq_cluster_season') !== false || stripos($msg, 'cluster_number') !== false) {
            $fieldErrors['cluster_number'] = 'A cluster with this Cluster Number and Season Year already exists.';
        } elseif (stripos($msg, 'season_year') !== false) {
            $fieldErrors['season_year'] = 'This Season Year already exists.';
        }
        jsonResponse(409, false, 'Duplicate record detected: value must be unique.', $includeDebugDetail ? ['sql_error' => $msg] : null, $fieldErrors);
    }

    if ($driverCode === 1451 || $driverCode === 1452) {
        error_log('OMAg Master Data FK Error: ' . $msg);
        jsonResponse(422, false, 'Operation blocked by a related record constraint.' . ($includeDebugDetail ? " ({$msg})" : ''));
    }

    if ($driverCode === 3819) {
        error_log('OMAg Master Data CHECK Error: ' . $msg);
        jsonResponse(422, false, 'Record failed database validation rules.' . ($includeDebugDetail ? " ({$msg})" : ''));
    }

    error_log('OMAg Master Data SQL Error: ' . $msg);
    jsonResponse(500, false, $fallbackMessage . ($includeDebugDetail ? " [{$msg}]" : ''));
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($method === 'GET') {
    $action = (string)($_GET['action'] ?? 'bootstrap');

    try {
        if ($action === 'bootstrap' || $action === 'list_batches') {
            $seasonFilter    = trim((string)($_GET['season_year'] ?? ''));
            $viabilityFilter = trim((string)($_GET['viability_status'] ?? ''));
            $varietyFilter   = (int)($_GET['variety_id'] ?? 0);
            $searchFilter    = trim((string)($_GET['search'] ?? ''));

            $where  = [];
            $params = [];

            if ($seasonFilter !== '' && $seasonFilter !== 'ALL') {
                $where[] = 'sb.season_year = :season_year';
                $params['season_year'] = $seasonFilter;
            }
            if ($viabilityFilter !== '' && $viabilityFilter !== 'ALL') {
                $where[] = 'sb.viability_status = :viability_status';
                $params['viability_status'] = $viabilityFilter;
            }
            if ($varietyFilter > 0) {
                $where[] = 'sb.variety_id = :variety_id';
                $params['variety_id'] = $varietyFilter;
            }
            if ($searchFilter !== '') {
                $where[] = '(sb.lot_number LIKE :q1 OR sb.bpi_nsqcs_tag_number LIKE :q2 OR sb.qr_code_token LIKE :q3 OR sb.supplier_name LIKE :q4)';
                $like = '%' . $searchFilter . '%';
                $params['q1'] = $like;
                $params['q2'] = $like;
                $params['q3'] = $like;
                $params['q4'] = $like;
            }

            $sql = "
                SELECT
                    sb.id,
                    sb.lot_number,
                    sb.bpi_nsqcs_tag_number,
                    sb.qr_code_token,
                    sb.variety_id,
                    vc.variety_code,
                    vc.seed_class,
                    vc.standard_bag_weight_kg,
                    sb.supplier_name,
                    sb.season_year,
                    sb.bags_received,
                    sb.bags_remaining,
                    GREATEST(0, CAST(sb.bags_received AS SIGNED) - CAST(sb.bags_remaining AS SIGNED)) AS bags_distributed,
                    sb.unit_cost_php,
                    ROUND(CAST(sb.bags_received AS SIGNED) * sb.unit_cost_php, 2) AS total_batch_value_php,
                    sb.date_received,
                    sb.initial_test_date,
                    sb.next_retest_due_date,
                    sb.latest_germination_pct,
                    sb.latest_moisture_pct,
                    sb.viability_status,
                    sb.warehouse_location,
                    sb.created_by,
                    sb.created_at,
                    COALESCE(dist_agg.released_bags, 0) AS logged_distributed_bags,
                    COALESCE(dist_agg.distribution_count, 0) AS distribution_count
                FROM `seed_batches` sb
                INNER JOIN `variety_catalog` vc ON vc.id = sb.variety_id
                LEFT JOIN (
                    SELECT
                        batch_id,
                        COUNT(*) AS distribution_count,
                        COALESCE(SUM(bags_released), 0) AS released_bags
                    FROM `seed_distributions`
                    GROUP BY batch_id
                ) dist_agg ON dist_agg.batch_id = sb.id
            ";
            if (!empty($where)) {
                $sql .= ' WHERE ' . implode(' AND ', $where);
            }
            $sql .= ' ORDER BY sb.id DESC';

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $batches = $stmt->fetchAll();

            if ($action === 'list_batches') {
                jsonResponse(200, true, 'Seed batches loaded.', ['batches' => $batches]);
            }
        }

        if ($action === 'bootstrap' || $action === 'list_varieties') {
            $stmt = $pdo->query("
                SELECT
                    vc.id,
                    vc.variety_code,
                    vc.seed_class,
                    vc.standard_bag_weight_kg,
                    vc.standard_unit_cost_php,
                    vc.suitable_irrigated,
                    vc.suitable_rainfed_lowland,
                    vc.suitable_rainfed_upland,
                    vc.maturity_days,
                    vc.avg_yield_t_ha,
                    vc.agronomic_traits,
                    vc.is_active,
                    COALESCE(b_agg.batch_count, 0) AS batch_count
                FROM `variety_catalog` vc
                LEFT JOIN (
                    SELECT variety_id, COUNT(*) AS batch_count
                    FROM `seed_batches`
                    GROUP BY variety_id
                ) b_agg ON b_agg.variety_id = vc.id
                ORDER BY vc.is_active DESC, vc.seed_class ASC, vc.variety_code ASC
            ");
            $varieties = $stmt->fetchAll();
            if ($action === 'list_varieties') {
                jsonResponse(200, true, 'Variety catalog loaded.', ['varieties' => $varieties]);
            }
        }

        if ($action === 'bootstrap' || $action === 'list_barangays') {
            $stmt = $pdo->query("
                SELECT
                    id,
                    barangay_name,
                    irrigated_ha,
                    rainfed_lowland_ha,
                    rainfed_upland_ha,
                    total_rice_ha,
                    dominant_ecosystem,
                    center_lat,
                    center_lng,
                    geojson_boundary,
                    updated_at
                FROM `barangays`
                ORDER BY barangay_name ASC
            ");
            $barangays = $stmt->fetchAll();
            if ($action === 'list_barangays') {
                jsonResponse(200, true, 'Barangays loaded.', ['barangays' => $barangays]);
            }
        }

        if ($action === 'bootstrap' || $action === 'list_seasons') {
            $seasons = [];
            try {
                $sStmt = $pdo->query("
                    SELECT
                        id,
                        season_year,
                        season_label,
                        start_date,
                        end_date,
                        is_active,
                        is_default,
                        status,
                        notes,
                        created_at,
                        updated_at
                    FROM `cropping_seasons`
                    ORDER BY is_default DESC, is_active DESC, id DESC
                ");
                $seasons = $sStmt->fetchAll();
            } catch (PDOException $e) {
                $seasons = [];
            }

            $cStmt = $pdo->query("
                SELECT
                    c.id,
                    c.cluster_number,
                    c.season_year,
                    c.endorsement_date,
                    c.target_delivery_schedule,
                    c.endorsement_status,
                    c.endorsed_by,
                    c.recipient_director,
                    c.created_at
                FROM `clusters` c
                ORDER BY c.season_year DESC, c.cluster_number ASC
            ");
            $clusters = $cStmt->fetchAll();

            $fStmt = $pdo->query("
                SELECT
                    id,
                    season_year,
                    funding_source,
                    seed_class,
                    allocated_bags,
                    unit_cost_php,
                    total_budget_php,
                    remarks,
                    created_at
                FROM `financial_allocations`
                ORDER BY season_year DESC, funding_source ASC, seed_class ASC, id DESC
            ");
            $financialAllocations = $fStmt->fetchAll();

            if ($action === 'list_seasons') {
                jsonResponse(200, true, 'Season & baseline configuration loaded.', [
                    'seasons'               => $seasons,
                    'clusters'              => $clusters,
                    'financial_allocations' => $financialAllocations,
                ]);
            }
        }

        if ($action === 'list_audit_logs') {
            $stmt = $pdo->query("
                SELECT
                    al.id,
                    al.user_id,
                    u.full_name AS actor_name,
                    al.actor_role,
                    al.action_type,
                    al.table_name,
                    al.record_id,
                    al.old_values,
                    al.new_values,
                    al.reason,
                    al.ip_address,
                    al.created_at
                FROM `audit_logs` al
                LEFT JOIN `users` u ON u.id = al.user_id
                ORDER BY al.id DESC
                LIMIT 50
            ");
            jsonResponse(200, true, 'Audit logs loaded.', ['audit_logs' => $stmt->fetchAll()]);
        }

        if ($action === 'bootstrap') {
            $aStmt = $pdo->query("
                SELECT
                    al.id,
                    al.user_id,
                    u.full_name AS actor_name,
                    al.actor_role,
                    al.action_type,
                    al.table_name,
                    al.record_id,
                    al.reason,
                    al.ip_address,
                    al.created_at
                FROM `audit_logs` al
                LEFT JOIN `users` u ON u.id = al.user_id
                ORDER BY al.id DESC
                LIMIT 30
            ");
            $auditLogs = $aStmt->fetchAll();

            jsonResponse(200, true, 'Master data bootstrap completed.', [
                'csrf_token'            => $_SESSION['csrf_token'],
                'batches'               => $batches ?? [],
                'varieties'             => $varieties ?? [],
                'barangays'             => $barangays ?? [],
                'seasons'               => $seasons ?? [],
                'clusters'              => $clusters ?? [],
                'financial_allocations' => $financialAllocations ?? [],
                'audit_logs'            => $auditLogs,
            ]);
        }

        jsonResponse(400, false, "Unsupported GET action: {$action}");
    } catch (PDOException $e) {
        handlePdoException($e, 'Failed to load master data.');
    }
}

if ($method !== 'POST') {
    jsonResponse(405, false, 'Method not allowed.');
}

$input = getRequestPayload();
requireCsrf($input);

$action = trim((string)($input['action'] ?? ''));

try {
    if ($action === 'save_batch') {
        $batchId           = isset($input['id']) && $input['id'] !== '' ? (int)$input['id'] : 0;
        $lotNumber         = strtoupper(trim((string)($input['lot_number'] ?? '')));
        $bpiTagNumber      = trim((string)($input['bpi_nsqcs_tag_number'] ?? ''));
        $qrCodeToken       = trim((string)($input['qr_code_token'] ?? ''));
        $varietyId         = (int)($input['variety_id'] ?? 0);
        $supplierName      = trim((string)($input['supplier_name'] ?? ''));
        $seasonYear        = trim((string)($input['season_year'] ?? ''));
        $warehouseLocation = trim((string)($input['warehouse_location'] ?? ''));
        $viabilityStatus   = trim((string)($input['viability_status'] ?? 'Passed'));
        $reason            = trim((string)($input['reason'] ?? ''));

        $errors = [];
        if ($lotNumber === '' || strlen($lotNumber) > 80) {
            $errors['lot_number'] = 'Lot Number is required (max 80 characters).';
        }
        if ($varietyId <= 0) {
            $errors['variety_id'] = 'Please select a valid seed variety.';
        }
        if ($supplierName === '' || strlen($supplierName) > 150) {
            $errors['supplier_name'] = 'Supplier Name is required (max 150 characters).';
        }
        if ($seasonYear === '' || strlen($seasonYear) > 60) {
            $errors['season_year'] = 'Season Year is required.';
        }
        if ($warehouseLocation === '' || strlen($warehouseLocation) > 150) {
            $errors['warehouse_location'] = 'Warehouse Location is required.';
        }

        $allowedViability = ['Passed', 'Due for Retest', 'Quarantined', 'Exhausted'];
        if (!in_array($viabilityStatus, $allowedViability, true)) {
            $errors['viability_status'] = 'Invalid viability status selected.';
        }

        $bagsReceived    = parseNullableInt($input['bags_received'] ?? null, 'bags_received', $errors, 1, 1000000);
        $bagsRemaining   = parseNullableInt($input['bags_remaining'] ?? null, 'bags_remaining', $errors, 0, 1000000);
        $unitCostPhp     = parseNullableFloat($input['unit_cost_php'] ?? null, 'unit_cost_php', $errors, 0.0, 1000000.0);
        $dateReceived    = parseNullableDate($input['date_received'] ?? null, 'date_received', $errors);
        $initialTestDate = parseNullableDate($input['initial_test_date'] ?? null, 'initial_test_date', $errors);
        $nextRetestDate  = parseNullableDate($input['next_retest_due_date'] ?? null, 'next_retest_due_date', $errors);
        $germPct         = parseNullableFloat($input['latest_germination_pct'] ?? null, 'latest_germination_pct', $errors, 0.0, 100.0);
        $moisturePct     = parseNullableFloat($input['latest_moisture_pct'] ?? null, 'latest_moisture_pct', $errors, 0.0, 100.0);

        if ($dateReceived === null) {
            $errors['date_received'] = 'Date Received is required.';
        }
        if ($bagsReceived !== null && $bagsRemaining !== null && $bagsRemaining > $bagsReceived) {
            $errors['bags_remaining'] = 'Bags Remaining cannot exceed Bags Received.';
        }
        if ($initialTestDate !== null && $nextRetestDate !== null && $nextRetestDate < $initialTestDate) {
            $errors['next_retest_due_date'] = 'Next Retest Due Date cannot be earlier than Initial Test Date.';
        }

        if ($qrCodeToken === '' && $lotNumber !== '') {
            $qrCodeToken = 'QR-' . $lotNumber;
        }
        if (strlen($qrCodeToken) > 120) {
            $errors['qr_code_token'] = 'QR Code Token must be 120 characters or fewer.';
        }

        if (!empty($errors)) {
            jsonResponse(422, false, 'Please correct the highlighted seed batch fields.', null, $errors);
        }

        $pdo->beginTransaction();

        $vCheck = $pdo->prepare("SELECT id, variety_code, standard_unit_cost_php FROM `variety_catalog` WHERE id = :id");
        $vCheck->execute(['id' => $varietyId]);
        $varietyRow = $vCheck->fetch();
        if (!$varietyRow) {
            $pdo->rollBack();
            jsonResponse(422, false, 'Selected variety does not exist.', null, ['variety_id' => 'Invalid variety selection.']);
        }

        $finalUnitCost = $unitCostPhp !== null ? $unitCostPhp : (float)$varietyRow['standard_unit_cost_php'];

        if ($batchId > 0) {
            $oldStmt = $pdo->prepare("SELECT * FROM `seed_batches` WHERE id = :id FOR UPDATE");
            $oldStmt->execute(['id' => $batchId]);
            $oldRow = $oldStmt->fetch();
            if (!$oldRow) {
                $pdo->rollBack();
                jsonResponse(404, false, 'Seed batch not found.');
            }

            $distStmt = $pdo->prepare("SELECT COALESCE(SUM(bags_released), 0) AS released_bags FROM `seed_distributions` WHERE batch_id = :id");
            $distStmt->execute(['id' => $batchId]);
            $releasedBags = (int)$distStmt->fetchColumn();

            $impliedDistributed = max(0, (int)$oldRow['bags_received'] - (int)$oldRow['bags_remaining']);
            $minRequiredBags    = max($releasedBags, $impliedDistributed);
            if ($bagsReceived < $minRequiredBags) {
                $pdo->rollBack();
                jsonResponse(
                    422,
                    false,
                    "Cannot reduce Bags Received below {$minRequiredBags} bags already distributed/allocated for this lot.",
                    null,
                    ['bags_received' => "Minimum allowed is {$minRequiredBags} bags due to existing distributions."]
                );
            }

            $upd = $pdo->prepare("
                UPDATE `seed_batches` SET
                    `lot_number` = :lot_number,
                    `bpi_nsqcs_tag_number` = :bpi_tag,
                    `qr_code_token` = :qr_token,
                    `variety_id` = :variety_id,
                    `supplier_name` = :supplier_name,
                    `season_year` = :season_year,
                    `bags_received` = :bags_received,
                    `bags_remaining` = :bags_remaining,
                    `unit_cost_php` = :unit_cost_php,
                    `date_received` = :date_received,
                    `initial_test_date` = :initial_test_date,
                    `next_retest_due_date` = :next_retest_due_date,
                    `latest_germination_pct` = :germ_pct,
                    `latest_moisture_pct` = :moisture_pct,
                    `viability_status` = :viability_status,
                    `warehouse_location` = :warehouse_location
                WHERE `id` = :id
            ");
            $upd->execute([
                'lot_number'           => $lotNumber,
                'bpi_tag'              => $bpiTagNumber !== '' ? $bpiTagNumber : null,
                'qr_token'             => $qrCodeToken,
                'variety_id'           => $varietyId,
                'supplier_name'        => $supplierName,
                'season_year'          => $seasonYear,
                'bags_received'        => $bagsReceived,
                'bags_remaining'       => $bagsRemaining,
                'unit_cost_php'        => $finalUnitCost,
                'date_received'        => $dateReceived,
                'initial_test_date'    => $initialTestDate,
                'next_retest_due_date' => $nextRetestDate,
                'germ_pct'             => $germPct,
                'moisture_pct'         => $moisturePct,
                'viability_status'     => $viabilityStatus,
                'warehouse_location'   => $warehouseLocation,
                'id'                   => $batchId,
            ]);

            $newStmt = $pdo->prepare("SELECT * FROM `seed_batches` WHERE id = :id");
            $newStmt->execute(['id' => $batchId]);
            $newRow = $newStmt->fetch();

            $auditReason = $reason !== '' ? $reason : "Updated seed batch {$lotNumber}";
            writeAudit($pdo, $actorId, $actorRole, 'UPDATE_SEED_BATCH', 'seed_batches', (string)$batchId, $oldRow, $newRow, $auditReason);
            $pdo->commit();

            jsonResponse(200, true, "Seed batch {$lotNumber} updated successfully.", ['batch' => $newRow]);
        } else {
            $ins = $pdo->prepare("
                INSERT INTO `seed_batches` (
                    `lot_number`,
                    `bpi_nsqcs_tag_number`,
                    `qr_code_token`,
                    `variety_id`,
                    `supplier_name`,
                    `season_year`,
                    `bags_received`,
                    `bags_remaining`,
                    `unit_cost_php`,
                    `date_received`,
                    `initial_test_date`,
                    `next_retest_due_date`,
                    `latest_germination_pct`,
                    `latest_moisture_pct`,
                    `viability_status`,
                    `warehouse_location`,
                    `created_by`
                ) VALUES (
                    :lot_number,
                    :bpi_tag,
                    :qr_token,
                    :variety_id,
                    :supplier_name,
                    :season_year,
                    :bags_received,
                    :bags_remaining,
                    :unit_cost_php,
                    :date_received,
                    :initial_test_date,
                    :next_retest_due_date,
                    :germ_pct,
                    :moisture_pct,
                    :viability_status,
                    :warehouse_location,
                    :created_by
                )
            ");
            $ins->execute([
                'lot_number'           => $lotNumber,
                'bpi_tag'              => $bpiTagNumber !== '' ? $bpiTagNumber : null,
                'qr_token'             => $qrCodeToken,
                'variety_id'           => $varietyId,
                'supplier_name'        => $supplierName,
                'season_year'          => $seasonYear,
                'bags_received'        => $bagsReceived,
                'bags_remaining'       => $bagsRemaining,
                'unit_cost_php'        => $finalUnitCost,
                'date_received'        => $dateReceived,
                'initial_test_date'    => $initialTestDate,
                'next_retest_due_date' => $nextRetestDate,
                'germ_pct'             => $germPct,
                'moisture_pct'         => $moisturePct,
                'viability_status'     => $viabilityStatus,
                'warehouse_location'   => $warehouseLocation,
                'created_by'           => $actorId,
            ]);

            $newId = (int)$pdo->lastInsertId();
            $newStmt = $pdo->prepare("SELECT * FROM `seed_batches` WHERE id = :id");
            $newStmt->execute(['id' => $newId]);
            $newRow = $newStmt->fetch();

            $auditReason = $reason !== '' ? $reason : "Created seed batch {$lotNumber} ({$bagsReceived} bags)";
            writeAudit($pdo, $actorId, $actorRole, 'CREATE_SEED_BATCH', 'seed_batches', (string)$newId, null, $newRow, $auditReason);
            $pdo->commit();

            jsonResponse(201, true, "Seed batch {$lotNumber} created successfully.", ['batch' => $newRow]);
        }
    }

    if ($action === 'save_variety') {
        $varietyId       = isset($input['id']) && $input['id'] !== '' ? (int)$input['id'] : 0;
        $varietyCode     = strtoupper(trim((string)($input['variety_code'] ?? '')));
        $seedClass       = trim((string)($input['seed_class'] ?? 'Inbred'));
        $agronomicTraits = trim((string)($input['agronomic_traits'] ?? ''));
        $reason          = trim((string)($input['reason'] ?? ''));

        $errors = [];
        if ($varietyCode === '' || strlen($varietyCode) > 60) {
            $errors['variety_code'] = 'Variety Code is required (max 60 characters).';
        }
        if (!in_array($seedClass, ['Hybrid', 'Inbred'], true)) {
            $errors['seed_class'] = 'Seed Class must be Hybrid or Inbred.';
        }

        $defaultBagWeight = $seedClass === 'Hybrid' ? 15.0 : 20.0;
        $bagWeightKg      = parseNullableFloat($input['standard_bag_weight_kg'] ?? $defaultBagWeight, 'standard_bag_weight_kg', $errors, 0.1, 200.0);
        $unitCostPhp      = parseNullableFloat($input['standard_unit_cost_php'] ?? null, 'standard_unit_cost_php', $errors, 0.0, 1000000.0);
        $maturityDays     = parseNullableInt($input['maturity_days'] ?? null, 'maturity_days', $errors, 30, 300);
        $avgYieldTHa      = parseNullableFloat($input['avg_yield_t_ha'] ?? null, 'avg_yield_t_ha', $errors, 0.0, 30.0);

        if ($bagWeightKg === null) {
            $bagWeightKg = $defaultBagWeight;
        }
        if ($unitCostPhp === null) {
            $errors['standard_unit_cost_php'] = 'Standard Unit Cost (PHP) is required.';
        }

        $suitIrrigated      = !empty($input['suitable_irrigated']) ? 1 : 0;
        $suitRainfedLowland = !empty($input['suitable_rainfed_lowland']) ? 1 : 0;
        $suitRainfedUpland  = !empty($input['suitable_rainfed_upland']) ? 1 : 0;
        $isActive           = isset($input['is_active']) ? (!empty($input['is_active']) ? 1 : 0) : 1;

        if (($suitIrrigated + $suitRainfedLowland + $suitRainfedUpland) === 0) {
            $errors['suitable_irrigated'] = 'Select at least one suitable rice ecosystem.';
        }

        if (!empty($errors)) {
            jsonResponse(422, false, 'Please correct the highlighted variety fields.', null, $errors);
        }

        $pdo->beginTransaction();

        if ($varietyId > 0) {
            $oldStmt = $pdo->prepare("SELECT * FROM `variety_catalog` WHERE id = :id FOR UPDATE");
            $oldStmt->execute(['id' => $varietyId]);
            $oldRow = $oldStmt->fetch();
            if (!$oldRow) {
                $pdo->rollBack();
                jsonResponse(404, false, 'Variety not found.');
            }

            if ((int)$oldRow['is_active'] === 1 && $isActive === 0) {
                $bStmt = $pdo->prepare("SELECT COUNT(*) FROM `seed_batches` WHERE variety_id = :id AND bags_remaining > 0");
                $bStmt->execute(['id' => $varietyId]);
                $activeStockBatches = (int)$bStmt->fetchColumn();
                if ($activeStockBatches > 0 && $reason === '') {
                    $pdo->rollBack();
                    jsonResponse(
                        422,
                        false,
                        "Variety {$varietyCode} has {$activeStockBatches} batch(es) with remaining bags. Provide a reason to deactivate.",
                        null,
                        ['reason' => 'Reason required when deactivating a variety with remaining stock.']
                    );
                }
            }

            $upd = $pdo->prepare("
                UPDATE `variety_catalog` SET
                    `variety_code` = :variety_code,
                    `seed_class` = :seed_class,
                    `standard_bag_weight_kg` = :bag_weight,
                    `standard_unit_cost_php` = :unit_cost,
                    `suitable_irrigated` = :suit_irr,
                    `suitable_rainfed_lowland` = :suit_rl,
                    `suitable_rainfed_upland` = :suit_ru,
                    `maturity_days` = :maturity_days,
                    `avg_yield_t_ha` = :avg_yield,
                    `agronomic_traits` = :traits,
                    `is_active` = :is_active
                WHERE `id` = :id
            ");
            $upd->execute([
                'variety_code'  => $varietyCode,
                'seed_class'    => $seedClass,
                'bag_weight'    => $bagWeightKg,
                'unit_cost'     => $unitCostPhp,
                'suit_irr'      => $suitIrrigated,
                'suit_rl'       => $suitRainfedLowland,
                'suit_ru'       => $suitRainfedUpland,
                'maturity_days' => $maturityDays,
                'avg_yield'     => $avgYieldTHa,
                'traits'        => $agronomicTraits !== '' ? $agronomicTraits : null,
                'is_active'     => $isActive,
                'id'            => $varietyId,
            ]);

            $newStmt = $pdo->prepare("SELECT * FROM `variety_catalog` WHERE id = :id");
            $newStmt->execute(['id' => $varietyId]);
            $newRow = $newStmt->fetch();

            $auditReason = $reason !== '' ? $reason : "Updated variety catalog entry {$varietyCode}";
            writeAudit($pdo, $actorId, $actorRole, 'UPDATE_VARIETY', 'variety_catalog', (string)$varietyId, $oldRow, $newRow, $auditReason);
            $pdo->commit();

            jsonResponse(200, true, "Variety {$varietyCode} updated.", ['variety' => $newRow]);
        } else {
            $ins = $pdo->prepare("
                INSERT INTO `variety_catalog` (
                    `variety_code`,
                    `seed_class`,
                    `standard_bag_weight_kg`,
                    `standard_unit_cost_php`,
                    `suitable_irrigated`,
                    `suitable_rainfed_lowland`,
                    `suitable_rainfed_upland`,
                    `maturity_days`,
                    `avg_yield_t_ha`,
                    `agronomic_traits`,
                    `is_active`
                ) VALUES (
                    :variety_code,
                    :seed_class,
                    :bag_weight,
                    :unit_cost,
                    :suit_irr,
                    :suit_rl,
                    :suit_ru,
                    :maturity_days,
                    :avg_yield,
                    :traits,
                    :is_active
                )
            ");
            $ins->execute([
                'variety_code'  => $varietyCode,
                'seed_class'    => $seedClass,
                'bag_weight'    => $bagWeightKg,
                'unit_cost'     => $unitCostPhp,
                'suit_irr'      => $suitIrrigated,
                'suit_rl'       => $suitRainfedLowland,
                'suit_ru'       => $suitRainfedUpland,
                'maturity_days' => $maturityDays,
                'avg_yield'     => $avgYieldTHa,
                'traits'        => $agronomicTraits !== '' ? $agronomicTraits : null,
                'is_active'     => $isActive,
            ]);

            $newId = (int)$pdo->lastInsertId();
            $newStmt = $pdo->prepare("SELECT * FROM `variety_catalog` WHERE id = :id");
            $newStmt->execute(['id' => $newId]);
            $newRow = $newStmt->fetch();

            $auditReason = $reason !== '' ? $reason : "Added variety {$varietyCode} ({$seedClass})";
            writeAudit($pdo, $actorId, $actorRole, 'CREATE_VARIETY', 'variety_catalog', (string)$newId, null, $newRow, $auditReason);
            $pdo->commit();

            jsonResponse(201, true, "Variety {$varietyCode} added to catalog.", ['variety' => $newRow]);
        }
    }

    if ($action === 'toggle_variety_active') {
        $varietyId = (int)($input['id'] ?? 0);
        $isActive  = !empty($input['is_active']) ? 1 : 0;
        $reason    = trim((string)($input['reason'] ?? ''));

        if ($varietyId <= 0) {
            jsonResponse(422, false, 'Valid variety ID is required.');
        }

        $pdo->beginTransaction();
        $oldStmt = $pdo->prepare("SELECT * FROM `variety_catalog` WHERE id = :id FOR UPDATE");
        $oldStmt->execute(['id' => $varietyId]);
        $oldRow = $oldStmt->fetch();
        if (!$oldRow) {
            $pdo->rollBack();
            jsonResponse(404, false, 'Variety not found.');
        }

        $upd = $pdo->prepare("UPDATE `variety_catalog` SET `is_active` = :is_active WHERE `id` = :id");
        $upd->execute(['is_active' => $isActive, 'id' => $varietyId]);

        $newStmt = $pdo->prepare("SELECT * FROM `variety_catalog` WHERE id = :id");
        $newStmt->execute(['id' => $varietyId]);
        $newRow = $newStmt->fetch();

        $stateLabel  = $isActive === 1 ? 'Activated' : 'Deactivated';
        $auditReason = $reason !== '' ? $reason : "{$stateLabel} variety {$oldRow['variety_code']}";
        writeAudit($pdo, $actorId, $actorRole, 'TOGGLE_VARIETY_STATUS', 'variety_catalog', (string)$varietyId, $oldRow, $newRow, $auditReason);
        $pdo->commit();

        jsonResponse(200, true, "{$stateLabel} variety {$oldRow['variety_code']}.", ['variety' => $newRow]);
    }

    if ($action === 'save_barangay') {
        $barangayId  = (int)($input['id'] ?? 0);
        $dominantEco = trim((string)($input['dominant_ecosystem'] ?? 'None'));
        $geojsonRaw  = trim((string)($input['geojson_boundary'] ?? ''));
        $reason      = trim((string)($input['reason'] ?? ''));

        $errors = [];
        if ($barangayId <= 0) {
            $errors['id'] = 'Valid barangay ID is required.';
        }

        $irrigatedHa = parseNullableFloat($input['irrigated_ha'] ?? null, 'irrigated_ha', $errors, 0.0, 50000.0);
        $rainfedLow  = parseNullableFloat($input['rainfed_lowland_ha'] ?? null, 'rainfed_lowland_ha', $errors, 0.0, 50000.0);
        $rainfedUp   = parseNullableFloat($input['rainfed_upland_ha'] ?? null, 'rainfed_upland_ha', $errors, 0.0, 50000.0);

        if ($irrigatedHa === null) {
            $errors['irrigated_ha'] = 'Irrigated area (ha) is required.';
        }
        if ($rainfedLow === null) {
            $errors['rainfed_lowland_ha'] = 'Rainfed lowland area (ha) is required.';
        }
        if ($rainfedUp === null) {
            $errors['rainfed_upland_ha'] = 'Rainfed upland area (ha) is required.';
        }

        $allowedEco = ['Irrigated', 'Rainfed-Lowland', 'Rainfed-Upland', 'None'];
        if (!in_array($dominantEco, $allowedEco, true)) {
            $errors['dominant_ecosystem'] = 'Invalid dominant ecosystem selected.';
        }

        $centerLat = parseNullableFloat($input['center_lat'] ?? null, 'center_lat', $errors, 13.80, 14.50);
        $centerLng = parseNullableFloat($input['center_lng'] ?? null, 'center_lng', $errors, 122.50, 123.20);

        if (($centerLat === null) !== ($centerLng === null)) {
            $errors['center_lat'] = 'Provide both Latitude and Longitude for Labo, or leave both blank.';
        }

        $geojsonNormalized = null;
        if ($geojsonRaw !== '') {
            json_decode($geojsonRaw, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $errors['geojson_boundary'] = 'Invalid GeoJSON/JSON syntax: ' . json_last_error_msg();
            } else {
                $geojsonNormalized = $geojsonRaw;
            }
        }

        if (!empty($errors)) {
            jsonResponse(422, false, 'Please fix the validation errors in the barangay form.', null, $errors);
        }

        $pdo->beginTransaction();

        $oldStmt = $pdo->prepare("SELECT * FROM `barangays` WHERE id = :id FOR UPDATE");
        $oldStmt->execute(['id' => $barangayId]);
        $oldRow = $oldStmt->fetch();
        if (!$oldRow) {
            $pdo->rollBack();
            jsonResponse(404, false, 'Barangay not found.');
        }

        $upd = $pdo->prepare("
            UPDATE `barangays` SET
                `irrigated_ha` = :irrigated_ha,
                `rainfed_lowland_ha` = :rainfed_lowland_ha,
                `rainfed_upland_ha` = :rainfed_upland_ha,
                `dominant_ecosystem` = :dominant_ecosystem,
                `center_lat` = :center_lat,
                `center_lng` = :center_lng,
                `geojson_boundary` = :geojson_boundary
            WHERE `id` = :id
        ");
        $upd->execute([
            'irrigated_ha'       => $irrigatedHa,
            'rainfed_lowland_ha' => $rainfedLow,
            'rainfed_upland_ha'  => $rainfedUp,
            'dominant_ecosystem' => $dominantEco,
            'center_lat'         => $centerLat,
            'center_lng'         => $centerLng,
            'geojson_boundary'   => $geojsonNormalized,
            'id'                 => $barangayId,
        ]);

        $newStmt = $pdo->prepare("SELECT * FROM `barangays` WHERE id = :id");
        $newStmt->execute(['id' => $barangayId]);
        $newRow = $newStmt->fetch();

        $auditReason = $reason !== '' ? $reason : "Updated ecosystem & GIS registry for Barangay {$oldRow['barangay_name']}";
        writeAudit($pdo, $actorId, $actorRole, 'UPDATE_BARANGAY', 'barangays', (string)$barangayId, $oldRow, $newRow, $auditReason);
        $pdo->commit();

        jsonResponse(200, true, "Barangay {$oldRow['barangay_name']} updated.", ['barangay' => $newRow]);
    }

    if ($action === 'save_season') {
        $seasonId    = isset($input['id']) && $input['id'] !== '' ? (int)$input['id'] : 0;
        $seasonYear  = trim((string)($input['season_year'] ?? ''));
        $seasonLabel = trim((string)($input['season_label'] ?? ''));
        $status      = trim((string)($input['status'] ?? 'Active'));
        $notes       = trim((string)($input['notes'] ?? ''));
        $reason      = trim((string)($input['reason'] ?? ''));
        $setDefault  = !empty($input['is_default']);

        $errors = [];
        if ($seasonYear === '' || strlen($seasonYear) > 60) {
            $errors['season_year'] = 'Season Year / Name is required (e.g. Wet Season 2026).';
        }
        if ($seasonLabel === '') {
            $seasonLabel = $seasonYear;
        }
        if (!in_array($status, ['Draft', 'Active', 'Closed', 'Archived'], true)) {
            $errors['status'] = 'Invalid season status.';
        }

        $startDate = parseNullableDate($input['start_date'] ?? null, 'start_date', $errors);
        $endDate   = parseNullableDate($input['end_date'] ?? null, 'end_date', $errors);
        if ($startDate !== null && $endDate !== null && $endDate < $startDate) {
            $errors['end_date'] = 'End Date cannot be earlier than Start Date.';
        }

        $isActive = in_array($status, ['Closed', 'Archived'], true) ? 0 : (!empty($input['is_active']) || $status === 'Active' ? 1 : 0);
        if ($setDefault && $isActive === 0) {
            $errors['is_default'] = 'Only an active season can be marked as default.';
        }

        if (!empty($errors)) {
            jsonResponse(422, false, 'Please fix the cropping season validation errors.', null, $errors);
        }

        $pdo->beginTransaction();

        if ($setDefault) {
            $pdo->exec("UPDATE `cropping_seasons` SET `is_default` = 0");
        }

        if ($seasonId > 0) {
            $oldStmt = $pdo->prepare("SELECT * FROM `cropping_seasons` WHERE id = :id FOR UPDATE");
            $oldStmt->execute(['id' => $seasonId]);
            $oldRow = $oldStmt->fetch();
            if (!$oldRow) {
                $pdo->rollBack();
                jsonResponse(404, false, 'Cropping season not found.');
            }

            $upd = $pdo->prepare("
                UPDATE `cropping_seasons` SET
                    `season_year` = :season_year,
                    `season_label` = :season_label,
                    `start_date` = :start_date,
                    `end_date` = :end_date,
                    `is_active` = :is_active,
                    `is_default` = :is_default,
                    `status` = :status,
                    `notes` = :notes,
                    `created_by` = COALESCE(`created_by`, :created_by)
                WHERE `id` = :id
            ");
            $upd->execute([
                'season_year'  => $seasonYear,
                'season_label' => $seasonLabel,
                'start_date'   => $startDate,
                'end_date'     => $endDate,
                'is_active'    => $isActive,
                'is_default'   => $setDefault ? 1 : 0,
                'status'       => $status,
                'notes'        => $notes !== '' ? $notes : null,
                'created_by'   => $actorId,
                'id'           => $seasonId,
            ]);

            $newStmt = $pdo->prepare("SELECT * FROM `cropping_seasons` WHERE id = :id");
            $newStmt->execute(['id' => $seasonId]);
            $newRow = $newStmt->fetch();

            $auditReason = $reason !== '' ? $reason : "Updated cropping season {$seasonYear}";
            writeAudit($pdo, $actorId, $actorRole, 'UPDATE_CROPPING_SEASON', 'cropping_seasons', (string)$seasonId, $oldRow, $newRow, $auditReason);
            $pdo->commit();

            jsonResponse(200, true, "Cropping season {$seasonYear} saved.", ['season' => $newRow]);
        } else {
            $ins = $pdo->prepare("
                INSERT INTO `cropping_seasons` (
                    `season_year`,
                    `season_label`,
                    `start_date`,
                    `end_date`,
                    `is_active`,
                    `is_default`,
                    `status`,
                    `notes`,
                    `created_by`
                ) VALUES (
                    :season_year,
                    :season_label,
                    :start_date,
                    :end_date,
                    :is_active,
                    :is_default,
                    :status,
                    :notes,
                    :created_by
                )
            ");
            $ins->execute([
                'season_year'  => $seasonYear,
                'season_label' => $seasonLabel,
                'start_date'   => $startDate,
                'end_date'     => $endDate,
                'is_active'    => $isActive,
                'is_default'   => $setDefault ? 1 : 0,
                'status'       => $status,
                'notes'        => $notes !== '' ? $notes : null,
                'created_by'   => $actorId,
            ]);

            $newId = (int)$pdo->lastInsertId();
            $newStmt = $pdo->prepare("SELECT * FROM `cropping_seasons` WHERE id = :id");
            $newStmt->execute(['id' => $newId]);
            $newRow = $newStmt->fetch();

            $auditReason = $reason !== '' ? $reason : "Created cropping season {$seasonYear}";
            writeAudit($pdo, $actorId, $actorRole, 'CREATE_CROPPING_SEASON', 'cropping_seasons', (string)$newId, null, $newRow, $auditReason);
            $pdo->commit();

            jsonResponse(201, true, "Cropping season {$seasonYear} created.", ['season' => $newRow]);
        }
    }

    if ($action === 'set_default_season') {
        $seasonId = (int)($input['id'] ?? 0);
        if ($seasonId <= 0) {
            jsonResponse(422, false, 'Valid season ID is required.');
        }

        $pdo->beginTransaction();
        $sStmt = $pdo->prepare("SELECT * FROM `cropping_seasons` WHERE id = :id FOR UPDATE");
        $sStmt->execute(['id' => $seasonId]);
        $season = $sStmt->fetch();
        if (!$season) {
            $pdo->rollBack();
            jsonResponse(404, false, 'Season not found.');
        }

        $pdo->exec("UPDATE `cropping_seasons` SET `is_default` = 0");
        $upd = $pdo->prepare("UPDATE `cropping_seasons` SET `is_default` = 1, `is_active` = 1, `status` = 'Active' WHERE `id` = :id");
        $upd->execute(['id' => $seasonId]);

        $newStmt = $pdo->prepare("SELECT * FROM `cropping_seasons` WHERE id = :id");
        $newStmt->execute(['id' => $seasonId]);
        $newRow = $newStmt->fetch();

        writeAudit(
            $pdo,
            $actorId,
            $actorRole,
            'SET_DEFAULT_SEASON',
            'cropping_seasons',
            (string)$seasonId,
            $season,
            $newRow,
            "Set {$season['season_year']} as default active dashboard season"
        );
        $pdo->commit();

        jsonResponse(200, true, "{$season['season_year']} is now the default active season.", ['season' => $newRow]);
    }

    if ($action === 'clone_season_baselines') {
        $sourceSeason = trim((string)($input['source_season'] ?? ''));
        $targetSeason = trim((string)($input['target_season'] ?? ''));
        $reason       = trim((string)($input['reason'] ?? ''));

        $errors = [];
        if ($sourceSeason === '') {
            $errors['source_season'] = 'Source season is required.';
        }
        if ($targetSeason === '') {
            $errors['target_season'] = 'Target season is required.';
        }
        if ($sourceSeason !== '' && $targetSeason !== '' && $sourceSeason === $targetSeason) {
            $errors['target_season'] = 'Target season must be different from source season.';
        }

        if (!empty($errors)) {
            jsonResponse(422, false, 'Invalid source/target season selection.', null, $errors);
        }

        $pdo->beginTransaction();

        $ensureSeason = $pdo->prepare("
            INSERT IGNORE INTO `cropping_seasons` (`season_year`, `season_label`, `is_active`, `is_default`, `status`, `notes`, `created_by`)
            VALUES (:sy, :sl, 1, 0, 'Draft', :notes, :uid)
        ");
        $ensureSeason->execute([
            'sy'    => $targetSeason,
            'sl'    => $targetSeason,
            'notes' => "Cloned from {$sourceSeason}",
            'uid'   => $actorId,
        ]);

        $srcClusters = $pdo->prepare("SELECT * FROM `clusters` WHERE `season_year` = :src ORDER BY `cluster_number` ASC");
        $srcClusters->execute(['src' => $sourceSeason]);
        $clusterRows = $srcClusters->fetchAll();

        $clonedClusters = 0;
        $chkCluster     = $pdo->prepare("SELECT id FROM `clusters` WHERE `cluster_number` = :cnum AND `season_year` = :tsy LIMIT 1");
        $insCluster     = $pdo->prepare("
            INSERT INTO `clusters` (
                `cluster_number`,
                `season_year`,
                `endorsement_date`,
                `target_delivery_schedule`,
                `endorsement_status`,
                `endorsed_by`,
                `recipient_director`
            ) VALUES (
                :cnum,
                :tsy,
                NULL,
                :sched,
                'Draft',
                :endorsed_by,
                :recipient_director
            )
        ");

        foreach ($clusterRows as $c) {
            $chkCluster->execute(['cnum' => $c['cluster_number'], 'tsy' => $targetSeason]);
            if (!$chkCluster->fetch()) {
                $insCluster->execute([
                    'cnum'               => $c['cluster_number'],
                    'tsy'                => $targetSeason,
                    'sched'              => $c['target_delivery_schedule'],
                    'endorsed_by'        => $c['endorsed_by'],
                    'recipient_director' => $c['recipient_director'],
                ]);
                $clonedClusters++;
            }
        }

        $srcFin = $pdo->prepare("SELECT * FROM `financial_allocations` WHERE `season_year` = :src ORDER BY `id` ASC");
        $srcFin->execute(['src' => $sourceSeason]);
        $finRows = $srcFin->fetchAll();

        $clonedFin = 0;
        $chkFin    = $pdo->prepare("
            SELECT id FROM `financial_allocations`
            WHERE `season_year` = :tsy AND `funding_source` = :fsrc AND `seed_class` = :sclass
            LIMIT 1
        ");
        $insFin = $pdo->prepare("
            INSERT INTO `financial_allocations` (
                `season_year`,
                `funding_source`,
                `seed_class`,
                `allocated_bags`,
                `unit_cost_php`,
                `remarks`
            ) VALUES (
                :tsy,
                :fsrc,
                :sclass,
                :bags,
                :cost,
                :remarks
            )
        ");

        foreach ($finRows as $f) {
            $chkFin->execute([
                'tsy'    => $targetSeason,
                'fsrc'   => $f['funding_source'],
                'sclass' => $f['seed_class'],
            ]);
            if (!$chkFin->fetch()) {
                $insFin->execute([
                    'tsy'     => $targetSeason,
                    'fsrc'    => $f['funding_source'],
                    'sclass'  => $f['seed_class'],
                    'bags'    => $f['allocated_bags'],
                    'cost'    => $f['unit_cost_php'],
                    'remarks' => "Cloned from {$sourceSeason}" . ($f['remarks'] ? " — {$f['remarks']}" : ''),
                ]);
                $clonedFin++;
            }
        }

        $auditReason = $reason !== '' ? $reason : "Cloned {$clonedClusters} cluster(s) and {$clonedFin} financial baseline(s) from {$sourceSeason} to {$targetSeason}";
        writeAudit(
            $pdo,
            $actorId,
            $actorRole,
            'CLONE_SEASON_BASELINES',
            'cropping_seasons',
            $targetSeason,
            ['source_season' => $sourceSeason],
            ['target_season' => $targetSeason, 'cloned_clusters' => $clonedClusters, 'cloned_financial_allocations' => $clonedFin],
            $auditReason
        );
        $pdo->commit();

        jsonResponse(
            200,
            true,
            "Cloned {$clonedClusters} cluster(s) and {$clonedFin} financial allocation baseline(s) from {$sourceSeason} to {$targetSeason}.",
            [
                'cloned_clusters'              => $clonedClusters,
                'cloned_financial_allocations' => $clonedFin,
            ]
        );
    }

    if ($action === 'save_cluster') {
        $clusterId         = isset($input['id']) && $input['id'] !== '' ? (int)$input['id'] : 0;
        $seasonYear        = trim((string)($input['season_year'] ?? ''));
        $endorsementStatus = trim((string)($input['endorsement_status'] ?? 'Draft'));
        $endorsedBy        = trim((string)($input['endorsed_by'] ?? ''));
        $recipientDirector = trim((string)($input['recipient_director'] ?? ''));
        $reason            = trim((string)($input['reason'] ?? ''));

        $errors = [];
        $clusterNumber = parseNullableInt($input['cluster_number'] ?? null, 'cluster_number', $errors, 1, 999);
        if ($clusterNumber === null) {
            $errors['cluster_number'] = 'Cluster Number must be a positive integer.';
        }
        if ($seasonYear === '' || strlen($seasonYear) > 60) {
            $errors['season_year'] = 'Season Year is required.';
        }

        $allowedStatus = ['Draft', 'Endorsed to DA RFO 5', 'Approved', 'Delivered', 'Completed'];
        if (!in_array($endorsementStatus, $allowedStatus, true)) {
            $errors['endorsement_status'] = 'Invalid endorsement status.';
        }

        $endorsementDate = parseNullableDate($input['endorsement_date'] ?? null, 'endorsement_date', $errors);
        $targetDelivery  = parseNullableDate($input['target_delivery_schedule'] ?? null, 'target_delivery_schedule', $errors);

        if (!empty($errors)) {
            jsonResponse(422, false, 'Please fix the cluster validation errors.', null, $errors);
        }

        $pdo->beginTransaction();

        if ($clusterId > 0) {
            $oldStmt = $pdo->prepare("SELECT * FROM `clusters` WHERE id = :id FOR UPDATE");
            $oldStmt->execute(['id' => $clusterId]);
            $oldRow = $oldStmt->fetch();
            if (!$oldRow) {
                $pdo->rollBack();
                jsonResponse(404, false, 'Cluster record not found.');
            }

            $upd = $pdo->prepare("
                UPDATE `clusters` SET
                    `cluster_number` = :cluster_number,
                    `season_year` = :season_year,
                    `endorsement_date` = :endorsement_date,
                    `target_delivery_schedule` = :target_delivery_schedule,
                    `endorsement_status` = :endorsement_status,
                    `endorsed_by` = :endorsed_by,
                    `recipient_director` = :recipient_director
                WHERE `id` = :id
            ");
            $upd->execute([
                'cluster_number'           => $clusterNumber,
                'season_year'              => $seasonYear,
                'endorsement_date'          => $endorsementDate,
                'target_delivery_schedule' => $targetDelivery,
                'endorsement_status'        => $endorsementStatus,
                'endorsed_by'              => $endorsedBy !== '' ? $endorsedBy : null,
                'recipient_director'       => $recipientDirector !== '' ? $recipientDirector : null,
                'id'                       => $clusterId,
            ]);

            $newStmt = $pdo->prepare("SELECT * FROM `clusters` WHERE id = :id");
            $newStmt->execute(['id' => $clusterId]);
            $newRow = $newStmt->fetch();

            $auditReason = $reason !== '' ? $reason : "Updated Cluster {$clusterNumber} ({$seasonYear}) status to {$endorsementStatus}";
            writeAudit($pdo, $actorId, $actorRole, 'UPDATE_CLUSTER', 'clusters', (string)$clusterId, $oldRow, $newRow, $auditReason);
            $pdo->commit();

            jsonResponse(200, true, "Cluster {$clusterNumber} ({$seasonYear}) updated.", ['cluster' => $newRow]);
        } else {
            $ins = $pdo->prepare("
                INSERT INTO `clusters` (
                    `cluster_number`,
                    `season_year`,
                    `endorsement_date`,
                    `target_delivery_schedule`,
                    `endorsement_status`,
                    `endorsed_by`,
                    `recipient_director`
                ) VALUES (
                    :cluster_number,
                    :season_year,
                    :endorsement_date,
                    :target_delivery_schedule,
                    :endorsement_status,
                    :endorsed_by,
                    :recipient_director
                )
            ");
            $ins->execute([
                'cluster_number'           => $clusterNumber,
                'season_year'              => $seasonYear,
                'endorsement_date'          => $endorsementDate,
                'target_delivery_schedule' => $targetDelivery,
                'endorsement_status'        => $endorsementStatus,
                'endorsed_by'              => $endorsedBy !== '' ? $endorsedBy : null,
                'recipient_director'       => $recipientDirector !== '' ? $recipientDirector : null,
            ]);

            $newId = (int)$pdo->lastInsertId();
            $newStmt = $pdo->prepare("SELECT * FROM `clusters` WHERE id = :id");
            $newStmt->execute(['id' => $newId]);
            $newRow = $newStmt->fetch();

            $auditReason = $reason !== '' ? $reason : "Created Cluster {$clusterNumber} for {$seasonYear}";
            writeAudit($pdo, $actorId, $actorRole, 'CREATE_CLUSTER', 'clusters', (string)$newId, null, $newRow, $auditReason);
            $pdo->commit();

            jsonResponse(201, true, "Cluster {$clusterNumber} ({$seasonYear}) created.", ['cluster' => $newRow]);
        }
    }

    if ($action === 'save_financial_allocation') {
        $allocId       = isset($input['id']) && $input['id'] !== '' ? (int)$input['id'] : 0;
        $seasonYear    = trim((string)($input['season_year'] ?? ''));
        $fundingSource = trim((string)($input['funding_source'] ?? ''));
        $seedClass     = trim((string)($input['seed_class'] ?? 'Inbred'));
        $remarks       = trim((string)($input['remarks'] ?? ''));
        $reason        = trim((string)($input['reason'] ?? ''));

        $errors = [];
        if ($seasonYear === '' || strlen($seasonYear) > 60) {
            $errors['season_year'] = 'Season Year is required.';
        }
        if ($fundingSource === '' || strlen($fundingSource) > 150) {
            $errors['funding_source'] = 'Funding Source is required (max 150 characters).';
        }
        if (!in_array($seedClass, ['Hybrid', 'Inbred'], true)) {
            $errors['seed_class'] = 'Seed Class must be Hybrid or Inbred.';
        }

        $allocatedBags = parseNullableInt($input['allocated_bags'] ?? null, 'allocated_bags', $errors, 0, 5000000);
        $unitCostPhp   = parseNullableFloat($input['unit_cost_php'] ?? null, 'unit_cost_php', $errors, 0.0, 1000000.0);

        if ($allocatedBags === null) {
            $errors['allocated_bags'] = 'Allocated Bags is required.';
        }
        if ($unitCostPhp === null) {
            $errors['unit_cost_php'] = 'Unit Cost (PHP) is required.';
        }

        if (!empty($errors)) {
            jsonResponse(422, false, 'Please fix the financial allocation validation errors.', null, $errors);
        }

        $pdo->beginTransaction();

        if ($allocId > 0) {
            $oldStmt = $pdo->prepare("SELECT * FROM `financial_allocations` WHERE id = :id FOR UPDATE");
            $oldStmt->execute(['id' => $allocId]);
            $oldRow = $oldStmt->fetch();
            if (!$oldRow) {
                $pdo->rollBack();
                jsonResponse(404, false, 'Financial allocation record not found.');
            }

            $upd = $pdo->prepare("
                UPDATE `financial_allocations` SET
                    `season_year` = :season_year,
                    `funding_source` = :funding_source,
                    `seed_class` = :seed_class,
                    `allocated_bags` = :allocated_bags,
                    `unit_cost_php` = :unit_cost_php,
                    `remarks` = :remarks
                WHERE `id` = :id
            ");
            $upd->execute([
                'season_year'    => $seasonYear,
                'funding_source' => $fundingSource,
                'seed_class'     => $seedClass,
                'allocated_bags' => $allocatedBags,
                'unit_cost_php'  => $unitCostPhp,
                'remarks'        => $remarks !== '' ? $remarks : null,
                'id'             => $allocId,
            ]);

            $newStmt = $pdo->prepare("SELECT * FROM `financial_allocations` WHERE id = :id");
            $newStmt->execute(['id' => $allocId]);
            $newRow = $newStmt->fetch();

            $auditReason = $reason !== '' ? $reason : "Updated financial allocation ({$seasonYear} / {$fundingSource} / {$seedClass})";
            writeAudit($pdo, $actorId, $actorRole, 'UPDATE_FINANCIAL_ALLOCATION', 'financial_allocations', (string)$allocId, $oldRow, $newRow, $auditReason);
            $pdo->commit();

            jsonResponse(200, true, 'Financial allocation baseline updated.', ['allocation' => $newRow]);
        } else {
            $ins = $pdo->prepare("
                INSERT INTO `financial_allocations` (
                    `season_year`,
                    `funding_source`,
                    `seed_class`,
                    `allocated_bags`,
                    `unit_cost_php`,
                    `remarks`
                ) VALUES (
                    :season_year,
                    :funding_source,
                    :seed_class,
                    :allocated_bags,
                    :unit_cost_php,
                    :remarks
                )
            ");
            $ins->execute([
                'season_year'    => $seasonYear,
                'funding_source' => $fundingSource,
                'seed_class'     => $seedClass,
                'allocated_bags' => $allocatedBags,
                'unit_cost_php'  => $unitCostPhp,
                'remarks'        => $remarks !== '' ? $remarks : null,
            ]);

            $newId = (int)$pdo->lastInsertId();
            $newStmt = $pdo->prepare("SELECT * FROM `financial_allocations` WHERE id = :id");
            $newStmt->execute(['id' => $newId]);
            $newRow = $newStmt->fetch();

            $auditReason = $reason !== '' ? $reason : "Added financial allocation ({$seasonYear} / {$fundingSource} / {$seedClass})";
            writeAudit($pdo, $actorId, $actorRole, 'CREATE_FINANCIAL_ALLOCATION', 'financial_allocations', (string)$newId, null, $newRow, $auditReason);
            $pdo->commit();

            jsonResponse(201, true, 'Financial allocation baseline added.', ['allocation' => $newRow]);
        }
    }

    jsonResponse(400, false, "Unsupported POST action: {$action}");
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    handlePdoException($e, 'Database operation failed while saving master data.');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('OMAg Master Data Unexpected Error: ' . $e->getMessage());
    jsonResponse(500, false, 'An unexpected server error occurred.');
}