<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
$user = scms_require_auth();

// Example page: dashboard.php
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard | SCMS</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <style>
        body { margin: 0; font-family: system-ui, sans-serif; background: #f8fafc; }
        .scms-main-content { margin-left: 240px; padding: 2rem; }
        @media (max-width: 768px) { .scms-main-content { margin-left: 60px; } }
    </style>
</head>
<body>
    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="scms-main-content">
        <h1>Dashboard</h1>
        <p>Welcome, <?= scms_escape($user['first_name'] . ' ' . $user['last_name']) ?>!</p>
    </main>
</body>
</html>
