<?php
include_once 'cors.php';
include_once 'config.php';

$action     = isset($_GET['action'])     ? $_GET['action']     : '';
$student_id = isset($_GET['student_id']) ? $_GET['student_id'] : '';

if (empty($student_id)) {
    http_response_code(400);
    echo json_encode(["message" => "Student ID required."]);
    exit();
}

// ─── Attendance ───────────────────────────────────────────────────────
// GET ?action=attendance&student_id=X[&enrollment_id=Y]
if ($action == 'attendance') {
    $enrollment_id = isset($_GET['enrollment_id']) ? (int)$_GET['enrollment_id'] : null;

    try {
        // Guard: if enrollment is Rejected, return empty array with context
        if ($enrollment_id) {
            $statusCheck = $conn->prepare(
                "SELECT enrolled_status, progress_status
                 FROM enrollment_table
                 WHERE enrollment_id = ? AND student_id = ?"
            );
            $statusCheck->execute([$enrollment_id, $student_id]);
            $statusRow = $statusCheck->fetch();
            if ($statusRow && $statusRow['enrolled_status'] === 'Rejected') {
                echo json_encode([
                    "records"          => [],
                    "enrollment_status" => "Rejected",
                    "progress_status"  => $statusRow['progress_status'],
                    "message"          => "Your application had been rejected."
                ]);
                exit();
            }
        }

        // admin_table has full_name as a single column (NOT split into first/last)
        $whereClause = $enrollment_id
            ? "WHERE a.enrollment_id = ? AND e.student_id = ?"
            : "WHERE e.student_id = ? AND e.enrolled_status != 'Rejected'";

        $query = "SELECT
                    a.attendance_id,
                    a.enrollment_id,
                    a.training_day,
                    a.session_date,
                    a.session_type,
                    a.hours,
                    a.time_in,
                    a.time_out,
                    a.venue,
                    IFNULL(CONCAT(v.plate_number, ' - ', v.brand, ' ', v.model), '-') AS vehicle_used,
                    a.weather_condition,
                    a.score,
                    a.status,
                    a.remarks,
                    a.date_added,
                    adm.full_name       AS instructor_name,
                    e.enrolled_status,
                    e.progress_status
                  FROM attendance_table a
                  JOIN enrollment_table e   ON a.enrollment_id = e.enrollment_id
                  LEFT JOIN admin_table adm ON a.instructor_id = adm.admin_id
                  LEFT JOIN vehicle_table v ON a.vehicle_id = v.vehicle_id
                  {$whereClause}
                  ORDER BY a.session_date DESC";

        $stmt = $conn->prepare($query);
        if ($enrollment_id) {
            $stmt->execute([$enrollment_id, $student_id]);
        } else {
            $stmt->execute([$student_id]);
        }
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["message" => "Database error: " . $e->getMessage()]);
    }

// ─── Progress ─────────────────────────────────────────────────────────
// GET ?action=progress&student_id=X[&enrollment_id=Y]
} elseif ($action == 'progress') {
    $enrollment_id = isset($_GET['enrollment_id']) ? (int)$_GET['enrollment_id'] : null;

    try {
        $baseSelect = "SELECT
                        e.enrollment_id,
                        e.enrolled_status,
                        e.progress_status,
                        e.accumulated_hours,
                        COALESCE(c.duration_hours, 0)                           AS total_hours,
                        c.course_type,
                        c.description                                           AS course_name,
                        COUNT(a.attendance_id)                                  AS total_sessions,
                        COALESCE(SUM(CASE WHEN a.status = 'Present' THEN 1 ELSE 0 END), 0)
                                                                                AS completed_sessions,
                        CASE
                            WHEN e.enrolled_status = 'Rejected'                THEN 0
                            WHEN COALESCE(c.duration_hours, 0) = 0             THEN 0
                            ELSE ROUND((e.accumulated_hours / c.duration_hours) * 100, 2)
                        END                                                     AS progress_percentage
                      FROM enrollment_table e
                      LEFT JOIN course_table c    ON e.course_id = c.course_id
                      LEFT JOIN attendance_table a ON a.enrollment_id = e.enrollment_id";

        if ($enrollment_id) {
            $query = $baseSelect . "
                      WHERE e.enrollment_id = ? AND e.student_id = ?
                      GROUP BY e.enrollment_id, e.enrolled_status, e.progress_status,
                               e.accumulated_hours, c.duration_hours, c.course_type, c.description";
            $stmt = $conn->prepare($query);
            $stmt->execute([$enrollment_id, $student_id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                // If rejected, zero out progress data
                if ($row['enrolled_status'] === 'Rejected') {
                    $row['total_sessions']      = 0;
                    $row['completed_sessions']  = 0;
                    $row['progress_percentage'] = 0;
                    $row['accumulated_hours']   = 0;
                    $row['rejection_message']   = "Your application had been rejected.";
                }
                echo json_encode($row);
            } else {
                http_response_code(404);
                echo json_encode(["message" => "Enrollment not found."]);
            }
        } else {
            $query = $baseSelect . "
                      WHERE e.student_id = ?
                      GROUP BY e.enrollment_id, e.enrolled_status, e.progress_status,
                               e.accumulated_hours, c.duration_hours, c.course_type, c.description
                      ORDER BY e.date_registered DESC";
            $stmt = $conn->prepare($query);
            $stmt->execute([$student_id]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Zero out progress for rejected enrollments
            foreach ($rows as &$row) {
                if ($row['enrolled_status'] === 'Rejected') {
                    $row['total_sessions']      = 0;
                    $row['completed_sessions']  = 0;
                    $row['progress_percentage'] = 0;
                    $row['accumulated_hours']   = 0;
                    $row['rejection_message']   = "Your application had been rejected.";
                }
            }
            unset($row);
            echo json_encode($rows);
        }
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["message" => "Database error: " . $e->getMessage()]);
    }

// ─── Certificates ─────────────────────────────────────────────────────
// GET ?action=certificates&student_id=X
} elseif ($action == 'certificates') {
    try {
        $query = "SELECT
                    cert.certificate_id,
                    cert.enrollment_id,
                    cert.cert_type,
                    cert.cert_status,
                    cert.cert_number,
                    cert.certificate_issuance_date,
                    cert.student_permit_code,
                    cert.permit_issue_date,
                    cert.expiry_date,
                    cert.is_released,
                    cert.release_date,
                    cert.release_mode,
                    cert.remarks,
                    c.course_type,
                    c.description   AS course_name,
                    c.license_code
                  FROM certificate_table cert
                  JOIN enrollment_table e   ON cert.enrollment_id = e.enrollment_id
                  LEFT JOIN course_table c  ON e.course_id = c.course_id
                  WHERE e.student_id = ?
                  ORDER BY cert.certificate_issuance_date DESC";
        $stmt = $conn->prepare($query);
        $stmt->execute([$student_id]);
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["message" => "Database error: " . $e->getMessage()]);
    }

// ─── Courses (catalogue) ──────────────────────────────────────────────
// GET ?action=courses&student_id=X  (student_id not used but required by global guard)
} elseif ($action == 'courses') {
    try {
        $query = "SELECT
                    course_id,
                    course_type,
                    description AS course_name,
                    license_code,
                    duration_hours,
                    fee
                  FROM course_table
                  WHERE is_active = 1
                  ORDER BY course_type ASC, fee ASC";
        $stmt = $conn->prepare($query);
        $stmt->execute();
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["message" => "Database error: " . $e->getMessage()]);
    }

} else {
    http_response_code(400);
    echo json_encode(["message" => "Invalid action."]);
}
?>
