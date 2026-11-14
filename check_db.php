<?php
require_once 'C:/xampp/htdocs/SCMS/config/database.php';
try {
    $pdo = scms_database();
    echo "DB connected successfully\n";
    
    $stmt = $pdo->query('DESCRIBE card_templates');
    echo "card_templates structure:\n";
    foreach ($stmt->fetchAll() as $row) {
        echo "  " . $row['Field'] . " " . $row['Type'] . " " . $row['Null'] . " " . $row['Key'] . " " . ($row['Default'] ?? 'NULL') . "\n";
    }
    
    $stmt = $pdo->query('DESCRIBE schools');
    echo "\nschools structure:\n";
    foreach ($stmt->fetchAll() as $row) {
        echo "  " . $row['Field'] . " " . $row['Type'] . " " . $row['Null'] . " " . $row['Key'] . " " . ($row['Default'] ?? 'NULL') . "\n";
    }
    
    $stmt = $pdo->query('DESCRIBE staff_members');
    echo "\nstaff_members structure:\n";
    foreach ($stmt->fetchAll() as $row) {
        echo "  " . $row['Field'] . " " . $row['Type'] . " " . $row['Null'] . " " . $row['Key'] . " " . ($row['Default'] ?? 'NULL') . "\n";
    }
    
} catch (Throwable $e) {
    echo "Error: " . $e->getMessage() . "\n";
}