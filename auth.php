<?php
include_once 'cors.php';
include_once 'config.php';

$json = file_get_contents("php://input");
$data = json_decode($json);
$action = isset($_GET['action']) ? $_GET['action'] : '';

// ─── Shared helper: fetch the most recent enrollment for a student ────
// Priority order:
//   1. Any non-rejected enrollment (Pending, Enrolled, Dropped, Cancelled) — most recent first
//   2. If ALL enrollments are rejected, return the most recent rejected one
//      so the frontend can show "Application Rejected + Apply Again"
// This ensures a new Pending application always supersedes an old Rejected one.
function fetchLatestEnrollment(PDO $conn, int $student_id): array {
    // Step 1: get the most recent non-rejected enrollment
    $stmt = $conn->prepare(
        "SELECT e.enrollment_id,
                e.enrolled_status,
                e.progress_status,
                e.payment_status,
                e.payment_method,
                e.receipt AS receipt_image,
                e.accumulated_hours,
                e.completion_date,
                e.enrollment_date,
                e.date_registered,
                c.course_type,
                c.description   AS course_name,
                c.license_code,
                c.duration_hours,
                c.fee
         FROM enrollment_table e
         JOIN course_table c ON e.course_id = c.course_id
         WHERE e.student_id = ?
           AND e.enrolled_status NOT IN ('Rejected', 'Dropped', 'Cancelled')
         ORDER BY e.date_registered DESC, e.enrollment_id DESC
         LIMIT 1"
    );
    $stmt->execute([$student_id]);
    if ($stmt->rowCount() > 0) {
        return $stmt->fetch();
    }

    // Step 2: no active enrollment — check for most recent rejected one
    // (so frontend can show "Apply Again" state)
    $stmt2 = $conn->prepare(
        "SELECT e.enrollment_id,
                e.enrolled_status,
                e.progress_status,
                e.payment_status,
                e.payment_method,
                e.receipt AS receipt_image,
                e.accumulated_hours,
                e.completion_date,
                e.enrollment_date,
                e.date_registered,
                c.course_type,
                c.description   AS course_name,
                c.license_code,
                c.duration_hours,
                c.fee
         FROM enrollment_table e
         JOIN course_table c ON e.course_id = c.course_id
         WHERE e.student_id = ?
           AND e.enrolled_status = 'Rejected'
         ORDER BY e.date_registered DESC, e.enrollment_id DESC
         LIMIT 1"
    );
    $stmt2->execute([$student_id]);
    if ($stmt2->rowCount() > 0) {
        return $stmt2->fetch();
    }

    return [];
}

// ─── Register ─────────────────────────────────────────────────────────
if ($action == 'register') {
    if (
        $data &&
        !empty($data->email) &&
        !empty($data->password) &&
        !empty($data->first_name) &&
        !empty($data->last_name)
    ) {
        try {
            $query = "SELECT student_id FROM student_table WHERE email = ?";
            $stmt  = $conn->prepare($query);
            $stmt->execute([$data->email]);
            if ($stmt->rowCount() > 0) {
                http_response_code(400);
                echo json_encode(["message" => "Email already exists."]);
                exit();
            }

            $query = "INSERT INTO student_table SET 
                first_name               = :first_name,
                middle_name              = :middle_name,
                last_name                = :last_name,
                email                    = :email,
                password                 = :password,
                date_of_birth            = :date_of_birth,
                sex                      = :sex,
                contact_number           = :contact_number,
                address                  = :address,
                marital_status           = :marital_status,
                emergency_person_name    = :emergency_person_name,
                emergency_person_contact = :emergency_person_contact,
                date_registered          = CURDATE()";

            $stmt          = $conn->prepare($query);
            $password_hash = hash('sha256', $data->password);

            $stmt->bindValue(':first_name',               $data->first_name);
            $stmt->bindValue(':middle_name',              isset($data->middle_name) ? $data->middle_name : null);
            $stmt->bindValue(':last_name',                $data->last_name);
            $stmt->bindValue(':email',                    $data->email);
            $stmt->bindValue(':password',                 $password_hash);
            $stmt->bindValue(':date_of_birth',            isset($data->date_of_birth) ? $data->date_of_birth : null);
            $stmt->bindValue(':sex',                      isset($data->sex) ? $data->sex : 'Male');
            $stmt->bindValue(':contact_number',           isset($data->contact_number) ? $data->contact_number : '');
            $stmt->bindValue(':address',                  isset($data->address) ? $data->address : '');
            $stmt->bindValue(':marital_status',           isset($data->marital_status) ? $data->marital_status : 'Single');
            $stmt->bindValue(':emergency_person_name',    isset($data->emergency_person_name) ? $data->emergency_person_name : null);
            $stmt->bindValue(':emergency_person_contact', isset($data->emergency_person_contact) ? $data->emergency_person_contact : null);

            if ($stmt->execute()) {
                $student_id = $conn->lastInsertId();

                $reqStmt = $conn->prepare(
                    "INSERT INTO document_requirements
                     (student_id, valid_id_status, birth_certificate_status,
                      medical_certificate_status, tdc_certificate_status, student_permit_status)
                     VALUES (?, 'Pending', 'Pending', 'Pending', 'N/A', 'N/A')"
                );
                $reqStmt->execute([$student_id]);

                http_response_code(201);
                echo json_encode(["message" => "User was created."]);
            } else {
                http_response_code(503);
                echo json_encode(["message" => "Unable to create user."]);
            }
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(["message" => "Database error: " . $e->getMessage()]);
        }
    } else {
        http_response_code(400);
        echo json_encode(["message" => "Incomplete data. Please fill all required fields."]);
    }

// ─── Login ────────────────────────────────────────────────────────────
} elseif ($action == 'login') {
    if ($data && !empty($data->email) && !empty($data->password)) {
        try {
            $query = "SELECT student_id, first_name, middle_name, last_name, email, password,
                             date_of_birth, sex, contact_number, address, marital_status,
                             emergency_person_name, emergency_person_contact,
                             date_registered, status
                      FROM student_table WHERE email = ? LIMIT 1";
            $stmt = $conn->prepare($query);
            $stmt->execute([$data->email]);

            if ($stmt->rowCount() > 0) {
                $row           = $stmt->fetch();

                // medcert_status removed from student_table — read from document_requirements
                $medStmt = $conn->prepare(
                    "SELECT medical_certificate_status AS medcert_status
                     FROM document_requirements WHERE student_id = ? LIMIT 1"
                );
                $medStmt->execute([$row['student_id']]);
                $medRow = $medStmt->fetch();
                $row['medcert_status'] = $medRow ? $medRow['medcert_status'] : null;

                $password_hash = hash('sha256', $data->password);

                if ($password_hash === $row['password']) {
                    $enrollRow = fetchLatestEnrollment($conn, (int)$row['student_id']);

                    if (!empty($enrollRow)) {
                        $row['enrollment_id']     = $enrollRow['enrollment_id'];
                        $row['enrolled_status']   = $enrollRow['enrolled_status'];
                        $row['progress_status']   = $enrollRow['progress_status'];
                        $row['payment_status']    = $enrollRow['payment_status'];
                        $row['payment_method']    = $enrollRow['payment_method'];
                        $row['receipt_image']           = $enrollRow['receipt_image'];
                        $row['accumulated_hours'] = $enrollRow['accumulated_hours'];
                        $row['completion_date']   = $enrollRow['completion_date'];
                        $row['course_type']       = $enrollRow['course_type'];
                        $row['course_name']       = $enrollRow['course_name'];
                        $row['license_code']      = $enrollRow['license_code'];
                        $row['duration_hours']    = $enrollRow['duration_hours'];
                        $row['fee']               = $enrollRow['fee'];
                    } else {
                        $row['enrollment_id']     = null;
                        $row['enrolled_status']   = null;
                        $row['progress_status']   = null;
                        $row['payment_status']    = null;
                        $row['payment_method']    = null;
                        $row['receipt_image']           = null;
                        $row['accumulated_hours'] = null;
                        $row['completion_date']   = null;
                        $row['course_type']       = null;
                        $row['course_name']       = null;
                        $row['license_code']      = null;
                        $row['duration_hours']    = null;
                        $row['fee']               = null;
                    }

                    unset($row['password']);
                    http_response_code(200);
                    echo json_encode(["message" => "Successful login.", "user" => $row]);
                } else {
                    http_response_code(401);
                    echo json_encode(["message" => "Login failed. Incorrect password."]);
                }
            } else {
                http_response_code(401);
                echo json_encode(["message" => "Login failed. Email not found."]);
            }
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(["message" => "Database error: " . $e->getMessage()]);
        }
    } else {
        http_response_code(400);
        echo json_encode(["message" => "Email and password are required."]);
    }

// ─── Me (session refresh) ─────────────────────────────────────────────
} elseif ($action == 'me') {
    $student_id = isset($_GET['student_id']) ? (int)$_GET['student_id'] : 0;
    if ($student_id > 0) {
        try {
            $query = "SELECT student_id, first_name, middle_name, last_name, email,
                             date_of_birth, sex, contact_number, address, marital_status,
                             emergency_person_name, emergency_person_contact,
                             date_registered, status
                      FROM student_table WHERE student_id = ?";
            $stmt = $conn->prepare($query);
            $stmt->execute([$student_id]);

            if ($stmt->rowCount() > 0) {
                $row       = $stmt->fetch();

                // medcert_status removed from student_table — read from document_requirements
                $medStmt = $conn->prepare(
                    "SELECT medical_certificate_status AS medcert_status
                     FROM document_requirements WHERE student_id = ? LIMIT 1"
                );
                $medStmt->execute([$student_id]);
                $medRow = $medStmt->fetch();
                $row['medcert_status'] = $medRow ? $medRow['medcert_status'] : null;

                $enrollRow = fetchLatestEnrollment($conn, $student_id);

                if (!empty($enrollRow)) {
                    $row['enrollment_id']     = $enrollRow['enrollment_id'];
                    $row['enrolled_status']   = $enrollRow['enrolled_status'];
                    $row['progress_status']   = $enrollRow['progress_status'];
                    $row['payment_status']    = $enrollRow['payment_status'];
                    $row['payment_method']    = $enrollRow['payment_method'];
                    $row['receipt_image']           = $enrollRow['receipt_image'];
                    $row['accumulated_hours'] = $enrollRow['accumulated_hours'];
                    $row['completion_date']   = $enrollRow['completion_date'];
                    $row['course_type']       = $enrollRow['course_type'];
                    $row['course_name']       = $enrollRow['course_name'];
                    $row['license_code']      = $enrollRow['license_code'];
                    $row['duration_hours']    = $enrollRow['duration_hours'];
                    $row['fee']               = $enrollRow['fee'];
                } else {
                    $row['enrollment_id']     = null;
                    $row['enrolled_status']   = null;
                    $row['progress_status']   = null;
                    $row['payment_status']    = null;
                    $row['payment_method']    = null;
                    $row['receipt_image']           = null;
                    $row['accumulated_hours'] = null;
                    $row['completion_date']   = null;
                    $row['course_type']       = null;
                    $row['course_name']       = null;
                    $row['license_code']      = null;
                    $row['duration_hours']    = null;
                    $row['fee']               = null;
                }

                unset($row['password']);
                http_response_code(200);
                echo json_encode($row);
            } else {
                http_response_code(404);
                echo json_encode(["message" => "Student not found."]);
            }
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(["message" => "Database error: " . $e->getMessage()]);
        }
    } else {
        http_response_code(401);
        echo json_encode(["message" => "Student ID required."]);
    }
}
?>
