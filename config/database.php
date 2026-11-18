<?php
declare(strict_types=1);

/**
 * Return a PDO connection to the SCMS MySQL database.
 *
 * Uses environment variables when available, otherwise falls back to the
 * typical XAMPP defaults (host=127.0.0.1, user=root, empty password).
 */
function scms_database(): PDO
{
    static $connection = null;

    if ($connection instanceof PDO) {
        return $connection;
    }

    // Load from environment – fallback to XAMPP defaults if not set.
    $hostSetting = getenv('SCMS_DB_HOST');
    $usernameSetting = getenv('SCMS_DB_USER');
    $passwordSetting = getenv('SCMS_DB_PASSWORD');

    $host = ($hostSetting !== false && $hostSetting !== '') ? $hostSetting : '127.0.0.1';
    $database = 'scms'; // you can change this if your DB name differs
    $username = ($usernameSetting !== false && $usernameSetting !== '') ? $usernameSetting : 'root';
    $password = ($passwordSetting !== false) ? $passwordSetting : '';

    // Basic sanity check – still allow empty password (common for local XAMPP).
    if (!is_string($host) || !is_string($username) || !is_string($password)) {
        throw new RuntimeException('The SCMS database credentials are not configured correctly.');
    }

    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=utf8mb4',
        $host,
        $database
    );

    $connection = new PDO(
        $dsn,
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 30,
        ]
    );

    // Run any pending migrations (no‑op if already up‑to‑date).
    scms_run_migrations();

    return $connection;
}

/**
 * Run pending database migrations.
 */
function scms_run_migrations(): void
{
    static $complete = false;
    if ($complete) {
        return;
    }

    $hostSetting = getenv('SCMS_DB_HOST');
    $migrationUser = getenv('SCMS_MIGRATION_DB_USER');
    $migrationPassword = getenv('SCMS_MIGRATION_DB_PASSWORD');
    $host = ($hostSetting !== false && $hostSetting !== '') ? $hostSetting : '127.0.0.1';

    if ($migrationUser === false || $migrationUser === '') {
        $usernameSetting = getenv('SCMS_DB_USER');
        $migrationUser = ($usernameSetting !== false && $usernameSetting !== '') ? $usernameSetting : 'root';
    }
    if ($migrationPassword === false) {
        $passwordSetting = getenv('SCMS_DB_PASSWORD');
        $migrationPassword = ($passwordSetting !== false) ? $passwordSetting : '';
    }

    $dsn = sprintf('mysql:host=%s;dbname=scms;charset=utf8mb4', $host);
    $database = new PDO(
        $dsn,
        $migrationUser,
        $migrationPassword,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 10,
        ]
    );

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
?>