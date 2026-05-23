<?php
include_once 'cors.php';
include_once 'config.php';

$data   = json_decode(file_get_contents("php://input"));
$action = isset($_GET['action']) ? $_GET['action'] : '';

// ─── Create Enrollment ────────────────────────────────────────────────
if ($action == 'create') {
    if (!empty($data->student_id) && !empty($data->course_id)) {
        try {
            $courseCheck = $conn->prepare(
                "SELECT course_id, course_type, license_code, description, duration_hours, fee
                 FROM course_table WHERE course_id = ? AND is_active = 1"
            );
            $courseCheck->execute([$data->course_id]);
            $courseRow = $courseCheck->fetch();

            if (!$courseRow) {
                http_response_code(404);
                echo json_encode(["message" => "Course not found or inactive."]);
                exit();
            }

            $paymentMethod = isset($data->payment_method) && !empty($data->payment_method)
                ? $data->payment_method
                : null;

            if ($paymentMethod !== null && !in_array($paymentMethod, ['Cash', 'GCash'])) {
                http_response_code(400);
                echo json_encode(["message" => "Invalid payment method. Only Cash and GCash are allowed."]);
                exit();
            }

            $stmt = $conn->prepare(
                "INSERT INTO enrollment_table SET
                 student_id        = :student_id,
                 course_id         = :course_id,
                 payment_method    = :payment_method,
                 payment_status    = 'Unpaid',
                 enrolled_status   = 'Pending',
                 progress_status   = 'Not Started',
                 accumulated_hours = 0,
                 date_registered   = CURDATE(),
                 enrollment_date   = CURDATE()"
            );
            $stmt->bindValue(':student_id',     $data->student_id,  PDO::PARAM_INT);
            $stmt->bindValue(':course_id',      $data->course_id,   PDO::PARAM_INT);
            $stmt->bindValue(':payment_method', $paymentMethod,
                             $paymentMethod === null ? PDO::PARAM_NULL : PDO::PARAM_STR);

            if ($stmt->execute()) {
                $enrollment_id = $conn->lastInsertId();

                // PDC enrollment: activate tdc_certificate and student_permit tracking
                if ($courseRow['course_type'] === 'PDC') {
                    $conn->prepare(
                        "UPDATE document_requirements
                         SET tdc_certificate_status = 'Pending',
                             student_permit_status  = 'Pending'
                         WHERE student_id = ?
                           AND tdc_certificate_status = 'N/A'"
                    )->execute([$data->student_id]);
                }

                http_response_code(201);
                echo json_encode([
                    "message"        => "Enrollment created.",
                    "id"             => $enrollment_id,
                    "enrollment_id"  => $enrollment_id,
                    "enrolled_status"=> "Pending",
                    "course_type"    => $courseRow['course_type'],
                    "course_name"    => $courseRow['description'],
                    "license_code"   => $courseRow['license_code'],
                    "duration_hours" => $courseRow['duration_hours'],
                    "fee"            => $courseRow['fee']
                ]);
            } else {
                http_response_code(503);
                echo json_encode(["message" => "Unable to create enrollment."]);
            }
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(["message" => "Database error: " . $e->getMessage()]);
        }
    } else {
        http_response_code(400);
        echo json_encode(["message" => "student_id and course_id are required."]);
    }

// ─── List All Enrollments for Student ────────────────────────────────
} elseif ($action == 'list') {
    $student_id = isset($_GET['student_id']) ? (int)$_GET['student_id'] : 0;
    if ($student_id > 0) {
        try {
            $stmt = $conn->prepare(
                "SELECT
                   e.enrollment_id,
                   e.student_id,
                   e.course_id,
                   e.approval_by_admin_id,
                   e.enrollment_date,
                   e.TDC_enrolled_at,
                   e.PDC_enrolled_at,
                   e.date_registered,
                   e.payment_status,
                   e.payment_method,
                   e.receipt AS receipt_image,
                   e.enrolled_status,
                   e.progress_status,
                   e.accumulated_hours,
                   e.completion_date,
                   c.course_type,
                   c.description    AS course_name,
                   c.license_code,
                   c.duration_hours AS course_duration,
                   c.fee
                 FROM enrollment_table e
                 LEFT JOIN course_table c ON e.course_id = c.course_id
                 WHERE e.student_id = ?
                 ORDER BY e.date_registered DESC, e.enrollment_id DESC"
            );
            $stmt->execute([$student_id]);
            echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(["message" => "Database error: " . $e->getMessage()]);
        }
    } else {
        http_response_code(400);
        echo json_encode(["message" => "Student ID required."]);
    }

// ─── Current / Latest Enrollment ─────────────────────────────────────
// Returns the most recent enrollment regardless of status so the frontend
// can render the correct dashboard state:
//   Pending   → waiting/review dashboard
//   Enrolled  → full dashboard
//   Rejected  → rejected state + Apply Again button
// A new Pending row always wins over an old Rejected row because we
// ORDER BY date_registered DESC, enrollment_id DESC.
} elseif ($action == 'current') {
    $student_id = isset($_GET['student_id']) ? (int)$_GET['student_id'] : 0;
    if ($student_id > 0) {
        try {
            // Step 1: most recent non-rejected enrollment
            $stmt = $conn->prepare(
                "SELECT
                   e.enrollment_id,
                   e.student_id,
                   e.course_id,
                   e.enrollment_date,
                   e.TDC_enrolled_at,
                   e.PDC_enrolled_at,
                   e.date_registered,
                   e.payment_status,
                   e.payment_method,
                   e.receipt AS receipt_image,
                   e.enrolled_status,
                   e.progress_status,
                   e.accumulated_hours,
                   e.completion_date,
                   c.course_type,
                   c.description    AS course_name,
                   c.license_code,
                   c.duration_hours AS course_duration,
                   c.fee
                 FROM enrollment_table e
                 LEFT JOIN course_table c ON e.course_id = c.course_id
                 WHERE e.student_id = ?
                   AND e.enrolled_status NOT IN ('Rejected', 'Dropped', 'Cancelled')
                 ORDER BY e.date_registered DESC, e.enrollment_id DESC
                 LIMIT 1"
            );
            $stmt->execute([$student_id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                // Step 2: fall back to most recent rejected enrollment
                $stmt2 = $conn->prepare(
                    "SELECT
                       e.enrollment_id,
                       e.student_id,
                       e.course_id,
                       e.enrollment_date,
                       e.TDC_enrolled_at,
                       e.PDC_enrolled_at,
                       e.date_registered,
                       e.payment_status,
                       e.payment_method,
                       e.receipt AS receipt_image,
                       e.enrolled_status,
                       e.progress_status,
                       e.accumulated_hours,
                       e.completion_date,
                       c.course_type,
                       c.description    AS course_name,
                       c.license_code,
                       c.duration_hours AS course_duration,
                       c.fee
                     FROM enrollment_table e
                     LEFT JOIN course_table c ON e.course_id = c.course_id
                     WHERE e.student_id = ?
                       AND e.enrolled_status = 'Rejected'
                     ORDER BY e.date_registered DESC, e.enrollment_id DESC
                     LIMIT 1"
                );
                $stmt2->execute([$student_id]);
                $row = $stmt2->fetch(PDO::FETCH_ASSOC);
            }

            if ($row) {
                echo json_encode($row);
            } else {
                http_response_code(404);
                echo json_encode(["message" => "No enrollment found."]);
            }
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(["message" => "Database error: " . $e->getMessage()]);
        }
    } else {
        http_response_code(400);
        echo json_encode(["message" => "Student ID required."]);
    }
}
?>
