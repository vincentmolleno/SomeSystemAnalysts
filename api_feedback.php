<?php
declare(strict_types=1);

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require_once __DIR__ . '/db.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    if ($method === 'GET') {
        $status = trim((string)($_GET['status'] ?? ''));
        $barangayId = (int)($_GET['barangay_id'] ?? 0);

        $where = [];
        $params = [];

        if ($status !== '' && $status !== 'All') {
            $where[] = 'f.status = :status';
            $params[':status'] = $status;
        }
        if ($barangayId > 0) {
            $where[] = 'f.barangay_id = :brgy_id';
            $params[':brgy_id'] = $barangayId;
        }

        $sql = "
            SELECT
                f.id,
                f.report_code,
                f.barangay_id,
                b.barangay_name,
                f.batch_id,
                sb.lot_number,
                vc.variety_code,
                vc.seed_class,
                f.cropping_season,
                f.issue_type,
                f.estimated_emergence_pct,
                f.affected_bags,
                f.affected_area_ha,
                f.sowing_date,
                f.observation_date,
                f.reported_by_name,
                f.reported_by_role,
                f.contact_info,
                f.details,
                f.status,
                f.review_notes,
                f.created_at,
                f.updated_at
            FROM seed_field_feedback f
            JOIN barangays b ON b.id = f.barangay_id
            JOIN seed_batches sb ON sb.id = f.batch_id
            JOIN variety_catalog vc ON vc.id = sb.variety_id
        ";

        if (!empty($where)) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY f.created_at DESC LIMIT 100';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $openCount = (int)$pdo->query("
            SELECT COUNT(*) FROM seed_field_feedback
            WHERE status IN ('Open', 'Under Investigation', 'Inspection Requested', 'Retest Triggered', 'Assigned')
        ")->fetchColumn();

        echo json_encode([
            'ok' => true,
            'open_count' => $openCount,
            'items' => $items,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($method === 'POST') {
        $raw = file_get_contents('php://input');
        $input = json_decode((string)$raw, true);
        if (!is_array($input)) {
            $input = $_POST;
        }

        $id = (int)($input['id'] ?? 0);
        $status = trim((string)($input['status'] ?? ''));
        $notes = trim((string)($input['review_notes'] ?? ''));

        $allowedStatuses = [
            'Open',
            'Assigned',
            'Under Investigation',
            'Inspection Requested',
            'Retest Triggered',
            'Quarantined',
            'Resolved',
        ];

        if ($id <= 0 || !in_array($status, $allowedStatuses, true)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid feedback ID or status.']);
            exit;
        }

        $upd = $pdo->prepare("
            UPDATE seed_field_feedback
            SET status = :status,
                review_notes = :notes,
                updated_at = NOW()
            WHERE id = :id
        ");
        $upd->execute([
            ':status' => $status,
            ':notes'  => $notes !== '' ? $notes : null,
            ':id'     => $id,
        ]);

        echo json_encode(['ok' => true, 'message' => 'Feedback updated.']);
        exit;
    }

    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
} catch (Throwable $e) {
    error_log('api_feedback.php error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Database error while processing feedback.']);
}