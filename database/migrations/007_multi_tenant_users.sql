-- Migration: Add school_id to users table and create audit_logs
-- Step 1: Add school_id column
ALTER TABLE users
  ADD COLUMN school_id BIGINT UNSIGNED NOT NULL DEFAULT 1 AFTER id,
  ADD COLUMN role_id BIGINT UNSIGNED NULL AFTER role;

-- Step 2: Add foreign key and index
ALTER TABLE users
  ADD KEY users_school_id (school_id),
  ADD CONSTRAINT users_school_fk FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE;

-- Step 3: Migrate existing role enum to role_id
-- First, seed system roles for the default school
INSERT INTO roles (school_id, name, description, is_system)
SELECT s.id, r.name, r.description, TRUE
FROM schools s
CROSS JOIN (
  SELECT 'super_admin' AS name, 'Platform administrator with full access' AS description
  UNION ALL SELECT 'school_admin', 'School-level administrator'
  UNION ALL SELECT 'registrar', 'Registration office staff'
  UNION ALL SELECT 'teacher', 'Teaching staff'
  UNION ALL SELECT 'staff', 'General staff'
  UNION ALL SELECT 'student', 'Student self-service'
) r
WHERE s.slug = 'default'
  AND NOT EXISTS (SELECT 1 FROM roles WHERE school_id = s.id AND name = r.name);

-- Map old role enum to new role_id
UPDATE users u
JOIN roles r ON r.school_id = u.school_id AND r.name = CASE u.role
  WHEN 'admin' THEN 'school_admin'
  WHEN 'registrar' THEN 'registrar'
  WHEN 'staff' THEN 'staff'
END
SET u.role_id = r.id
WHERE u.role_id IS NULL;

-- Make role_id required
ALTER TABLE users
  MODIFY role_id BIGINT UNSIGNED NOT NULL,
  ADD CONSTRAINT users_role_fk FOREIGN KEY (role_id) REFERENCES roles (id);

-- Step 4: Create audit_logs table
CREATE TABLE IF NOT EXISTS audit_logs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  school_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NULL,
  action VARCHAR(100) NOT NULL,
  entity_type VARCHAR(50) NULL,
  entity_id BIGINT UNSIGNED NULL,
  ip_address VARCHAR(45) NULL,
  user_agent VARCHAR(500) NULL,
  metadata JSON NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY audit_school_id (school_id),
  KEY audit_user (school_id, user_id),
  KEY audit_created (school_id, created_at),
  CONSTRAINT audit_school_fk FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
