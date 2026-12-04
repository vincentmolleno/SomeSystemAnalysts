<?php
declare(strict_types=1);

require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/db.php';

$admin = requireRoleJson(['admin_agriculturist']);

function writeAuditLog(
    PDO $pdo,
    array $actor,
    string $actionType,
    string $tableName,
    string $recordId,
    ?array $oldValues,
    ?array $newValues,
    string $reason
): void {
    $stmt = $pdo->prepare("
        INSERT INTO audit_logs
            (user_id, actor_role, action_type, table_name, record_id, old_values, new_values, reason, ip_address)
        VALUES
            (:uid, :role, :action, :tbl, :rid, :old_v, :new_v, :reason, :ip)
    ");
    $stmt->execute([
        'uid'    => $actor['id'],
        'role'   => $actor['role'],
        'action' => $actionType,
        'tbl'    => $tableName,
        'rid'    => $recordId,
        'old_v'  => $oldValues !== null ? json_encode($oldValues, JSON_UNESCAPED_UNICODE) : null,
        'new_v'  => $newValues !== null ? json_encode($newValues, JSON_UNESCAPED_UNICODE) : null,
        'reason' => $reason,
        'ip'     => $_SERVER['REMOTE_ADDR'] ?? null,
    ]);
}

function verifyCsrfJson(array $payload): void {
    $token = (string)($payload['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (empty($_SESSION['csrf_token']) || !hash_equals((string)$_SESSION['csrf_token'], $token)) {
        sendJson(['error' => 'Invalid or expired security token. Please refresh the page.'], 403);
    }
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// ============================================================================
// GET: Load Governance Queues & Master Data
// ============================================================================
if ($method === 'GET') {
    $action = (string)($_GET['action'] ?? 'governance_state');

    if ($action === 'governance_state') {
        // 1. Active technicians & inspectors for assignment dropdowns
        $staffStmt = $pdo->query("
            SELECT id, full_name, position_title, role
            FROM users
            WHERE is_active = 1 AND role IN ('field_technician', 'seed_inspector')
            ORDER BY role ASC, full_name ASC
        ");
        $staff = $staffStmt->fetchAll();

        // 2. Barangay Field Feedback Triage Queue (with aging hours)
        $fbStmt = $pdo->query("
            SELECT
                f.id,
                f.report_code,
                f.barangay_id,
                b.barangay_name,
                f.distribution_id,
                sd.distribution_code,
                f.batch_id,
                sb.lot_number,
                vc.variety_code,
                f.reported_by_name,
                f.reported_by_role,
                f.contact_info,
                f.cropping_season,
                f.issue_type,
                f.severity,
                f.estimated_emergence_pct,
                f.affected_bags,
                f.affected_area_ha,
                f.observation_date,
                f.details,
                f.status,
                f.assigned_to_user_id,
                u_ass.full_name AS assigned_to_name,
                u_ass.role AS assigned_to_role,
                f.assigned_at,
                f.inspection_requested,
                f.inspection_type,
                f.linked_lot_id,
                sb_link.lot_number AS linked_lot_number,
                f.resolution_notes,
                f.resolved_at,
                u_res.full_name AS resolved_by_name,
                f.created_at,
                TIMESTAMPDIFF(HOUR, f.created_at, NOW()) AS age_hours
            FROM seed_field_feedback f
            JOIN barangays b ON b.id = f.barangay_id
            JOIN seed_batches sb ON sb.id = f.batch_id
            JOIN variety_catalog vc ON vc.id = sb.variety_id
            LEFT JOIN seed_distributions sd ON sd.id = f.distribution_id
            LEFT JOIN users u_ass ON u_ass.id = f.assigned_to_user_id
            LEFT JOIN seed_batches sb_link ON sb_link.id = f.linked_lot_id
            LEFT JOIN users u_res ON u_res.id = f.resolved_by
            ORDER BY
                FIELD(f.status, 'Open', 'Submitted', 'Assigned', 'Inspection Requested', 'Under Verification', 'Lot Quarantined', 'Resolved / Closed'),
                FIELD(f.severity, 'Critical', 'High', 'Medium', 'Low'),
                f.created_at ASC
        ");
        $feedback = $fbStmt->fetchAll();

        // 3. Flagged & Active Seed Batches + Decision History
        $batchesStmt = $pdo->query("
            SELECT
                sb.id AS batch_id,
                sb.lot_number,
                sb.bpi_nsqcs_tag_number,
                sb.qr_code_token,
                vc.variety_code,
                vc.seed_class,
                sb.season_year,
                sb.bags_received,
                sb.bags_remaining,
                sb.latest_germination_pct,
                sb.latest_moisture_pct,
                sb.next_retest_due_date,
                DATEDIFF(sb.next_retest_due_date, CURDATE()) AS days_to_retest,
                sb.viability_status,
                sb.quality_status,
                sb.distribution_locked,
                sb.quarantine_reason,
                sb.decision_at,
                u_dec.full_name AS decided_by_name,
                (sb.latest_germination_pct < 85.00) AS low_germination,
                (sb.latest_moisture_pct > 14.00) AS high_moisture,
                (
                    sb.latest_germination_pct < 85.00
                    OR sb.latest_moisture_pct > 14.00
                    OR sb.viability_status IN ('Quarantined', 'Due for Retest')
                    OR sb.quality_status IN ('quarantined', 'retest_requested', 'pending_review')
                    OR DATEDIFF(sb.next_retest_due_date, CURDATE()) <= 14
                ) AS is_flagged
            FROM seed_batches sb
            JOIN variety_catalog vc ON vc.id = sb.variety_id
            LEFT JOIN users u_dec ON u_dec.id = sb.decision_by
            ORDER BY is_flagged DESC, sb.next_retest_due_date ASC, sb.id DESC
        ");
        $batches = $batchesStmt->fetchAll();

        $decHistStmt = $pdo->query("
            SELECT
                d.id,
                d.batch_id,
                sb.lot_number,
                d.previous_status,
                d.new_status,
                d.distribution_locked,
                d.decision_reason,
                d.decided_at,
                u.full_name AS decided_by_name
            FROM seed_batch_decisions d
            JOIN seed_batches sb ON sb.id = d.batch_id
            JOIN users u ON u.id = d.decided_by
            ORDER BY d.decided_at DESC, d.id DESC
            LIMIT 25
        ");
        $batchDecisions = $decHistStmt->fetchAll();

        // 4. Cluster Override & Allocation Review (DA RFO 5 Readiness)
        $clusterStmt = $pdo->query("
            SELECT
                r.*,
                u_ov.full_name AS last_override_by_name,
                u_rev.full_name AS da_reviewed_by_name
            FROM vw_cluster_da_rfo5_readiness r
            LEFT JOIN users u_ov ON u_ov.id = r.last_override_by
            LEFT JOIN users u_rev ON u_rev.id = r.da_reviewed_by
            ORDER BY r.needs_da_signoff_attention DESC, r.abs_variance_pct DESC, r.cluster_number ASC
        ");
        $clusters = $clusterStmt->fetchAll();

        $ovHistStmt = $pdo->query("
            SELECT
                o.id,
                o.cluster_allocation_id,
                c.cluster_number,
                ca.season_year,
                o.previous_allocation,
                o.new_allocation,
                o.override_reason,
                o.approved_at,
                u.full_name AS approved_by_name
            FROM cluster_allocation_overrides o
            JOIN cluster_allocations ca ON ca.id = o.cluster_allocation_id
            JOIN clusters c ON c.id = ca.cluster_id
            JOIN users u ON u.id = o.approved_by
            ORDER BY o.approved_at DESC, o.id DESC
            LIMIT 25
        ");
        $clusterOverrides = $ovHistStmt->fetchAll();

        // 5. Recent Immutable Audit Logs
        $auditStmt = $pdo->query("
            SELECT
                al.id,
                al.actor_role,
                al.action_type,
                al.table_name,
                al.record_id,
                al.reason,
                al.created_at,
                u.full_name AS actor_name
            FROM audit_logs al
            LEFT JOIN users u ON u.id = al.user_id
            ORDER BY al.id DESC
            LIMIT 20
        ");
        $auditLogs = $auditStmt->fetchAll();

        sendJson([
            'staff'             => $staff,
            'feedback'          => $feedback,
            'batches'           => $batches,
            'batch_decisions'   => $batchDecisions,
            'clusters'          => $clusters,
            'cluster_overrides' => $clusterOverrides,
            'audit_logs'        => $auditLogs,
        ]);
    }

    sendJson(['error' => 'Unsupported GET action.'], 400);
}

// ============================================================================
// POST: Controlled Governance Actions
// ============================================================================
if ($method === 'POST') {
    $input  = json_decode(file_get_contents('php://input'), true) ?? [];
    verifyCsrfJson($input);
    $action = (string)($input['action'] ?? '');

    try {
        // --------------------------------------------------------------------
        // WORKFLOW 1: Field Feedback Triage, Assignment, Inspection & Closure
        // --------------------------------------------------------------------
        if ($action === 'triage_feedback') {
            $feedbackId     = (int)($input['feedback_id'] ?? 0);
            $op             = (string)($input['operation'] ?? ''); // assign | request_inspection | resolve
            $assigneeId     = (int)($input['assigned_to_user_id'] ?? 0);
            $inspectionType = (string)($input['inspection_type'] ?? 'field_visit');
            $linkedLotId    = (int)($input['linked_lot_id'] ?? 0);
            $notes          = trim((string)($input['notes'] ?? ''));

            if ($feedbackId <= 0) {
                sendJson(['error' => 'Valid feedback_id is required.'], 422);
            }

            $pdo->beginTransaction();

            $curStmt = $pdo->prepare("SELECT * FROM seed_field_feedback WHERE id = :id FOR UPDATE");
            $curStmt->execute(['id' => $feedbackId]);
            $current = $curStmt->fetch();
            if (!$current) {
                $pdo->rollBack();
                sendJson(['error' => 'Feedback report not found.'], 404);
            }

            if ($op === 'assign') {
                if ($assigneeId <= 0) {
                    $pdo->rollBack();
                    sendJson(['error' => 'Select a Field Technician or Seed Inspector to assign.'], 422);
                }
                $uStmt = $pdo->prepare("SELECT id, full_name, role FROM users WHERE id = :id AND is_active = 1");
                $uStmt->execute(['id' => $assigneeId]);
                $assignee = $uStmt->fetch();
                if (!$assignee || !in_array($assignee['role'], ['field_technician', 'seed_inspector'], true)) {
                    $pdo->rollBack();
                    sendJson(['error' => 'Invalid assignee selected.'], 422);
                }

                $upd = $pdo->prepare("
                    UPDATE seed_field_feedback
                    SET assigned_to_user_id = :uid,
                        assigned_at = NOW(),
                        status = 'Assigned',
                        reviewed_by = :admin_id,
                        review_notes = COALESCE(NULLIF(:notes, ''), review_notes)
                    WHERE id = :id
                ");
                $upd->execute([
                    'uid'      => $assigneeId,
                    'admin_id' => $admin['id'],
                    'notes'    => $notes,
                    'id'       => $feedbackId,
                ]);

                $reason = $notes !== '' ? $notes : "Assigned report {$current['report_code']} to {$assignee['full_name']}";
                writeAuditLog($pdo, $admin, 'FEEDBACK_ASSIGNED', 'seed_field_feedback', (string)$feedbackId, [
                    'status' => $current['status'],
                    'assigned_to_user_id' => $current['assigned_to_user_id'],
                ], [
                    'status' => 'Assigned',
                    'assigned_to_user_id' => $assigneeId,
                ], $reason);

                $pdo->commit();
                sendJson(['message' => "Report {$current['report_code']} assigned to {$assignee['full_name']}."]);
            }

            if ($op === 'request_inspection') {
                if (!in_array($inspectionType, ['field_visit', 'seed_retest'], true)) {
                    $pdo->rollBack();
                    sendJson(['error' => 'Invalid inspection_type. Use field_visit or seed_retest.'], 422);
                }
                $targetUserId = $assigneeId > 0 ? $assigneeId : (int)($current['assigned_to_user_id'] ?? 0);
                if ($targetUserId <= 0) {
                    $pdo->rollBack();
                    sendJson(['error' => 'Assign a Field Technician or Seed Inspector before requesting inspection.'], 422);
                }

                $lotIdToLink = $linkedLotId > 0 ? $linkedLotId : (int)$current['batch_id'];

                $upd = $pdo->prepare("
                    UPDATE seed_field_feedback
                    SET assigned_to_user_id = :uid,
                        assigned_at = COALESCE(assigned_at, NOW()),
                        inspection_requested = 1,
                        inspection_type = :itype,
                        linked_lot_id = :lot_id,
                        status = 'Inspection Requested',
                        reviewed_by = :admin_id,
                        review_notes = COALESCE(NULLIF(:notes, ''), review_notes)
                    WHERE id = :id
                ");
                $upd->execute([
                    'uid'      => $targetUserId,
                    'itype'    => $inspectionType,
                    'lot_id'   => $lotIdToLink,
                    'admin_id' => $admin['id'],
                    'notes'    => $notes,
                    'id'       => $feedbackId,
                ]);

                $taskIns = $pdo->prepare("
                    INSERT INTO feedback_inspection_tasks
                        (feedback_id, assigned_to_user_id, inspection_type, linked_lot_id, task_status, findings_notes)
                    VALUES
                        (:fid, :uid, :itype, :lot_id, 'pending', :notes)
                ");
                $taskIns->execute([
                    'fid'    => $feedbackId,
                    'uid'    => $targetUserId,
                    'itype'  => $inspectionType,
                    'lot_id' => $lotIdToLink,
                    'notes'  => $notes !== '' ? $notes : null,
                ]);

                $reason = $notes !== '' ? $notes : "Requested {$inspectionType} for {$current['report_code']}";
                writeAuditLog($pdo, $admin, 'FEEDBACK_INSPECTION_REQUESTED', 'seed_field_feedback', (string)$feedbackId, [
                    'status' => $current['status'],
                ], [
                    'status' => 'Inspection Requested',
                    'inspection_type' => $inspectionType,
                    'linked_lot_id' => $lotIdToLink,
                    'assigned_to_user_id' => $targetUserId,
                ], $reason);

                $pdo->commit();
                sendJson(['message' => "Formal {$inspectionType} requested for {$current['report_code']}."]);
            }

            if ($op === 'resolve') {
                if ($notes === '') {
                    $pdo->rollBack();
                    sendJson(['error' => 'Resolution notes are mandatory before resolving or closing a report.'], 422);
                }

                $upd = $pdo->prepare("
                    UPDATE seed_field_feedback
                    SET status = 'Resolved / Closed',
                        resolution_notes = :rnotes,
                        resolved_at = NOW(),
                        resolved_by = :admin_id,
                        reviewed_by = :admin_id2
                    WHERE id = :id
                ");
                $upd->execute([
                    'rnotes'    => $notes,
                    'admin_id'  => $admin['id'],
                    'admin_id2' => $admin['id'],
                    'id'        => $feedbackId,
                ]);

                writeAuditLog($pdo, $admin, 'FEEDBACK_RESOLVED', 'seed_field_feedback', (string)$feedbackId, [
                    'status' => $current['status'],
                ], [
                    'status' => 'Resolved / Closed',
                    'resolution_notes' => $notes,
                    'resolved_by' => $admin['id'],
                ], $notes);

                $pdo->commit();
                sendJson(['message' => "Report {$current['report_code']} marked Resolved / Closed."]);
            }

            $pdo->rollBack();
            sendJson(['error' => 'Invalid feedback triage operation.'], 422);
        }

        // --------------------------------------------------------------------
        // WORKFLOW 2: Batch Quarantine / Retest / Release Decision & Lock
        // --------------------------------------------------------------------
        if ($action === 'batch_quality_decision') {
            $batchId  = (int)($input['batch_id'] ?? 0);
            $decision = (string)($input['decision'] ?? ''); // quarantined | retest_requested | released
            $reason   = trim((string)($input['reason'] ?? ''));

            if ($batchId <= 0 || !in_array($decision, ['quarantined', 'retest_requested', 'released'], true)) {
                sendJson(['error' => 'Valid batch_id and decision (quarantined, retest_requested, released) are required.'], 422);
            }
            if ($reason === '') {
                sendJson(['error' => 'A mandatory decision reason is required for all lot quality actions.'], 422);
            }

            $pdo->beginTransaction();

            $bStmt = $pdo->prepare("SELECT * FROM seed_batches WHERE id = :id FOR UPDATE");
            $bStmt->execute(['id' => $batchId]);
            $batch = $bStmt->fetch();
            if (!$batch) {
                $pdo->rollBack();
                sendJson(['error' => 'Seed batch not found.'], 404);
            }

            // Guard against releasing a batch whose latest lab metrics breach BPI-NSQCS minimums
            if ($decision === 'released') {
                $germ  = (float)$batch['latest_germination_pct'];
                $moist = (float)$batch['latest_moisture_pct'];
                if ($germ < 85.00 || $moist > 14.00) {
                    $pdo->rollBack();
                    sendJson([
                        'error' => "Cannot release lot {$batch['lot_number']}: current lab metrics ({$germ}% germ, {$moist}% moisture) breach BPI-NSQCS standards (>=85% germ, <=14% moisture). Order a retest first."
                    ], 422);
                }
            }

            $lockFlag = ($decision === 'released') ? 0 : 1;
            $viabilityMap = [
                'quarantined'      => 'Quarantined',
                'retest_requested' => 'Due for Retest',
                'released'         => ((int)$batch['bags_remaining'] === 0 ? 'Exhausted' : 'Passed'),
            ];
            $newViability = $viabilityMap[$decision];

            $upd = $pdo->prepare("
                UPDATE seed_batches
                SET quality_status      = :qstatus,
                    viability_status    = :vstatus,
                    distribution_locked = :locked,
                    quarantine_reason   = :qreason,
                    decision_by         = :uid,
                    decision_at         = NOW()
                WHERE id = :id
            ");
            $upd->execute([
                'qstatus' => $decision,
                'vstatus' => $newViability,
                'locked'  => $lockFlag,
                'qreason' => ($decision === 'released') ? null : $reason,
                'uid'     => $admin['id'],
                'id'      => $batchId,
            ]);

            $hist = $pdo->prepare("
                INSERT INTO seed_batch_decisions
                    (batch_id, previous_status, new_status, distribution_locked, decision_reason, decided_by)
                VALUES
                    (:bid, :prev, :next, :locked, :reason, :uid)
            ");
            $hist->execute([
                'bid'    => $batchId,
                'prev'   => $batch['quality_status'],
                'next'   => $decision,
                'locked' => $lockFlag,
                'reason' => $reason,
                'uid'    => $admin['id'],
            ]);

            writeAuditLog($pdo, $admin, 'BATCH_QUALITY_DECISION', 'seed_batches', (string)$batchId, [
                'quality_status'      => $batch['quality_status'],
                'viability_status'    => $batch['viability_status'],
                'distribution_locked' => (int)$batch['distribution_locked'],
            ], [
                'quality_status'      => $decision,
                'viability_status'    => $newViability,
                'distribution_locked' => $lockFlag,
            ], $reason);

            $pdo->commit();
            sendJson([
                'message' => "Lot {$batch['lot_number']} updated to '{$decision}' (distribution_locked={$lockFlag})."
            ]);
        }

        // --------------------------------------------------------------------
        // WORKFLOW 3: Cluster Override & DA RFO 5 Sign-off Review
        // --------------------------------------------------------------------
        if ($action === 'cluster_allocation_action') {
            $allocId = (int)($input['cluster_allocation_id'] ?? 0);
            $op      = (string)($input['operation'] ?? ''); // override | review
            $reason  = trim((string)($input['reason'] ?? ''));

            if ($allocId <= 0) {
                sendJson(['error' => 'Valid cluster_allocation_id is required.'], 422);
            }

            $pdo->beginTransaction();

            $cStmt = $pdo->prepare("
                SELECT ca.*, c.cluster_number
                FROM cluster_allocations ca
                JOIN clusters c ON c.id = ca.cluster_id
                WHERE ca.id = :id
                FOR UPDATE
            ");
            $cStmt->execute(['id' => $allocId]);
            $alloc = $cStmt->fetch();
            if (!$alloc) {
                $pdo->rollBack();
                sendJson(['error' => 'Cluster allocation record not found.'], 404);
            }

            if ($op === 'override') {
                $newAlloc = round((float)($input['new_allocation'] ?? -1), 2);
                if ($newAlloc < 0) {
                    $pdo->rollBack();
                    sendJson(['error' => 'New allocation must be 0 or greater.'], 422);
                }
                if ($reason === '') {
                    $pdo->rollBack();
                    sendJson(['error' => 'Override reason is mandatory when modifying cluster allocation.'], 422);
                }

                $prevAlloc = (float)$alloc['current_allocation'];

                $upd = $pdo->prepare("
                    UPDATE cluster_allocations
                    SET current_allocation = :new_val,
                        override_count     = override_count + 1,
                        last_override_by   = :uid,
                        last_override_at   = NOW(),
                        override_reason    = :reason,
                        da_review_status   = 'unreviewed'
                    WHERE id = :id
                ");
                $upd->execute([
                    'new_val' => $newAlloc,
                    'uid'     => $admin['id'],
                    'reason'  => $reason,
                    'id'      => $allocId,
                ]);

                $ovIns = $pdo->prepare("
                    INSERT INTO cluster_allocation_overrides
                        (cluster_allocation_id, previous_allocation, new_allocation, override_reason, approved_by)
                    VALUES
                        (:caid, :prev, :next, :reason, :uid)
                ");
                $ovIns->execute([
                    'caid'   => $allocId,
                    'prev'   => $prevAlloc,
                    'next'   => $newAlloc,
                    'reason' => $reason,
                    'uid'    => $admin['id'],
                ]);

                writeAuditLog($pdo, $admin, 'CLUSTER_ALLOCATION_OVERRIDE', 'cluster_allocations', (string)$allocId, [
                    'current_allocation' => $prevAlloc,
                    'override_count'     => (int)$alloc['override_count'],
                ], [
                    'current_allocation' => $newAlloc,
                    'override_count'     => (int)$alloc['override_count'] + 1,
                ], $reason);

                $pdo->commit();
                sendJson([
                    'message' => "Cluster {$alloc['cluster_number']} allocation updated from {$prevAlloc} to {$newAlloc} and queued for DA RFO 5 review."
                ]);
            }

            if ($op === 'review') {
                $reviewStatus = (string)($input['da_review_status'] ?? ''); // reviewed | flagged
                if (!in_array($reviewStatus, ['reviewed', 'flagged'], true)) {
                    $pdo->rollBack();
                    sendJson(['error' => 'da_review_status must be reviewed or flagged.'], 422);
                }
                if ($reviewStatus === 'flagged' && $reason === '') {
                    $pdo->rollBack();
                    sendJson(['error' => 'A review note is mandatory when flagging a cluster for DA RFO 5 attention.'], 422);
                }
                if ($reviewStatus === 'reviewed' && abs((float)$alloc['variance_pct']) >= 15.00 && trim((string)$alloc['override_reason']) === '') {
                    $pdo->rollBack();
                    sendJson(['error' => 'High-variance clusters (>=15%) require a documented override reason before marking Reviewed.'], 422);
                }

                $upd = $pdo->prepare("
                    UPDATE cluster_allocations
                    SET da_review_status = :rstatus,
                        da_reviewed_by   = :uid,
                        da_reviewed_at   = NOW(),
                        da_review_note   = NULLIF(:note, '')
                    WHERE id = :id
                ");
                $upd->execute([
                    'rstatus' => $reviewStatus,
                    'uid'     => $admin['id'],
                    'note'    => $reason,
                    'id'      => $allocId,
                ]);

                $auditNote = $reason !== '' ? $reason : "Cluster {$alloc['cluster_number']} marked {$reviewStatus} for DA RFO 5 export";
                writeAuditLog($pdo, $admin, 'CLUSTER_DA_REVIEW', 'cluster_allocations', (string)$allocId, [
                    'da_review_status' => $alloc['da_review_status'],
                ], [
                    'da_review_status' => $reviewStatus,
                    'da_review_note'   => $reason,
                ], $auditNote);

                $pdo->commit();
                sendJson([
                    'message' => "Cluster {$alloc['cluster_number']} marked as '{$reviewStatus}'."
                ]);
            }

            $pdo->rollBack();
            sendJson(['error' => 'Invalid cluster allocation operation.'], 422);
        }

        sendJson(['error' => 'Unknown governance action.'], 400);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        sendJson(['error' => 'Governance transaction failed: ' . $e->getMessage()], 500);
    }
}