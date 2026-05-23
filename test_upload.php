<?php
include 'config.php';
// Insert fake enrollment
$conn->exec("INSERT INTO student_table (first_name, last_name, email, password) VALUES ('Test', 'User', 'test@test.com', 'pass')");
$student_id = $conn->lastInsertId();

$conn->exec("INSERT INTO course_table (description, fee) VALUES ('Test Course', 1000)");
$course_id = $conn->lastInsertId();

$conn->exec("INSERT INTO enrollment_table (student_id, course_id, payment_status, enrolled_status) VALUES ($student_id, $course_id, 'Unpaid', 'Pending')");
$enrollment_id = $conn->lastInsertId();

// Now simulate upload_document.php
$target_file = 'uploads/receipt_test.jpg';
$payment_method = 'GCash';

$update = $conn->prepare(
    "UPDATE enrollment_table
     SET receipt        = ?,
         payment_status = 'Paid',
         payment_method = COALESCE(payment_method, ?)
     WHERE enrollment_id = ? AND student_id = ?"
);
$update->execute([$target_file, $payment_method, $enrollment_id, $student_id]);

$stmt = $conn->query("SELECT receipt, payment_status, payment_method FROM enrollment_table WHERE enrollment_id = $enrollment_id");
print_r($stmt->fetch());

// Cleanup
$conn->exec("DELETE FROM enrollment_table WHERE enrollment_id = $enrollment_id");
$conn->exec("DELETE FROM course_table WHERE course_id = $course_id");
$conn->exec("DELETE FROM student_table WHERE student_id = $student_id");
?>
