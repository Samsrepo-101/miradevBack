<?php
// Test script to invoke the API directly
include 'config.php';

// Insert fake enrollment
$conn->exec("INSERT INTO student_table (first_name, last_name, email, password) VALUES ('TestAPI', 'User', 'api@test.com', 'pass')");
$student_id = $conn->lastInsertId();

$conn->exec("INSERT INTO course_table (description, fee) VALUES ('Test API Course', 1000)");
$course_id = $conn->lastInsertId();

$conn->exec("INSERT INTO enrollment_table (student_id, course_id, payment_status, enrolled_status) VALUES ($student_id, $course_id, 'Unpaid', 'Pending')");
$enrollment_id = $conn->lastInsertId();

// Create a dummy file
file_put_contents('dummy.jpg', 'fake image content');

// Prepare the multipart request
$cfile = new CURLFile('dummy.jpg', 'image/jpeg', 'dummy.jpg');
$post = [
    'student_id' => $student_id,
    'enrollment_id' => $enrollment_id,
    'payment_method' => 'GCash',
    'receipt' => $cfile
];

$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, "http://localhost/miradeweb-api/upload_document.php?action=upload_receipt");
curl_setopt($ch, CURLOPT_POST, 1);
curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
$response = curl_exec($ch);
curl_close($ch);

echo "API Response:\n" . $response . "\n\n";

$stmt = $conn->query("SELECT receipt, payment_status, payment_method FROM enrollment_table WHERE enrollment_id = $enrollment_id");
print_r($stmt->fetch(PDO::FETCH_ASSOC));

// Cleanup
unlink('dummy.jpg');
$conn->exec("DELETE FROM enrollment_table WHERE enrollment_id = $enrollment_id");
$conn->exec("DELETE FROM course_table WHERE course_id = $course_id");
$conn->exec("DELETE FROM student_table WHERE student_id = $student_id");
?>
