<?php
session_start();
header('Content-Type: application/json');

$is_logged_in = isset($_SESSION['admin_logged_in']) || isset($_SESSION['admin']);
if (!$is_logged_in) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit();
}
$current_role = $_SESSION['admin_role'] ?? '';
if (!in_array($current_role, ['master_admin', 'course_coordinator'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Access denied']);
    exit();
}
$is_coord = ($current_role === 'course_coordinator');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/batch_assignment_helper.php';

batch_assignment_ensure_schema($conn);

$action = $_POST['action'] ?? '';
switch ($action) {
    case 'assign_batches':
        $saved = batch_assignment_save($conn, (int) ($_POST['admin_id'] ?? 0), (array) ($_POST['batch_ids'] ?? []));
        echo json_encode($saved);
        break;
    case 'remove_assignment':
        removeBatchAssignment($conn);
        break;
    case 'get_assignments':
        $rows = batch_assignment_rows($conn);
        if ($is_coord) {
            $rows = filterCoordinatorBatchAssignmentRows($conn, $rows);
        }
        echo json_encode(['success' => true, 'assignments' => $rows]);
        break;
    case 'get_stats':
        if ($is_coord) {
            $rows = filterCoordinatorBatchAssignmentRows($conn, batch_assignment_rows($conn));
            $coordIds = [];
            $batchIds = [];
            foreach ($rows as $r) {
                $coordIds[(int) ($r['admin_id'] ?? 0)] = true;
                $batchIds[(int) ($r['batch_id'] ?? 0)] = true;
            }
            echo json_encode(['success' => true, 'stats' => [
                'total_coordinators_with_assignments' => count($coordIds),
                'total_assignments' => count($rows),
                'total_batches_assigned' => count($batchIds),
            ]]);
        } else {
            echo json_encode(['success' => true, 'stats' => batch_assignment_stats($conn)]);
        }
        break;
    default:
        echo json_encode(['success' => false, 'message' => 'Invalid action']);
}

function filterCoordinatorBatchAssignmentRows($conn, array $rows) {
    $actorId = batch_assignment_actor_id($conn);
    if ($actorId <= 0) {
        return [];
    }
    $allowedBatchIds = [];
    $stmt = $conn->prepare("SELECT b.id FROM batches b
        WHERE b.created_by = ?
           OR b.course_id IN (SELECT course_id FROM admin_course_assignments WHERE admin_id = ? AND is_active = 1)
           OR b.id IN (SELECT batch_id FROM admin_batch_assignments WHERE admin_id = ? AND is_active = 1)");
    if ($stmt) {
        $stmt->bind_param('iii', $actorId, $actorId, $actorId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $allowedBatchIds[(int) $row['id']] = true;
        }
        $stmt->close();
    }
    $asstIds = [];
    $aRes = $conn->query("SELECT id FROM admin WHERE role = 'assistant_course_coordinator' AND is_active = 1");
    if ($aRes) {
        while ($ar = $aRes->fetch_assoc()) {
            $asstIds[(int) $ar['id']] = true;
        }
    }
    return array_values(array_filter($rows, static function ($r) use ($allowedBatchIds, $asstIds) {
        return isset($allowedBatchIds[(int) ($r['batch_id'] ?? 0)]) && isset($asstIds[(int) ($r['admin_id'] ?? 0)]);
    }));
}

function removeBatchAssignment($conn) {
    $assignment_id = (int) ($_POST['assignment_id'] ?? 0);
    if ($assignment_id <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid assignment ID']);
        return;
    }

    $s = $conn->prepare("SELECT a.username AS admin_name, a.role AS admin_role, aba.batch_id, b.batch_name, b.course_id, b.created_by
        FROM admin_batch_assignments aba
        JOIN admin a ON aba.admin_id = a.id
        JOIN batches b ON aba.batch_id = b.id
        WHERE aba.id = ? AND aba.is_active = 1");
    $s->bind_param('i', $assignment_id);
    $s->execute();
    $details = $s->get_result()->fetch_assoc();
    if (!$details) {
        echo json_encode(['success' => false, 'message' => 'Assignment not found or already removed']);
        return;
    }

    if (($_SESSION['admin_role'] ?? '') === 'course_coordinator') {
        $actorId = batch_assignment_actor_id($conn);
        $bId = (int) ($details['batch_id'] ?? 0);
        $bCourseId = (int) ($details['course_id'] ?? 0);
        $bCreatedBy = (int) ($details['created_by'] ?? 0);
        $owns = ($bCreatedBy === $actorId);
        if (!$owns && $actorId > 0) {
            $chk = $conn->prepare("SELECT 1 FROM admin_course_assignments WHERE admin_id = ? AND course_id = ? AND is_active = 1 LIMIT 1");
            if ($chk) {
                $chk->bind_param('ii', $actorId, $bCourseId);
                $chk->execute();
                $owns = (bool) $chk->get_result()->fetch_assoc();
                $chk->close();
            }
        }
        if (!$owns && $actorId > 0) {
            $chk2 = $conn->prepare("SELECT 1 FROM admin_batch_assignments WHERE admin_id = ? AND batch_id = ? AND is_active = 1 LIMIT 1");
            if ($chk2) {
                $chk2->bind_param('ii', $actorId, $bId);
                $chk2->execute();
                $owns = (bool) $chk2->get_result()->fetch_assoc();
                $chk2->close();
            }
        }
        if (($details['admin_role'] ?? '') !== 'assistant_course_coordinator' || !$owns) {
            echo json_encode(['success' => false, 'message' => 'Access denied. You can only remove your own Assistant Course Coordinator batch assignments.']);
            return;
        }
    }

    $r = $conn->prepare("UPDATE admin_batch_assignments SET is_active = 0 WHERE id = ?");
    $r->bind_param('i', $assignment_id);
    if ($r->execute()) {
        echo json_encode([
            'success' => true,
            'message' => "Successfully removed '{$details['batch_name']}' from '{$details['admin_name']}'",
        ]);
        return;
    }
    echo json_encode(['success' => false, 'message' => 'Failed to remove batch assignment']);
}
