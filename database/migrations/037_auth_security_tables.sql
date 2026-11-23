-- Migration 037: Auth Security, Rate Limiting, and Multi-Factor Authentication
-- Designed for high scalability and zero-trust security

CREATE TABLE IF NOT EXISTS login_rate_limits (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  identifier_key VARCHAR(64) NOT NULL,
  attempt_type ENUM('ip', 'identifier') NOT NULL,
  attempt_count INT UNSIGNED NOT NULL DEFAULT 1,
  first_attempt_at DATETIME NOT NULL,
  last_attempt_at DATETIME NOT NULL,
  locked_until DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_rate_key_type (identifier_key, attempt_type),
  KEY idx_locked_until (locked_until),
  KEY idx_last_attempt (last_attempt_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Add MFA and OAuth federation fields to users table if not already existing
SET @has_mfa = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'mfa_enabled');
SET @sql_mfa = IF(@has_mfa = 0, 'ALTER TABLE users ADD COLUMN mfa_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER status, ADD COLUMN mfa_secret VARCHAR(64) NULL AFTER mfa_enabled, ADD COLUMN mfa_type ENUM(\'totp\', \'email\') NOT NULL DEFAULT \'totp\' AFTER mfa_secret, ADD COLUMN auth_provider VARCHAR(50) NOT NULL DEFAULT \'local\' AFTER mfa_type, ADD COLUMN provider_id VARCHAR(191) NULL AFTER auth_provider, ADD KEY idx_users_provider (auth_provider, provider_id);', 'SELECT 1');
PREPARE stmt FROM @sql_mfa;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
