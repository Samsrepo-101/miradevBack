<?php
/**
 * settings.php — School configuration and dropdown values
 *
 * NOTE: System images (logo, banner, course images) are handled by
 *       system_images.php which reads/writes the system_images table.
 *       Do NOT add image logic here.
 */
include_once 'cors.php';
include_once 'config.php';

$action = isset($_GET['action']) ? $_GET['action'] : '';

// ─── School Settings ──────────────────────────────────────────────────
// GET ?action=school
// Returns all setting_key/setting_value pairs where key starts with 'school_'
if ($action == 'school') {
    try {
        $stmt = $conn->prepare(
            "SELECT setting_key, setting_value
             FROM system_settings
             WHERE setting_key LIKE 'school_%'"
        );
        $stmt->execute();
        $settings = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $settings[$row['setting_key']] = $row['setting_value'];
        }
        http_response_code(200);
        echo json_encode($settings);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["message" => "Error: " . $e->getMessage()]);
    }

// ─── All Settings ─────────────────────────────────────────────────────
// GET ?action=all
// Returns every row in system_settings as { key: { value, category } }
} elseif ($action == 'all') {
    try {
        $stmt = $conn->prepare(
            "SELECT setting_key, setting_value, category
             FROM system_settings
             ORDER BY category, setting_key"
        );
        $stmt->execute();
        $settings = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $settings[$row['setting_key']] = [
                'value'    => $row['setting_value'],
                'category' => $row['category'],
            ];
        }
        http_response_code(200);
        echo json_encode($settings);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["message" => "Error: " . $e->getMessage()]);
    }

// ─── Dropdown Values ──────────────────────────────────────────────────
// GET ?action=dropdowns
// Returns all category='dropdown' rows split into arrays for <select> elements
// e.g. { "dropdown_sex": ["Male","Female"], ... }
} elseif ($action == 'dropdowns') {
    try {
        $stmt = $conn->prepare(
            "SELECT setting_key, setting_value
             FROM system_settings
             WHERE category = 'dropdown'"
        );
        $stmt->execute();
        $dropdowns = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $dropdowns[$row['setting_key']] = array_map('trim', explode(',', $row['setting_value']));
        }
        http_response_code(200);
        echo json_encode($dropdowns);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["message" => "Error: " . $e->getMessage()]);
    }

} else {
    http_response_code(400);
    echo json_encode(["message" => "Invalid action. Use: school, all, dropdowns."]);
}
?>
