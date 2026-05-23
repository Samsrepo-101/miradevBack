<?php
include 'config.php';
try {
    $conn->exec("ALTER TABLE enrollment_table MODIFY payment_method ENUM('Cash','GCash') DEFAULT NULL");
    echo "Enum modified successfully.\n";
} catch (Exception $e) { 
    echo "Error: " . $e->getMessage() . "\n"; 
}
?>
