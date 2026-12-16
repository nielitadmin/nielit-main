<?php
/**
 * Per sub-category registration forms edited by the NSQF course coordinator.
 * A form is used on the public apply page only after it is published.
 */

if (!function_exists('registrationFormEnsureSchema')) {
    function registrationFormEnsureSchema(mysqli $conn): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        $conn->query(
            "CREATE TABLE IF NOT EXISTS registration_form_layouts (
                sub_category_name VARCHAR(80) NOT NULL PRIMARY KEY,
                form_title VARCHAR(120) NOT NULL DEFAULT '',
                intro_text VARCHAR(500) NOT NULL DEFAULT '',
                is_published TINYINT(1) NOT NULL DEFAULT 0,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        $conn->query(
            "CREATE TABLE IF NOT EXISTS registration_form_fields (
                id INT AUTO_INCREMENT PRIMARY KEY,
                sub_category_name VARCHAR(80) NOT NULL,
                field_key VARCHAR(40) NOT NULL,
                label VARCHAR(120) NOT NULL,
                field_type VARCHAR(20) NOT NULL DEFAULT 'text',
                maps_to VARCHAR(40) NOT NULL DEFAULT 'custom',
                options_text TEXT NULL,
                placeholder VARCHAR(160) NOT NULL DEFAULT '',
                help_text VARCHAR(240) NOT NULL DEFAULT '',
                is_required TINYINT(1) NOT NULL DEFAULT 0,
                sort_order INT NOT NULL DEFAULT 100,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                column_width VARCHAR(10) NOT NULL DEFAULT 'half',
                UNIQUE KEY uniq_reg_form_field (sub_category_name, field_key),
                KEY idx_reg_form_sort (sub_category_name, sort_order)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }
}

if (!function_exists('registrationFormLockedKeys')) {
    function registrationFormLockedKeys(): array
    {
        return ['name', 'mobile', 'email'];
    }
}

if (!function_exists('registrationFormMapChoices')) {
    /** @return array<string,string> */
    function registrationFormMapChoices(): array
    {
        return [
            'name' => 'Candidate / student name',
            'class_standard' => 'Designation or class',
            'dob' => 'Date of birth',
            'gender' => 'Gender',
            'category' => 'Category',
            'mobile' => 'Mobile number',
            'email' => 'Email',
            'aadhar' => 'Aadhaar number',
            'school_name' => 'Organisation or school',
            'address' => 'Address',
            'location' => 'State, city, and pincode',
            'father_name' => 'Father name',
            'mother_name' => 'Mother name',
            'marital_status' => 'Marital status',
            'nationality' => 'Nationality',
            'religion' => 'Religion',
            'pwd_status' => 'Persons with disabilities',
            'distinguishing_marks' => 'Distinguishing marks',
            'apaar_id' => 'APAAR ID',
            'position' => 'Position / occupation',
            'state' => 'State',
            'city' => 'City / district',
            'pincode' => 'Pincode',
            'college_name' => 'College / institution',
            'education' => 'Academic qualifications table',
            'custom' => 'Extra question (saved with the application)',
        ];
    }
}

if (!function_exists('registrationFormTypeChoices')) {
    function registrationFormTypeChoices(): array
    {
        return [
            'text' => 'Short text',
            'textarea' => 'Long text',
            'email' => 'Email',
            'tel' => 'Mobile number',
            'date' => 'Date',
            'number' => 'Number',
            'select' => 'Dropdown',
            'location' => 'State, city, and pincode',
        ];
    }
}

if (!function_exists('registrationFormDefaultFieldRows')) {
    function registrationFormDefaultFieldRows(): array
    {
        $designations = "Faculty\nIndustry professional\nGovernment official\nResearcher\nTrainer\nOther";
        return [
            ['name', 'Candidate full name', 'text', 'name', '', 'Enter candidate full name', '', 1, 10, 'half'],
            ['class_standard', 'Designation', 'select', 'class_standard', $designations, '', 'Choose Other to type a designation that is not in the list', 1, 20, 'half'],
            ['dob', 'Date of birth', 'date', 'dob', '', '', '', 1, 30, 'half'],
            ['gender', 'Gender', 'select', 'gender', "Male\nFemale\nOther", '', '', 1, 40, 'half'],
            ['category', 'Category', 'select', 'category', "General\nOBC\nSC\nST\nEWS", '', '', 0, 50, 'half'],
            ['mobile', 'Candidate mobile', 'tel', 'mobile', '', '10-digit mobile', '', 1, 60, 'half'],
            ['email', 'Email', 'email', 'email', '', 'name@example.com', 'Confirmation is sent here', 1, 70, 'half'],
            ['aadhar', 'Candidate Aadhaar number', 'text', 'aadhar', '', '12-digit Aadhaar number', 'Use the candidate’s own Aadhaar', 1, 80, 'half'],
            ['school_name', 'Organisation / institute / company', 'text', 'school_name', '', 'Department, college, company, or industry name', '', 1, 90, 'full'],
            ['address', 'Address', 'textarea', 'address', '', 'House no., street, locality', '', 1, 100, 'full'],
            ['location', 'State, city, and pincode', 'location', 'location', '', '', '', 1, 110, 'full'],
        ];
    }
}

if (!function_exists('registrationFormLongFieldRows')) {
    function registrationFormLongFieldRows(): array
    {
        return [
            ['name', 'Full name', 'text', 'name', '', 'Enter your full name', '', 1, 10, 'full'],
            ['father_name', "Father's name", 'text', 'father_name', '', "Enter father's name", '', 1, 20, 'half'],
            ['mother_name', "Mother's name", 'text', 'mother_name', '', "Enter mother's name", '', 1, 30, 'half'],
            ['dob', 'Date of birth', 'date', 'dob', '', '', '', 1, 40, 'half'],
            ['gender', 'Gender', 'select', 'gender', "Male\nFemale\nOther", '', '', 1, 50, 'half'],
            ['marital_status', 'Marital status', 'select', 'marital_status', "Single\nMarried", '', '', 1, 60, 'half'],
            ['mobile', 'Mobile number', 'tel', 'mobile', '', '10-digit mobile number', '', 1, 70, 'half'],
            ['email', 'Email address', 'email', 'email', '', 'your.email@example.com', '', 1, 80, 'half'],
            ['aadhar', 'Aadhaar number', 'text', 'aadhar', '', '12-digit Aadhaar number', '', 1, 90, 'half'],
            ['nationality', 'Nationality', 'select', 'nationality', "Indian\nForeign", '', '', 1, 100, 'half'],
            ['religion', 'Religion', 'select', 'religion', "Hindu\nMuslim\nChristian\nSikh\nOther", '', '', 1, 110, 'half'],
            ['category', 'Category', 'select', 'category', "General\nOBC\nSC\nST\nEWS", '', '', 1, 120, 'half'],
            ['pwd_status', 'Persons with disabilities', 'select', 'pwd_status', "No\nYes", '', 'Optional disclosure', 0, 130, 'half'],
            ['distinguishing_marks', 'Distinguishing marks', 'text', 'distinguishing_marks', '', 'e.g. Birthmark on left arm', 'Optional', 0, 140, 'half'],
            ['apaar_id', 'APAAR ID', 'text', 'apaar_id', '', 'Enter APAAR ID (optional)', '', 0, 150, 'half'],
            ['position', 'Position / occupation', 'select', 'position', "Student\nResearcher\nFaculty\nIndustrial\nServices Holder", '', '', 1, 160, 'half'],
            ['address', 'Address', 'textarea', 'address', '', 'Enter your complete address', '', 1, 170, 'full'],
            ['state', 'State', 'select', 'state', '', '', '', 1, 180, 'half'],
            ['city', 'City / district', 'select', 'city', '', '', '', 1, 190, 'half'],
            ['pincode', 'Pincode', 'text', 'pincode', '', '6-digit pincode', '', 1, 200, 'half'],
            ['college_name', 'College / institution name', 'text', 'college_name', '', 'Enter your college/institution name', '', 0, 210, 'full'],
            ['education', 'Academic qualifications', 'text', 'education', '', '', 'The exam, year, and marks table on step 3', 1, 220, 'full'],
        ];
    }
}

if (!function_exists('registrationFormInsertDefaultRows')) {
    function registrationFormInsertDefaultRows(mysqli $conn, string $subCategory, array $rows, string $title, string $intro): void
    {
        $layout = $conn->prepare(
            'INSERT IGNORE INTO registration_form_layouts (sub_category_name, form_title, intro_text, is_published)
             VALUES (?, ?, ?, 0)'
        );
        if ($layout) {
            $layout->bind_param('sss', $subCategory, $title, $intro);
            $layout->execute();
            $layout->close();
        }
        $ins = $conn->prepare(
            'INSERT INTO registration_form_fields
                (sub_category_name, field_key, label, field_type, maps_to, options_text, placeholder, help_text, is_required, sort_order, is_active, column_width)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)'
        );
        if (!$ins) {
            return;
        }
        foreach ($rows as $row) {
            $ins->bind_param(
                'ssssssssiis',
                $subCategory,
                $row[0],
                $row[1],
                $row[2],
                $row[3],
                $row[4],
                $row[5],
                $row[6],
                $row[7],
                $row[8],
                $row[9]
            );
            $ins->execute();
        }
        $ins->close();
    }
}

if (!function_exists('registrationFormSeedDefaults')) {
    function registrationFormSeedDefaults(mysqli $conn, string $subCategory, string $profile = 'short'): void
    {
        registrationFormEnsureSchema($conn);
        $subCategory = trim($subCategory);
        $profile = $profile === 'long' ? 'long' : 'short';
        if ($subCategory === '') {
            return;
        }
        $check = $conn->prepare('SELECT field_key FROM registration_form_fields WHERE sub_category_name = ?');
        if (!$check) {
            return;
        }
        $check->bind_param('s', $subCategory);
        $check->execute();
        $keys = [];
        $result = $check->get_result();
        while ($result && ($found = $result->fetch_assoc())) {
            $keys[] = (string) $found['field_key'];
        }
        $check->close();
        $layout = registrationFormLayout($conn, $subCategory);
        $published = $layout && (int) ($layout['is_published'] ?? 0) === 1;
        $shortSeedOnLongForm = $profile === 'long'
            && !$published
            && in_array('class_standard', $keys, true)
            && !in_array('father_name', $keys, true);
        if ($keys !== [] && !$shortSeedOnLongForm) {
            return;
        }
        if ($shortSeedOnLongForm) {
            $del = $conn->prepare('DELETE FROM registration_form_fields WHERE sub_category_name = ?');
            if ($del) {
                $del->bind_param('s', $subCategory);
                $del->execute();
                $del->close();
            }
        }
        if ($profile === 'long') {
            registrationFormInsertDefaultRows(
                $conn,
                $subCategory,
                registrationFormLongFieldRows(),
                'Registration',
                'Complete each step. Fields marked with * are required.'
            );
            return;
        }
        registrationFormInsertDefaultRows(
            $conn,
            $subCategory,
            registrationFormDefaultFieldRows(),
            'Registration',
            'Fill in the details for this programme. Fields marked with * are required.'
        );
    }
}

if (!function_exists('registrationFormLayout')) {
    function registrationFormLayout(mysqli $conn, string $subCategory): ?array
    {
        registrationFormEnsureSchema($conn);
        $stmt = $conn->prepare('SELECT * FROM registration_form_layouts WHERE sub_category_name = ? LIMIT 1');
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('s', $subCategory);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        return $row;
    }
}

if (!function_exists('registrationFormFields')) {
    function registrationFormFields(mysqli $conn, string $subCategory, bool $activeOnly): array
    {
        registrationFormEnsureSchema($conn);
        $sql = 'SELECT * FROM registration_form_fields WHERE sub_category_name = ?';
        if ($activeOnly) {
            $sql .= ' AND is_active = 1';
        }
        $sql .= ' ORDER BY sort_order ASC, id ASC';
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('s', $subCategory);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows ?: [];
    }
}

if (!function_exists('registrationFormCourseSubCategory')) {
    function registrationFormCourseSubCategory(array $course): string
    {
        return trim((string) ($course['course_sub_category'] ?? ''));
    }
}

if (!function_exists('registrationFormIsPublishedForCourse')) {
    function registrationFormIsPublishedForCourse(mysqli $conn, array $course): bool
    {
        $sub = registrationFormCourseSubCategory($course);
        if ($sub === '') {
            return false;
        }
        $layout = registrationFormLayout($conn, $sub);
        return $layout && (int) ($layout['is_published'] ?? 0) === 1 && registrationFormFields($conn, $sub, true) !== [];
    }
}

if (!function_exists('registrationFormTargetsShortPage')) {
    function registrationFormTargetsShortPage(mysqli $conn, array $course): bool
    {
        if (!registrationFormIsPublishedForCourse($conn, $course)) {
            return false;
        }
        $sub = registrationFormCourseSubCategory($course);
        if ($sub !== '' && function_exists('registration_form_for_sub_category') && registration_form_for_sub_category($sub) === 'workshop') {
            return true;
        }
        return function_exists('workshopCourseUsesShortForm') && workshopCourseUsesShortForm($course);
    }
}

if (!function_exists('registrationFormLongConfig')) {
    /**
     * Published field list for the 3-step register.php form.
     * Short-form courses keep using the one-page form instead.
     *
     * @return array{fields:array<int,array<string,mixed>>,custom:array<int,array<string,mixed>>}|null
     */
    function registrationFormLongConfig(mysqli $conn, array $course): ?array
    {
        if (!registrationFormIsPublishedForCourse($conn, $course) || registrationFormTargetsShortPage($conn, $course)) {
            return null;
        }
        $sub = registrationFormCourseSubCategory($course);
        $fields = [];
        $custom = [];
        foreach (registrationFormFields($conn, $sub, false) as $field) {
            $payload = [
                'key' => (string) $field['field_key'],
                'label' => (string) $field['label'],
                'type' => (string) $field['field_type'],
                'required' => !empty($field['is_required']),
                'active' => !empty($field['is_active']),
                'placeholder' => (string) ($field['placeholder'] ?? ''),
                'help' => (string) ($field['help_text'] ?? ''),
                'options' => registrationFormOptionLines((string) ($field['options_text'] ?? '')),
            ];
            if (($field['maps_to'] ?? '') === 'custom') {
                if (!empty($field['is_active'])) {
                    $custom[] = $payload;
                }
                continue;
            }
            $fields[] = $payload;
        }
        return ['fields' => $fields, 'custom' => $custom];
    }
}

if (!function_exists('registrationFormLongDefaultsForHidden')) {
    function registrationFormLongDefaultsForHidden(): array
    {
        return [
            'father_name' => '-',
            'mother_name' => '-',
            'dob' => '1900-01-01',
            'gender' => 'Male',
            'marital_status' => 'Single',
            'nationality' => 'Indian',
            'religion' => 'Other',
            'category' => 'General',
            'position' => 'Student',
            'address' => '-',
            'state' => 'Odisha',
            'city' => 'Bhubaneswar',
            'pincode' => '751001',
            'pwd_status' => 'No',
        ];
    }
}

if (!function_exists('registrationFormRenameSubCategory')) {
    function registrationFormRenameSubCategory(mysqli $conn, string $oldName, string $newName): void
    {
        if ($oldName === '' || $oldName === $newName) {
            return;
        }
        registrationFormEnsureSchema($conn);
        $a = $conn->prepare('UPDATE registration_form_layouts SET sub_category_name = ? WHERE sub_category_name = ?');
        if ($a) {
            $a->bind_param('ss', $newName, $oldName);
            $a->execute();
            $a->close();
        }
        $b = $conn->prepare('UPDATE registration_form_fields SET sub_category_name = ? WHERE sub_category_name = ?');
        if ($b) {
            $b->bind_param('ss', $newName, $oldName);
            $b->execute();
            $b->close();
        }
    }
}

if (!function_exists('registrationFormOptionLines')) {
    function registrationFormOptionLines(string $optionsText): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $optionsText) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && !in_array($line, $out, true)) {
                $out[] = $line;
            }
        }
        return $out;
    }
}

if (!function_exists('registrationFormSlug')) {
    function registrationFormSlug(string $label): string
    {
        $slug = strtolower(trim($label));
        $slug = preg_replace('/[^a-z0-9]+/', '_', $slug) ?? '';
        $slug = trim($slug, '_');
        if ($slug === '') {
            $slug = 'question';
        }
        return substr($slug, 0, 24);
    }
}

if (!function_exists('registrationFormRenderFields')) {
    function registrationFormRenderFields(array $fields, array $formData): void
    {
        echo '<section class="form-section"><div class="row g-4">';
        $locationRendered = false;
        foreach ($fields as $field) {
            $key = (string) ($field['field_key'] ?? '');
            $type = (string) ($field['field_type'] ?? 'text');
            $label = (string) ($field['label'] ?? $key);
            $required = !empty($field['is_required']);
            $width = (($field['column_width'] ?? '') === 'full') ? 'col-12' : 'col-md-6';
            $placeholder = (string) ($field['placeholder'] ?? '');
            $help = (string) ($field['help_text'] ?? '');
            $value = (string) ($formData[$key] ?? '');
            if ($type === 'location' || ($field['maps_to'] ?? '') === 'location') {
                if ($locationRendered) {
                    continue;
                }
                $locationRendered = true;
                echo '<div class="col-12">';
                if (function_exists('renderStateCityPincodeFields')) {
                    renderStateCityPincodeFields($formData);
                }
                echo '</div>';
                continue;
            }
            echo '<div class="' . $width . '">';
            echo '<label class="form-label">' . htmlspecialchars($label);
            if ($required) {
                echo ' <span class="required-mark">*</span>';
            }
            echo '</label>';
            $reqAttr = $required ? ' required' : '';
            $nameAttr = htmlspecialchars($key, ENT_QUOTES, 'UTF-8');
            $ph = htmlspecialchars($placeholder, ENT_QUOTES, 'UTF-8');
            if ($type === 'textarea') {
                echo '<textarea name="' . $nameAttr . '" class="form-control" rows="2" placeholder="' . $ph . '"' . $reqAttr . '>'
                    . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '</textarea>';
            } elseif ($type === 'select') {
                $selectId = $key === 'class_standard' ? ' id="awareness_designation" onchange="toggleOtherDesignation()"' : '';
                echo '<select name="' . $nameAttr . '" class="form-select"' . $selectId . $reqAttr . '>';
                echo '<option value="">Select</option>';
                foreach (registrationFormOptionLines((string) ($field['options_text'] ?? '')) as $opt) {
                    $sel = $value === $opt ? ' selected' : '';
                    echo '<option value="' . htmlspecialchars($opt, ENT_QUOTES, 'UTF-8') . '"' . $sel . '>'
                        . htmlspecialchars($opt) . '</option>';
                }
                echo '</select>';
                if ($key === 'class_standard') {
                    $other = trim((string) ($formData['designation_other'] ?? ''));
                    $show = $value === 'Other' || $other !== '';
                    echo '</div><div class="col-12" id="other_designation_wrap" style="' . ($show ? '' : 'display:none;') . '">';
                    echo '<label class="form-label" for="designation_other">Your designation <span class="required-mark">*</span></label>';
                    echo '<input type="text" name="designation_other" id="designation_other" class="form-control" maxlength="120" placeholder="Type your designation" value="'
                        . htmlspecialchars($other, ENT_QUOTES, 'UTF-8') . '">';
                }
            } else {
                $inputType = in_array($type, ['email', 'tel', 'date', 'number'], true) ? $type : 'text';
                $extra = '';
                if ($key === 'mobile' || $type === 'tel') {
                    $extra = ' pattern="[0-9]{10}" maxlength="10" inputmode="numeric"';
                } elseif ($key === 'aadhar') {
                    $extra = ' maxlength="12" pattern="[0-9]{12}" inputmode="numeric"';
                } elseif ($key === 'dob' || $type === 'date') {
                    $extra = ' id="workshop_dob" max="' . htmlspecialchars(date('Y-m-d'), ENT_QUOTES, 'UTF-8') . '" onchange="calculateWorkshopAge()"';
                }
                echo '<input type="' . $inputType . '" name="' . $nameAttr . '" class="form-control" placeholder="' . $ph . '" value="'
                    . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '"' . $extra . $reqAttr . '>';
                if ($key === 'dob') {
                    echo '</div><div class="col-md-3"><label class="form-label">Age</label>';
                    echo '<input type="number" name="age" id="workshop_age" class="form-control" readonly placeholder="Auto" value="'
                        . htmlspecialchars((string) ($formData['age'] ?? ''), ENT_QUOTES, 'UTF-8') . '">';
                }
            }
            if ($help !== '') {
                echo '<span class="field-hint">' . htmlspecialchars($help) . '</span>';
            }
            echo '</div>';
        }
        echo '</div></section>';
    }
}

if (!function_exists('registrationFormCollectPost')) {
    /**
     * @param array<int,array<string,mixed>> $fields
     * @return array{values:array<string,string>,custom:array<string,string>,errors:array<int,string>,missing:array<int,string>}
     */
    function registrationFormCollectPost(array $fields): array
    {
        $values = [
            'name' => '',
            'class_standard' => '',
            'father_name' => '-',
            'mother_name' => '-',
            'dob' => '1900-01-01',
            'gender' => 'Male',
            'category' => 'General',
            'mobile' => '',
            'email' => '',
            'aadhar' => '',
            'school_name' => '',
            'address' => '-',
            'state' => 'Odisha',
            'city' => 'Bhubaneswar',
            'pincode' => '751001',
        ];
        $custom = [];
        $errors = [];
        $missing = [];
        $asked = [];

        foreach ($fields as $field) {
            $key = (string) ($field['field_key'] ?? '');
            $maps = (string) ($field['maps_to'] ?? 'custom');
            $label = (string) ($field['label'] ?? $key);
            $type = (string) ($field['field_type'] ?? 'text');
            $required = !empty($field['is_required']);
            if ($key === '' || $type === 'location' || $maps === 'location') {
                if ($type === 'location' || $maps === 'location') {
                    $asked['state'] = true;
                    $asked['city'] = true;
                    $asked['pincode'] = true;
                    $state = function_exists('normalizeStateName') ? normalizeStateName(trim((string) ($_POST['state'] ?? ''))) : trim((string) ($_POST['state'] ?? ''));
                    $city = trim((string) ($_POST['city'] ?? ''));
                    $pin = trim((string) ($_POST['pincode'] ?? ''));
                    if ($required && $state === '') {
                        $errors[] = 'State is required.';
                        $missing[] = 'state';
                    }
                    if ($required && ($city === '' || $city === 'manual_input')) {
                        $errors[] = 'City / District is required.';
                        $missing[] = 'city';
                    }
                    if ($required && !preg_match('/^\d{6}$/', $pin)) {
                        $errors[] = 'Valid 6-digit pincode is required.';
                        $missing[] = 'pincode';
                    }
                    if ($state !== '') {
                        $values['state'] = $state;
                    }
                    if ($city !== '' && $city !== 'manual_input') {
                        $values['city'] = $city;
                    }
                    if ($pin !== '') {
                        $values['pincode'] = $pin;
                    }
                }
                continue;
            }

            $raw = trim((string) ($_POST[$key] ?? ''));
            $asked[$maps === 'custom' ? $key : $maps] = true;
            if ($type === 'select' && $raw !== '') {
                $options = registrationFormOptionLines((string) ($field['options_text'] ?? ''));
                if ($options !== [] && !in_array($raw, $options, true)) {
                    $errors[] = 'Select a valid ' . $label . '.';
                    $missing[] = $key;
                    continue;
                }
            }
            if ($maps === 'class_standard' && $raw === 'Other') {
                $other = trim((string) ($_POST['designation_other'] ?? ''));
                if ($other === '') {
                    $errors[] = 'Please type your designation.';
                    $missing[] = 'designation_other';
                } elseif (strlen($other) > 120) {
                    $errors[] = 'Designation must be 120 characters or fewer.';
                    $missing[] = 'designation_other';
                } else {
                    $raw = $other;
                }
            }
            if ($required && $raw === '') {
                $errors[] = $label . ' is required.';
                $missing[] = $key;
                continue;
            }
            if ($raw === '') {
                continue;
            }
            if ($maps === 'email' || $type === 'email') {
                if (!filter_var($raw, FILTER_VALIDATE_EMAIL)) {
                    $errors[] = 'Enter a valid email address.';
                    $missing[] = $key;
                    continue;
                }
            }
            if ($maps === 'mobile' || $type === 'tel') {
                $raw = function_exists('workshopNormalizeMobile') ? workshopNormalizeMobile($raw) : preg_replace('/\D+/', '', $raw);
                if (strlen((string) $raw) !== 10) {
                    $errors[] = 'Enter a valid 10-digit mobile number.';
                    $missing[] = $key;
                    continue;
                }
            }
            if ($maps === 'aadhar') {
                $raw = function_exists('normalizeAadhar') ? normalizeAadhar($raw) : preg_replace('/\D+/', '', $raw);
                if (strlen((string) $raw) !== 12) {
                    $errors[] = 'Aadhaar number must be exactly 12 digits.';
                    $missing[] = $key;
                    continue;
                }
            }
            if ($maps === 'dob' || $type === 'date') {
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) || $raw > date('Y-m-d')) {
                    $errors[] = 'Enter a valid date that is not in the future.';
                    $missing[] = $key;
                    continue;
                }
            }
            if ($maps === 'gender' && !in_array($raw, ['Male', 'Female', 'Other'], true)) {
                $errors[] = 'Select a gender.';
                $missing[] = $key;
                continue;
            }
            if ($maps === 'category' && !in_array($raw, ['General', 'OBC', 'SC', 'ST', 'EWS'], true)) {
                $raw = 'General';
            }
            if (strlen($raw) > 500) {
                $raw = substr($raw, 0, 500);
            }
            if ($maps === 'custom') {
                $custom[$key] = $raw;
            } else {
                $values[$maps] = $raw;
            }
        }

        foreach (registrationFormLockedKeys() as $locked) {
            if (trim((string) ($values[$locked] ?? '')) === '') {
                $errors[] = ucfirst($locked) . ' is required.';
                $missing[] = $locked;
            }
        }

        return ['values' => $values, 'custom' => $custom, 'errors' => $errors, 'missing' => $missing, 'dob_collected' => !empty($asked['dob']) && ($values['dob'] ?? '') !== '1900-01-01'];
    }
}
