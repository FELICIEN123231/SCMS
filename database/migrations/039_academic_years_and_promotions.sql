-- Migration 039: Academic Year tracking on students and Bulk Student Promotion history

SET @has_student_ay = (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'students'
    AND COLUMN_NAME = 'academic_year'
);
SET @sql_student_ay = IF(
  @has_student_ay = 0,
  'ALTER TABLE students ADD COLUMN academic_year VARCHAR(20) NULL AFTER enrollment_date, ADD KEY idx_students_academic_year (school_id, academic_year);',
  'SELECT 1;'
);
PREPARE stmt_student_ay FROM @sql_student_ay;
EXECUTE stmt_student_ay;
DEALLOCATE PREPARE stmt_student_ay;

UPDATE students AS s
INNER JOIN schools AS sc ON sc.id = s.school_id
SET s.academic_year = NULLIF(TRIM(sc.academic_year), '')
WHERE s.academic_year IS NULL
  AND sc.academic_year IS NOT NULL
  AND TRIM(sc.academic_year) <> '';

CREATE TABLE IF NOT EXISTS student_promotion_batches (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  school_id BIGINT UNSIGNED NOT NULL,
  from_class_id BIGINT UNSIGNED NULL,
  to_class_id BIGINT UNSIGNED NULL,
  from_class_label VARCHAR(160) NOT NULL,
  to_class_label VARCHAR(160) NULL,
  academic_year_from VARCHAR(20) NULL,
  academic_year_to VARCHAR(20) NULL,
  action_type ENUM('promote', 'graduate') NOT NULL DEFAULT 'promote',
  student_count INT UNSIGNED NOT NULL DEFAULT 0,
  promoted_by BIGINT UNSIGNED NULL,
  notes VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_promotion_batches_school_created (school_id, created_at),
  CONSTRAINT fk_promotion_batches_school FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE,
  CONSTRAINT fk_promotion_batches_from_class FOREIGN KEY (from_class_id) REFERENCES school_classes (id) ON DELETE SET NULL,
  CONSTRAINT fk_promotion_batches_to_class FOREIGN KEY (to_class_id) REFERENCES school_classes (id) ON DELETE SET NULL,
  CONSTRAINT fk_promotion_batches_user FOREIGN KEY (promoted_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS student_promotion_items (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  batch_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  previous_status VARCHAR(30) NOT NULL,
  new_status VARCHAR(30) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_promotion_items_batch (batch_id),
  KEY idx_promotion_items_student (student_id),
  CONSTRAINT fk_promotion_items_batch FOREIGN KEY (batch_id) REFERENCES student_promotion_batches (id) ON DELETE CASCADE,
  CONSTRAINT fk_promotion_items_student FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
