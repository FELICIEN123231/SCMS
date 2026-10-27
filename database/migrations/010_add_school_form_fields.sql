ALTER TABLE schools
  ADD COLUMN school_type VARCHAR(80) NULL AFTER slug,
  ADD COLUMN academic_year VARCHAR(20) NULL AFTER school_type,
  ADD COLUMN phone VARCHAR(30) NULL AFTER academic_year,
  ADD COLUMN email VARCHAR(255) NULL AFTER phone,
  ADD COLUMN website VARCHAR(255) NULL AFTER email,
  ADD COLUMN location VARCHAR(255) NULL AFTER website,
  ADD COLUMN district VARCHAR(100) NULL AFTER location,
  ADD COLUMN province VARCHAR(100) NULL AFTER district,
  ADD COLUMN description TEXT NULL AFTER province;

UPDATE schools
SET school_type = COALESCE(school_type, 'Secondary School'),
    academic_year = COALESCE(academic_year, '2025 - 2026'),
    phone = COALESCE(phone, ''),
    email = COALESCE(email, ''),
    website = COALESCE(website, ''),
    location = COALESCE(location, 'N/A'),
    district = COALESCE(district, 'N/A'),
    province = COALESCE(province, 'N/A'),
    description = COALESCE(description, '');
