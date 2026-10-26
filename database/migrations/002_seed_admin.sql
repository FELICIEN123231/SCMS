INSERT INTO users (username, email, first_name, last_name, password_hash, role)
SELECT
  'admin',
  'admin@example.org',
  'System',
  'Administrator',
  '$2y$10$EBpSRaAhJSIJNY6fxgdwl.rpXOB4W9JelH8.74QlTsV9utcNcEvPG',
  'admin'
WHERE NOT EXISTS (
  SELECT 1 FROM users
  WHERE username = 'admin' OR email = 'admin@example.org'
)
