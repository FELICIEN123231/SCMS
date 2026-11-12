CREATE TABLE IF NOT EXISTS students (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  school_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NULL,
  first_name VARCHAR(80) NOT NULL,
  last_name VARCHAR(80) NOT NULL,
  profile_image_path VARCHAR(500) NOT NULL DEFAULT 'assets/images/user-placeholder.svg',
  admission_number VARCHAR(60) NOT NULL,
  email VARCHAR(255) NULL,
  phone VARCHAR(30) NULL,
  gender ENUM('male', 'female', 'other', 'prefer_not_to_say') NULL,
  date_of_birth DATE NULL,
  class_name VARCHAR(100) NOT NULL,
  section VARCHAR(50) NULL,
  guardian_name VARCHAR(160) NULL,
  guardian_phone VARCHAR(30) NULL,
  address TEXT NULL,
  enrollment_date DATE NULL,
  status ENUM('active', 'inactive', 'transferred', 'graduated') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY students_school_admission_number_unique (school_id, admission_number),
  KEY students_school_id_index (school_id),
  KEY students_class_index (school_id, class_name, section),
  KEY students_status_index (school_id, status),
  KEY students_user_id_index (user_id),
  CONSTRAINT fk_students_school FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE,
  CONSTRAINT fk_students_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE id_cards
  MODIFY source_type ENUM('staff', 'student', 'user') NOT NULL;
