<?php
include_once 'cors.php';
include_once 'config.php';

$action = isset($_GET['action']) ? $_GET['action'] : '';

// ─── Document Upload ──────────────────────────────────────────────────
// POST ?action=upload
// Fields: student_id, document_type, file (multipart/form-data)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && $action == 'upload') {
    if (!isset($_POST['student_id']) || !isset($_POST['document_type'])) {
        http_response_code(400);
        echo json_encode(["message" => "student_id and document_type are required."]);
        exit();
    }

    $student_id    = $_POST['student_id'];
    $document_type = $_POST['document_type'];

    $allowed_types = ['valid_id', 'birth_certificate', 'medical_certificate', 'tdc_certificate', 'student_permit', 'receipt'];
    if (!in_array($document_type, $allowed_types)) {
        http_response_code(400);
        echo json_encode(["message" => "Invalid document type."]);
        exit();
    }

    // Accept file field named either 'file' or matching the document_type
    $fileKey = isset($_FILES['file']) ? 'file' : (isset($_FILES[$document_type]) ? $document_type : null);
    if ($fileKey === null || $_FILES[$fileKey]['error'] !== UPLOAD_ERR_OK) {
        http_response_code(400);
        echo json_encode(["message" => "No file uploaded or upload error."]);
        exit();
    }

    $file = $_FILES[$fileKey];
    $ext  = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'pdf'])) {
        http_response_code(400);
        echo json_encode(["message" => "Invalid file type. Only JPG, PNG, and PDF are allowed."]);
        exit();
    }

    if ($file['size'] > 5 * 1024 * 1024) {
        http_response_code(400);
        echo json_encode(["message" => "File too large. Maximum 5 MB."]);
        exit();
    }

    $filename    = $student_id . '_' . $document_type . '_' . time() . '.' . $ext;
    $target_dir  = "uploads/";
    $target_file = $target_dir . $filename;

    if (!is_dir($target_dir)) {
        mkdir($target_dir, 0777, true);
    }

    $enrollment_id = null;
    $payment_method = null;
    if ($document_type === 'receipt') {
        $payment_method = isset($_POST['payment_method']) && !empty($_POST['payment_method']) ? $_POST['payment_method'] : null;
        if ($payment_method !== null && !in_array($payment_method, ['Cash', 'GCash'])) {
            http_response_code(400);
            echo json_encode(["message" => "Invalid payment method. Only Cash and GCash are allowed."]);
            exit();
        }
        $enrollment_id = isset($_POST['enrollment_id']) && !empty($_POST['enrollment_id']) ? $_POST['enrollment_id'] : null;
        if (!$enrollment_id) {
            $stmt = $conn->prepare("SELECT enrollment_id FROM enrollment_table WHERE student_id = ? ORDER BY enrollment_id DESC LIMIT 1");
            $stmt->execute([$student_id]);
            if ($stmt->rowCount() > 0) {
                $enrollment_id = $stmt->fetchColumn();
            } else {
                http_response_code(404);
                echo json_encode(["message" => "No active enrollment found for this student."]);
                exit();
            }
        }
    }

    if (move_uploaded_file($file['tmp_name'], $target_file)) {
        try {
            if ($document_type === 'receipt') {
                $update = $conn->prepare(
                    "UPDATE enrollment_table
                     SET receipt        = ?,
                         payment_status = 'Partial',
                         payment_method = COALESCE(payment_method, ?)
                     WHERE enrollment_id = ? AND student_id = ?"
                );
                $update->execute([$filename, $payment_method, $enrollment_id, $student_id]);
            } else {
                $check = $conn->prepare("SELECT doc_req_id FROM document_requirements WHERE student_id = ?");
                $check->execute([$student_id]);

                $col        = $document_type;
                $col_status = $document_type . "_status";
                $col_date   = $document_type . "_date";

                if ($check->rowCount() > 0) {
                    $stmt = $conn->prepare(
                        "UPDATE document_requirements
                         SET {$col} = ?, {$col_status} = 'Pending', {$col_date} = CURDATE()
                         WHERE student_id = ?"
                    );
                    $stmt->execute([$target_file, $student_id]);
                } else {
                    $stmt = $conn->prepare(
                        "INSERT INTO document_requirements
                         (student_id, {$col}, {$col_status}, {$col_date})
                         VALUES (?, ?, 'Pending', CURDATE())"
                    );
                    $stmt->execute([$student_id, $target_file]);
                }
            }

            http_response_code(200);
            echo json_encode(["message" => "File uploaded successfully.", "file_path" => $target_file]);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(["message" => "Database error: " . $e->getMessage()]);
        }
    } else {
        http_response_code(500);
        echo json_encode(["message" => "Failed to save uploaded file."]);
    }

// ─── GCash / Payment Receipt Upload ──────────────────────────────────
// POST ?action=upload_receipt
// Fields: student_id, enrollment_id, payment_method (optional)
// File field: 'file' OR 'receipt' (both accepted)
// Saves to uploads/receipts/
// Updates:
//   enrollment_table.receipt          (VARCHAR 50 — filename only)
//   enrollment_table.payment_status   → 'Partial'
//   enrollment_table.payment_method   (if not already set)
//   document_requirements.tdc_payment_method / tdc_payment_date  (TDC courses)
//   document_requirements.pdc_payment_date                        (PDC courses)
} elseif ($_SERVER['REQUEST_METHOD'] == 'POST' && $action == 'upload_receipt') {
    if (!isset($_POST['student_id']) || !isset($_POST['enrollment_id'])) {
        http_response_code(400);
        echo json_encode(["message" => "student_id and enrollment_id are required."]);
        exit();
    }

    file_put_contents('uploads/debug.txt', date('Y-m-d H:i:s') . "\nPOST: " . print_r($_POST, true) . "\nFILES: " . print_r($_FILES, true) . "\n", FILE_APPEND);

    $student_id     = $_POST['student_id'];
    $enrollment_id  = $_POST['enrollment_id'];
    $payment_method = isset($_POST['payment_method']) && !empty($_POST['payment_method'])
        ? $_POST['payment_method']
        : null;

    if ($payment_method !== null && !in_array($payment_method, ['Cash', 'GCash'])) {
        http_response_code(400);
        echo json_encode(["message" => "Invalid payment method. Only Cash and GCash are allowed."]);
        exit();
    }

    // Accept file field named 'file' or 'receipt'
    $fileKey = null;
    if (isset($_FILES['file'])    && $_FILES['file']['error']    === UPLOAD_ERR_OK) $fileKey = 'file';
    if (isset($_FILES['receipt']) && $_FILES['receipt']['error'] === UPLOAD_ERR_OK) $fileKey = 'receipt';

    if ($fileKey === null) {
        http_response_code(400);
        echo json_encode(["message" => "No receipt file uploaded or upload error."]);
        exit();
    }

    $file = $_FILES[$fileKey];
    $ext  = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'pdf'])) {
        http_response_code(400);
        echo json_encode(["message" => "Invalid file type. Only JPG, PNG, and PDF are allowed."]);
        exit();
    }

    if ($file['size'] > 5 * 1024 * 1024) {
        http_response_code(400);
        echo json_encode(["message" => "File too large. Maximum 5 MB."]);
        exit();
    }

    $filename    = 'receipt_' . $student_id . '_' . $enrollment_id . '_' . time() . '.' . $ext;
    $target_dir  = "uploads/";
    $target_file = $target_dir . $filename;

    if (!is_dir($target_dir)) {
        mkdir($target_dir, 0777, true);
    }

    if (move_uploaded_file($file['tmp_name'], $target_file)) {
        try {
            // Verify enrollment belongs to this student; get course_type for payment tracking
            $verify = $conn->prepare(
                "SELECT e.enrollment_id, c.course_type
                 FROM enrollment_table e
                 JOIN course_table c ON e.course_id = c.course_id
                 WHERE e.enrollment_id = ? AND e.student_id = ?"
            );
            $verify->execute([$enrollment_id, $student_id]);
            if ($verify->rowCount() === 0) {
                http_response_code(403);
                echo json_encode(["message" => "Enrollment not found for this student."]);
                exit();
            }
            $enrollRow = $verify->fetch();

            // Store filename only — VARCHAR(50) cannot hold a full path
            // Use COALESCE so existing payment_method is not overwritten if already set
            $update = $conn->prepare(
                "UPDATE enrollment_table
                 SET receipt        = ?,
                     payment_status = 'Partial',
                     payment_method = COALESCE(payment_method, ?)
                 WHERE enrollment_id = ? AND student_id = ?"
            );
            $update->execute([$filename, $payment_method, $enrollment_id, $student_id]);

            // Update document_requirements payment tracking
            $docCheck = $conn->prepare(
                "SELECT doc_req_id FROM document_requirements WHERE student_id = ?"
            );
            $docCheck->execute([$student_id]);

            if ($docCheck->rowCount() > 0) {
                if ($enrollRow['course_type'] === 'TDC' && $payment_method !== null) {
                    // TDC: record payment method and date
                    $conn->prepare(
                        "UPDATE document_requirements
                         SET tdc_payment_method = ?, tdc_payment_date = CURDATE()
                         WHERE student_id = ?"
                    )->execute([$payment_method, $student_id]);
                } elseif ($enrollRow['course_type'] === 'PDC') {
                    // PDC: record payment date
                    $conn->prepare(
                        "UPDATE document_requirements
                         SET pdc_payment_date = CURDATE()
                         WHERE student_id = ?"
                    )->execute([$student_id]);
                }
            }

            http_response_code(200);
            echo json_encode([
                "message"        => "Receipt uploaded successfully.",
                "file_path"      => $target_file,
                "receipt_image"  => $target_file,
                "enrollment_id"  => $enrollment_id,
                "payment_method" => $payment_method
            ]);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(["message" => "Database error: " . $e->getMessage()]);
        }
    } else {
        http_response_code(500);
        echo json_encode(["message" => "Failed to save receipt file."]);
    }

} else {
    http_response_code(400);
    echo json_encode(["message" => "Invalid request."]);
}
?>
