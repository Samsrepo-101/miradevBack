<?php
include_once 'cors.php';
include_once 'config.php';

$json = file_get_contents("php://input");
$data = json_decode($json);
$action = isset($_GET['action']) ? $_GET['action'] : '';

// ─── Requirements Status ─────────────────────────────────────────────
if ($action == 'requirements') {
    $student_id = isset($_GET['student_id']) ? $_GET['student_id'] : '';
    if (empty($student_id)) {
        http_response_code(400);
        echo json_encode(["message" => "Student ID required."]);
        exit();
    }

    try {
        $query = "SELECT * FROM document_requirements WHERE student_id = ? LIMIT 1";
        $stmt  = $conn->prepare($query);
        $stmt->execute([$student_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            echo json_encode($row);
        } else {
            // Create default row — tdc/permit default to 'N/A' per schema ENUM
            $insertQuery = "INSERT INTO document_requirements
                            (student_id,
                             valid_id_status, birth_certificate_status, medical_certificate_status,
                             tdc_certificate_status, student_permit_status)
                            VALUES (?, 'Pending', 'Pending', 'Pending', 'N/A', 'N/A')";
            $insertStmt = $conn->prepare($insertQuery);
            $insertStmt->execute([$student_id]);

            $stmt->execute([$student_id]);
            echo json_encode($stmt->fetch(PDO::FETCH_ASSOC));
        }
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["message" => "Error: " . $e->getMessage()]);
    }

// ─── Notifications ────────────────────────────────────────────────────
} elseif ($action == 'notifications') {
    $student_id = isset($_GET['student_id']) ? $_GET['student_id'] : '';
    if (empty($student_id)) {
        http_response_code(400);
        echo json_encode(["message" => "Student ID required."]);
        exit();
    }

    try {
        // 1. Stored notifications from student_notifications table
        $query = "SELECT * FROM student_notifications
                  WHERE student_id = ?
                  ORDER BY created_at DESC LIMIT 50";
        $stmt = $conn->prepare($query);
        $stmt->execute([$student_id]);
        $notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $autoNotifications = [];

        // 2. Auto: certificate_ready — cert issued and has issuance date
        $certQuery = "SELECT
                        cert.certificate_id,
                        cert.cert_type,
                        cert.certificate_issuance_date AS cert_date,
                        c.description AS course_name
                      FROM certificate_table cert
                      JOIN enrollment_table e  ON cert.enrollment_id = e.enrollment_id
                      LEFT JOIN course_table c ON e.course_id = c.course_id
                      WHERE e.student_id = ?
                        AND cert.certificate_issuance_date IS NOT NULL
                        AND cert.cert_status = 'Issued'";
        $certStmt = $conn->prepare($certQuery);
        $certStmt->execute([$student_id]);
        foreach ($certStmt->fetchAll(PDO::FETCH_ASSOC) as $cert) {
            $label = $cert['course_name'] ?: $cert['cert_type'];
            $autoNotifications[] = [
                'notification_id'   => 'cert_' . $cert['certificate_id'],
                'student_id'        => $student_id,
                'notification_type' => 'certificate_ready',
                'message'           => 'Your ' . $label . ' certificate is ready for issuance.',
                'created_at'        => $cert['cert_date'],
                'is_read'           => 0,
                'auto_generated'    => true,
            ];
        }

        // 3. Auto: enrollment_approved — enrolled_status = 'Enrolled'
        $approvedQuery = "SELECT
                            e.enrollment_id,
                            e.enrollment_date,
                            c.description AS course_name,
                            c.course_type
                          FROM enrollment_table e
                          LEFT JOIN course_table c ON e.course_id = c.course_id
                          WHERE e.student_id = ?
                            AND e.enrolled_status = 'Enrolled'";
        $approvedStmt = $conn->prepare($approvedQuery);
        $approvedStmt->execute([$student_id]);
        foreach ($approvedStmt->fetchAll(PDO::FETCH_ASSOC) as $enroll) {
            $label = $enroll['course_name'] ?: $enroll['course_type'];
            $autoNotifications[] = [
                'notification_id'   => 'enroll_approved_' . $enroll['enrollment_id'],
                'student_id'        => $student_id,
                'notification_type' => 'enrollment_approved',
                'message'           => 'Your enrollment application has been approved. Welcome to ' . $label . '.',
                'created_at'        => $enroll['enrollment_date'],
                'is_read'           => 0,
                'auto_generated'    => true,
            ];
        }

        // 4. Auto: application_rejected — enrolled_status = 'Rejected'
        $rejectedQuery = "SELECT
                            e.enrollment_id,
                            e.last_updated,
                            c.description AS course_name,
                            c.course_type
                          FROM enrollment_table e
                          LEFT JOIN course_table c ON e.course_id = c.course_id
                          WHERE e.student_id = ?
                            AND e.enrolled_status = 'Rejected'";
        $rejectedStmt = $conn->prepare($rejectedQuery);
        $rejectedStmt->execute([$student_id]);
        foreach ($rejectedStmt->fetchAll(PDO::FETCH_ASSOC) as $enroll) {
            $label = $enroll['course_name'] ?: $enroll['course_type'];
            $autoNotifications[] = [
                'notification_id'   => 'enroll_rejected_' . $enroll['enrollment_id'],
                'student_id'        => $student_id,
                'notification_type' => 'application_rejected',
                'message'           => 'Your application had been rejected. Please contact the school for more information.',
                'created_at'        => $enroll['last_updated'],
                'is_read'           => 0,
                'auto_generated'    => true,
            ];
        }

        // Merge auto-generated first, then stored notifications
        echo json_encode(array_merge($autoNotifications, $notifications));
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["message" => "Error: " . $e->getMessage()]);
    }

// ─── Request Certificate ──────────────────────────────────────────────
} elseif ($action == 'request_certificate') {
    if (!$data || empty($data->student_id) || empty($data->enrollment_id)) {
        http_response_code(400);
        echo json_encode(["message" => "Student ID and Enrollment ID required."]);
        exit();
    }

    try {
        // Check if already requested
        $checkStmt = $conn->prepare(
            "SELECT request_id FROM certificate_request_table
             WHERE student_id = ? AND enrollment_id = ?"
        );
        $checkStmt->execute([$data->student_id, $data->enrollment_id]);
        if ($checkStmt->rowCount() > 0) {
            $existing = $checkStmt->fetch();
            http_response_code(200);
            echo json_encode(["message" => "Certificate already requested.", "request_id" => $existing['request_id']]);
            exit();
        }

        // Verify course is completed — enrollment_table has progress_status ENUM
        $verifyStmt = $conn->prepare(
            "SELECT progress_status, enrolled_status FROM enrollment_table
             WHERE enrollment_id = ? AND student_id = ?"
        );
        $verifyStmt->execute([$data->enrollment_id, $data->student_id]);
        $enrollment = $verifyStmt->fetch();

        if (!$enrollment) {
            http_response_code(404);
            echo json_encode(["message" => "Enrollment not found."]);
            exit();
        }

        if ($enrollment['enrolled_status'] === 'Rejected') {
            http_response_code(403);
            echo json_encode(["message" => "Your application had been rejected."]);
            exit();
        }

        if ($enrollment['progress_status'] !== 'Completed') {
            http_response_code(403);
            echo json_encode(["message" => "Course must be completed before requesting a certificate."]);
            exit();
        }

        $stmt = $conn->prepare(
            "INSERT INTO certificate_request_table
             (student_id, enrollment_id, request_reason, request_status, requested_at)
             VALUES (:student_id, :enrollment_id, :request_reason, 'Pending', NOW())"
        );
        $stmt->bindValue(':student_id',     $data->student_id);
        $stmt->bindValue(':enrollment_id',  $data->enrollment_id);
        $stmt->bindValue(':request_reason', isset($data->request_reason) ? $data->request_reason : 'Certificate request from student portal');

        if ($stmt->execute()) {
            http_response_code(201);
            echo json_encode(["message" => "Certificate request submitted successfully.", "request_id" => $conn->lastInsertId()]);
        } else {
            http_response_code(503);
            echo json_encode(["message" => "Unable to submit certificate request."]);
        }
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["message" => "Error: " . $e->getMessage()]);
    }

// ─── Get Certificate Requests ─────────────────────────────────────────
} elseif ($action == 'certificate_requests') {
    $student_id = isset($_GET['student_id']) ? $_GET['student_id'] : '';
    if (empty($student_id)) {
        http_response_code(400);
        echo json_encode(["message" => "Student ID required."]);
        exit();
    }

    try {
        $stmt = $conn->prepare(
            "SELECT * FROM certificate_request_table
             WHERE student_id = ? ORDER BY requested_at DESC"
        );
        $stmt->execute([$student_id]);
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["message" => "Error: " . $e->getMessage()]);
    }

// ─── Update Profile ───────────────────────────────────────────────────
} elseif ($action == 'update_profile') {
    if (!$data || empty($data->student_id)) {
        http_response_code(400);
        echo json_encode(["message" => "Student ID required."]);
        exit();
    }

    if (!empty($data->email) && !filter_var($data->email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(["message" => "Invalid email format."]);
        exit();
    }

    if (!empty($data->email)) {
        $emailCheck = $conn->prepare(
            "SELECT student_id FROM student_table WHERE email = ? AND student_id != ?"
        );
        $emailCheck->execute([$data->email, $data->student_id]);
        if ($emailCheck->rowCount() > 0) {
            http_response_code(400);
            echo json_encode(["message" => "Email is already taken by another student."]);
            exit();
        }
    }

    try {
        $stmt = $conn->prepare(
            "UPDATE student_table SET
               first_name               = :first_name,
               middle_name              = :middle_name,
               last_name                = :last_name,
               email                    = :email,
               contact_number           = :contact_number,
               address                  = :address
             WHERE student_id = :student_id"
        );
        $stmt->bindValue(':first_name',     $data->first_name);
        $stmt->bindValue(':middle_name',    isset($data->middle_name) ? $data->middle_name : null);
        $stmt->bindValue(':last_name',      $data->last_name);
        $stmt->bindValue(':email',          $data->email);
        $stmt->bindValue(':contact_number', isset($data->contact_number) ? $data->contact_number : '');
        $stmt->bindValue(':address',        isset($data->address) ? $data->address : '');
        $stmt->bindValue(':student_id',     $data->student_id);

        if ($stmt->execute()) {
            $fetchStmt = $conn->prepare(
                "SELECT student_id, first_name, middle_name, last_name, email,
                        date_of_birth, sex, contact_number, address, marital_status,
                        emergency_person_name, emergency_person_contact,
                        date_registered, status
                 FROM student_table WHERE student_id = ?"
            );
            $fetchStmt->execute([$data->student_id]);
            $updatedUser = $fetchStmt->fetch(PDO::FETCH_ASSOC);

            // medcert_status removed from student_table — read from document_requirements
            $medStmt = $conn->prepare(
                "SELECT medical_certificate_status AS medcert_status
                 FROM document_requirements WHERE student_id = ? LIMIT 1"
            );
            $medStmt->execute([$data->student_id]);
            $medRow = $medStmt->fetch();
            $updatedUser['medcert_status'] = $medRow ? $medRow['medcert_status'] : null;

            http_response_code(200);
            echo json_encode(["message" => "Profile updated successfully.", "user" => $updatedUser]);
        } else {
            http_response_code(503);
            echo json_encode(["message" => "Unable to update profile."]);
        }
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["message" => "Error: " . $e->getMessage()]);
    }

// ─── Update Password ──────────────────────────────────────────────────
} elseif ($action == 'update_password') {
    if (!$data || empty($data->student_id) || empty($data->current_password) || empty($data->new_password)) {
        http_response_code(400);
        echo json_encode(["message" => "Student ID, current password, and new password are required."]);
        exit();
    }

    try {
        $stmt = $conn->prepare("SELECT password FROM student_table WHERE student_id = ?");
        $stmt->execute([$data->student_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        // Schema uses SHA-256 hex
        if (!$row || hash('sha256', $data->current_password) !== $row['password']) {
            http_response_code(401);
            echo json_encode(["message" => "Current password is incorrect."]);
            exit();
        }

        $newHash    = hash('sha256', $data->new_password);
        $updateStmt = $conn->prepare("UPDATE student_table SET password = ? WHERE student_id = ?");

        if ($updateStmt->execute([$newHash, $data->student_id])) {
            http_response_code(200);
            echo json_encode(["message" => "Password updated successfully."]);
        } else {
            http_response_code(503);
            echo json_encode(["message" => "Unable to update password."]);
        }
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["message" => "Error: " . $e->getMessage()]);
    }

} else {
    http_response_code(400);
    echo json_encode(["message" => "Invalid action."]);
}
?>
