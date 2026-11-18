<?php
require_once __DIR__ . '/config/database.php';
try {
    $pdo = scms_database();
    echo "DB Connected successfully!\n";
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    echo "Tables in DB:\n" . implode(", ", $tables) . "\n";
    
    // Check columns of staff_registrations if it exists
    if (in_array('staff_registrations', $tables)) {
        echo "\nColumns in staff_registrations:\n";
        $cols = $pdo->query('DESCRIBE staff_registrations')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($cols as $c) {
            echo " - {$c['Field']} ({$c['Type']})\n";
        }
    } else {
        echo "\nstaff_registrations TABLE DOES NOT EXIST!\n";
    }
} catch (Throwable $e) {
    echo "DB Error: " . $e->getMessage() . "\n";
}