-- Migration 038: Progressive Login Lockout Security
-- Adds per-identifier lockout tracking with escalating durations.
-- Three failed attempts → 3-minute lockout (first),  5-minute lockout (second+).
-- Compatible with existing login_rate_limits table (migration 037).

CREATE TABLE IF NOT EXISTS login_security (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  identifier_key   VARCHAR(64)     NOT NULL COMMENT 'SHA-256 hash of lowercased username/email',
  ip_key           VARCHAR(64)     NOT NULL DEFAULT '' COMMENT 'SHA-256 hash of client IP',
  failed_attempts  TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Consecutive failures in current window',
  lockout_count    TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Total lockouts triggered (escalation tier)',
  locked_until     DATETIME        NULL     DEFAULT NULL COMMENT 'Server-side lockout expiry (NULL = not locked)',
  last_failed_at   DATETIME        NULL     DEFAULT NULL COMMENT 'Timestamp of most recent failure',
  updated_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_identifier (identifier_key),
  KEY idx_locked_until (locked_until),
  KEY idx_ip_key      (ip_key),
  KEY idx_last_failed (last_failed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Progressive login attempt tracking with escalating lockouts';
