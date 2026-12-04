<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth_guard.php';
$authUser = requireRoleJson(['admin_agriculturist', 'field_technician']);
$releasedBy = $authUser['id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(['error' => 'Method not allowed'], 405);
}

$input = json_decode(file_get_contents('php://input'), true) ?: $_POST;

$batchId      = (int)($input['batch_id'] ?? 0);
$farmerId     = (int)($input['farmer_id'] ?? 0);
$seasonYear   = trim($input['season_year'] ?? 'Wet Season 2025');
$bagsReleased = (int)($input['bags_released'] ?? 0);
$areaCovered  = (float)($input['area_covered_ha'] ?? 0);
$overrideNote = trim($input['override_justification'] ?? '');
$releasedBy   = (int)($input['released_by'] ?? 1);

if ($batchId <= 0 || $farmerId <= 0 || $bagsReleased <= 0 || $areaCovered <= 0) {
    sendJson(['error' => 'Please complete all required seed distribution fields.'], 400);
}

$fStmt = $pdo->prepare("SELECT id, rsbsa_number, association_id, ecosystem_type FROM farmers WHERE id = :id");
$fStmt->execute(['id' => $farmerId]);
$farmer = $fStmt->fetch();
if (!$farmer) {
    sendJson(['error' => 'Farmer not found.'], 404);
}

$bStmt = $pdo->prepare("
    SELECT sb.*, vc.variety_code, vc.suitable_irrigated, vc.suitable_rainfed_lowland, vc.suitable_rainfed_upland
    FROM seed_batches sb
    JOIN variety_catalog vc ON vc.id = sb.variety_id
    WHERE sb.id = :id
");
$bStmt->execute(['id' => $batchId]);
$batch = $bStmt->fetch();
if (!$batch) {
    sendJson(['error' => 'Seed batch not found.'], 404);
}

$eco = $farmer['ecosystem_type'];
$isSuitable =
    ($eco === 'Irrigated' && (int)$batch['suitable_irrigated'] === 1) ||
    ($eco === 'Rainfed-Lowland' && (int)$batch['suitable_rainfed_lowland'] === 1) ||
    ($eco === 'Rainfed-Upland' && (int)$batch['suitable_rainfed_upland'] === 1);

$matchStatus = $isSuitable ? 'Recommended' : 'Overridden Warning';
if (!$isSuitable && $overrideNote === '') {
    sendJson([
        'error' => "Ecosystem Mismatch: {$batch['variety_code']} is NOT suitable for {$eco} farms. Enter an override justification if supplemental irrigation exists."
    ], 422);
}

$traceCode = 'LABO-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));

try {
    $ins = $pdo->prepare("
        INSERT INTO seed_distributions
            (distribution_code, batch_id, farmer_id, association_id, season_year, bags_released, area_covered_ha, plot_ecosystem, ecosystem_match_status, override_justification, released_by)
        VALUES
            (:code, :batch_id, :farmer_id, :assoc_id, :season, :bags, :area, :eco, :match_status, :override_note, :released_by)
    ");
    $ins->execute([
        'code'          => $traceCode,
        'batch_id'      => $batchId,
        'farmer_id'     => $farmerId,
        'assoc_id'      => $farmer['association_id'],
        'season'        => $seasonYear,
        'bags'          => $bagsReleased,
        'area'          => $areaCovered,
        'eco'           => $eco,
        'match_status'  => $matchStatus,
        'override_note' => $overrideNote ?: null,
        'released_by'   => $releasedBy,
    ]);

    sendJson([
        'message'           => "Distribution recorded! Trace Code: {$traceCode}",
        'distribution_code' => $traceCode,
    ], 201);
} catch (PDOException $e) {
    sendJson(['error' => $e->getMessage()], 400);
}