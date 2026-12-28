<?php
/**
 * Student ID Generation Helper
 * NIELIT Bhubaneswar Student Management System
 * 
 * Generates unique student IDs in format: NIELITYYYY#####
 * Example: NIELIT202600001
 */

/**
 * Generate next student ID for a course
 * 
 * @param int $course_id The course ID
 * @param mysqli $conn Database connection
 * @return string|null Generated student ID or null on error
 */
function generateStudentID($course_id, $conn) {
    $stmt = $conn->prepare("SELECT id FROM courses WHERE id = ?");
    $stmt->bind_param("i", $course_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $course = $result->fetch_assoc();
    $stmt->close();

    if (!$course) {
        error_log("Course not found for ID: $course_id");
        return null;
    }

    if (!function_exists('generateGlobalStudentID')) {
        require_once __DIR__ . '/multi_course_helper.php';
    }

    return generateGlobalStudentID($conn);
}

/**
 * Validate student ID format
 * 
 * @param string $student_id The student ID to validate
 * @return bool True if valid, false otherwise
 */
function validateStudentID($student_id) {
    $student_id = strtoupper(trim((string) $student_id));
    // New sequential IDs: NIELIT202600001. Older slash IDs remain valid for existing students.
    return preg_match('/^NIELIT\d{4}\d{5,}$/', $student_id) === 1
        || preg_match('/^NIELIT\/\d{4}\/[A-Z0-9]{1,10}\/\d{4,6}$/', $student_id) === 1;
}

/**
 * Parse student ID into components
 * 
 * @param string $student_id The student ID to parse
 * @return array|null Array with components or null if invalid
 */
function parseStudentID($student_id) {
    $student_id = strtoupper(trim((string) $student_id));
    if (!validateStudentID($student_id)) {
        return null;
    }

    if (preg_match('/^NIELIT(\d{4})(\d{5,})$/', $student_id, $match)) {
        return [
            'institute' => 'NIELIT',
            'year' => $match[1],
            'course_abbreviation' => '',
            'sequence' => $match[2]
        ];
    }
    
    $parts = explode('/', $student_id);
    
    return [
        'institute' => $parts[0],
        'year' => $parts[1],
        'course_abbreviation' => $parts[2],
        'sequence' => $parts[3]
    ];
}

/**
 * Get student count for a course in current year
 * 
 * @param int $course_id The course ID
 * @param mysqli $conn Database connection
 * @return int Number of students
 */
function getStudentCountForCourse($course_id, $conn) {
    // Get course abbreviation
    $stmt = $conn->prepare("SELECT course_abbreviation FROM courses WHERE id = ?");
    $stmt->bind_param("i", $course_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $course = $result->fetch_assoc();
    
    if (!$course || empty($course['course_abbreviation'])) {
        return 0;
    }
    
    $abbreviation = strtoupper($course['course_abbreviation']);
    $year = date('Y');
    $prefix = "NIELIT/{$year}/{$abbreviation}/%";
    
    $stmt = $conn->prepare("SELECT COUNT(*) as count FROM students WHERE student_id LIKE ?");
    $stmt->bind_param("s", $prefix);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result->fetch_assoc();
    
    return intval($row['count']);
}

/**
 * Check if student ID already exists
 * 
 * @param string $student_id The student ID to check
 * @param mysqli $conn Database connection
 * @return bool True if exists, false otherwise
 */
function studentIDExists($student_id, $conn) {
    $stmt = $conn->prepare("SELECT id FROM students WHERE student_id = ?");
    $stmt->bind_param("s", $student_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    return $result->num_rows > 0;
}

/**
 * Get next available student ID (with retry logic)
 * 
 * @param int $course_id The course ID
 * @param mysqli $conn Database connection
 * @param int $max_retries Maximum number of retries
 * @return string|null Generated student ID or null on error
 */
function getNextStudentID($course_id, $conn, $max_retries = 5) {
    if (!function_exists('getNextGlobalStudentID')) {
        require_once __DIR__ . '/multi_course_helper.php';
    }

    $student_id = getNextGlobalStudentID($conn, $max_retries);
    if ($student_id === null) {
        error_log("Failed to generate unique student ID after $max_retries attempts");
    }
    return $student_id;
}

/**
 * Format student ID for display
 * 
 * @param string $student_id The student ID
 * @return string Formatted student ID with HTML
 */
function formatStudentIDDisplay($student_id) {
    if (!validateStudentID($student_id)) {
        return htmlspecialchars($student_id);
    }
    
    $parts = parseStudentID($student_id);
    if (($parts['course_abbreviation'] ?? '') === '') {
        return '<span class="student-id-display">' . htmlspecialchars($student_id) . '</span>';
    }
    
    return sprintf(
        '<span class="student-id-display">' .
        '<span class="institute">%s</span>/' .
        '<span class="year">%s</span>/' .
        '<span class="course">%s</span>/' .
        '<span class="sequence">%s</span>' .
        '</span>',
        htmlspecialchars($parts['institute']),
        htmlspecialchars($parts['year']),
        htmlspecialchars($parts['course_abbreviation']),
        htmlspecialchars($parts['sequence'])
    );
}

/**
 * Get statistics for student IDs
 * 
 * @param mysqli $conn Database connection
 * @return array Statistics array
 */
function getStudentIDStatistics($conn) {
    $year = date('Y');
    
    // Total students this year
    $stmt = $conn->prepare("SELECT COUNT(*) as count FROM students WHERE student_id LIKE ? OR student_id LIKE ?");
    $pattern = "NIELIT/{$year}/%";
    $compactPattern = "NIELIT{$year}%";
    $stmt->bind_param("ss", $pattern, $compactPattern);
    $stmt->execute();
    $result = $stmt->get_result();
    $total_this_year = $result->fetch_assoc()['count'];
    
    // Students per course this year
    $stmt = $conn->query("
        SELECT 
            c.course_name,
            c.course_abbreviation,
            COUNT(s.id) as student_count
        FROM courses c
        LEFT JOIN students s ON s.course_id = c.id 
            AND (s.student_id LIKE 'NIELIT/{$year}/%' OR s.student_id LIKE 'NIELIT{$year}%')
        WHERE c.course_abbreviation IS NOT NULL
        GROUP BY c.id
        ORDER BY student_count DESC
    ");
    
    $courses = [];
    while ($row = $stmt->fetch_assoc()) {
        $courses[] = $row;
    }
    
    return [
        'total_this_year' => $total_this_year,
        'courses' => $courses,
        'year' => $year
    ];
}
?>
