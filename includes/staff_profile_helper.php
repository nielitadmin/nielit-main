<?php
/**
 * NIELIT Centre staff profile — extended fields for Non S&T / faculty records.
 */

if (!function_exists('facultyTableHasColumn')) {
    function facultyTableHasColumn(mysqli $conn, string $column): bool
    {
        $check = $conn->query("SHOW COLUMNS FROM faculty LIKE '" . $conn->real_escape_string($column) . "'");
        return $check && $check->num_rows > 0;
    }
}

if (!function_exists('ensureStaffProfileSchema')) {
    function ensureStaffProfileSchema(mysqli $conn): void
    {
        static $ensured = false;
        if ($ensured) {
            return;
        }

        ensureMysqlIstTimezone($conn);

        $columnDefinitions = [
            'nielit_centre'            => 'VARCHAR(255) DEFAULT NULL',
            'employment_type'          => 'VARCHAR(50) DEFAULT NULL',
            'date_of_joining'          => 'DATE DEFAULT NULL',
            'highest_qualification'    => 'VARCHAR(255) DEFAULT NULL',
            'university_institute'     => 'VARCHAR(255) DEFAULT NULL',
            'year_of_passing'          => 'VARCHAR(10) DEFAULT NULL',
            'specialization'           => 'VARCHAR(255) DEFAULT NULL',
            'areas_of_expertise'       => 'TEXT DEFAULT NULL',
            'experience_years'         => 'DECIMAL(5,1) DEFAULT NULL',
            'research_interests'       => 'TEXT DEFAULT NULL',
            'research_publications'    => 'TEXT DEFAULT NULL',
            'books_chapters'           => 'TEXT DEFAULT NULL',
            'patents'                  => 'TEXT DEFAULT NULL',
            'sponsored_projects'       => 'TEXT DEFAULT NULL',
            'consultancy_projects'     => 'TEXT DEFAULT NULL',
            'technology_developed'     => 'TEXT DEFAULT NULL',
            'research_guidance'        => 'TEXT DEFAULT NULL',
            'awards_recognitions'      => 'TEXT DEFAULT NULL',
            'professional_memberships' => 'TEXT DEFAULT NULL',
            'profile_photo'            => 'VARCHAR(255) DEFAULT NULL',
            'name_hi'                  => 'VARCHAR(255) DEFAULT NULL',
            'date_of_birth'            => 'DATE DEFAULT NULL',
            'blood_group'              => 'VARCHAR(8) DEFAULT NULL',
            'aadhaar_no'               => 'VARCHAR(12) DEFAULT NULL',
            'address'                  => 'VARCHAR(500) DEFAULT NULL',
            'emergency_phone'          => 'VARCHAR(20) DEFAULT NULL',
            'signature_path'           => 'VARCHAR(255) DEFAULT NULL',
            'issued_on'                => 'DATE DEFAULT NULL',
            'valid_upto'               => 'DATE DEFAULT NULL',
            'profile_updated_at'       => 'TIMESTAMP NULL DEFAULT NULL',
            'profile_token'            => 'VARCHAR(32) DEFAULT NULL',
            'profile_token_expires_at' => 'TIMESTAMP NULL DEFAULT NULL',
            'show_on_website'          => 'TINYINT(1) NOT NULL DEFAULT 0',
            'show_on_contact'          => 'TINYINT(1) NOT NULL DEFAULT 0',
            'hide_phone'               => 'TINYINT(1) NOT NULL DEFAULT 0',
            'display_order'            => 'INT NOT NULL DEFAULT 0',
            'public_bio'               => 'VARCHAR(500) DEFAULT NULL',
        ];

        $orderedColumns = array_keys($columnDefinitions);
        $afterColumn = facultyTableHasColumn($conn, 'department') ? 'department' : '';

        foreach ($orderedColumns as $column) {
            if (facultyTableHasColumn($conn, $column)) {
                $afterColumn = $column;
                continue;
            }

            $definition = $columnDefinitions[$column];
            $sql = "ALTER TABLE faculty ADD COLUMN `$column` $definition";
            if ($afterColumn !== '') {
                $sql .= " AFTER `$afterColumn`";
            }
            @$conn->query($sql);

            if (!facultyTableHasColumn($conn, $column)) {
                @$conn->query("ALTER TABLE faculty ADD COLUMN `$column` $definition");
            }

            if (facultyTableHasColumn($conn, $column)) {
                $afterColumn = $column;
            }
        }

        if (facultyTableHasColumn($conn, 'profile_token')) {
            $idx = $conn->query("SHOW INDEX FROM faculty WHERE Key_name = 'uniq_profile_token'");
            if ($idx && $idx->num_rows === 0) {
                @$conn->query('ALTER TABLE faculty ADD UNIQUE KEY uniq_profile_token (profile_token)');
            }
        }

        $ensured = true;
    }
}

if (!function_exists('generateStaffProfileToken')) {
    function generateStaffProfileToken(int $length = 8): string
    {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
        $token = '';
        $max = strlen($chars) - 1;
        for ($i = 0; $i < $length; $i++) {
            $token .= $chars[random_int(0, $max)];
        }
        return $token;
    }
}

if (!function_exists('staffProfileAppTimezone')) {
    function staffProfileAppTimezone(): string
    {
        return 'Asia/Kolkata';
    }
}

if (!function_exists('ensureMysqlIstTimezone')) {
    function ensureMysqlIstTimezone(mysqli $conn): void
    {
        static $set = false;
        if ($set) {
            return;
        }
        $conn->query("SET time_zone = '+05:30'");
        $set = true;
    }
}

if (!function_exists('formatStaffProfileExpiryIst')) {
    function formatStaffProfileExpiryIst(int $expiresTs, bool $includeDate = true): string
    {
        if ($expiresTs <= 0) {
            return '';
        }

        $dt = new DateTime('@' . $expiresTs);
        $dt->setTimezone(new DateTimeZone(staffProfileAppTimezone()));

        if ($includeDate) {
            return $dt->format('d M Y, g:i A') . ' IST';
        }

        return $dt->format('g:i A') . ' IST';
    }
}

if (!function_exists('staffProfileLinkTtlSeconds')) {
    function staffProfileLinkTtlSeconds(): int
    {
        return 3600;
    }
}

if (!function_exists('isStaffProfileLinkExpired')) {
    function isStaffProfileLinkExpired(array $row): bool
    {
        if (isset($row['expires_unix']) && $row['expires_unix'] !== null && $row['expires_unix'] !== '') {
            return (int) $row['expires_unix'] <= time();
        }

        $expires = trim((string) ($row['profile_token_expires_at'] ?? ''));
        if ($expires === '') {
            return true;
        }

        return strtotime($expires) <= time();
    }
}

if (!function_exists('staffProfileLinkSecondsRemaining')) {
    function staffProfileLinkSecondsRemaining(array $row): int
    {
        if (isStaffProfileLinkExpired($row)) {
            return 0;
        }

        if (isset($row['expires_unix']) && $row['expires_unix'] !== null && $row['expires_unix'] !== '') {
            return max(0, (int) $row['expires_unix'] - time());
        }

        $expires = trim((string) ($row['profile_token_expires_at'] ?? ''));
        if ($expires === '') {
            return 0;
        }

        return max(0, strtotime($expires) - time());
    }
}

if (!function_exists('getStaffProfileLinkMeta')) {
    function getStaffProfileLinkMeta(mysqli $conn, int $facultyId): array
    {
        ensureStaffProfileSchema($conn);

        $empty = [
            'token' => '',
            'expires_at' => null,
            'expires_ts' => 0,
            'seconds_remaining' => 0,
            'is_expired' => true,
            'has_token' => false,
        ];

        if (!facultyTableHasColumn($conn, 'profile_token')) {
            return $empty;
        }

        $selectCols = 'profile_token';
        if (facultyTableHasColumn($conn, 'profile_token_expires_at')) {
            $selectCols .= ', profile_token_expires_at, UNIX_TIMESTAMP(profile_token_expires_at) AS expires_unix';
        }

        $stmt = $conn->prepare("SELECT $selectCols FROM faculty WHERE id = ? LIMIT 1");
        if (!$stmt) {
            return $empty;
        }
        $stmt->bind_param('i', $facultyId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            return $empty;
        }

        $token = trim((string) ($row['profile_token'] ?? ''));
        if ($token === '') {
            return $empty;
        }

        $expiresAt = trim((string) ($row['profile_token_expires_at'] ?? ''));
        $expiresTs = isset($row['expires_unix']) && $row['expires_unix'] !== null
            ? (int) $row['expires_unix']
            : ($expiresAt !== '' ? (int) strtotime($expiresAt) : 0);
        $isExpired = isStaffProfileLinkExpired($row);

        return [
            'token' => $token,
            'expires_at' => $expiresAt !== '' ? $expiresAt : null,
            'expires_ts' => $expiresTs,
            'seconds_remaining' => staffProfileLinkSecondsRemaining($row),
            'is_expired' => $isExpired,
            'has_token' => true,
        ];
    }
}

if (!function_exists('getStaffProfilePublicUrl')) {
    function getStaffProfilePublicUrl(string $token): string
    {
        $token = trim($token);
        if ($token === '') {
            return '';
        }

        return rtrim(APP_URL, '/') . '/public/staff_profile.php?token=' . rawurlencode($token);
    }
}

if (!function_exists('buildStaffProfileShareLink')) {
    function buildStaffProfileShareLink(mysqli $conn, int $facultyId): array
    {
        $meta = getStaffProfileLinkMeta($conn, $facultyId);

        if (!$meta['has_token']) {
            return [
                'success' => false,
                'token' => '',
                'url' => '',
                'expires_at' => null,
                'expires_ts' => 0,
                'seconds_remaining' => 0,
                'is_expired' => false,
                'message' => 'No profile link yet. Click Generate link (valid for 1 hour).',
            ];
        }

        if ($meta['is_expired']) {
            return [
                'success' => false,
                'token' => $meta['token'],
                'url' => '',
                'expires_at' => $meta['expires_at'],
                'expires_ts' => $meta['expires_ts'],
                'seconds_remaining' => 0,
                'is_expired' => true,
                'message' => 'Profile link expired. Click Generate link to create a new one (valid for 1 hour).',
            ];
        }

        return [
            'success' => true,
            'token' => $meta['token'],
            'url' => getStaffProfilePublicUrl($meta['token']),
            'expires_at' => $meta['expires_at'],
            'expires_ts' => $meta['expires_ts'],
            'seconds_remaining' => $meta['seconds_remaining'],
            'is_expired' => false,
            'message' => '',
        ];
    }
}

if (!function_exists('ensureStaffProfileToken')) {
    function ensureStaffProfileToken(mysqli $conn, int $facultyId): string
    {
        $meta = getStaffProfileLinkMeta($conn, $facultyId);
        if (!$meta['has_token'] || $meta['is_expired']) {
            return '';
        }

        return $meta['token'];
    }
}

if (!function_exists('regenerateStaffProfileToken')) {
    function regenerateStaffProfileToken(mysqli $conn, int $facultyId): array
    {
        ensureStaffProfileSchema($conn);

        if (!facultyTableHasColumn($conn, 'profile_token')) {
            return [
                'success' => false,
                'message' => 'Database is missing profile_token column. Open /migrations/add_faculty_profile_fields.php once.',
            ];
        }

        do {
            $token = generateStaffProfileToken(8);
            $check = $conn->prepare('SELECT id FROM faculty WHERE profile_token = ? AND id <> ? LIMIT 1');
            if (!$check) {
                return ['success' => false, 'message' => 'Could not validate token uniqueness: ' . $conn->error];
            }
            $check->bind_param('si', $token, $facultyId);
            $check->execute();
            $exists = $check->get_result()->num_rows > 0;
            $check->close();
        } while ($exists);

        if (facultyTableHasColumn($conn, 'profile_token_expires_at')) {
            if (facultyTableHasColumn($conn, 'profile_updated_at')) {
                $stmt = $conn->prepare('UPDATE faculty SET profile_token = ?, profile_token_expires_at = DATE_ADD(NOW(), INTERVAL 1 HOUR), profile_updated_at = NOW() WHERE id = ?');
            } else {
                $stmt = $conn->prepare('UPDATE faculty SET profile_token = ?, profile_token_expires_at = DATE_ADD(NOW(), INTERVAL 1 HOUR) WHERE id = ?');
            }
        } elseif (facultyTableHasColumn($conn, 'profile_updated_at')) {
            $stmt = $conn->prepare('UPDATE faculty SET profile_token = ?, profile_updated_at = NOW() WHERE id = ?');
        } else {
            $stmt = $conn->prepare('UPDATE faculty SET profile_token = ? WHERE id = ?');
        }

        if (!$stmt) {
            return ['success' => false, 'message' => 'Could not save profile link token: ' . $conn->error];
        }

        $stmt->bind_param('si', $token, $facultyId);
        if (!$stmt->execute()) {
            $error = $stmt->error ?: $conn->error;
            $stmt->close();
            return ['success' => false, 'message' => 'Failed to generate profile link: ' . $error];
        }

        if ($stmt->affected_rows <= 0) {
            $stmt->close();
            return ['success' => false, 'message' => 'Staff record not found. Could not save profile link.'];
        }
        $stmt->close();

        $expiresTs = time() + staffProfileLinkTtlSeconds();
        $secondsRemaining = staffProfileLinkTtlSeconds();
        $meta = getStaffProfileLinkMeta($conn, $facultyId);
        if ((int) ($meta['expires_ts'] ?? 0) > time()) {
            $expiresTs = (int) $meta['expires_ts'];
            $secondsRemaining = max(1, (int) ($meta['seconds_remaining'] ?? staffProfileLinkTtlSeconds()));
        }

        $url = getStaffProfilePublicUrl($token);
        if ($url === '') {
            return [
                'success' => false,
                'message' => 'Link token saved but URL is empty. Check APP_URL in config/app.php on the server.',
            ];
        }

        return [
            'success' => true,
            'message' => 'New profile link generated. Link is valid for 1 hour.',
            'token' => $token,
            'url' => $url,
            'expires_at' => $meta['expires_at'],
            'expires_ts' => $expiresTs,
            'seconds_remaining' => $secondsRemaining,
            'is_expired' => false,
        ];
    }
}

if (!function_exists('loadStaffByProfileToken')) {
    function loadStaffByProfileToken(mysqli $conn, string $token): ?array
    {
        ensureStaffProfileSchema($conn);
        $token = trim($token);
        if ($token === '') {
            return null;
        }

        $stmt = $conn->prepare('SELECT * FROM faculty WHERE profile_token = ? AND is_active = 1 LIMIT 1');
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('s', $token);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            return null;
        }

        if (facultyTableHasColumn($conn, 'profile_token_expires_at')) {
            $expStmt = $conn->prepare('SELECT UNIX_TIMESTAMP(profile_token_expires_at) AS expires_unix FROM faculty WHERE id = ? LIMIT 1');
            if ($expStmt) {
                $rowId = (int) $row['id'];
                $expStmt->bind_param('i', $rowId);
                $expStmt->execute();
                $expRow = $expStmt->get_result()->fetch_assoc();
                $expStmt->close();
                if ($expRow && $expRow['expires_unix'] !== null) {
                    $row['expires_unix'] = $expRow['expires_unix'];
                }
            }
        }

        if (isStaffProfileLinkExpired($row)) {
            return null;
        }

        return $row;
    }
}

if (!function_exists('validateStaffProfileTokenAccess')) {
    function validateStaffProfileTokenAccess(mysqli $conn, string $token): array
    {
        ensureStaffProfileSchema($conn);
        $token = trim($token);
        if ($token === '') {
            return ['status' => 'invalid', 'staff' => null];
        }

        $stmt = $conn->prepare('SELECT * FROM faculty WHERE profile_token = ? AND is_active = 1 LIMIT 1');
        if (!$stmt) {
            return ['status' => 'invalid', 'staff' => null];
        }
        $stmt->bind_param('s', $token);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            return ['status' => 'invalid', 'staff' => null];
        }

        if (facultyTableHasColumn($conn, 'profile_token_expires_at')) {
            $expStmt = $conn->prepare('SELECT UNIX_TIMESTAMP(profile_token_expires_at) AS expires_unix FROM faculty WHERE id = ? LIMIT 1');
            if ($expStmt) {
                $rowId = (int) $row['id'];
                $expStmt->bind_param('i', $rowId);
                $expStmt->execute();
                $expRow = $expStmt->get_result()->fetch_assoc();
                $expStmt->close();
                if ($expRow && $expRow['expires_unix'] !== null) {
                    $row['expires_unix'] = $expRow['expires_unix'];
                }
            }
        }

        if (isStaffProfileLinkExpired($row)) {
            return ['status' => 'expired', 'staff' => null];
        }

        return ['status' => 'valid', 'staff' => $row];
    }
}

if (!function_exists('staffProfilePublicFieldGroups')) {
    function staffProfilePublicFieldGroups(mysqli $conn): array
    {
        $groups = staffProfileFieldGroups($conn);
        unset($groups['basic']['fields']['staff_category']);
        return $groups;
    }
}

if (!function_exists('getActiveTrainingCentres')) {
    function getActiveTrainingCentres(mysqli $conn): array
    {
        if (!function_exists('normalize_nielit_centre_name')) {
            require_once __DIR__ . '/institute_branding.php';
        }

        $centres = [];
        $res = $conn->query('SELECT id, name, code FROM centres WHERE is_active = 1 ORDER BY name ASC');
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $centres[] = [
                    'id' => (int) $row['id'],
                    'name' => normalize_nielit_centre_name(trim((string) $row['name'])),
                    'code' => trim((string) ($row['code'] ?? '')),
                ];
            }
        }

        if (empty($centres)) {
            if (!defined('NIELIT_BALESHWAR_EXTENSION')) {
                require_once __DIR__ . '/institute_branding.php';
            }
            $centres = [
                ['id' => 0, 'name' => 'NIELIT Bhubaneswar', 'code' => 'BBSR'],
                ['id' => 0, 'name' => NIELIT_BALESHWAR_EXTENSION, 'code' => 'BLSW'],
                ['id' => 0, 'name' => 'NIELIT Raipur', 'code' => 'RPR'],
            ];
        }

        return $centres;
    }
}

if (!function_exists('staffTrainingCentreOptionNames')) {
    function staffTrainingCentreOptionNames(mysqli $conn): array
    {
        $names = [];
        foreach (getActiveTrainingCentres($conn) as $centre) {
            if ($centre['name'] !== '') {
                $names[] = $centre['name'];
            }
        }
        return array_values(array_unique($names));
    }
}

if (!function_exists('staffEmploymentTypeOptions')) {
    function staffEmploymentTypeOptions(): array
    {
        return ['Regular', 'Contractual', 'Project', 'Outsourced', 'Intern'];
    }
}

if (!function_exists('staffProfileFieldGroups')) {
    function staffProfileFieldGroups(?mysqli $conn = null): array
    {
        $groups = [
            'basic' => [
                'title' => 'Basic Information',
                'icon'  => 'fa-id-card',
                'fields' => [
                    'name'              => ['label' => 'Name', 'type' => 'text', 'required' => true, 'col' => 'name'],
                    'name_hi'           => ['label' => 'Name (Hindi)', 'type' => 'text', 'required' => false, 'col' => 'name_hi', 'placeholder' => 'हिंदी में नाम'],
                    'designation'       => ['label' => 'Designation', 'type' => 'text', 'required' => false, 'col' => 'designation'],
                    'department'        => ['label' => 'Department / School', 'type' => 'text', 'required' => false, 'col' => 'department'],
                    'nielit_centre'     => ['label' => 'NIELIT Centre', 'type' => 'select', 'required' => false, 'col' => 'nielit_centre', 'options' => [], 'placeholder' => 'Select Training Centre'],
                    'employment_type'   => ['label' => 'Employment Type', 'type' => 'select', 'required' => false, 'col' => 'employment_type', 'options' => staffEmploymentTypeOptions()],
                    'date_of_joining'   => ['label' => 'Date of Joining NIELIT', 'type' => 'date', 'required' => false, 'col' => 'date_of_joining'],
                    'email'             => ['label' => 'Official Email', 'type' => 'email', 'required' => false, 'col' => 'email'],
                    'phone'             => ['label' => 'Mobile Number', 'type' => 'tel', 'required' => false, 'col' => 'phone'],
                    'date_of_birth'     => ['label' => 'Date of Birth', 'type' => 'date', 'required' => false, 'col' => 'date_of_birth'],
                    'blood_group'       => ['label' => 'Blood Group', 'type' => 'select', 'required' => false, 'col' => 'blood_group', 'options' => ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-']],
                    'aadhaar_no'        => ['label' => 'Aadhaar No.', 'type' => 'text', 'required' => false, 'col' => 'aadhaar_no', 'placeholder' => '12 digits'],
                    'address'           => ['label' => 'Address', 'type' => 'textarea', 'required' => false, 'col' => 'address', 'rows' => 2],
                    'emergency_phone'   => ['label' => 'Emergency Contact No.', 'type' => 'tel', 'required' => false, 'col' => 'emergency_phone'],
                    'issued_on'         => ['label' => 'ID Card Issued On', 'type' => 'date', 'required' => false, 'col' => 'issued_on'],
                    'valid_upto'        => ['label' => 'ID Card Valid Upto', 'type' => 'date', 'required' => false, 'col' => 'valid_upto'],
                    'staff_category'    => ['label' => 'Staff Category', 'type' => 'select', 'required' => true, 'col' => 'staff_category', 'options' => [
                        'Faculty Staff', 'Scientists', 'Non S&T', 'Scientific and Technical Staff', 'Technical Staff',
                    ]],
                ],
            ],
            'academic' => [
                'title' => 'Academic Profile',
                'icon'  => 'fa-graduation-cap',
                'fields' => [
                    'highest_qualification' => ['label' => 'Highest Qualification', 'type' => 'text', 'required' => false, 'col' => 'highest_qualification'],
                    'university_institute' => ['label' => 'University / Institute', 'type' => 'text', 'required' => false, 'col' => 'university_institute'],
                    'year_of_passing'     => ['label' => 'Year of Passing', 'type' => 'text', 'required' => false, 'col' => 'year_of_passing', 'placeholder' => 'e.g. 2018'],
                    'specialization'      => ['label' => 'Specialization', 'type' => 'text', 'required' => false, 'col' => 'specialization'],
                    'areas_of_expertise'  => ['label' => 'Areas of Expertise (Top 5 Keywords)', 'type' => 'textarea', 'required' => false, 'col' => 'areas_of_expertise', 'rows' => 2, 'placeholder' => 'e.g. AI, IoT, Cyber Security, Cloud, Data Science'],
                    'experience_years'    => ['label' => 'Experience (Years)', 'type' => 'number', 'required' => false, 'col' => 'experience_years', 'step' => '0.1', 'min' => '0'],
                ],
            ],
            'research' => [
                'title' => 'Research & Professional Achievements',
                'icon'  => 'fa-flask',
                'fields' => [
                    'research_interests'       => ['label' => 'Research Interests', 'type' => 'textarea', 'required' => false, 'col' => 'research_interests', 'rows' => 3],
                    'research_publications'    => ['label' => 'Research Publications (Journals / Papers)', 'type' => 'textarea', 'required' => false, 'col' => 'research_publications', 'rows' => 4],
                    'books_chapters'           => ['label' => 'Books / Book Chapters', 'type' => 'textarea', 'required' => false, 'col' => 'books_chapters', 'rows' => 3],
                    'patents'                  => ['label' => 'Patents (Granted / Filed)', 'type' => 'textarea', 'required' => false, 'col' => 'patents', 'rows' => 3],
                    'sponsored_projects'       => ['label' => 'Sponsored Projects', 'type' => 'textarea', 'required' => false, 'col' => 'sponsored_projects', 'rows' => 3],
                    'consultancy_projects'     => ['label' => 'Consultancy Projects', 'type' => 'textarea', 'required' => false, 'col' => 'consultancy_projects', 'rows' => 3],
                    'technology_developed'     => ['label' => 'Technology / Product Developed', 'type' => 'textarea', 'required' => false, 'col' => 'technology_developed', 'rows' => 3],
                    'research_guidance'        => ['label' => 'Research Guidance (Ph.D. / M.Tech.)', 'type' => 'textarea', 'required' => false, 'col' => 'research_guidance', 'rows' => 3],
                    'awards_recognitions'      => ['label' => 'Awards & Recognitions', 'type' => 'textarea', 'required' => false, 'col' => 'awards_recognitions', 'rows' => 3],
                    'professional_memberships' => ['label' => 'Professional Memberships', 'type' => 'textarea', 'required' => false, 'col' => 'professional_memberships', 'rows' => 3],
                ],
            ],
        ];

        if ($conn instanceof mysqli) {
            $groups['basic']['fields']['nielit_centre']['options'] = staffTrainingCentreOptionNames($conn);
        }

        return $groups;
    }
}

if (!function_exists('loadStaffProfileById')) {
    function loadStaffProfileById(mysqli $conn, int $facultyId): ?array
    {
        ensureStaffProfileSchema($conn);

        $stmt = $conn->prepare("SELECT * FROM faculty WHERE id = ? LIMIT 1");
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('i', $facultyId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row ?: null;
    }
}

if (!function_exists('saveStaffProfile')) {
    function saveStaffProfile(mysqli $conn, int $facultyId, array $data): array
    {
        ensureStaffProfileSchema($conn);

        $groups = staffProfileFieldGroups();
        $columns = [];
        $values = [];
        $types = '';

        foreach ($groups as $group) {
            foreach ($group['fields'] as $key => $field) {
                $col = $field['col'];
                if (!array_key_exists($key, $data)) {
                    continue;
                }
                $value = is_string($data[$key]) ? trim($data[$key]) : $data[$key];
                if ($value === '') {
                    $value = null;
                }
                if ($col === 'email') {
                    if ($value !== null && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                        return ['success' => false, 'message' => 'Please enter a valid official email address.'];
                    }
                }
                if ($col === 'phone' && $value === null) {
                    $value = null;
                }
                if ($col === 'aadhaar_no' && $value !== null) {
                    $value = preg_replace('/\D/', '', (string) $value);
                    if ($value !== '' && strlen($value) !== 12) {
                        return ['success' => false, 'message' => 'Aadhaar number must be 12 digits.'];
                    }
                    if ($value === '') {
                        $value = null;
                    }
                }
                if (in_array($col, ['issued_on', 'valid_upto'], true) && $value !== null) {
                    $date = DateTime::createFromFormat('Y-m-d', (string) $value);
                    if (!$date || $date->format('Y-m-d') !== $value) {
                        return ['success' => false, 'message' => 'Please enter a valid ID card date.'];
                    }
                }
                if ($col === 'blood_group' && $value !== null) {
                    $allowedBlood = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
                    if (!in_array($value, $allowedBlood, true)) {
                        return ['success' => false, 'message' => 'Please select a valid blood group.'];
                    }
                }
                if ($col === 'experience_years') {
                    $value = ($value !== null && is_numeric($value)) ? number_format((float) $value, 1, '.', '') : null;
                }
                $columns[] = "`$col` = ?";
                $values[] = $value;
                $types .= 's';
            }
        }

        if (trim((string) ($data['name'] ?? '')) === '') {
            return ['success' => false, 'message' => 'Name is required.'];
        }

        $columns[] = 'profile_updated_at = NOW()';
        $sql = 'UPDATE faculty SET ' . implode(', ', $columns) . ' WHERE id = ?';
        $types .= 'i';
        $values[] = $facultyId;

        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return ['success' => false, 'message' => 'Could not prepare save: ' . $conn->error];
        }

        $stmt->bind_param($types, ...$values);
        if (!$stmt->execute()) {
            $msg = $conn->errno === 1062
                ? 'Another staff member already uses this official email.'
                : 'Save failed: ' . $stmt->error;
            $stmt->close();
            return ['success' => false, 'message' => $msg];
        }
        $stmt->close();

        return ['success' => true, 'message' => 'Staff profile saved successfully.'];
    }
}

if (!function_exists('saveStaffWebsiteVisibility')) {
    /**
     * @param array<string, mixed> $data
     * @return array{success: bool, message: string}
     */
    function saveStaffWebsiteVisibility(mysqli $conn, int $facultyId, array $data): array
    {
        ensureStaffProfileSchema($conn);
        if ($facultyId <= 0) {
            return ['success' => false, 'message' => 'Invalid staff member.'];
        }

        $showOnWebsite = !empty($data['show_on_website']) ? 1 : 0;
        $showOnContact = !empty($data['show_on_contact']) ? 1 : 0;
        $hidePhone = !empty($data['hide_phone']) ? 1 : 0;
        $displayOrder = max(0, (int) ($data['display_order'] ?? 0));
        $publicBio = trim((string) ($data['public_bio'] ?? ''));
        if (function_exists('mb_substr')) {
            $publicBio = mb_substr($publicBio, 0, 500);
        } else {
            $publicBio = substr($publicBio, 0, 500);
        }

        if (!facultyTableHasColumn($conn, 'show_on_website')) {
            return ['success' => true, 'message' => ''];
        }

        if (facultyTableHasColumn($conn, 'hide_phone')) {
            $stmt = $conn->prepare(
                'UPDATE faculty
                 SET show_on_website = ?, show_on_contact = ?, hide_phone = ?, display_order = ?, public_bio = ?
                 WHERE id = ?'
            );
            if (!$stmt) {
                return ['success' => false, 'message' => 'Could not save website visibility: ' . $conn->error];
            }
            $stmt->bind_param('iiiisi', $showOnWebsite, $showOnContact, $hidePhone, $displayOrder, $publicBio, $facultyId);
        } else {
            $stmt = $conn->prepare(
                'UPDATE faculty
                 SET show_on_website = ?, show_on_contact = ?, display_order = ?, public_bio = ?
                 WHERE id = ?'
            );
            if (!$stmt) {
                return ['success' => false, 'message' => 'Could not save website visibility: ' . $conn->error];
            }

            $stmt->bind_param('iiisi', $showOnWebsite, $showOnContact, $displayOrder, $publicBio, $facultyId);
        }
        $ok = $stmt->execute();
        $stmt->close();

        return $ok
            ? ['success' => true, 'message' => 'Website visibility updated.']
            : ['success' => false, 'message' => 'Could not save website visibility.'];
    }
}

if (!function_exists('staffProfileCompletionPercent')) {
    function staffProfileCompletionPercent(array $staff): int
    {
        $filled = 0;
        $total = 0;

        foreach (staffProfileFieldGroups() as $group) {
            foreach ($group['fields'] as $key => $field) {
                if ($key === 'staff_category') {
                    continue;
                }
                $total++;
                $col = $field['col'];
                $val = $staff[$col] ?? '';
                if ($val !== null && trim((string) $val) !== '') {
                    $filled++;
                }
            }
        }

        return $total > 0 ? (int) round(($filled / $total) * 100) : 0;
    }
}

if (!function_exists('uploadStaffProfilePhoto')) {
    function uploadStaffProfilePhoto(mysqli $conn, int $facultyId, array $file): array
    {
        ensureStaffProfileSchema($conn);

        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return ['success' => true, 'message' => ''];
        }

        if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            return ['success' => false, 'message' => 'Photo upload failed. Please try again.'];
        }

        $allowed = ['image/jpeg', 'image/jpg', 'image/png'];
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        if (!in_array($mime, $allowed, true)) {
            return ['success' => false, 'message' => 'Photo must be JPG or PNG.'];
        }

        if (($file['size'] ?? 0) > 5 * 1024 * 1024) {
            return ['success' => false, 'message' => 'Photo must be 5 MB or smaller.'];
        }

        $ext = $mime === 'image/png' ? 'png' : 'jpg';
        $dir = __DIR__ . '/../uploads/staff_photos/';
        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            return ['success' => false, 'message' => 'Could not create photo upload folder.'];
        }

        $filename = 'staff_' . $facultyId . '_' . time() . '.' . $ext;
        $dest = $dir . $filename;
        if (!move_uploaded_file($file['tmp_name'], $dest)) {
            return ['success' => false, 'message' => 'Could not save uploaded photo.'];
        }

        $relative = 'uploads/staff_photos/' . $filename;
        $stmt = $conn->prepare('UPDATE faculty SET profile_photo = ?, profile_updated_at = NOW() WHERE id = ?');
        if (!$stmt) {
            return ['success' => false, 'message' => 'Could not update photo path.'];
        }
        $stmt->bind_param('si', $relative, $facultyId);
        if (!$stmt->execute()) {
            $stmt->close();
            return ['success' => false, 'message' => 'Could not save photo to profile.'];
        }
        $stmt->close();

        return ['success' => true, 'message' => 'Photo uploaded.', 'path' => $relative];
    }
}

if (!function_exists('makeSignatureTransparentPng')) {
    /**
     * Convert a scanned/photographed signature (JPG/PNG) into a transparent-background PNG.
     */
    function makeSignatureTransparentPng(string $sourcePath, string $mime, string $destPngPath): bool
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng')) {
            return false;
        }
        $src = null;
        if ($mime === 'image/png' && function_exists('imagecreatefrompng')) {
            $src = @imagecreatefrompng($sourcePath);
        } elseif ($mime === 'image/jpeg' && function_exists('imagecreatefromjpeg')) {
            $src = @imagecreatefromjpeg($sourcePath);
        }
        if (!$src) {
            return false;
        }

        $w = imagesx($src);
        $h = imagesy($src);
        if ($w <= 0 || $h <= 0) {
            imagedestroy($src);
            return false;
        }

        $out = imagecreatetruecolor($w, $h);
        if (!$out) {
            imagedestroy($src);
            return false;
        }
        imagealphablending($out, false);
        imagesavealpha($out, true);
        $clear = imagecolorallocatealpha($out, 0, 0, 0, 127);
        imagefilledrectangle($out, 0, 0, $w - 1, $h - 1, $clear);

        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $rgba = imagecolorat($src, $x, $y);
                $srcAlpha = ($rgba >> 24) & 0x7F;
                if ($srcAlpha >= 120) {
                    continue;
                }
                $r = ($rgba >> 16) & 0xFF;
                $g = ($rgba >> 8) & 0xFF;
                $b = $rgba & 0xFF;

                $minC = min($r, $g, $b);
                $maxC = max($r, $g, $b);
                $luma = (0.299 * $r) + (0.587 * $g) + (0.114 * $b);
                $sat = $maxC - $minC;

                $newAlpha = $srcAlpha;
                if ($sat <= 40 && $luma >= 210) {
                    $newAlpha = 127;
                } elseif ($sat <= 45 && $luma >= 165) {
                    $ratio = ($luma - 165.0) / 45.0;
                    $edgeAlpha = (int) round(127 * max(0.0, min(1.0, $ratio)));
                    $newAlpha = max($srcAlpha, $edgeAlpha);
                }

                if ($newAlpha >= 127) {
                    continue;
                }
                $col = imagecolorallocatealpha($out, $r, $g, $b, $newAlpha);
                imagesetpixel($out, $x, $y, $col);
            }
        }

        $ok = @imagepng($out, $destPngPath, 6);
        imagedestroy($out);
        imagedestroy($src);
        return (bool) $ok && is_file($destPngPath);
    }
}

if (!function_exists('uploadStaffSignature')) {
    /**
     * @param array<string, mixed> $file
     * @return array{success: bool, message: string, path?: string}
     */
    function uploadStaffSignature(mysqli $conn, int $facultyId, array $file): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return ['success' => true, 'message' => ''];
        }
        if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            return ['success' => false, 'message' => 'Signature upload failed.'];
        }

        $tmp = (string) ($file['tmp_name'] ?? '');
        $info = @getimagesize($tmp);
        $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';
        if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
            return ['success' => false, 'message' => 'Signature must be JPG or PNG.'];
        }
        if (($file['size'] ?? 0) > 2 * 1024 * 1024) {
            return ['success' => false, 'message' => 'Signature must be 2 MB or smaller.'];
        }

        $dir = __DIR__ . '/../uploads/staff_signatures/';
        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            return ['success' => false, 'message' => 'Could not create signature upload folder.'];
        }

        $baseName = 'sign_' . $facultyId . '_' . time();
        $pngDest = $dir . $baseName . '.png';
        $filename = $baseName . '.png';

        if (!makeSignatureTransparentPng($tmp, $mime, $pngDest)) {
            $ext = $mime === 'image/png' ? 'png' : 'jpg';
            $filename = $baseName . '.' . $ext;
            $dest = $dir . $filename;
            if (!move_uploaded_file($tmp, $dest)) {
                return ['success' => false, 'message' => 'Could not save uploaded signature.'];
            }
        }

        $relative = 'uploads/staff_signatures/' . $filename;
        $stmt = $conn->prepare('UPDATE faculty SET signature_path = ?, profile_updated_at = NOW() WHERE id = ?');
        if (!$stmt) {
            return ['success' => false, 'message' => 'Could not update signature path.'];
        }
        $stmt->bind_param('si', $relative, $facultyId);
        if (!$stmt->execute()) {
            $stmt->close();
            return ['success' => false, 'message' => 'Could not save signature to profile.'];
        }
        $stmt->close();

        return ['success' => true, 'message' => 'Signature uploaded.', 'path' => $relative];
    }
}

if (!function_exists('staffSignatureUrl')) {
    function staffSignatureUrl(?array $staff): string
    {
        $path = trim((string) ($staff['signature_path'] ?? ''));
        if ($path === '') {
            return '';
        }
        $relative = ltrim(str_replace('\\', '/', $path), '/');
        $full = dirname(__DIR__) . '/' . $relative;
        if (!is_file($full)) {
            return '';
        }
        $base = defined('APP_URL') ? rtrim((string) APP_URL, '/') : '';
        return $base . '/' . $relative;
    }
}

if (!function_exists('staffPhotoUrl')) {
    function staffPhotoUrl(?array $staff): string
    {
        $path = trim((string) ($staff['profile_photo'] ?? ''));
        if ($path === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }
        $relative = ltrim(str_replace('\\', '/', $path), '/');
        $full = dirname(__DIR__) . '/' . $relative;
        if (!is_file($full)) {
            return '';
        }
        $base = defined('APP_URL') ? rtrim((string) APP_URL, '/') : '';
        return $base . '/' . $relative;
    }
}

if (!function_exists('staffPublicDirectoryCategories')) {
    /**
     * @return array<int, string>
     */
    function staffPublicDirectoryCategories(): array
    {
        return [
            'Scientists',
            'Faculty Staff',
            'Scientific and Technical Staff',
            'Technical Staff',
            'Non S&T',
        ];
    }
}

if (!function_exists('staffPublicCategoryLabel')) {
    function staffPublicCategoryLabel(string $category): string
    {
        $labels = [
            'Faculty Staff' => 'Academic Department',
            'Technical Staff' => 'Technical Department',
        ];
        return $labels[$category] ?? $category;
    }
}

if (!function_exists('listPublicTeamStaff')) {
    /**
     * Active staff marked for Our Team / Management website pages.
     *
     * @return array<int, array<string, mixed>>
     */
    function listPublicTeamStaff(mysqli $conn, int $limit = 200): array
    {
        ensureStaffProfileSchema($conn);
        $limit = max(1, min(500, $limit));

        if (!facultyTableHasColumn($conn, 'show_on_website')) {
            return [];
        }

        $orderCol = facultyTableHasColumn($conn, 'display_order')
            ? 'CASE WHEN display_order > 0 THEN 0 ELSE 1 END ASC, display_order ASC,'
            : '';
        $sql = "SELECT * FROM faculty
                WHERE is_active = 1 AND show_on_website = 1
                ORDER BY {$orderCol} staff_category ASC, name ASC
                LIMIT {$limit}";
        $result = $conn->query($sql);
        if (!$result) {
            return [];
        }

        $items = [];
        while ($row = $result->fetch_assoc()) {
            $items[] = $row;
        }
        return $items;
    }
}

if (!function_exists('listPublicContactStaff')) {
    /**
     * Active staff marked as key contacts on the Contact page.
     *
     * @return array<int, array<string, mixed>>
     */
    function listPublicContactStaff(mysqli $conn, int $limit = 50): array
    {
        ensureStaffProfileSchema($conn);
        $limit = max(1, min(200, $limit));

        if (!facultyTableHasColumn($conn, 'show_on_contact')) {
            return [];
        }

        $orderCol = facultyTableHasColumn($conn, 'display_order')
            ? 'CASE WHEN display_order > 0 THEN 0 ELSE 1 END ASC, display_order ASC,'
            : '';
        $sql = "SELECT * FROM faculty
                WHERE is_active = 1 AND show_on_contact = 1
                ORDER BY {$orderCol} name ASC
                LIMIT {$limit}";
        $result = $conn->query($sql);
        if (!$result) {
            return [];
        }

        $items = [];
        while ($row = $result->fetch_assoc()) {
            $items[] = $row;
        }
        return $items;
    }
}

if (!function_exists('groupStaffByCategory')) {
    /**
     * @param array<int, array<string, mixed>> $staffList
     * @return array<string, array<int, array<string, mixed>>>
     */
    function groupStaffByCategory(array $staffList): array
    {
        $grouped = [];
        foreach (staffPublicDirectoryCategories() as $category) {
            $grouped[$category] = [];
        }

        foreach ($staffList as $staff) {
            $category = trim((string) ($staff['staff_category'] ?? ''));
            if ($category === '') {
                $category = 'Other';
            }
            if (!isset($grouped[$category])) {
                $grouped[$category] = [];
            }
            $grouped[$category][] = $staff;
        }

        foreach ($grouped as $category => $members) {
            if ($members === []) {
                unset($grouped[$category]);
            }
        }

        return $grouped;
    }
}

if (!function_exists('renderPublicStaffCard')) {
    /**
     * HTML card for public team / contact listings.
     *
     * @param array<string, mixed> $staff
     * @param array<string, mixed> $options
     */
    function renderPublicStaffCard(array $staff, array $options = []): string
    {
        $photo = staffPhotoUrl($staff);
        $name = htmlspecialchars((string) ($staff['name'] ?? ''), ENT_QUOTES, 'UTF-8');
        $designation = htmlspecialchars((string) ($staff['designation'] ?? ''), ENT_QUOTES, 'UTF-8');
        $department = htmlspecialchars((string) ($staff['department'] ?? ''), ENT_QUOTES, 'UTF-8');
        $email = trim((string) ($staff['email'] ?? ''));
        $phone = trim((string) ($staff['phone'] ?? ''));
        $bio = trim((string) ($staff['public_bio'] ?? ''));
        $category = htmlspecialchars((string) ($staff['staff_category'] ?? ''), ENT_QUOTES, 'UTF-8');
        $showCategory = !empty($options['show_category']);
        $compact = !empty($options['compact']);

        $html = '<div class="card h-100 border-0 shadow-sm public-staff-card">';
        $html .= '<div class="card-body ' . ($compact ? 'p-3' : 'p-4') . ' text-center">';
        if ($photo !== '') {
            $html .= '<img src="' . htmlspecialchars($photo, ENT_QUOTES, 'UTF-8') . '" alt="' . $name .
                '" class="public-staff-photo mb-3">';
        } else {
            $html .= '<div class="public-staff-photo-placeholder mb-3"><i class="fas fa-user"></i></div>';
        }
        $html .= '<h5 class="mb-1 public-staff-name">' . $name . '</h5>';
        if ($designation !== '') {
            $html .= '<div class="text-primary fw-semibold small mb-1">' . $designation . '</div>';
        }
        if ($department !== '') {
            $html .= '<div class="text-muted small mb-2">' . $department . '</div>';
        }
        if ($showCategory && $category !== '') {
            $html .= '<span class="badge bg-light text-dark border mb-2">' . $category . '</span>';
        }
        if ($bio !== '' && empty($options['hide_bio'])) {
            $html .= '<p class="text-muted small mt-2 mb-3">' . htmlspecialchars($bio, ENT_QUOTES, 'UTF-8') . '</p>';
        }
        $html .= '<div class="public-staff-contacts mt-auto">';
        if ($email !== '') {
            $html .= '<div class="small mb-1"><i class="fas fa-envelope me-1 text-primary"></i>' .
                '<a class="text-decoration-none" href="mailto:' . htmlspecialchars($email, ENT_QUOTES, 'UTF-8') . '">' .
                htmlspecialchars($email, ENT_QUOTES, 'UTF-8') . '</a></div>';
        }
        if ($phone !== '' && empty($options['hide_phone']) && empty($staff['hide_phone'])) {
            $tel = preg_replace('/\s+/', '', $phone);
            $html .= '<div class="small"><i class="fas fa-phone-alt me-1 text-primary"></i>' .
                '<a class="text-decoration-none" href="tel:' . htmlspecialchars((string) $tel, ENT_QUOTES, 'UTF-8') . '">' .
                htmlspecialchars($phone, ENT_QUOTES, 'UTF-8') . '</a></div>';
        }
        $html .= '</div></div></div>';

        return $html;
    }
}

if (!function_exists('publicStaffCardCss')) {
    function publicStaffCardCss(): string
    {
        return <<<'CSS'
.public-staff-card { transition: transform .2s ease, box-shadow .2s ease; }
.public-staff-card:hover { transform: translateY(-4px); box-shadow: 0 12px 28px rgba(15,23,42,.12) !important; }
.public-staff-photo {
    width: 120px; height: 120px; object-fit: cover; border-radius: 50%;
    border: 3px solid #e8eef7; box-shadow: 0 4px 12px rgba(15,23,42,.08);
}
.public-staff-photo-placeholder {
    width: 120px; height: 120px; margin-left: auto; margin-right: auto; border-radius: 50%;
    display: flex; align-items: center; justify-content: center;
    background: linear-gradient(135deg, #e8eef7, #f8fafc); color: #64748b; font-size: 2.4rem;
}
.public-staff-name { font-weight: 700; color: #0f172a; }
.public-staff-contacts a { color: inherit; word-break: break-word; }
.public-staff-card .card-body { display: flex; flex-direction: column; align-items: center; }
CSS;
    }
}
