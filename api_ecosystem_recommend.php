<?php
require_once __DIR__ . '/db.php';

$barangayId = isset($_GET['barangay_id']) ? (int)$_GET['barangay_id'] : 0;
$ecosystem  = trim($_GET['ecosystem'] ?? '');

$barangay = null;
if ($barangayId > 0) {
    $stmt = $pdo->prepare("SELECT * FROM barangays WHERE id = :id");
    $stmt->execute(['id' => $barangayId]);
    $barangay = $stmt->fetch();
    if (!$barangay) {
        sendJson(['error' => 'Barangay not found'], 404);
    }
    if ($ecosystem === '') {
        $ecosystem = $barangay['dominant_ecosystem'];
    }
}

$validEcosystems = ['Irrigated', 'Rainfed-Lowland', 'Rainfed-Upland'];
if (!in_array($ecosystem, $validEcosystems, true)) {
    sendJson(['error' => 'Selected area has no active rice ecosystem or invalid ecosystem provided.'], 400);
}

$columnMap = [
    'Irrigated'       => 'suitable_irrigated = 1',
    'Rainfed-Lowland' => 'suitable_rainfed_lowland = 1',
    'Rainfed-Upland'  => 'suitable_rainfed_upland = 1',
];

$varieties = $pdo->query("
    SELECT id, variety_code, seed_class, standard_bag_weight_kg, standard_unit_cost_php,
           maturity_days, avg_yield_t_ha, agronomic_traits
    FROM variety_catalog
    WHERE is_active = 1 AND {$columnMap[$ecosystem]}
    ORDER BY seed_class ASC, avg_yield_t_ha DESC
")->fetchAll();

sendJson([
    'barangay'              => $barangay,
    'target_ecosystem'      => $ecosystem,
    'recommended_varieties' => $varieties,
]);