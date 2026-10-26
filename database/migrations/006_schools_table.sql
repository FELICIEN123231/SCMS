CREATE TABLE IF NOT EXISTS schools (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(200) NOT NULL,
  slug VARCHAR(100) NOT NULL,
  logo_url VARCHAR(500) NULL,
  primary_color VARCHAR(7) NULL DEFAULT '#102a43',
  secondary_color VARCHAR(7) NULL DEFAULT '#138a83',
  timezone VARCHAR(50) NOT NULL DEFAULT 'UTC',
  status ENUM('active', 'suspended', 'archived') NOT NULL DEFAULT 'active',
  plan ENUM('free', 'standard', 'premium') NOT NULL DEFAULT 'free',
  max_students INT UNSIGNED NOT NULL DEFAULT 500,
  max_staff INT UNSIGNED NOT NULL DEFAULT 50,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY schools_slug_unique (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed default school for existing data
INSERT INTO schools (name, slug, status, plan)
SELECT 'Default School', 'default', 'active', 'premium'
WHERE NOT EXISTS (SELECT 1 FROM schools WHERE slug = 'default');
