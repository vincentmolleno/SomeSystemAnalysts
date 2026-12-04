<?php
require_once __DIR__ . '/db.php';

$query = trim($_GET['q'] ?? '');
if ($query === '') {
    sendJson(['error' => 'Enter a Lot #, QR token, Trace Code, or RSBSA ID.'], 400);
}

$like = '%' . $query . '%';
$stmt = $pdo->prepare("
    SELECT sd.distribution_code, sd.season_year, sd.bags_released, sd.area_covered_ha,
           sd.plot_ecosystem, sd.ecosystem_match_status, sd.release_date,
           sb.lot_number, sb.bpi_nsqcs_tag_number, sb.qr_code_token, sb.supplier_name,
           sb.viability_status, sb.latest_germination_pct,
           vc.variety_code, vc.seed_class,
           f.rsbsa_number, CONCAT(f.first_name, ' ', f.last_name) AS farmer_name,
           b.barangay_name, a.association_name
    FROM seed_distributions sd
    JOIN seed_batches sb ON sb.id = sd.batch_id
    JOIN variety_catalog vc ON vc.id = sb.variety_id
    JOIN farmers f ON f.id = sd.farmer_id
    JOIN barangays b ON b.id = f.barangay_id
    LEFT JOIN associations a ON a.id = sd.association_id
    WHERE sd.distribution_code LIKE :q1
       OR sb.lot_number LIKE :q2
       OR sb.qr_code_token LIKE :q3
       OR f.rsbsa_number LIKE :q4
       OR f.last_name LIKE :q5
    ORDER BY sd.release_date DESC
");
$stmt->execute(['q1' => $like, 'q2' => $like, 'q3' => $like, 'q4' => $like, 'q5' => $like]);

sendJson([
    'query'   => $query,
    'records' => $stmt->fetchAll(),
]);