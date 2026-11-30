<?php
declare(strict_types=1);

/**
 * Load environment variables from a `.env` file if present.
 * Checks one directory above the web root first (recommended for production),
 * then falls back to the project root for local development.
 */
function scms_load_env(): void
{
    static $loaded = false;
    if ($loaded) {
        return;
    }
    $loaded = true;

    $candidates = [
        dirname(__DIR__, 2) . '/.env',
        dirname(__DIR__) . '/.env',
    ];

    foreach ($candidates as $envPath) {
        if (!is_file($envPath) || !is_readable($envPath)) {
            continue;
        }
        $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            continue;
        }
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $eqPos = strpos($trimmed, '=');
            if ($eqPos === false) {
                continue;
            }
            $key = trim(substr($trimmed, 0, $eqPos));
            $value = trim(substr($trimmed, $eqPos + 1));
            if ($key === '' || preg_match('/^[A-Z0-9_]+$/', $key) !== 1) {
                continue;
            }
            if ((str_starts_with($value, '"') && str_ends_with($value, '"'))
                || (str_starts_with($value, "'") && str_ends_with($value, "'"))) {
                $value = substr($value, 1, -1);
            }
            if (getenv($key) === false && !array_key_exists($key, $_ENV) && !array_key_exists($key, $_SERVER)) {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
        }
        break;
    }
}

/**
 * Read an environment variable from getenv(), $_ENV, or $_SERVER with a fallback.
 */
function scms_env(string $key, ?string $default = null): ?string
{
    scms_load_env();
    $value = getenv($key);
    if ($value !== false) {
        return $value;
    }
    if (isset($_ENV[$key]) && is_string($_ENV[$key])) {
        return $_ENV[$key];
    }
    if (isset($_SERVER[$key]) && is_string($_SERVER[$key])) {
        return $_SERVER[$key];
    }
    return $default;
}

/**
 * Build a MySQL PDO DSN string with optional SCMS_DB_PORT support.
 */
function scms_mysql_dsn(string $host, string $database): string
{
    $port = scms_env('SCMS_DB_PORT', '');
    if ($port !== null && $port !== '' && ctype_digit($port)) {
        return sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $database);
    }
    return sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $host, $database);
}

/**
 * Return a PDO connection to the SCMS MySQL database.
 *
 * Uses environment variables (or `.env`) when available, otherwise falls back
 * to typical local XAMPP defaults (host=127.0.0.1, user=root, empty password).
 */
function scms_database(): PDO
{
    static $connection = null;

    if ($connection instanceof PDO) {
        return $connection;
    }

    $host = scms_env('SCMS_DB_HOST', '127.0.0.1');
    $database = scms_env('SCMS_DB_NAME', 'scms');
    $username = scms_env('SCMS_DB_USER', 'root');
    $password = scms_env('SCMS_DB_PASSWORD', '');

    if ($host === '' || $host === null) {
        $host = '127.0.0.1';
    }
    if ($database === '' || $database === null) {
        $database = 'scms';
    }
    if ($username === '' || $username === null) {
        $username = 'root';
    }
    if ($password === null) {
        $password = '';
    }

    $dsn = scms_mysql_dsn($host, $database);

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

    // Run any pending migrations (no-op if already up-to-date).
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

    $host = scms_env('SCMS_DB_HOST', '127.0.0.1');
    $databaseName = scms_env('SCMS_DB_NAME', 'scms');
    $migrationUser = scms_env('SCMS_MIGRATION_DB_USER');
    $migrationPassword = scms_env('SCMS_MIGRATION_DB_PASSWORD');

    if ($host === '' || $host === null) {
        $host = '127.0.0.1';
    }
    if ($databaseName === '' || $databaseName === null) {
        $databaseName = 'scms';
    }
    if ($migrationUser === null || $migrationUser === '') {
        $migrationUser = scms_env('SCMS_DB_USER', 'root') ?: 'root';
    }
    if ($migrationPassword === null) {
        $migrationPassword = scms_env('SCMS_DB_PASSWORD', '') ?? '';
    }

    $dsn = scms_mysql_dsn($host, $databaseName);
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