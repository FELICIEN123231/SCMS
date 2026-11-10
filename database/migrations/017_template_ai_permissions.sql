INSERT INTO permissions (name, module, description) VALUES
('templates.generate', 'templates', 'Generate card template design previews'),
('templates.manage', 'templates', 'Create and manage card templates')
ON DUPLICATE KEY UPDATE name = name;

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.name = 'templates.generate'
WHERE r.name IN ('super_admin', 'school_admin', 'registrar')
  AND NOT EXISTS (
    SELECT 1
    FROM role_permissions rp
    WHERE rp.role_id = r.id AND rp.permission_id = p.id
  );

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.name = 'templates.manage'
WHERE r.name = 'super_admin'
  AND NOT EXISTS (
    SELECT 1
    FROM role_permissions rp
    WHERE rp.role_id = r.id AND rp.permission_id = p.id
  );
