<?php
session_start();
if (!isset($_SESSION['admin']) || !in_array($_SESSION['admin_role'] ?? '', ['nsqf_course_manager', 'master_admin'], true)) {
    header('Location: login.php');
    exit();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/url_helper.php';
require_once __DIR__ . '/../includes/sidebar_theme_helper.php';
require_once __DIR__ . '/../includes/admin_assets.php';
require_once __DIR__ . '/../includes/theme_loader.php';
require_once __DIR__ . '/../includes/course_category_options.php';
require_once __DIR__ . '/../includes/registration_form_builder.php';

ensure_course_sub_category_catalog($conn);
$active_theme = loadActiveTheme($conn);
$success = '';
$error = '';

function subCategoryRenameInUse(mysqli $conn, string $oldName, string $newName): void
{
    if ($oldName === '' || $oldName === $newName) {
        return;
    }
    $course = $conn->prepare('UPDATE courses SET course_sub_category = ? WHERE course_sub_category = ?');
    if ($course) {
        $course->bind_param('ss', $newName, $oldName);
        $course->execute();
        $course->close();
    }
    $tpl = @$conn->query("SHOW TABLES LIKE 'nsqf_course_templates'");
    if ($tpl && $tpl->num_rows > 0) {
        $upd = $conn->prepare('UPDATE nsqf_course_templates SET nsqf_type = ? WHERE nsqf_type = ?');
        if ($upd) {
            $upd->bind_param('ss', $newName, $oldName);
            $upd->execute();
            $upd->close();
        }
    }
    registrationFormRenameSubCategory($conn, $oldName, $newName);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'add' || $action === 'save') {
        $name = trim((string) ($_POST['name'] ?? ''));
        $form = (($_POST['registration_form'] ?? '') === 'workshop') ? 'workshop' : 'full';
        $isNsqf = !empty($_POST['is_nsqf']) ? 1 : 0;
        $isSpecial = !empty($_POST['is_special']) ? 1 : 0;
        $useTemplates = !empty($_POST['use_on_templates']) ? 1 : 0;
        $sort = (int) ($_POST['sort_order'] ?? 100);
        $note = trim((string) ($_POST['coordinator_note'] ?? ''));
        if (strlen($note) > 500) {
            $note = substr($note, 0, 500);
        }
        if ($name === '' || strlen($name) > 80) {
            $error = 'Enter a sub-category name (up to 80 characters).';
        } elseif ($action === 'add') {
            $stmt = $conn->prepare(
                'INSERT INTO course_sub_category_settings
                    (name, registration_form, is_nsqf, is_special, use_on_templates, sort_order, coordinator_note, is_active)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 1)'
            );
            if (!$stmt) {
                $error = 'Could not add sub-category.';
            } else {
                $stmt->bind_param('ssiiiis', $name, $form, $isNsqf, $isSpecial, $useTemplates, $sort, $note);
                if ($stmt->execute()) {
                    $success = 'Sub-category added. It now appears on Add Course.';
                } else {
                    $error = 'That name already exists. Edit the existing row instead.';
                }
                $stmt->close();
            }
        } else {
            $id = (int) ($_POST['id'] ?? 0);
            $oldStmt = $conn->prepare('SELECT name FROM course_sub_category_settings WHERE id = ? LIMIT 1');
            $oldName = '';
            if ($oldStmt) {
                $oldStmt->bind_param('i', $id);
                $oldStmt->execute();
                $oldRow = $oldStmt->get_result()->fetch_assoc();
                $oldName = (string) ($oldRow['name'] ?? '');
                $oldStmt->close();
            }
            $stmt = $conn->prepare(
                'UPDATE course_sub_category_settings
                 SET name = ?, registration_form = ?, is_nsqf = ?, is_special = ?, use_on_templates = ?, sort_order = ?, coordinator_note = ?
                 WHERE id = ?'
            );
            if (!$stmt || $id <= 0 || $oldName === '') {
                $error = 'Could not update that sub-category.';
            } else {
                $stmt->bind_param('ssiiiisi', $name, $form, $isNsqf, $isSpecial, $useTemplates, $sort, $note, $id);
                if ($stmt->execute()) {
                    subCategoryRenameInUse($conn, $oldName, $name);
                    $sync = $conn->prepare('UPDATE courses SET registration_form = ? WHERE course_sub_category = ?');
                    if ($sync) {
                        $sync->bind_param('ss', $form, $name);
                        $sync->execute();
                        $sync->close();
                    }
                    $success = 'Sub-category saved. Courses in this sub-category now use the registration form you selected.';
                } else {
                    $error = 'Could not save. The name may already be used by another sub-category.';
                }
                $stmt->close();
            }
        }
        if ($error === '' && $isNsqf === 1) {
            $clear = $conn->prepare('UPDATE course_sub_category_settings SET is_nsqf = 0 WHERE name <> ?');
            if ($clear) {
                $clear->bind_param('s', $name);
                $clear->execute();
                $clear->close();
            }
        }
    } elseif ($action === 'toggle') {
        $id = (int) ($_POST['id'] ?? 0);
        $next = !empty($_POST['is_active']) ? 1 : 0;
        if ($next === 0) {
            $check = $conn->prepare('SELECT is_nsqf, is_active FROM course_sub_category_settings WHERE id = ?');
            if ($check) {
                $check->bind_param('i', $id);
                $check->execute();
                $row = $check->get_result()->fetch_assoc();
                $check->close();
                if ($row && (int) $row['is_nsqf'] === 1) {
                    $error = 'Keep the NSQF Course sub-category active so coordinators can still create NSQF courses.';
                }
            }
        }
        if ($error === '' && $id > 0) {
            $stmt = $conn->prepare('UPDATE course_sub_category_settings SET is_active = ? WHERE id = ?');
            if ($stmt) {
                $stmt->bind_param('ii', $next, $id);
                $stmt->execute();
                $stmt->close();
                $success = $next ? 'Sub-category is visible on Add Course again.' : 'Sub-category hidden from new courses. Existing courses are unchanged.';
            }
        }
    }
    course_sub_category_catalog_reset();
}

$rows = course_sub_category_rows(false, $conn);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Course Sub-Categories - NIELIT Admin</title>
    <?php adminEmitHeadAssets($active_theme); ?>
</head>
<body class="admin-body <?php echo htmlspecialchars(adminBodySidebarClass($conn)); ?>">
<div class="admin-wrapper">
    <?php include 'includes/sidebar.php'; ?>
    <main class="admin-content">
        <div class="container-fluid">
            <div class="pt-3 pb-2 mb-3 border-bottom">
                <h1 class="h2"><i class="fas fa-tags"></i> Course sub-categories</h1>
                <p class="text-muted mb-0">NSQF Course Managers edit this list. Each sub-category chooses the student form and shows a short note on Add Course.</p>
            </div>

            <div class="alert alert-info">
                <strong>How to use this</strong>
                <ul class="mb-0">
                    <li><strong>Long registration form</strong> — the full student application (documents, education, address).</li>
                    <li><strong>Soft (short) registration form</strong> — the shorter workshop form (class, school, Aadhaar, photo). Use this for workshops and awareness programmes.</li>
                    <li><strong>Note for coordinators</strong> — shown under the Sub-Category dropdown when someone adds a course, so they know which form students will get.</li>
                    <li>Renaming a sub-category updates courses that already use that name. Hiding one only removes it from new courses.</li>
                </ul>
            </div>

            <?php if ($success !== ''): ?>
                <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
            <?php endif; ?>

            <div class="card mb-4">
                <div class="card-header"><strong>Add a sub-category</strong></div>
                <div class="card-body">
                    <form method="POST" class="row g-3">
                        <input type="hidden" name="action" value="add">
                        <div class="col-md-4">
                            <label class="form-label">Name</label>
                            <input type="text" name="name" class="form-control" required maxlength="80" placeholder="e.g. Summer Camp">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Student registration form</label>
                            <select name="registration_form" class="form-select">
                                <option value="full">Long registration form</option>
                                <option value="workshop">Soft (short) registration form</option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Sort order</label>
                            <input type="number" name="sort_order" class="form-control" value="100">
                        </div>
                        <div class="col-md-12">
                            <label class="form-label">Note for coordinators</label>
                            <input type="text" name="coordinator_note" class="form-control" maxlength="500" placeholder="Shown under Sub-Category when a course is created">
                        </div>
                        <div class="col-md-12">
                            <label class="me-3"><input type="checkbox" name="is_special" value="1"> Programme type (internship, workshop, camp)</label>
                            <label class="me-3"><input type="checkbox" name="use_on_templates" value="1"> Show on NSQF template form</label>
                            <label><input type="checkbox" name="is_nsqf" value="1"> This is the NSQF course type (template dropdown)</label>
                        </div>
                        <div class="col-md-12">
                            <button type="submit" class="btn btn-primary"><i class="fas fa-plus"></i> Add sub-category</button>
                        </div>
                    </form>
                </div>
            </div>

            <?php foreach ($rows as $row): ?>
            <div class="card mb-3" style="<?php echo empty($row['is_active']) ? 'opacity:.65;' : ''; ?>">
                <div class="card-body">
                    <form method="POST" class="row g-3 align-items-end">
                        <input type="hidden" name="action" value="save">
                        <input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>">
                        <div class="col-md-3">
                            <label class="form-label">Name</label>
                            <input type="text" name="name" class="form-control" required maxlength="80" value="<?php echo htmlspecialchars($row['name']); ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Student registration form</label>
                            <select name="registration_form" class="form-select">
                                <option value="full" <?php echo $row['registration_form'] === 'full' ? 'selected' : ''; ?>>Long registration form</option>
                                <option value="workshop" <?php echo $row['registration_form'] === 'workshop' ? 'selected' : ''; ?>>Soft (short) registration form</option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Sort</label>
                            <input type="number" name="sort_order" class="form-control" value="<?php echo (int) $row['sort_order']; ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Note for coordinators</label>
                            <input type="text" name="coordinator_note" class="form-control" maxlength="500" value="<?php echo htmlspecialchars($row['coordinator_note']); ?>">
                        </div>
                        <div class="col-md-8">
                            <label class="me-3"><input type="checkbox" name="is_special" value="1" <?php echo !empty($row['is_special']) ? 'checked' : ''; ?>> Programme type</label>
                            <label class="me-3"><input type="checkbox" name="use_on_templates" value="1" <?php echo !empty($row['use_on_templates']) ? 'checked' : ''; ?>> NSQF templates</label>
                            <label><input type="checkbox" name="is_nsqf" value="1" <?php echo !empty($row['is_nsqf']) ? 'checked' : ''; ?>> NSQF course type</label>
                            <?php if (empty($row['is_active'])): ?>
                                <span class="badge bg-secondary ms-2">Hidden</span>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-4 text-md-end">
                            <a class="btn btn-outline-primary" href="manage_registration_forms.php?sub=<?php echo rawurlencode($row['name']); ?>">Edit form</a>
                            <button type="submit" class="btn btn-primary">Save</button>
                        </div>
                    </form>
                    <form method="POST" class="mt-2">
                        <input type="hidden" name="action" value="toggle">
                        <input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>">
                        <input type="hidden" name="is_active" value="<?php echo empty($row['is_active']) ? '1' : '0'; ?>">
                        <button type="submit" class="btn btn-sm btn-outline-secondary">
                            <?php echo empty($row['is_active']) ? 'Show on Add Course' : 'Hide from new courses'; ?>
                        </button>
                    </form>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </main>
</div>
</body>
</html>
