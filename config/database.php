<?php
declare(strict_types=1);

function scms_database(): PDO
{
    static $connection = null;

    if (!$connection instanceof PDO) {
        $hostSetting = getenv('SCMS_DB_HOST');
        $usernameSetting = getenv('SCMS_DB_USER');
        $passwordSetting = getenv('SCMS_DB_PASSWORD');
        $host = $hostSetting !== false && $hostSetting !== '' ? $hostSetting : '127.0.0.1';
        $database = 'scms';
        $username = $usernameSetting !== false ? $usernameSetting : null;
        $password = $passwordSetting !== false ? $passwordSetting : null;
        if ($username === false || $password === false || $username === '') {
            throw new RuntimeException('Set SCMS_DB_USER and SCMS_DB_PASSWORD for the SCMS database connection.');
        }
        if (!is_string($host) || !is_string($username) || !is_string($password) || $username === '') {
            throw new RuntimeException('The SCMS database credentials are not configured correctly.');
        }

        $dsn = sprintf(
            'mysql:host=%s;dbname=%s;charset=utf8mb4',
            $host,
            $database
        );

        $connection = new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);
    }

    scms_run_migrations();

    return $connection;
}

function scms_run_migrations(): void
{
    static $complete = false;
    if ($complete) {
        return;
    }

    $hostSetting = getenv('SCMS_DB_HOST');
    $migrationUser = getenv('SCMS_MIGRATION_DB_USER');
    $migrationPassword = getenv('SCMS_MIGRATION_DB_PASSWORD');
    $host = $hostSetting !== false && $hostSetting !== '' ? $hostSetting : '127.0.0.1';

    if ($migrationUser === false || $migrationPassword === false || $migrationUser === '') {
        throw new RuntimeException('Set SCMS_MIGRATION_DB_USER and SCMS_MIGRATION_DB_PASSWORD to run database migrations.');
    }

    $dsn = sprintf('mysql:host=%s;dbname=scms;charset=utf8mb4', $host);
    $database = new PDO($dsn, $migrationUser, $migrationPassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 10,
    ]);
    $lockName = 'scms_schema_migrations';
    $lock = $database->prepare('SELECT GET_LOCK(:lock_name, 10)');
    $lock->execute(['lock_name' => $lockName]);

    if ((int) $lock->fetchColumn() !== 1) {
        throw new RuntimeException('Could not acquire the database migration lock.');
    }

    try {
        $database->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version VARCHAR(190) NOT NULL,
                applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (version)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        $migrationDirectory = __DIR__ . '/../database/migrations';
        $migrationFiles = glob($migrationDirectory . '/*.sql');
        if ($migrationFiles === false) {
            throw new RuntimeException('Could not read database migrations.');
        }
        sort($migrationFiles, SORT_STRING);

        $applied = $database->query('SELECT version FROM schema_migrations')
            ->fetchAll(PDO::FETCH_COLUMN);
        $appliedVersions = array_fill_keys($applied, true);

        foreach ($migrationFiles as $migrationFile) {
            $version = basename($migrationFile);
            if (!preg_match('/^\d{3}_[a-z0-9_]+\.sql$/', $version)) {
                throw new RuntimeException('Invalid database migration filename: ' . $version);
            }
            if (isset($appliedVersions[$version])) {
                continue;
            }

            $sql = file_get_contents($migrationFile);
            if ($sql === false || trim($sql) === '') {
                throw new RuntimeException('Database migration is empty or unreadable: ' . $version);
            }

            $database->exec($sql);
            $record = $database->prepare('INSERT INTO schema_migrations (version) VALUES (:version)');
            $record->execute(['version' => $version]);
            $appliedVersions[$version] = true;
        }
    } finally {
        $release = $database->prepare('SELECT RELEASE_LOCK(:lock_name)');
        $release->execute(['lock_name' => $lockName]);
    }

    $complete = true;
}
