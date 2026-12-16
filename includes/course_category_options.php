<?php
/**
 * Shared course category and sub-category definitions.
 * Single source of truth for dashboard, manage_courses, edit_course, and NSQF templates.
 */

if (!function_exists('get_course_main_categories')) {

    function get_default_non_nsqf_sub_category() {
        return 'Non-NSQF Course';
    }

    function get_govt_corporate_training_label() {
        return 'Govt/Corporate Training';
    }

    /** Maps legacy stored values to current canonical labels */
    function get_legacy_sub_category_map() {
        return [
            'NON-NSQF Course' => 'Non-NSQF Course',
            'NON-NSQF' => 'Non-NSQF',
            'GOVT/CORPORATE Training' => 'Govt/Corporate Training',
            'Bootcamp' => 'Boot Camps',
            'Boot Camp' => 'Boot Camps',
            'Bootcamp Program' => 'Boot Camps',
        ];
    }

    function normalize_course_sub_category($value) {
        if ($value === null || $value === '') {
            return $value;
        }
        $trimmed = trim((string) $value);
        $map = get_legacy_sub_category_map();
        return $map[$trimmed] ?? $trimmed;
    }

    function is_nsqf_course_sub_category($value) {
        $normalized = normalize_course_sub_category($value);
        if ($normalized === 'NSQF Course') {
            return true;
        }
        foreach (course_sub_category_rows() as $row) {
            if (sub_category_matches($row['name'], $normalized) && !empty($row['is_nsqf'])) {
                return true;
            }
        }
        return false;
    }

    function sub_category_matches($value, $canonical) {
        return normalize_course_sub_category($value) === normalize_course_sub_category($canonical);
    }

    function is_special_subcategory($value) {
        $normalized = normalize_course_sub_category($value);
        return in_array($normalized, get_special_subcategories(), true);
    }

    /** Values that match a filter for a canonical sub-category (includes legacy DB rows) */
    function get_sub_category_filter_values($canonical) {
        $canonical = normalize_course_sub_category($canonical);
        $values = [$canonical];
        foreach (get_legacy_sub_category_map() as $legacy => $normalized) {
            if ($normalized === $canonical) {
                $values[] = $legacy;
            }
        }
        return array_values(array_unique($values));
    }

    function sub_category_option_selected($selected, $value) {
        return sub_category_matches($selected, $value) ? ' selected' : '';
    }

    function get_course_main_categories() {
        return [
            'Degree / Diploma / PG' => 'Degree / Diploma Courses / PG',
            'Skill Based (Long Term) >500 hrs' => 'Skill Based (Long Term) Courses > 500 hrs',
            'Skill Based (Short Term) 90-500 hrs' => 'Skill Based (Short Term) Courses >90 hrs to <=500 hrs',
            'Short Term / Digital Competency <=90 hrs' => 'Short Term Courses / Digital Competency Courses <= 90 hours',
            'NIELIT HQ Digital Literacy (CCC/ECC/BCC/ACC)' => "NIELIT HQ's Digital Literacy Courses (CCC / ECC / CCCP / BCC / ACC)",
        ];
    }

    function builtin_course_sub_category_seed(): array {
        return [
            ['name' => 'NSQF Course', 'registration_form' => 'full', 'is_nsqf' => 1, 'is_special' => 0, 'use_on_templates' => 1, 'sort_order' => 10, 'coordinator_note' => 'Students use the long registration form. Course name is picked from NSQF templates.'],
            ['name' => 'Non-NSQF Course', 'registration_form' => 'full', 'is_nsqf' => 0, 'is_special' => 0, 'use_on_templates' => 1, 'sort_order' => 20, 'coordinator_note' => 'Standard course. Students use the long registration form.'],
            ['name' => 'Internship Program', 'registration_form' => 'full', 'is_nsqf' => 0, 'is_special' => 1, 'use_on_templates' => 0, 'sort_order' => 30, 'coordinator_note' => 'Internship. Students use the long registration form.'],
            ['name' => 'Boot Camps', 'registration_form' => 'full', 'is_nsqf' => 0, 'is_special' => 1, 'use_on_templates' => 0, 'sort_order' => 40, 'coordinator_note' => 'Boot camp. Students use the long registration form.'],
            ['name' => 'Awareness Program', 'registration_form' => 'workshop', 'is_nsqf' => 0, 'is_special' => 1, 'use_on_templates' => 0, 'sort_order' => 50, 'coordinator_note' => 'Soft (short) form for faculty, industry, and similar programmes. Asks for candidate name, designation, and organisation — not a school class.'],
            ['name' => 'FDP Program', 'registration_form' => 'full', 'is_nsqf' => 0, 'is_special' => 1, 'use_on_templates' => 0, 'sort_order' => 60, 'coordinator_note' => 'Faculty development programme. Students use the long registration form.'],
            ['name' => 'Workshop', 'registration_form' => 'workshop', 'is_nsqf' => 0, 'is_special' => 1, 'use_on_templates' => 0, 'sort_order' => 70, 'coordinator_note' => 'Soft (short) registration form: class, Aadhaar upload, and photo.'],
            ['name' => 'Govt/Corporate Training', 'registration_form' => 'full', 'is_nsqf' => 0, 'is_special' => 1, 'use_on_templates' => 0, 'sort_order' => 80, 'coordinator_note' => 'Government or corporate training. Students use the long registration form.'],
        ];
    }

    function course_sub_category_catalog_reset(): void {
        $GLOBALS['course_sub_category_catalog_cache'] = null;
    }

    function ensure_course_sub_category_catalog($conn): void {
        if (!($conn instanceof mysqli)) {
            return;
        }
        @$conn->query(
            "CREATE TABLE IF NOT EXISTS course_sub_category_settings (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(80) NOT NULL,
                registration_form ENUM('full','workshop') NOT NULL DEFAULT 'full',
                is_nsqf TINYINT(1) NOT NULL DEFAULT 0,
                is_special TINYINT(1) NOT NULL DEFAULT 0,
                use_on_templates TINYINT(1) NOT NULL DEFAULT 0,
                sort_order INT NOT NULL DEFAULT 100,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                coordinator_note VARCHAR(500) NOT NULL DEFAULT '',
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_subcat_name (name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        $countRes = @$conn->query('SELECT COUNT(*) AS c FROM course_sub_category_settings');
        $count = 0;
        if ($countRes && ($row = $countRes->fetch_assoc())) {
            $count = (int) ($row['c'] ?? 0);
        }
        $oldAwarenessNote = 'Soft (short) registration form: class, Aadhaar upload, and photo.';
        $newAwarenessNote = 'Soft (short) form for faculty, industry, and similar programmes. Asks for candidate name, designation, and organisation — not a school class.';
        $noteUpd = $conn->prepare(
            "UPDATE course_sub_category_settings SET coordinator_note = ? WHERE name = 'Awareness Program' AND coordinator_note = ?"
        );
        if ($noteUpd) {
            $noteUpd->bind_param('ss', $newAwarenessNote, $oldAwarenessNote);
            $noteUpd->execute();
            $noteUpd->close();
        }
        $regCol = @$conn->query("SHOW COLUMNS FROM courses LIKE 'registration_form'");
        $subCol = @$conn->query("SHOW COLUMNS FROM courses LIKE 'course_sub_category'");
        if ($regCol && $regCol->num_rows > 0 && $subCol && $subCol->num_rows > 0) {
            @$conn->query(
                "UPDATE courses c
                 INNER JOIN course_sub_category_settings s ON s.name = c.course_sub_category
                 SET c.registration_form = s.registration_form
                 WHERE c.registration_form <> s.registration_form"
            );
        }
        if ($count > 0) {
            return;
        }
        $stmt = $conn->prepare(
            'INSERT INTO course_sub_category_settings
                (name, registration_form, is_nsqf, is_special, use_on_templates, sort_order, coordinator_note)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        if (!$stmt) {
            return;
        }
        foreach (builtin_course_sub_category_seed() as $seed) {
            $stmt->bind_param(
                'ssiiiis',
                $seed['name'],
                $seed['registration_form'],
                $seed['is_nsqf'],
                $seed['is_special'],
                $seed['use_on_templates'],
                $seed['sort_order'],
                $seed['coordinator_note']
            );
            $stmt->execute();
        }
        $stmt->close();
    }

    /**
     * @return list<array{id:int,name:string,registration_form:string,is_nsqf:int,is_special:int,use_on_templates:int,sort_order:int,is_active:int,coordinator_note:string}>
     */
    function course_sub_category_rows(bool $activeOnly = true, $conn = null): array {
        if (isset($GLOBALS['course_sub_category_catalog_cache']) && is_array($GLOBALS['course_sub_category_catalog_cache']) && $activeOnly) {
            return $GLOBALS['course_sub_category_catalog_cache'];
        }
        if (!$conn && isset($GLOBALS['conn']) && $GLOBALS['conn'] instanceof mysqli) {
            $conn = $GLOBALS['conn'];
        }
        $fallback = [];
        foreach (builtin_course_sub_category_seed() as $seed) {
            $fallback[] = [
                'id' => 0,
                'name' => $seed['name'],
                'registration_form' => $seed['registration_form'],
                'is_nsqf' => $seed['is_nsqf'],
                'is_special' => $seed['is_special'],
                'use_on_templates' => $seed['use_on_templates'],
                'sort_order' => $seed['sort_order'],
                'is_active' => 1,
                'coordinator_note' => $seed['coordinator_note'],
            ];
        }
        if (!($conn instanceof mysqli)) {
            return $activeOnly ? $fallback : $fallback;
        }
        ensure_course_sub_category_catalog($conn);
        $sql = 'SELECT id, name, registration_form, is_nsqf, is_special, use_on_templates, sort_order, is_active, coordinator_note
                FROM course_sub_category_settings';
        if ($activeOnly) {
            $sql .= ' WHERE is_active = 1';
        }
        $sql .= ' ORDER BY sort_order ASC, name ASC';
        $res = @$conn->query($sql);
        $rows = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $rows[] = [
                    'id' => (int) $row['id'],
                    'name' => (string) $row['name'],
                    'registration_form' => (($row['registration_form'] ?? '') === 'workshop') ? 'workshop' : 'full',
                    'is_nsqf' => (int) $row['is_nsqf'],
                    'is_special' => (int) $row['is_special'],
                    'use_on_templates' => (int) $row['use_on_templates'],
                    'sort_order' => (int) $row['sort_order'],
                    'is_active' => (int) $row['is_active'],
                    'coordinator_note' => (string) ($row['coordinator_note'] ?? ''),
                ];
            }
        }
        if ($rows === []) {
            $rows = $fallback;
        }
        if ($activeOnly) {
            $GLOBALS['course_sub_category_catalog_cache'] = $rows;
        }
        return $rows;
    }

    function find_course_sub_category_row(string $name, bool $activeOnly = false): ?array {
        $name = normalize_course_sub_category($name);
        foreach (course_sub_category_rows($activeOnly) as $row) {
            if (sub_category_matches($row['name'], $name)) {
                return $row;
            }
        }
        if ($activeOnly) {
            foreach (course_sub_category_rows(false) as $row) {
                if (sub_category_matches($row['name'], $name)) {
                    return $row;
                }
            }
        }
        return null;
    }

    function registration_form_for_sub_category($name): string {
        $row = find_course_sub_category_row((string) $name, false);
        if ($row && ($row['registration_form'] ?? '') === 'workshop') {
            return 'workshop';
        }
        $normalized = normalize_course_sub_category($name);
        if (in_array($normalized, ['Workshop', 'Awareness Program'], true)) {
            return 'workshop';
        }
        return 'full';
    }

    function get_course_sub_categories() {
        $out = [];
        foreach (course_sub_category_rows(true) as $row) {
            $out[$row['name']] = $row['name'];
        }
        if ($out === []) {
            foreach (builtin_course_sub_category_seed() as $seed) {
                $out[$seed['name']] = $seed['name'];
            }
        }
        return $out;
    }

    /** Sub-categories available when creating NSQF course templates */
    function get_nsqf_template_sub_categories() {
        $out = [];
        foreach (course_sub_category_rows(true) as $row) {
            if (!empty($row['use_on_templates']) || !empty($row['is_nsqf'])) {
                $out[$row['name']] = $row['name'];
            }
        }
        if ($out === []) {
            return [
                'NSQF Course' => 'NSQF Course',
                'Non-NSQF Course' => 'Non-NSQF Course',
            ];
        }
        return $out;
    }

    /** Sub-categories that are program types (not main skill categories). */
    function get_special_subcategories() {
        $names = [];
        foreach (course_sub_category_rows(true) as $row) {
            if (!empty($row['is_special'])) {
                $names[] = $row['name'];
            }
        }
        if ($names === []) {
            return [
                'Internship Program',
                'Boot Camps',
                'Awareness Program',
                'FDP Program',
                'Workshop',
                'Govt/Corporate Training',
            ];
        }
        return $names;
    }

    function ensure_course_sub_category_column($conn): void {
        if (!($conn instanceof mysqli)) {
            return;
        }
        @$conn->query(
            "ALTER TABLE courses ADD COLUMN IF NOT EXISTS course_sub_category VARCHAR(80) NULL DEFAULT NULL AFTER category"
        );
    }

    function resolve_course_main_category_from_row(array $course): string {
        foreach (['category', 'course_type'] as $field) {
            $value = trim((string) ($course[$field] ?? ''));
            if ($value !== '' && in_array($value, array_keys(get_course_main_categories()), true)) {
                return $value;
            }
        }

        $legacyCategory = trim((string) ($course['category'] ?? ''));
        if ($legacyCategory !== '' && !is_special_subcategory($legacyCategory)) {
            return $legacyCategory;
        }

        return '';
    }

    function resolve_course_sub_category_from_row(array $course): string {
        $stored = trim((string) ($course['course_sub_category'] ?? ''));
        if ($stored !== '') {
            return normalize_course_sub_category($stored);
        }

        if (!empty($course['is_nsqf']) && (int) $course['is_nsqf'] === 1) {
            return 'NSQF Course';
        }

        $legacyCategory = trim((string) ($course['category'] ?? ''));
        if ($legacyCategory !== '' && is_special_subcategory($legacyCategory)) {
            return normalize_course_sub_category($legacyCategory);
        }

        $legacyType = trim((string) ($course['course_type'] ?? ''));
        if ($legacyType !== '' && is_special_subcategory($legacyType)) {
            return normalize_course_sub_category($legacyType);
        }

        return get_default_non_nsqf_sub_category();
    }

    /** Legacy labels still stored in older DB rows */
    function get_legacy_course_categories() {
        return [
            'NSQF',
            'Long Term NSQF',
            'Short Term NSQF',
            'Internship Program',
            'GOVT/CORPORATE Training',
            'Skill Based (Long Term) Courses (> 500 hrs)',
            'Skill Based (Short Term) Courses (90-500 hrs)',
            'Short Term / Digital Competency Courses (<= 90 hrs)',
            'NIELIT HQ Digital Literacy Courses (CCC/ECC/BCC/ACC)',
        ];
    }

    function get_all_valid_nsqf_template_categories() {
        return array_values(array_unique(array_merge(
            array_keys(get_course_main_categories()),
            get_legacy_course_categories()
        )));
    }

    /**
     * All DB category values that should match a selected course category
     * (canonical keys, display labels, and legacy stored values).
     */
    function get_equivalent_template_categories($category) {
        $category = trim((string) $category);
        if ($category === '' || $category === 'NSQF') {
            return [];
        }

        $values = [$category];

        foreach (get_course_main_categories() as $key => $label) {
            if ($category === $key || $category === $label) {
                $values[] = $key;
                $values[] = $label;
            }
        }

        $legacy_groups = [
            'Degree / Diploma / PG' => [
                'Degree / Diploma / PG',
            ],
            'Skill Based (Long Term) >500 hrs' => [
                'Long Term NSQF',
                'Skill Based (Long Term) Courses (> 500 hrs)',
            ],
            'Skill Based (Short Term) 90-500 hrs' => [
                'Short Term NSQF',
                'Skill Based (Short Term) Courses (90-500 hrs)',
                'Skill Based (Short Term) Courses >90 hrs to <=500 hrs',
            ],
            'Short Term / Digital Competency <=90 hrs' => [
                'Short Term NSQF',
                'Short Term / Digital Competency Courses (<= 90 hrs)',
            ],
            'NIELIT HQ Digital Literacy (CCC/ECC/BCC/ACC)' => [
                'NIELIT HQ Digital Literacy Courses (CCC/ECC/BCC/ACC)',
            ],
        ];

        $canonical = null;
        foreach ($legacy_groups as $canonical_key => $legacy_values) {
            $group_values = array_merge([$canonical_key], $legacy_values);
            if (in_array($category, $group_values, true)) {
                $canonical = $canonical_key;
                break;
            }
        }

        if ($canonical === null) {
            foreach (get_course_main_categories() as $key => $label) {
                if ($category === $key || $category === $label) {
                    $canonical = $key;
                    break;
                }
            }
        }

        if ($canonical !== null) {
            $values[] = $canonical;
            if (isset($legacy_groups[$canonical])) {
                $values = array_merge($values, $legacy_groups[$canonical]);
            }
            if (isset(get_course_main_categories()[$canonical])) {
                $values[] = get_course_main_categories()[$canonical];
            }
        }

        foreach (get_legacy_course_categories() as $legacy) {
            if ($legacy === $category) {
                $values[] = $legacy;
            }
        }

        return array_values(array_unique($values));
    }

    function render_course_category_options($selected = '', $placeholder = '--Select Category--') {
        $html = '<option value="">' . htmlspecialchars($placeholder) . '</option>';
        foreach (get_course_main_categories() as $value => $label) {
            $sel = ($selected === $value) ? ' selected' : '';
            $html .= '<option value="' . htmlspecialchars($value) . '"' . $sel . '>' . htmlspecialchars($label) . '</option>';
        }
        return $html;
    }

    function render_course_sub_category_options($selected = '', $placeholder = '--Select Sub-Category--', $nsqf_template_mode = false) {
        $categories = $nsqf_template_mode ? get_nsqf_template_sub_categories() : get_course_sub_categories();
        $html = '<option value="">' . htmlspecialchars($placeholder) . '</option>';
        $selectedIncluded = ($selected === '' || $selected === null);
        foreach ($categories as $value => $label) {
            $sel = sub_category_option_selected($selected, $value);
            if ($sel !== '') {
                $selectedIncluded = true;
            }
            $meta = find_course_sub_category_row((string) $value, false);
            $form = ($meta['registration_form'] ?? 'full') === 'workshop' ? 'workshop' : 'full';
            $note = (string) ($meta['coordinator_note'] ?? '');
            $html .= '<option value="' . htmlspecialchars($value) . '"'
                . $sel
                . ' data-form="' . htmlspecialchars($form) . '"'
                . ' data-note="' . htmlspecialchars($note) . '">'
                . htmlspecialchars($label) . '</option>';
        }
        if (!$selectedIncluded && trim((string) $selected) !== '') {
            $meta = find_course_sub_category_row((string) $selected, false);
            $form = ($meta['registration_form'] ?? registration_form_for_sub_category($selected));
            $note = (string) ($meta['coordinator_note'] ?? 'This sub-category is inactive. Pick another one or ask the NSQF manager to turn it back on.');
            $html .= '<option value="' . htmlspecialchars((string) $selected) . '" selected'
                . ' data-form="' . htmlspecialchars($form) . '"'
                . ' data-note="' . htmlspecialchars($note) . '">'
                . htmlspecialchars((string) $selected) . ' (inactive)</option>';
        }
        return $html;
    }

    function format_course_sub_category_display($value) {
        return normalize_course_sub_category($value ?? get_default_non_nsqf_sub_category());
    }
}
