<?php
declare(strict_types=1);

session_start();

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/db.php';

function tableExistsAndCols(PDO $pdo, string $table): array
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

try {
    $seasonParam = (string)($_GET['season'] ?? 'All');
    $season      = in_array($seasonParam, ['Wet Season', 'Dry Season'], true) ? $seasonParam : 'All';

    // 1. Cluster status rows
    $clusters = [];
    if (!empty(tableExistsAndCols($pdo, 'vw_cluster_status_report'))) {
        $clusters = $pdo->query("SELECT * FROM `vw_cluster_status_report` ORDER BY 1 ASC")->fetchAll(PDO::FETCH_ASSOC);
    }

    // 2. Seed batch viability status summary
    $batches = [];
    $bCols = tableExistsAndCols($pdo, 'seed_batches');
    $vCols = tableExistsAndCols($pdo, 'variety_catalog');
    if (!empty($bCols)) {
        $joinVar = (!empty($vCols) && isset($bCols['variety_id'], $vCols['id']))
            ? "LEFT JOIN `variety_catalog` `vc` ON `vc`.`id` = `sb`.`variety_id`"
            : '';
        $varCode = !empty($vCols) ? "`vc`.`variety_code`" : (isset($bCols['variety_code']) ? "`sb`.`variety_code`" : "'N/A'");
        $seedCls = !empty($vCols) ? "`vc`.`seed_class`" : (isset($bCols['seed_class']) ? "`sb`.`seed_class`" : "'Inbred'");
        $remExpr = isset($bCols['bags_remaining']) ? "`sb`.`bags_remaining`" : '0';
        $stExpr  = isset($bCols['viability_status']) ? "`sb`.`viability_status`" : (isset($bCols['status']) ? "`sb`.`status`" : "'Monitored'");

        $batches = $pdo->query("
            SELECT
                `sb`.`id`,
                `sb`.`lot_number`,
                {$varCode} AS variety_code,
                {$seedCls} AS seed_class,
                {$remExpr} AS bags_remaining,
                {$stExpr} AS viability_status
            FROM `seed_batches` `sb`
            {$joinVar}
            ORDER BY `sb`.`lot_number` ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    // 3. Field monitoring / feedback status rows (if table exists)
    $fieldReports = [];
    $fCols  = tableExistsAndCols($pdo, 'seed_field_feedback');
    $brCols = tableExistsAndCols($pdo, 'barangays');
    if (!empty($fCols)) {
        $joinBrgy = (!empty($brCols) && isset($fCols['barangay_id'], $brCols['id']))
            ? "LEFT JOIN `barangays` `br` ON `br`.`id` = `sff`.`barangay_id`"
            : '';
        $brName = !empty($brCols) ? "COALESCE(`br`.`barangay_name`, 'Unspecified')" : "'Unspecified'";
        $codeCol = isset($fCols['report_code']) ? "`sff`.`report_code`" : "CONCAT('RPT-', `sff`.`id`)";
        $issueCol = isset($fCols['issue_type']) ? "`sff`.`issue_type`" : "'Field Observation'";
        $statCol = isset($fCols['status']) ? "`sff`.`status`" : "'Open'";
        $dateCol = isset($fCols['observation_date']) ? "`sff`.`observation_date`" : (isset($fCols['created_at']) ? "`sff`.`created_at`" : "''");

        $fieldReports = $pdo->query("
            SELECT
                `sff`.`id`,
                {$codeCol} AS report_code,
                {$brName} AS barangay_name,
                {$issueCol} AS issue_type,
                {$statCol} AS status,
                {$dateCol} AS report_date
            FROM `seed_field_feedback` `sff`
            {$joinBrgy}
            ORDER BY `sff`.`id` DESC
            LIMIT 50
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    $quarantinedCount = 0;
    $retestCount      = 0;
    foreach ($batches as $b) {
        $st = strtolower((string)($b['viability_status'] ?? ''));
        if (str_contains($st, 'quarantin')) {
            $quarantinedCount++;
        } elseif (str_contains($st, 'retest')) {
            $retestCount++;
        }
    }

    $clusterVarianceCount = 0;
    foreach ($clusters as $c) {
        if ((int)($c['variance_flag'] ?? 0) === 1 || (int)($c['override_count'] ?? 0) > 0) {
            $clusterVarianceCount++;
        }
    }

    echo json_encode([
        'season'  => $season,
        'summary' => [
            'clusters_total'         => count($clusters),
            'cluster_variances'      => $clusterVarianceCount,
            'batches_total'          => count($batches),
            'batches_quarantined'    => $quarantinedCount,
            'batches_retest_watch'   => $retestCount,
            'field_reports_total'    => count($fieldReports),
        ],
        'clusters'      => $clusters,
        'batches'       => $batches,
        'field_reports' => $fieldReports,
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Failed to build status report: ' . $e->getMessage()]);
}