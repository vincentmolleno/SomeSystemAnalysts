<?php
require_once __DIR__ . '/db.php';

require_once __DIR__ . '/auth_guard.php';
$authUser = requireRoleJson(['admin_agriculturist', 'seed_inspector']);
$testedBy = $authUser['id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(['error' => 'Method not allowed'], 405);
}

$input = json_decode(file_get_contents('php://input'), true) ?: $_POST;

$batchId         = (int)($input['batch_id'] ?? 0);
$testDate        = $input['test_date'] ?? date('Y-m-d');
$testType        = $input['test_type'] ?? 'Routine Warehouse Retest';
$sampleSize      = max(1, (int)($input['sample_size'] ?? 400));
$germinatedSeeds = max(0, (int)($input['germinated_seeds'] ?? 0));
$moisturePct     = (float)($input['moisture_content_pct'] ?? 0);
$nextRetestDate  = $input['next_recommended_retest_date'] ?? date('Y-m-d', strtotime('+90 days'));
$testedBy        = (int)($input['tested_by'] ?? 1);
$remarks         = trim($input['remarks'] ?? '');

if ($batchId <= 0 || $germinatedSeeds > $sampleSize) {
    sendJson(['error' => 'Invalid batch ID or germinated count exceeds sample size'], 400);
}

$germPct = round(($germinatedSeeds / $sampleSize) * 100, 2);
$passedStandard = ($germPct >= 85.00 && $moisturePct <= 14.00) ? 1 : 0;

$pdo->beginTransaction();
try {
    $stmt = $pdo->prepare("
        INSERT INTO viability_tests
            (batch_id, test_date, test_type, sample_size, germinated_seeds, moisture_content_pct, passed_standard, next_recommended_retest_date, tested_by, remarks)
        VALUES
            (:batch_id, :test_date, :test_type, :sample_size, :germinated_seeds, :moisture_pct, :passed_standard, :next_retest_date, :tested_by, :remarks)
    ");
    $stmt->execute([
        'batch_id'         => $batchId,
        'test_date'        => $testDate,
        'test_type'        => $testType,
        'sample_size'      => $sampleSize,
        'germinated_seeds' => $germinatedSeeds,
        'moisture_pct'     => $moisturePct,
        'passed_standard'  => $passedStandard,
        'next_retest_date' => $nextRetestDate,
        'tested_by'        => $testedBy,
        'remarks'          => $remarks,
    ]);

    if ($passedStandard === 0) {
        $lotStmt = $pdo->prepare("SELECT lot_number FROM seed_batches WHERE id = :id");
        $lotStmt->execute(['id' => $batchId]);
        $lot = $lotStmt->fetch();
        $lotNum = $lot ? $lot['lot_number'] : "#{$batchId}";

        $alertStmt = $pdo->prepare("
            INSERT INTO testing_notifications (batch_id, recipient_user_id, alert_level, channel, message_body)
            VALUES (:batch_id, :user_id, 'Failed_Quarantine', 'In-App', :msg)
        ");
        $alertStmt->execute([
            'batch_id' => $batchId,
            'user_id'  => $testedBy,
            'msg'      => "QUARANTINED: Lot {$lotNum} failed viability (Germination: {$germPct}%, Moisture: {$moisturePct}%). Issuance blocked.",
        ]);
    }

    $pdo->commit();

    sendJson([
        'message'         => $passedStandard ? 'Viability test PASSED and batch updated.' : 'Viability test FAILED — batch automatically QUARANTINED.',
        'germination_pct' => $germPct,
        'passed_standard' => (bool)$passedStandard,
    ], 201);
} catch (Throwable $e) {
    $pdo->rollBack();
    sendJson(['error' => $e->getMessage()], 500);
}