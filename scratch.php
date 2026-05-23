<?php
include 'config.php';
$stmt = $conn->query("SELECT count(*) FROM enrollment_table WHERE payment_method = 'Bank Transfer'");
print_r($stmt->fetch());
?>
