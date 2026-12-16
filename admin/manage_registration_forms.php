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
registrationFormEnsureSchema($conn);
$active_theme = loadActiveTheme($conn);
$success = '';
$error = '';

$catalog = course_sub_category_rows(false, $conn);
$selected = trim((string) ($_POST['sub_category'] ?? $_GET['sub'] ?? ''));
$known = [];
foreach ($catalog as $row) {
    $known[$row['name']] = $row;
}
if ($selected === '' || !isset($known[$selected])) {
    $selected = $catalog ? (string) $catalog[0]['name'] : '';
}

function registrationFormRedirect(string $sub, string $message, bool $ok): void
{
    $key = $ok ? 'ok' : 'err';
    header('Location: manage_registration_forms.php?sub=' . rawurlencode($sub) . '&' . $key . '=' . rawurlencode($message));
    exit();
}

if ($selected !== '' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'save_intro') {
        $title = substr(trim((string) ($_POST['form_title'] ?? '')), 0, 120);
        $intro = substr(trim((string) ($_POST['intro_text'] ?? '')), 0, 500);
        $stmt = $conn->prepare(
            'INSERT INTO registration_form_layouts (sub_category_name, form_title, intro_text, is_published)
             VALUES (?, ?, ?, 0)
             ON DUPLICATE KEY UPDATE form_title = VALUES(form_title), intro_text = VALUES(intro_text)'
        );
        if ($stmt) {
            $stmt->bind_param('sss', $selected, $title, $intro);
            $stmt->execute();
            $stmt->close();
        }
        registrationFormRedirect($selected, 'Heading saved. Publish when applicants should see this form.', true);
    }

    if ($action === 'publish' || $action === 'unpublish') {
        $flag = $action === 'publish' ? 1 : 0;
        $existing = registrationFormLayout($conn, $selected);
        $title = $existing ? (string) $existing['form_title'] : 'Registration';
        $intro = $existing ? (string) $existing['intro_text'] : '';
        $stmt = $conn->prepare(
            'INSERT INTO registration_form_layouts (sub_category_name, form_title, intro_text, is_published)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE is_published = VALUES(is_published)'
        );
        if ($stmt) {
            $stmt->bind_param('sssi', $selected, $title, $intro, $flag);
            $stmt->execute();
            $stmt->close();
        }
        registrationFormRedirect(
            $selected,
            $flag
                ? 'Published. Courses in this sub-category now use this form.'
                : 'Unpublished. Those courses use the fixed form again.',
            true
        );
    }

    if ($action === 'reset') {
        $del = $conn->prepare('DELETE FROM registration_form_fields WHERE sub_category_name = ?');
        if ($del) {
            $del->bind_param('s', $selected);
            $del->execute();
            $del->close();
        }
        $pub = $conn->prepare('UPDATE registration_form_layouts SET is_published = 0 WHERE sub_category_name = ?');
        if ($pub) {
            $pub->bind_param('s', $selected);
            $pub->execute();
            $pub->close();
        }
        registrationFormSeedDefaults($conn, $selected, (($known[$selected]['registration_form'] ?? 'full') === 'workshop') ? 'short' : 'long');
        registrationFormRedirect($selected, 'Form reset to the standard fields for this sub-category. It is not published yet.', true);
    }

    if ($action === 'add_field') {
        $label = substr(trim((string) ($_POST['label'] ?? '')), 0, 120);
        $type = (string) ($_POST['field_type'] ?? 'text');
        $maps = (string) ($_POST['maps_to'] ?? 'custom');
        $options = substr(trim((string) ($_POST['options_text'] ?? '')), 0, 2000);
        $placeholder = substr(trim((string) ($_POST['placeholder'] ?? '')), 0, 160);
        $help = substr(trim((string) ($_POST['help_text'] ?? '')), 0, 240);
        $required = !empty($_POST['is_required']) ? 1 : 0;
        $width = (($_POST['column_width'] ?? '') === 'full') ? 'full' : 'half';
        $mapsChoices = registrationFormMapChoices();
        $typeChoices = registrationFormTypeChoices();
        if ($label === '' || !isset($typeChoices[$type]) || !isset($mapsChoices[$maps])) {
            registrationFormRedirect($selected, 'Enter a label and choose what the answer is saved as.', false);
        }
        if ($maps === 'location') {
            $type = 'location';
        }
        $fieldKey = $maps === 'custom' ? ('c_' . registrationFormSlug($label)) : $maps;
        if ($maps !== 'custom') {
            $dup = $conn->prepare('SELECT id FROM registration_form_fields WHERE sub_category_name = ? AND maps_to = ? LIMIT 1');
            if ($dup) {
                $dup->bind_param('ss', $selected, $maps);
                $dup->execute();
                $exists = $dup->get_result()->fetch_assoc();
                $dup->close();
                if ($exists) {
                    registrationFormRedirect($selected, 'That answer is already on the form. Edit the existing field, or add an extra question.', false);
                }
            }
        } else {
            $base = $fieldKey;
            $n = 2;
            while (true) {
                $dup = $conn->prepare('SELECT id FROM registration_form_fields WHERE sub_category_name = ? AND field_key = ? LIMIT 1');
                if (!$dup) {
                    break;
                }
                $dup->bind_param('ss', $selected, $fieldKey);
                $dup->execute();
                $exists = $dup->get_result()->fetch_assoc();
                $dup->close();
                if (!$exists) {
                    break;
                }
                $fieldKey = substr($base, 0, 20) . '_' . $n;
                $n++;
            }
        }
        $sort = 200;
        $max = $conn->prepare('SELECT COALESCE(MAX(sort_order), 0) AS m FROM registration_form_fields WHERE sub_category_name = ?');
        if ($max) {
            $max->bind_param('s', $selected);
            $max->execute();
            $sort = ((int) ($max->get_result()->fetch_assoc()['m'] ?? 0)) + 10;
            $max->close();
        }
        $ins = $conn->prepare(
            'INSERT INTO registration_form_fields
                (sub_category_name, field_key, label, field_type, maps_to, options_text, placeholder, help_text, is_required, sort_order, is_active, column_width)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)'
        );
        if ($ins) {
            $ins->bind_param('ssssssssiis', $selected, $fieldKey, $label, $type, $maps, $options, $placeholder, $help, $required, $sort, $width);
            $ins->execute();
            $ins->close();
        }
        registrationFormRedirect($selected, 'Field added. Publish the form to show it to applicants.', true);
    }

    if ($action === 'save_field') {
        $id = (int) ($_POST['field_id'] ?? 0);
        $label = substr(trim((string) ($_POST['label'] ?? '')), 0, 120);
        $type = (string) ($_POST['field_type'] ?? 'text');
        $options = substr(trim((string) ($_POST['options_text'] ?? '')), 0, 2000);
        $placeholder = substr(trim((string) ($_POST['placeholder'] ?? '')), 0, 160);
        $help = substr(trim((string) ($_POST['help_text'] ?? '')), 0, 240);
        $required = !empty($_POST['is_required']) ? 1 : 0;
        $active = !empty($_POST['is_active']) ? 1 : 0;
        $width = (($_POST['column_width'] ?? '') === 'full') ? 'full' : 'half';
        if ($label === '' || !isset(registrationFormTypeChoices()[$type])) {
            registrationFormRedirect($selected, 'Enter a label and choose a field type.', false);
        }
        $current = $conn->prepare('SELECT field_key, maps_to FROM registration_form_fields WHERE id = ? AND sub_category_name = ? LIMIT 1');
        $fieldKey = '';
        $maps = '';
        if ($current) {
            $current->bind_param('is', $id, $selected);
            $current->execute();
            $found = $current->get_result()->fetch_assoc();
            $current->close();
            $fieldKey = (string) ($found['field_key'] ?? '');
            $maps = (string) ($found['maps_to'] ?? '');
        }
        if ($fieldKey === '') {
            registrationFormRedirect($selected, 'That field was not found.', false);
        }
        if (in_array($fieldKey, registrationFormLockedKeys(), true)) {
            $required = 1;
            $active = 1;
        }
        if ($maps === 'location') {
            $type = 'location';
        }
        $stmt = $conn->prepare(
            'UPDATE registration_form_fields
             SET label = ?, field_type = ?, options_text = ?, placeholder = ?, help_text = ?, is_required = ?, is_active = ?, column_width = ?
             WHERE id = ? AND sub_category_name = ?'
        );
        if ($stmt) {
            $stmt->bind_param('sssssiisis', $label, $type, $options, $placeholder, $help, $required, $active, $width, $id, $selected);
            $stmt->execute();
            $stmt->close();
        }
        registrationFormRedirect($selected, 'Field updated.', true);
    }

    if ($action === 'delete_field') {
        $id = (int) ($_POST['field_id'] ?? 0);
        $current = $conn->prepare('SELECT field_key FROM registration_form_fields WHERE id = ? AND sub_category_name = ? LIMIT 1');
        $fieldKey = '';
        if ($current) {
            $current->bind_param('is', $id, $selected);
            $current->execute();
            $fieldKey = (string) ($current->get_result()->fetch_assoc()['field_key'] ?? '');
            $current->close();
        }
        if (in_array($fieldKey, registrationFormLockedKeys(), true)) {
            registrationFormRedirect($selected, 'Name, mobile, and email stay on every form. You can change their labels.', false);
        }
        $del = $conn->prepare('DELETE FROM registration_form_fields WHERE id = ? AND sub_category_name = ?');
        if ($del) {
            $del->bind_param('is', $id, $selected);
            $del->execute();
            $del->close();
        }
        registrationFormRedirect($selected, 'Field removed.', true);
    }

    if ($action === 'move') {
        $id = (int) ($_POST['field_id'] ?? 0);
        $dir = (($_POST['direction'] ?? '') === 'up') ? -1 : 1;
        $fields = registrationFormFields($conn, $selected, false);
        $index = null;
        foreach ($fields as $i => $field) {
            if ((int) $field['id'] === $id) {
                $index = $i;
                break;
            }
        }
        if ($index !== null && isset($fields[$index + $dir])) {
            $a = $fields[$index];
            $b = $fields[$index + $dir];
            $swap = $conn->prepare('UPDATE registration_form_fields SET sort_order = ? WHERE id = ? AND sub_category_name = ?');
            if ($swap) {
                $orderA = (int) $b['sort_order'];
                $orderB = (int) $a['sort_order'];
                if ($orderA === $orderB) {
                    $orderA = $dir < 0 ? $orderB - 1 : $orderB + 1;
                }
                $idA = (int) $a['id'];
                $idB = (int) $b['id'];
                $swap->bind_param('iis', $orderA, $idA, $selected);
                $swap->execute();
                $swap->bind_param('iis', $orderB, $idB, $selected);
                $swap->execute();
                $swap->close();
            }
        }
        registrationFormRedirect($selected, 'Order updated.', true);
    }
}

$formProfile = (($known[$selected]['registration_form'] ?? 'full') === 'workshop') ? 'short' : 'long';
if ($selected !== '') {
    registrationFormSeedDefaults($conn, $selected, $formProfile);
}

if (isset($_GET['ok'])) {
    $success = (string) $_GET['ok'];
}
if (isset($_GET['err'])) {
    $error = (string) $_GET['err'];
}

$layout = $selected !== '' ? registrationFormLayout($conn, $selected) : null;
$fields = $selected !== '' ? registrationFormFields($conn, $selected, false) : [];
$published = $layout && (int) ($layout['is_published'] ?? 0) === 1;
$typeChoices = registrationFormTypeChoices();
$mapChoices = registrationFormMapChoices();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Registration forms - NIELIT Admin</title>
    <?php adminEmitHeadAssets($active_theme); ?>
</head>
<body class="admin-body <?php echo htmlspecialchars(adminBodySidebarClass($conn)); ?>">
<div class="admin-wrapper">
    <?php include 'includes/sidebar.php'; ?>
    <main class="admin-content">
        <div class="container-fluid">
            <div class="pt-3 pb-2 mb-3 border-bottom d-flex flex-wrap justify-content-between gap-2">
                <div>
                    <h1 class="h2"><i class="fas fa-wpforms"></i> Registration forms</h1>
                    <p class="text-muted mb-0">Change the questions applicants see for each sub-category. Nothing goes live until you publish.</p>
                </div>
                <a class="btn btn-outline-secondary align-self-start" href="<?php echo app_url('admin/manage_sub_categories'); ?>">Sub-categories</a>
            </div>

            <div class="alert alert-info">
                A <strong>long form</strong> sub-category changes the 3-step application (personal details, contact, academic table). A <strong>short form</strong> sub-category changes the one-page form. Name, mobile, and email stay on every form. Nothing changes for applicants until you publish.
            </div>

            <?php if ($success !== ''): ?>
                <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
            <?php endif; ?>

            <form method="get" class="card mb-4">
                <div class="card-body row g-3 align-items-end">
                    <div class="col-md-6">
                        <label class="form-label">Sub-category</label>
                        <select name="sub" class="form-select" onchange="this.form.submit()">
                            <?php foreach ($catalog as $row): ?>
                                <option value="<?php echo htmlspecialchars($row['name']); ?>" <?php echo $row['name'] === $selected ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($row['name']); ?>
                                    — <?php echo $row['registration_form'] === 'workshop' ? 'short form' : 'long form'; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <?php if ($published): ?>
                            <span class="badge bg-success">Published — applicants see this form</span>
                        <?php else: ?>
                            <span class="badge bg-secondary">Draft — applicants still see the fixed form</span>
                        <?php endif; ?>
                    </div>
                </div>
            </form>

            <?php if ($selected !== ''): ?>
            <div class="card mb-4">
                <div class="card-header"><strong>Heading shown to applicants</strong></div>
                <div class="card-body">
                    <form method="post" class="row g-3">
                        <input type="hidden" name="sub_category" value="<?php echo htmlspecialchars($selected); ?>">
                        <input type="hidden" name="action" value="save_intro">
                        <div class="col-md-4">
                            <label class="form-label">Form title</label>
                            <input type="text" name="form_title" class="form-control" maxlength="120" value="<?php echo htmlspecialchars((string) ($layout['form_title'] ?? 'Registration')); ?>">
                        </div>
                        <div class="col-md-8">
                            <label class="form-label">Short introduction</label>
                            <input type="text" name="intro_text" class="form-control" maxlength="500" value="<?php echo htmlspecialchars((string) ($layout['intro_text'] ?? '')); ?>">
                        </div>
                        <div class="col-12 d-flex flex-wrap gap-2">
                            <button class="btn btn-primary" type="submit">Save heading</button>
                        </div>
                    </form>
                    <div class="d-flex flex-wrap gap-2 mt-3">
                        <form method="post">
                            <input type="hidden" name="sub_category" value="<?php echo htmlspecialchars($selected); ?>">
                            <input type="hidden" name="action" value="<?php echo $published ? 'unpublish' : 'publish'; ?>">
                            <button class="btn <?php echo $published ? 'btn-outline-warning' : 'btn-success'; ?>" type="submit">
                                <?php echo $published ? 'Unpublish' : 'Publish this form'; ?>
                            </button>
                        </form>
                        <form method="post" onsubmit="return confirm('Replace this form with the standard awareness fields? It will be unpublished.');">
                            <input type="hidden" name="sub_category" value="<?php echo htmlspecialchars($selected); ?>">
                            <input type="hidden" name="action" value="reset">
                            <button class="btn btn-outline-secondary" type="submit">Reset to standard fields</button>
                        </form>
                    </div>
                </div>
            </div>

            <?php foreach ($fields as $field):
                $locked = in_array($field['field_key'], registrationFormLockedKeys(), true);
            ?>
            <div class="card mb-3" style="<?php echo empty($field['is_active']) ? 'opacity:.6;' : ''; ?>">
                <div class="card-body">
                    <form method="post" class="row g-2 align-items-end">
                        <input type="hidden" name="sub_category" value="<?php echo htmlspecialchars($selected); ?>">
                        <input type="hidden" name="action" value="save_field">
                        <input type="hidden" name="field_id" value="<?php echo (int) $field['id']; ?>">
                        <div class="col-md-3">
                            <label class="form-label">Label</label>
                            <input type="text" name="label" class="form-control" required maxlength="120" value="<?php echo htmlspecialchars($field['label']); ?>">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Type</label>
                            <select name="field_type" class="form-select">
                                <?php foreach ($typeChoices as $value => $text): ?>
                                    <option value="<?php echo htmlspecialchars($value); ?>" <?php echo $field['field_type'] === $value ? 'selected' : ''; ?>><?php echo htmlspecialchars($text); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Saved as</label>
                            <input type="text" class="form-control" readonly value="<?php echo htmlspecialchars($mapChoices[$field['maps_to']] ?? $field['maps_to']); ?>">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Width</label>
                            <select name="column_width" class="form-select">
                                <option value="half" <?php echo $field['column_width'] !== 'full' ? 'selected' : ''; ?>>Half row</option>
                                <option value="full" <?php echo $field['column_width'] === 'full' ? 'selected' : ''; ?>>Full row</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="me-3">
                                <input type="checkbox" name="is_required" value="1" <?php echo !empty($field['is_required']) || $locked ? 'checked' : ''; ?> <?php echo $locked ? 'disabled' : ''; ?>>
                                Required
                            </label>
                            <?php if ($locked): ?>
                                <input type="hidden" name="is_required" value="1">
                                <input type="hidden" name="is_active" value="1">
                            <?php else: ?>
                            <label>
                                <input type="checkbox" name="is_active" value="1" <?php echo !empty($field['is_active']) ? 'checked' : ''; ?>>
                                Show
                            </label>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Placeholder</label>
                            <input type="text" name="placeholder" class="form-control" maxlength="160" value="<?php echo htmlspecialchars($field['placeholder']); ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Help text</label>
                            <input type="text" name="help_text" class="form-control" maxlength="240" value="<?php echo htmlspecialchars($field['help_text']); ?>">
                        </div>
                        <?php if ($field['field_type'] === 'select' || $field['maps_to'] === 'class_standard' || $field['maps_to'] === 'gender' || $field['maps_to'] === 'category'): ?>
                        <div class="col-12">
                            <label class="form-label">Dropdown choices (one per line). Include Other on designation if they should type their own.</label>
                            <textarea name="options_text" class="form-control" rows="4"><?php echo htmlspecialchars((string) $field['options_text']); ?></textarea>
                        </div>
                        <?php else: ?>
                            <input type="hidden" name="options_text" value="<?php echo htmlspecialchars((string) $field['options_text']); ?>">
                        <?php endif; ?>
                        <div class="col-12">
                            <button class="btn btn-primary btn-sm" type="submit">Save field</button>
                        </div>
                    </form>
                    <div class="d-flex gap-2 mt-2">
                        <form method="post">
                            <input type="hidden" name="sub_category" value="<?php echo htmlspecialchars($selected); ?>">
                            <input type="hidden" name="action" value="move">
                            <input type="hidden" name="field_id" value="<?php echo (int) $field['id']; ?>">
                            <input type="hidden" name="direction" value="up">
                            <button class="btn btn-sm btn-outline-secondary" type="submit">Move up</button>
                        </form>
                        <form method="post">
                            <input type="hidden" name="sub_category" value="<?php echo htmlspecialchars($selected); ?>">
                            <input type="hidden" name="action" value="move">
                            <input type="hidden" name="field_id" value="<?php echo (int) $field['id']; ?>">
                            <input type="hidden" name="direction" value="down">
                            <button class="btn btn-sm btn-outline-secondary" type="submit">Move down</button>
                        </form>
                        <?php if (!$locked): ?>
                        <form method="post" onsubmit="return confirm('Remove this field?');">
                            <input type="hidden" name="sub_category" value="<?php echo htmlspecialchars($selected); ?>">
                            <input type="hidden" name="action" value="delete_field">
                            <input type="hidden" name="field_id" value="<?php echo (int) $field['id']; ?>">
                            <button class="btn btn-sm btn-outline-danger" type="submit">Remove</button>
                        </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>

            <div class="card mb-5">
                <div class="card-header"><strong>Add a question</strong></div>
                <div class="card-body">
                    <form method="post" class="row g-3">
                        <input type="hidden" name="sub_category" value="<?php echo htmlspecialchars($selected); ?>">
                        <input type="hidden" name="action" value="add_field">
                        <div class="col-md-4">
                            <label class="form-label">Label</label>
                            <input type="text" name="label" class="form-control" required maxlength="120" placeholder="e.g. Department">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Saved as</label>
                            <select name="maps_to" class="form-select">
                                <?php foreach ($mapChoices as $value => $text): ?>
                                    <option value="<?php echo htmlspecialchars($value); ?>" <?php echo $value === 'custom' ? 'selected' : ''; ?>><?php echo htmlspecialchars($text); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Type</label>
                            <select name="field_type" class="form-select">
                                <?php foreach ($typeChoices as $value => $text): ?>
                                    <option value="<?php echo htmlspecialchars($value); ?>"><?php echo htmlspecialchars($text); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Placeholder</label>
                            <input type="text" name="placeholder" class="form-control" maxlength="160">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Help text</label>
                            <input type="text" name="help_text" class="form-control" maxlength="240">
                        </div>
                        <div class="col-12">
                            <label class="form-label">Dropdown choices, one per line (only for a dropdown)</label>
                            <textarea name="options_text" class="form-control" rows="3" placeholder="Faculty&#10;Industry professional&#10;Other"></textarea>
                        </div>
                        <div class="col-12">
                            <label class="me-3"><input type="checkbox" name="is_required" value="1"> Required</label>
                            <label><input type="checkbox" name="column_width" value="full"> Full width</label>
                        </div>
                        <div class="col-12">
                            <button class="btn btn-primary" type="submit"><i class="fas fa-plus"></i> Add question</button>
                        </div>
                    </form>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </main>
</div>
</body>
</html>
