INSERT INTO users (username, email, full_name, password_hash, role)
SELECT
  'admin',
  'admin@example.org',
  'Administrator',
  '$2y$10$82kzU6iuW89Wcv5GNhoxTef59AXB9CsFc6SzKMK7IKhar4lN4XAOy',
  'admin'
WHERE NOT EXISTS (
  SELECT 1 FROM users
  WHERE username = 'admin' OR email = 'admin@example.org'
)
