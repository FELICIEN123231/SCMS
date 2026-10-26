CREATE DATABASE IF NOT EXISTS scms
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE scms;

CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  username VARCHAR(100) NOT NULL,
  first_name VARCHAR(80) NOT NULL,
  last_name VARCHAR(80) NOT NULL,
  image_path VARCHAR(500) NULL,
  telephone_number VARCHAR(10) NULL,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('admin', 'registrar', 'staff') NOT NULL,
  status ENUM('active', 'disabled') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY users_username_unique (username),
  UNIQUE KEY users_email_unique (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Initial administrator account. Change its password after the first sign-in.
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
);
