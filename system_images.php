<?php
/**
 * system_images.php
 *
 * Handles binary image storage and retrieval from the system_images table.
 *
 * Table schema:
 *   image_key   VARCHAR(50)  PK  — e.g. school_logo, homepage_banner
 *   image_data  LONGBLOB         — raw binary image bytes
 *   image_type  VARCHAR(20)      — MIME type e.g. image/png, image/jpeg
 *   updated_at  DATETIME         — auto-updated
 *
 * Endpoints:
 *   GET  ?action=get&key=school_logo          → serve image as binary (browser-ready)
 *   GET  ?action=list                         → return all keys + metadata (no binary)
 *   POST ?action=upload  (multipart)          → upload/replace an image by key
 *   GET  ?action=urls                         → return all keys as API URL strings
 *                                               for frontend <img src="..."> usage
 */

include_once 'cors.php';
include_once 'config.php';

$action = isset($_GET['action']) ? $_GET['action'] : '';

// Valid image keys — matches what the frontend/admin expects
$validKeys = [
    'school_logo',
    'school_banner',
    'homepage_banner',
    'course_image_tdc',
    'course_image_pdc',
];

// ─── Serve a single image as binary ──────────────────────────────────
// GET ?action=get&key=school_logo
// Returns the raw image bytes with the correct Content-Type header.
// Frontend uses this as <img src="http://localhost/miradeweb-api/system_images.php?action=get&key=school_logo">
if ($action === 'get') {
    $key = isset($_GET['key']) ? trim($_GET['key']) : '';

    if (empty($key) || !in_array($key, $validKeys)) {
        http_response_code(400);
        // Override Content-Type set by cors.php for this binary response
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(["message" => "Invalid or missing image key."]);
        exit();
    }

    try {
        $stmt = $conn->prepare(
            "SELECT image_data, image_type FROM system_images WHERE image_key = ?"
        );
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || empty($row['image_data'])) {
            http_response_code(404);
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(["message" => "Image not found."]);
            exit();
        }

        // Serve as binary — override the JSON Content-Type from cors.php
        $mimeType = !empty($row['image_type']) ? $row['image_type'] : 'image/jpeg';
        header('Content-Type: ' . $mimeType);
        header('Cache-Control: public, max-age=86400'); // cache 24 h
        echo $row['image_data'];
        exit();

    } catch (PDOException $e) {
        http_response_code(500);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(["message" => "Database error: " . $e->getMessage()]);
        exit();
    }

// ─── List all image keys + metadata (no binary) ───────────────────────
// GET ?action=list
// Returns: [ { image_key, image_type, updated_at, has_image } ]
} elseif ($action === 'list') {
    try {
        $stmt = $conn->prepare(
            "SELECT image_key,
                    image_type,
                    updated_at,
                    CASE WHEN image_data IS NOT NULL THEN 1 ELSE 0 END AS has_image
             FROM system_images
             ORDER BY image_key"
        );
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Build a keyed map and fill missing valid keys with null entries
        $result = [];
        foreach ($rows as $row) {
            $result[$row['image_key']] = [
                'image_key'  => $row['image_key'],
                'image_type' => $row['image_type'],
                'updated_at' => $row['updated_at'],
                'has_image'  => (bool)$row['has_image'],
                'url'        => (bool)$row['has_image']
                    ? 'system_images.php?action=get&key=' . urlencode($row['image_key'])
                    : null,
            ];
        }

        foreach ($validKeys as $key) {
            if (!isset($result[$key])) {
                $result[$key] = [
                    'image_key'  => $key,
                    'image_type' => null,
                    'updated_at' => null,
                    'has_image'  => false,
                    'url'        => null,
                ];
            }
        }

        http_response_code(200);
        echo json_encode($result);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["message" => "Database error: " . $e->getMessage()]);
    }

// ─── Return URL map for all images ───────────────────────────────────
// GET ?action=urls
// Returns: { school_logo: "system_images.php?action=get&key=school_logo", ... }
// Frontend uses these as <img src> values.
// Keys with no image stored return null.
} elseif ($action === 'urls') {
    try {
        $placeholders = implode(',', array_fill(0, count($validKeys), '?'));
        $stmt = $conn->prepare(
            "SELECT image_key,
                    CASE WHEN image_data IS NOT NULL THEN 1 ELSE 0 END AS has_image
             FROM system_images
             WHERE image_key IN ({$placeholders})"
        );
        $stmt->execute($validKeys);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $urls = [];
        foreach ($rows as $row) {
            $urls[$row['image_key']] = (bool)$row['has_image']
                ? 'system_images.php?action=get&key=' . urlencode($row['image_key'])
                : null;
        }

        // Fill missing keys with null
        foreach ($validKeys as $key) {
            if (!array_key_exists($key, $urls)) {
                $urls[$key] = null;
            }
        }

        http_response_code(200);
        echo json_encode($urls);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["message" => "Database error: " . $e->getMessage()]);
    }

// ─── Upload / replace an image ────────────────────────────────────────
// POST ?action=upload  (multipart/form-data)
// Fields: key (string), file (image file)
// Allowed keys: school_logo, school_banner, homepage_banner,
//               course_image_tdc, course_image_pdc
// Allowed types: jpg, jpeg, png, gif, webp
// Max size: 5 MB
// Uses INSERT ... ON DUPLICATE KEY UPDATE — safe to call multiple times.
} elseif ($action === 'upload' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['key']) || empty($_POST['key'])) {
        http_response_code(400);
        echo json_encode(["message" => "Image key is required."]);
        exit();
    }

    $key = trim($_POST['key']);
    if (!in_array($key, $validKeys)) {
        http_response_code(400);
        echo json_encode(["message" => "Invalid image key. Allowed: " . implode(', ', $validKeys)]);
        exit();
    }

    // Accept file field named 'file' or matching the key name
    $fileKey = null;
    if (isset($_FILES['file'])  && $_FILES['file']['error']  === UPLOAD_ERR_OK) $fileKey = 'file';
    if (isset($_FILES[$key])    && $_FILES[$key]['error']    === UPLOAD_ERR_OK) $fileKey = $key;

    if ($fileKey === null) {
        http_response_code(400);
        echo json_encode(["message" => "No file uploaded or upload error."]);
        exit();
    }

    $file     = $_FILES[$fileKey];
    $ext      = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $mimeMap  = [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
    ];

    if (!array_key_exists($ext, $mimeMap)) {
        http_response_code(400);
        echo json_encode(["message" => "Invalid file type. Allowed: JPG, PNG, GIF, WEBP."]);
        exit();
    }

    if ($file['size'] > 5 * 1024 * 1024) {
        http_response_code(400);
        echo json_encode(["message" => "File too large. Maximum 5 MB."]);
        exit();
    }

    // Read binary content
    $imageData = file_get_contents($file['tmp_name']);
    if ($imageData === false) {
        http_response_code(500);
        echo json_encode(["message" => "Failed to read uploaded file."]);
        exit();
    }

    $mimeType = $mimeMap[$ext];

    try {
        // INSERT or UPDATE — image_key is the PK
        $stmt = $conn->prepare(
            "INSERT INTO system_images (image_key, image_data, image_type)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE
               image_data = VALUES(image_data),
               image_type = VALUES(image_type)"
        );
        $stmt->bindValue(1, $key,       PDO::PARAM_STR);
        $stmt->bindValue(2, $imageData, PDO::PARAM_LOB);
        $stmt->bindValue(3, $mimeType,  PDO::PARAM_STR);
        $stmt->execute();

        http_response_code(200);
        echo json_encode([
            "message"    => "Image uploaded successfully.",
            "image_key"  => $key,
            "image_type" => $mimeType,
            "url"        => "system_images.php?action=get&key=" . urlencode($key),
        ]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["message" => "Database error: " . $e->getMessage()]);
    }

} else {
    http_response_code(400);
    echo json_encode(["message" => "Invalid action. Use: get, list, urls, upload."]);
}
?>
