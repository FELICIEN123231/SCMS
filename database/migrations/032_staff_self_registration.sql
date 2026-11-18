-- Migration: 032_staff_self_registration.sql
-- Description: Creates staff_registrations, staff_registration_documents, and staff_registration_logs tables for staff onboarding (no login credentials required).

CREATE TABLE IF NOT EXISTS staff_registrations (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  registration_token VARCHAR(64) NOT NULL,
  school_id BIGINT UNSIGNED NOT NULL,
  first_name VARCHAR(80) NOT NULL,
  middle_name VARCHAR(80) NULL,
  last_name VARCHAR(80) NOT NULL,
  date_of_birth DATE NOT NULL,
  gender ENUM('male', 'female', 'other', 'prefer_not_to_say') NOT NULL DEFAULT 'prefer_not_to_say',
  national_id_number VARCHAR(50) NOT NULL,
  nationality VARCHAR(80) NOT NULL,
  email VARCHAR(255) NOT NULL,
  phone VARCHAR(10) NOT NULL,
  alt_phone VARCHAR(10) NULL,
  address TEXT NOT NULL,
  city VARCHAR(100) NOT NULL,
  postal_code VARCHAR(20) NULL,
  emergency_name VARCHAR(100) NOT NULL,
  emergency_relation VARCHAR(50) NOT NULL,
  emergency_phone VARCHAR(10) NOT NULL,
  department VARCHAR(100) NOT NULL,
  role ENUM('teacher', 'head_teacher', 'administrator', 'accountant', 'school_nurse', 'librarian', 'support_staff', 'other') NOT NULL,
  employment_type ENUM('full_time', 'part_time', 'contract', 'temporary') NOT NULL DEFAULT 'full_time',
  sdms_code VARCHAR(50) NULL,
  hire_date DATE NOT NULL,
  highest_qualification ENUM('high_school', 'diploma', 'bachelors', 'masters', 'doctorate', 'other') NOT NULL,
  specialization VARCHAR(150) NULL,
  previous_employer VARCHAR(150) NULL,
  profile_image_path VARCHAR(500) NOT NULL DEFAULT 'assets/images/staff-placeholder.svg',
  status ENUM('pending', 'approved', 'rejected', 'action_required') NOT NULL DEFAULT 'pending',
  admin_notes TEXT NULL,
  reviewed_by BIGINT UNSIGNED NULL,
  reviewed_at TIMESTAMP NULL DEFAULT NULL,
  ip_address VARCHAR(45) NOT NULL,
  user_agent VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY staff_reg_token_unique (registration_token),
  KEY staff_reg_school_id_idx (school_id),
  KEY staff_reg_status_idx (status),
  KEY staff_reg_email_idx (email),
  CONSTRAINT fk_staff_reg_school FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE,
  CONSTRAINT fk_staff_reg_reviewer FOREIGN KEY (reviewed_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staff_registration_documents (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  registration_id BIGINT UNSIGNED NOT NULL,
  document_type ENUM('national_id', 'academic_cert', 'resume', 'appointment_letter', 'other') NOT NULL,
  original_filename VARCHAR(255) NOT NULL,
  stored_file_path VARCHAR(500) NOT NULL,
  file_size_bytes INT UNSIGNED NOT NULL,
  mime_type VARCHAR(100) NOT NULL,
  uploaded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY staff_doc_reg_id_idx (registration_id),
  CONSTRAINT fk_staff_doc_registration FOREIGN KEY (registration_id) REFERENCES staff_registrations (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staff_registration_logs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  registration_id BIGINT UNSIGNED NOT NULL,
  action ENUM('submitted', 'reviewed', 'requested_changes', 'approved', 'rejected') NOT NULL,
  performed_by BIGINT UNSIGNED NULL,
  comment TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY staff_log_reg_id_idx (registration_id),
  CONSTRAINT fk_staff_log_reg FOREIGN KEY (registration_id) REFERENCES staff_registrations (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
