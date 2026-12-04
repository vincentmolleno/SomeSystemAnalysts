<?php
require_once __DIR__ . '/db.php';

$stmt = $pdo->query("
    SELECT id, lot_number, next_retest_due_date, viability_status,
           DATEDIFF(next_retest_due_date, CURDATE()) AS days_left
    FROM seed_batches
    WHERE bags_remaining > 0
      AND viability_status IN ('Passed', 'Due for Retest')
      AND DATEDIFF(next_retest_due_date, CURDATE()) <= 14
");
$batches = $stmt->fetchAll();

$recipients = $pdo->query("
    SELECT id FROM users
    WHERE is_active = 1 AND role IN ('seed_inspector', 'warehouse_custodian', 'admin_agriculturist')
")->fetchAll();

$created = 0;
foreach ($batches as $batch) {
    $daysLeft = (int)$batch['days_left'];
    if ($daysLeft < 0) {
        $level = 'Overdue_Critical';
        $msg   = "OVERDUE RETEST: Lot {$batch['lot_number']} retest was due on {$batch['next_retest_due_date']} (" . abs($daysLeft) . " days overdue).";
    } elseif ($daysLeft <= 3) {
        $level = 'T3_Urgent';
        $msg   = "URGENT ({$daysLeft}d left): Lot {$batch['lot_number']} germination retest due on {$batch['next_retest_due_date']}.";
    } else {
        $level = 'T14_Reminder';
        $msg   = "REMINDER ({$daysLeft}d left): Lot {$batch['lot_number']} germination retest due on {$batch['next_retest_due_date']}.";
    }

    $pdo->prepare("UPDATE seed_batches SET viability_status = 'Due for Retest' WHERE id = :id AND viability_status = 'Passed'")
        ->execute(['id' => $batch['id']]);

    foreach ($recipients as $user) {
        $dup = $pdo->prepare("
            SELECT id FROM testing_notifications
            WHERE batch_id = :bid AND recipient_user_id = :uid AND alert_level = :lvl
              AND is_read = 0 AND DATE(sent_at) = CURDATE()
        ");
        $dup->execute(['bid' => $batch['id'], 'uid' => $user['id'], 'lvl' => $level]);
        if (!$dup->fetch()) {
            $ins = $pdo->prepare("
                INSERT INTO testing_notifications (batch_id, recipient_user_id, alert_level, channel, message_body)
                VALUES (:bid, :uid, :lvl, 'In-App', :msg)
            ");
            $ins->execute([
                'bid' => $batch['id'],
                'uid' => $user['id'],
                'lvl' => $level,
                'msg' => $msg,
            ]);
            $created++;
        }
    }
}

if (PHP_SAPI === 'cli') {
    echo "[" . date('Y-m-d H:i:s') . "] Checked " . count($batches) . " batches; created {$created} notifications.\n";
} else {
    sendJson(['checked_batches' => count($batches), 'notifications_created' => $created]);
}