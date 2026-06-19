<?php
/**
 * Enterprise Admin Users Filter API v3.0.0
 * 
 * Supports ALL enterprise filter parameters:
 * - search: Name, email, phone
 * - role: All roles / specific role
 * - status: active / inactive / suspended
 * - approval: approved / pending / rejected
 * - transfer_status: has_active / no_active / completed
 * - region: Single region ID or name
 * - regions[]: Multiple region IDs
 * - phase: Single phase name
 * - phases[]: Multiple phase names
 * - grade: Single grade
 * - grades[]: Multiple grades
 * - subject: Single subject name
 * - subjects[]: Multiple subject names
 * - school: School name search
 * - date_from: Registration start date (YYYY-MM-DD)
 * - date_to: Registration end date (YYYY-MM-DD)
 * - page: Page number (default 1)
 * - limit: Items per page (default 25, max 100)
 * 
 * Returns: JSON with users array, total count, pagination info
 */

// CRITICAL: Suppress ALL output until we're ready
ob_start();

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Access-Control-Allow-Origin: *');

function sendJsonResponse($data, $httpCode = 200) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($httpCode);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// Shutdown handler for fatal errors
register_shutdown_function(function() {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        sendJsonResponse([
            'success' => false,
            'message' => 'A fatal PHP error occurred: ' . $error['message'],
            'file' => basename($error['file']),
            'line' => $error['line']
        ], 500);
    }
});

try {
    require_once __DIR__ . '/../../config.php';
    require_once __DIR__ . '/../../includes/Auth.php';
} catch (Exception $e) {
    sendJsonResponse(['success' => false, 'message' => 'Failed to load dependencies: ' . $e->getMessage()], 500);
}

// Clear buffer and set headers again
while (ob_get_level() > 0) {
    ob_end_clean();
}
header('Content-Type: application/json; charset=utf-8');

// Auth check
if (!Auth::check()) {
    sendJsonResponse(['success' => false, 'message' => 'Unauthorized'], 401);
}

$currentUser = Auth::user();
if (!in_array($currentUser['role'], ['admin', 'sales_admin', 'super_admin'])) {
    sendJsonResponse(['success' => false, 'message' => 'Admin access required'], 403);
}

/**
 * v3.0.1: Detect whether a column actually exists on a table.
 * The profiles schema differs between deployments (some have current_school as a
 * VARCHAR, others only current_school_id; grades_taught / subjects_taught /
 * primary_teaching_phase may or may not exist). Referencing a missing column in a
 * query throws a fatal SQL error, which previously made EVERY filter return zero.
 * We guard every optional column behind this check.
 */
function colExists($pdo, $table, $column) {
    static $cache = [];
    $key = "{$table}.{$column}";
    if (!array_key_exists($key, $cache)) {
        try {
            $stmt = $pdo->prepare("
                SELECT COUNT(*) FROM information_schema.columns
                WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?
            ");
            $stmt->execute([$table, $column]);
            $cache[$key] = ((int)$stmt->fetchColumn()) > 0;
        } catch (Exception $e) {
            $cache[$key] = false;
        }
    }
    return $cache[$key];
}

try {
    global $pdo;
    
    // v3.0.1: Resolve which optional profile columns exist on THIS database
    $hasCurrentSchoolText   = colExists($pdo, 'profiles', 'current_school');
    $hasCurrentSchoolId     = colExists($pdo, 'profiles', 'current_school_id');
    $hasPrimaryPhase        = colExists($pdo, 'profiles', 'primary_teaching_phase');
    $hasTeachingPhases      = colExists($pdo, 'profiles', 'teaching_phases');
    $hasGradesTaught        = colExists($pdo, 'profiles', 'grades_taught');
    $hasTeachingGrades      = colExists($pdo, 'profiles', 'teaching_grades');
    $hasSubjectsTaught      = colExists($pdo, 'profiles', 'subjects_taught');
    
    // Parse all filter parameters
    $page = max(1, (int)($_GET['page'] ?? 1));
    $limit = min(100, max(1, (int)($_GET['limit'] ?? 25)));
    $offset = ($page - 1) * $limit;
    
    // Basic filters
    $search = trim($_GET['search'] ?? '');
    $roleFilter = $_GET['role'] ?? '';
    $statusFilter = $_GET['status'] ?? '';
    $approvalFilter = $_GET['approval'] ?? '';
    $transferFilter = $_GET['transfer_status'] ?? '';
    
    // Location filters
    $regionFilter = $_GET['region'] ?? '';
    $regionFilters = !empty($_GET['regions']) ? (is_array($_GET['regions']) ? $_GET['regions'] : explode(',', $_GET['regions'])) : [];
    
    // Educational filters
    $phaseFilter = $_GET['phase'] ?? '';
    $phaseFilters = !empty($_GET['phases']) ? (is_array($_GET['phases']) ? $_GET['phases'] : explode(',', $_GET['phases'])) : [];
    
    $gradeFilter = $_GET['grade'] ?? '';
    $gradeFilters = !empty($_GET['grades']) ? (is_array($_GET['grades']) ? $_GET['grades'] : explode(',', $_GET['grades'])) : [];
    
    $subjectFilter = $_GET['subject'] ?? '';
    $subjectFilters = !empty($_GET['subjects']) ? (is_array($_GET['subjects']) ? $_GET['subjects'] : explode(',', $_GET['subjects'])) : [];
    
    // Other filters
    $schoolFilter = $_GET['school'] ?? '';
    $dateFrom = $_GET['date_from'] ?? '';
    $dateTo = $_GET['date_to'] ?? '';
    
    // Build WHERE clause
    $whereConditions = ["u.role NOT IN ('admin', 'super_admin')"];
    $params = [];
    
    // Search filter
    if (!empty($search)) {
        $whereConditions[] = "(u.name LIKE ? OR u.email LIKE ? OR u.phone LIKE ?)";
        $searchTerm = "%{$search}%";
        $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm]);
    }
    
    // Role filter
    if (!empty($roleFilter)) {
        $whereConditions[] = "u.role = ?";
        $params[] = $roleFilter;
    }
    
    // Status filter
    if (!empty($statusFilter)) {
        $whereConditions[] = "u.status = ?";
        $params[] = $statusFilter;
    }
    
    // Approval filter
    if (!empty($approvalFilter)) {
        $whereConditions[] = "u.approval_status = ?";
        $params[] = $approvalFilter;
    }
    
    // Transfer status filter
    if (!empty($transferFilter)) {
        if ($transferFilter === 'has_active') {
            $whereConditions[] = "EXISTS (SELECT 1 FROM transfer_requests tr WHERE tr.user_id = u.id AND tr.status = 'active')";
        } elseif ($transferFilter === 'no_active') {
            $whereConditions[] = "NOT EXISTS (SELECT 1 FROM transfer_requests tr WHERE tr.user_id = u.id AND tr.status = 'active')";
        } elseif ($transferFilter === 'completed') {
            $whereConditions[] = "EXISTS (SELECT 1 FROM transfer_requests tr WHERE tr.user_id = u.id AND tr.status = 'completed')";
        }
    }
    
    // Region filter(s)
    $allRegions = !empty($regionFilters) ? $regionFilters : (!empty($regionFilter) ? [$regionFilter] : []);
    if (!empty($allRegions)) {
        $regionConditions = [];
        foreach ($allRegions as $region) {
            $region = trim($region);
            if (empty($region)) continue;
            
            if (is_numeric($region)) {
                $regionConditions[] = "(
                    EXISTS (SELECT 1 FROM transfer_requests tr WHERE tr.user_id = u.id AND tr.status = 'active' AND (tr.current_region_id = ? OR tr.desired_region_id = ?))
                )";
                $params[] = $region;
                $params[] = $region;
            } else {
                $regionConditions[] = "(
                    EXISTS (SELECT 1 FROM transfer_requests tr 
                            JOIN regions r ON tr.current_region_id = r.id OR tr.desired_region_id = r.id
                            WHERE tr.user_id = u.id AND tr.status = 'active' AND r.name LIKE ?)
                )";
                $params[] = '%' . $region . '%';
            }
        }
        if (!empty($regionConditions)) {
            $whereConditions[] = "(" . implode(' OR ', $regionConditions) . ")";
        }
    }
    
    // Phase filter(s)
    $allPhases = !empty($phaseFilters) ? $phaseFilters : (!empty($phaseFilter) ? [$phaseFilter] : []);
    if (!empty($allPhases)) {
        $phaseConditions = [];
        foreach ($allPhases as $phase) {
            $phase = trim($phase);
            if (empty($phase)) continue;
            
            $phaseParts = ["EXISTS (SELECT 1 FROM user_phase_assignments upa WHERE upa.user_id = u.id AND upa.phase = ?)"];
            $phaseConditionParams = [$phase];
            if ($hasPrimaryPhase) {
                $phaseParts[] = "EXISTS (SELECT 1 FROM profiles p WHERE p.user_id = u.id AND p.primary_teaching_phase = ?)";
                $phaseConditionParams[] = $phase;
            }
            if ($hasTeachingPhases) {
                $phaseParts[] = "EXISTS (SELECT 1 FROM profiles p WHERE p.user_id = u.id AND p.teaching_phases LIKE ?)";
                $phaseConditionParams[] = '%"' . $phase . '"%';
            }
            $phaseConditions[] = "(" . implode(' OR ', $phaseParts) . ")";
            $params = array_merge($params, $phaseConditionParams);
        }
        if (!empty($phaseConditions)) {
            $whereConditions[] = "(" . implode(' OR ', $phaseConditions) . ")";
        }
    }
    
    // Grade filter(s)
    $allGrades = !empty($gradeFilters) ? $gradeFilters : (!empty($gradeFilter) ? [$gradeFilter] : []);
    if (!empty($allGrades)) {
        $gradeConditions = [];
        foreach ($allGrades as $grade) {
            $grade = trim($grade);
            if (empty($grade)) continue;
            
            $gradeNum = preg_replace('/\D/', '', $grade);
            $gradeParts = ["EXISTS (SELECT 1 FROM user_grades ug WHERE ug.user_id = u.id AND (ug.grade_level = ? OR ug.grade_level = ?))"];
            $gradeConditionParams = [$grade, $gradeNum];
            if ($hasGradesTaught) {
                $gradeParts[] = "EXISTS (SELECT 1 FROM profiles p WHERE p.user_id = u.id AND p.grades_taught LIKE ?)";
                $gradeConditionParams[] = '%' . $grade . '%';
            }
            if ($hasTeachingGrades) {
                $gradeParts[] = "EXISTS (SELECT 1 FROM profiles p WHERE p.user_id = u.id AND p.teaching_grades LIKE ?)";
                $gradeConditionParams[] = '%"' . $grade . '"%';
            }
            $gradeConditions[] = "(" . implode(' OR ', $gradeParts) . ")";
            $params = array_merge($params, $gradeConditionParams);
        }
        if (!empty($gradeConditions)) {
            $whereConditions[] = "(" . implode(' OR ', $gradeConditions) . ")";
        }
    }
    
    // Subject filter(s)
    $allSubjects = !empty($subjectFilters) ? $subjectFilters : (!empty($subjectFilter) ? [$subjectFilter] : []);
    if (!empty($allSubjects)) {
        $subjectConditions = [];
        foreach ($allSubjects as $subject) {
            $subject = trim($subject);
            if (empty($subject)) continue;
            
            // user_subjects may store either a subject_id (FK to subjects) or a
            // denormalized subject_name; cover both so the filter never silently misses.
            $subjectParts = [
                "EXISTS (SELECT 1 FROM user_subjects us JOIN subjects s ON us.subject_id = s.id WHERE us.user_id = u.id AND s.name LIKE ?)"
            ];
            $subjectConditionParams = ['%' . $subject . '%'];
            if (colExists($pdo, 'user_subjects', 'subject_name')) {
                $subjectParts[] = "EXISTS (SELECT 1 FROM user_subjects us WHERE us.user_id = u.id AND us.subject_name LIKE ?)";
                $subjectConditionParams[] = '%' . $subject . '%';
            }
            if ($hasSubjectsTaught) {
                $subjectParts[] = "EXISTS (SELECT 1 FROM profiles p WHERE p.user_id = u.id AND p.subjects_taught LIKE ?)";
                $subjectConditionParams[] = '%' . $subject . '%';
            }
            $subjectConditions[] = "(" . implode(' OR ', $subjectParts) . ")";
            $params = array_merge($params, $subjectConditionParams);
        }
        if (!empty($subjectConditions)) {
            $whereConditions[] = "(" . implode(' OR ', $subjectConditions) . ")";
        }
    }
    
    // School filter
    // v3.0.1: Resolve the school name through the authoritative schools table via
    // current_school_id (on profiles AND users), and also match the optional
    // profiles.current_school text column when it exists. The previous version only
    // queried profiles.current_school, which is empty/missing on most deployments, so
    // the filter always returned zero.
    if (!empty($schoolFilter)) {
        $schoolLike = '%' . $schoolFilter . '%';
        $schoolParts = [];
        $schoolParams = [];
        if ($hasCurrentSchoolId) {
            $schoolParts[] = "EXISTS (SELECT 1 FROM profiles p JOIN schools s ON p.current_school_id = s.id WHERE p.user_id = u.id AND s.name LIKE ?)";
            $schoolParams[] = $schoolLike;
        }
        if (colExists($pdo, 'users', 'current_school_id')) {
            $schoolParts[] = "EXISTS (SELECT 1 FROM schools s WHERE s.id = u.current_school_id AND s.name LIKE ?)";
            $schoolParams[] = $schoolLike;
        }
        if ($hasCurrentSchoolText) {
            $schoolParts[] = "EXISTS (SELECT 1 FROM profiles p WHERE p.user_id = u.id AND p.current_school LIKE ?)";
            $schoolParams[] = $schoolLike;
        }
        // Also match the school recorded on the user's transfer requests.
        $schoolParts[] = "EXISTS (SELECT 1 FROM transfer_requests tr JOIN schools s ON tr.current_school_id = s.id WHERE tr.user_id = u.id AND s.name LIKE ?)";
        $schoolParams[] = $schoolLike;

        if (!empty($schoolParts)) {
            $whereConditions[] = "(" . implode(' OR ', $schoolParts) . ")";
            $params = array_merge($params, $schoolParams);
        }
    }
    
    // Date range filter
    if (!empty($dateFrom)) {
        $whereConditions[] = "DATE(u.created_at) >= ?";
        $params[] = $dateFrom;
    }
    if (!empty($dateTo)) {
        $whereConditions[] = "DATE(u.created_at) <= ?";
        $params[] = $dateTo;
    }
    
    $whereSQL = implode(' AND ', $whereConditions);
    
    // Get total count
    $countStmt = $pdo->prepare("SELECT COUNT(DISTINCT u.id) as cnt FROM users u WHERE $whereSQL");
    $countStmt->execute($params);
    $totalUsers = (int)($countStmt->fetch()['cnt'] ?? 0);
    $totalPages = ceil($totalUsers / $limit);
    
    // v3.0.1: Build the current-school SELECT defensively. Prefer the authoritative
    // schools table (via current_school_id), fall back to the optional text column.
    // Referencing a non-existent column here used to crash the WHOLE query, which is
    // why every filter returned zero on deployments without profiles.current_school.
    $schoolNameParts = [];
    if ($hasCurrentSchoolId) {
        $schoolNameParts[] = "(SELECT s.name FROM profiles p JOIN schools s ON p.current_school_id = s.id WHERE p.user_id = u.id LIMIT 1)";
    }
    if (colExists($pdo, 'users', 'current_school_id')) {
        $schoolNameParts[] = "(SELECT s.name FROM schools s WHERE s.id = u.current_school_id LIMIT 1)";
    }
    if ($hasCurrentSchoolText) {
        $schoolNameParts[] = "(SELECT p.current_school FROM profiles p WHERE p.user_id = u.id LIMIT 1)";
    }
    $currentSchoolSelect = empty($schoolNameParts)
        ? "NULL as current_school"
        : "COALESCE(" . implode(', ', $schoolNameParts) . ") as current_school";
    
    $primaryPhaseSelect = $hasPrimaryPhase
        ? "(SELECT p.primary_teaching_phase FROM profiles p WHERE p.user_id = u.id LIMIT 1) as primary_phase"
        : "(SELECT upa.phase FROM user_phase_assignments upa WHERE upa.user_id = u.id ORDER BY upa.is_primary_assignment DESC LIMIT 1) as primary_phase";
    
    // Get users with additional data
    $stmt = $pdo->prepare("
        SELECT 
            u.id, 
            u.name, 
            u.email, 
            u.phone, 
            u.role, 
            u.status, 
            u.approval_status, 
            u.selected_package,
            u.created_at, 
            u.last_login,
            (SELECT COUNT(*) FROM transfer_requests tr WHERE tr.user_id = u.id AND tr.status = 'active') as active_transfers_count,
            {$currentSchoolSelect},
            {$primaryPhaseSelect},
            (SELECT GROUP_CONCAT(DISTINCT r.name) 
             FROM transfer_requests tr 
             JOIN regions r ON tr.current_region_id = r.id 
             WHERE tr.user_id = u.id AND tr.status = 'active') as current_regions,
            (SELECT GROUP_CONCAT(DISTINCT r.name) 
             FROM transfer_requests tr 
             JOIN regions r ON tr.desired_region_id = r.id 
             WHERE tr.user_id = u.id AND tr.status = 'active') as desired_regions
        FROM users u
        WHERE $whereSQL 
        ORDER BY u.created_at DESC 
        LIMIT ? OFFSET ?
    ");
    $stmt->execute(array_merge($params, [$limit, $offset]));
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Format response
    foreach ($users as &$user) {
        $user['role_formatted'] = ucwords(str_replace('_', ' ', $user['role']));
        $user['status_formatted'] = ucfirst($user['status']);
        $user['approval_formatted'] = ucfirst($user['approval_status']);
        $user['has_active_transfer'] = (int)$user['active_transfers_count'] > 0;
        $user['registered_date'] = date('M j, Y', strtotime($user['created_at']));
        $user['last_login_formatted'] = $user['last_login'] ? date('M j, Y H:i', strtotime($user['last_login'])) : 'Never';
    }
    
    sendJsonResponse([
        'success' => true,
        'data' => $users,
        'pagination' => [
            'page' => $page,
            'limit' => $limit,
            'total' => $totalUsers,
            'total_pages' => $totalPages,
            'has_more' => $page < $totalPages
        ],
        'filters_applied' => [
            'search' => $search ?: null,
            'role' => $roleFilter ?: null,
            'status' => $statusFilter ?: null,
            'approval' => $approvalFilter ?: null,
            'transfer_status' => $transferFilter ?: null,
            'regions' => !empty($allRegions) ? $allRegions : null,
            'phases' => !empty($allPhases) ? $allPhases : null,
            'grades' => !empty($allGrades) ? $allGrades : null,
            'subjects' => !empty($allSubjects) ? $allSubjects : null,
            'school' => $schoolFilter ?: null,
            'date_from' => $dateFrom ?: null,
            'date_to' => $dateTo ?: null
        ],
        'query_time' => microtime(true) - $_SERVER['REQUEST_TIME_FLOAT']
    ]);
    
} catch (PDOException $e) {
    error_log("Enterprise filter API DB error: " . $e->getMessage());
    sendJsonResponse([
        'success' => false,
        'message' => 'Database error: ' . $e->getMessage(),
        'sql_state' => $e->errorInfo[0] ?? 'Unknown'
    ], 500);
} catch (Exception $e) {
    error_log("Enterprise filter API error: " . $e->getMessage());
    sendJsonResponse([
        'success' => false,
        'message' => 'Server error: ' . $e->getMessage()
    ], 500);
}
