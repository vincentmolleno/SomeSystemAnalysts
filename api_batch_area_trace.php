<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth_guard.php';

$authUser = requireRoleJson(['admin_agriculturist', 'seed_inspector', 'field_technician']);

$barangayId   = (int)($_GET['barangay_id'] ?? 0);
$barangayName = trim((string)($_GET['barangay_name'] ?? ''));
$batchId      = (int)($_GET['batch_id'] ?? 0);
$lotNumber    = trim((string)($_GET['lot_number'] ?? ''));

function tableExists(PDO $pdo, string $table): bool {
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
    $hasFeedbackTbl = tableExists($pdo, 'seed_field_feedback');

    // 1. Area Seed Monitoring: What varieties/batches were distributed in a barangay
    if ($barangayId > 0 || $barangayName !== '') {
        $whereSql = $barangayId > 0 ? "b.id = :brgy_id" : "LOWER(b.barangay_name) LIKE LOWER(:brgy_name)";
        $params   = $barangayId > 0 ? ['brgy_id' => $barangayId] : ['brgy_name' => '%' . $barangayName . '%'];

        $bStmt = $pdo->prepare("
            SELECT
                b.id,
                b.barangay_name,
                b.dominant_ecosystem,
                b.total_rice_ha,
                b.irrigated_ha,
                b.rainfed_lowland_ha,
                b.rainfed_upland_ha
            FROM barangays b
            WHERE {$whereSql}
            LIMIT 1
        ");
        $bStmt->execute($params);
        $barangay = $bStmt->fetch(PDO::FETCH_ASSOC);

        if (!$barangay) {
            http_response_code(404);
            echo json_encode(['error' => 'Barangay not found.']);
            exit;
        }

        $dStmt = $pdo->prepare("
            SELECT
                sb.id AS batch_id,
                sb.lot_number,
                sb.bpi_nsqcs_tag_number,
                sb.viability_status AS batch_status,
                sb.latest_germination_pct,
                sb.latest_moisture_pct,
                vc.variety_code,
                vc.seed_class,
                vc.standard_bag_weight_kg,
                COUNT(sd.id) AS release_count,
                COUNT(DISTINCT sd.farmer_id) AS farmers_served,
                COALESCE(SUM(sd.bags_released), 0) AS bags_released,
                COALESCE(SUM(sd.area_covered_ha), 0) AS area_covered_ha
            FROM seed_distributions sd
            JOIN seed_batches sb ON sb.id = sd.batch_id
            JOIN variety_catalog vc ON vc.id = sb.variety_id
            JOIN farmers f ON f.id = sd.farmer_id
            WHERE f.barangay_id = :bid
            GROUP BY
                sb.id, sb.lot_number, sb.bpi_nsqcs_tag_number, sb.viability_status,
                sb.latest_germination_pct, sb.latest_moisture_pct,
                vc.variety_code, vc.seed_class, vc.standard_bag_weight_kg
            ORDER BY bags_released DESC, sb.lot_number ASC
        ");
        $dStmt->execute(['bid' => (int)$barangay['id']]);
        $areaSeeds = $dStmt->fetchAll(PDO::FETCH_ASSOC);

        $areaFeedback = [];
        if ($hasFeedbackTbl) {
            $fStmt = $pdo->prepare("
                SELECT
                    sff.id,
                    sff.report_code,
                    sff.batch_id,
                    sb.lot_number,
                    vc.variety_code,
                    sff.issue_type,
                    sff.affected_bags,
                    sff.affected_area_ha,
                    sff.observation_date,
                    sff.status,
                    sff.review_notes
                FROM seed_field_feedback sff
                JOIN seed_batches sb ON sb.id = sff.batch_id
                JOIN variety_catalog vc ON vc.id = sb.variety_id
                WHERE sff.barangay_id = :bid
                ORDER BY sff.created_at DESC
            ");
            $fStmt->execute(['bid' => (int)$barangay['id']]);
            $areaFeedback = $fStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        echo json_encode([
            'mode'     => 'area',
            'barangay' => $barangay,
            'seeds'    => $areaSeeds,
            'feedback' => $areaFeedback,
        ]);
        exit;
    }

    // 2. Batch Investigation: Identify batch & find all barangays, viability tests, and feedback tied to it
    if ($batchId > 0 || $lotNumber !== '') {
        $bWhere = $batchId > 0 ? "sb.id = :bid" : "UPPER(sb.lot_number) = UPPER(:lot)";
        $bParam = $batchId > 0 ? ['bid' => $batchId] : ['lot' => $lotNumber];

        $batchStmt = $pdo->prepare("
            SELECT
                sb.id AS batch_id,
                sb.lot_number,
                sb.bpi_nsqcs_tag_number,
                sb.supplier_name,
                sb.season_year,
                sb.bags_received,
                sb.bags_remaining,
                sb.latest_germination_pct,
                sb.latest_moisture_pct,
                sb.viability_status,
                sb.warehouse_location,
                vc.variety_code,
                vc.seed_class,
                vc.standard_bag_weight_kg
            FROM seed_batches sb
            JOIN variety_catalog vc ON vc.id = sb.variety_id
            WHERE {$bWhere}
            LIMIT 1
        ");
        $batchStmt->execute($bParam);
        $batch = $batchStmt->fetch(PDO::FETCH_ASSOC);

        if (!$batch) {
            http_response_code(404);
            echo json_encode(['error' => 'Seed batch/lot not found.']);
            exit;
        }

        $resolvedBatchId = (int)$batch['batch_id'];

        $areasStmt = $pdo->prepare("
            SELECT
                b.id AS barangay_id,
                b.barangay_name,
                b.dominant_ecosystem,
                COUNT(sd.id) AS release_count,
                COUNT(DISTINCT sd.farmer_id) AS farmers_served,
                COALESCE(SUM(sd.bags_released), 0) AS bags_released,
                COALESCE(SUM(sd.area_covered_ha), 0) AS area_covered_ha
            FROM seed_distributions sd
            JOIN farmers f ON f.id = sd.farmer_id
            JOIN barangays b ON b.id = f.barangay_id
            WHERE sd.batch_id = :bid
            GROUP BY b.id, b.barangay_name, b.dominant_ecosystem
            ORDER BY bags_released DESC, b.barangay_name ASC
        ");
        $areasStmt->execute(['bid' => $resolvedBatchId]);
        $affectedAreas = $areasStmt->fetchAll(PDO::FETCH_ASSOC);

        $testsStmt = $pdo->prepare("
            SELECT *
            FROM viability_tests
            WHERE batch_id = :bid
            ORDER BY id DESC
            LIMIT 10
        ");
        $testsStmt->execute(['bid' => $resolvedBatchId]);
        $viabilityHistory = $testsStmt->fetchAll(PDO::FETCH_ASSOC);

        $batchFeedback = [];
        if ($hasFeedbackTbl) {
            $fbStmt = $pdo->prepare("
                SELECT
                    sff.id,
                    sff.report_code,
                    b.barangay_name,
                    sff.issue_type,
                    sff.estimated_emergence_pct,
                    sff.affected_bags,
                    sff.affected_area_ha,
                    sff.sowing_date,
                    sff.observation_date,
                    sff.details,
                    sff.status,
                    sff.review_notes
                FROM seed_field_feedback sff
                JOIN barangays b ON b.id = sff.barangay_id
                WHERE sff.batch_id = :bid
                ORDER BY sff.created_at DESC
            ");
            $fbStmt->execute(['bid' => $resolvedBatchId]);
            $batchFeedback = $fbStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        echo json_encode([
            'mode'              => 'batch',
            'batch'             => $batch,
            'affected_areas'    => $affectedAreas,
            'viability_history' => $viabilityHistory,
            'feedback_reports'  => $batchFeedback,
        ]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['error' => 'Provide barangay_id/barangay_name or batch_id/lot_number.']);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Trace lookup failed: ' . $e->getMessage()]);
}