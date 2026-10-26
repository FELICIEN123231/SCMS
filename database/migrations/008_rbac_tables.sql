CREATE TABLE IF NOT EXISTS roles (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  school_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(50) NOT NULL,
  description VARCHAR(255) NULL,
  is_system BOOLEAN NOT NULL DEFAULT FALSE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY roles_school_name (school_id, name),
  CONSTRAINT roles_school_fk FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS permissions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(100) NOT NULL,
  module VARCHAR(50) NOT NULL,
  description VARCHAR(255) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY permissions_name_unique (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS role_permissions (
  role_id BIGINT UNSIGNED NOT NULL,
  permission_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (role_id, permission_id),
  CONSTRAINT rp_role_fk FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE CASCADE,
  CONSTRAINT rp_perm_fk FOREIGN KEY (permission_id) REFERENCES permissions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed global permissions
INSERT INTO permissions (name, module, description) VALUES
('students.view', 'students', 'View student records'),
('students.create', 'students', 'Register new students'),
('students.edit', 'students', 'Edit student information'),
('students.delete', 'students', 'Delete student records'),
('students.export', 'students', 'Export student data'),
('staff.view', 'staff', 'View staff records'),
('staff.create', 'staff', 'Create staff accounts'),
('staff.edit', 'staff', 'Edit staff accounts'),
('staff.delete', 'staff', 'Delete staff accounts'),
('cards.view', 'cards', 'View ID cards'),
('cards.generate', 'cards', 'Generate ID cards'),
('cards.print', 'cards', 'Print ID cards'),
('cards.revoke', 'cards', 'Revoke ID cards'),
('cards.verify', 'cards', 'Verify ID cards via QR'),
('reports.view', 'reports', 'View reports'),
('reports.export', 'reports', 'Export reports'),
('admin.settings', 'admin', 'Manage school settings'),
('admin.users', 'admin', 'Manage user accounts'),
('admin.roles', 'admin', 'Manage roles and permissions'),
('admin.audit', 'admin', 'View audit logs'),
('admin.backup', 'admin', 'Backup and restore data')
ON DUPLICATE KEY UPDATE name = name;
