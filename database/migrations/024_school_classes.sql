CREATE TABLE IF NOT EXISTS school_classes (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  school_id BIGINT UNSIGNED NOT NULL,
  class_name VARCHAR(100) NOT NULL,
  section VARCHAR(50) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY school_classes_school_id_id_unique (school_id, id),
  UNIQUE KEY school_classes_name_section_unique (school_id, class_name, section),
  CONSTRAINT fk_school_classes_school FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO school_classes (school_id, class_name, section)
SELECT DISTINCT school_id, class_name, COALESCE(section, '')
FROM students;

ALTER TABLE students
  ADD COLUMN class_id BIGINT UNSIGNED NULL AFTER school_id;

UPDATE students AS student
INNER JOIN school_classes AS school_class
  ON school_class.school_id = student.school_id
 AND school_class.class_name = student.class_name
 AND school_class.section = COALESCE(student.section, '')
SET student.class_id = school_class.id;

ALTER TABLE students
  MODIFY class_id BIGINT UNSIGNED NOT NULL,
  ADD KEY students_school_class_index (school_id, class_id),
  ADD CONSTRAINT fk_students_school_class
    FOREIGN KEY (school_id, class_id)
    REFERENCES school_classes (school_id, id)
    ON UPDATE CASCADE
    ON DELETE RESTRICT;
