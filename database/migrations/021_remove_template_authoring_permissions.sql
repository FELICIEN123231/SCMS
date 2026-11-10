DELETE rp
FROM role_permissions rp
INNER JOIN permissions p ON p.id = rp.permission_id
WHERE p.name IN ('templates.generate', 'templates.manage');

DELETE FROM permissions
WHERE name IN ('templates.generate', 'templates.manage');
