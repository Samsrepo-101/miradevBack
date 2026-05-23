<?php
include_once 'cors.php';
include_once 'config.php';

$action = isset($_GET['action']) ? $_GET['action'] : '';

if ($action == 'list') {
    try {
        $stmt = $conn->prepare(
            "SELECT course_id, course_type, license_code, description,
                    duration_hours, fee, is_active
             FROM course_table
             WHERE is_active = 1
             ORDER BY course_id ASC"
        );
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