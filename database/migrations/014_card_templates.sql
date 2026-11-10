CREATE TABLE IF NOT EXISTS card_templates (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  school_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  card_type ENUM('staff', 'student') NOT NULL,
  layout TEXT NULL,
  is_default BOOLEAN NOT NULL DEFAULT FALSE,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY card_templates_school_id_index (school_id),
  KEY card_templates_type_index (card_type),
  CONSTRAINT fk_card_templates_school FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed default card templates for each school.
INSERT INTO card_templates (school_id, name, card_type, layout, is_default, is_active)
SELECT s.id, 'Staff ID Card', 'staff',
'<div class="scms-card-print scms-card-staff">
  <div class="scms-card-band"></div>
  <div class="scms-card-body">
    <div class="scms-card-school">{{SCHOOL_NAME}}</div>
    <div class="scms-card-type">Staff Identification Card</div>
    <div class="scms-card-photo-wrap">
      <img class="scms-card-photo" src="{{PHOTO_URL}}" alt="Staff photo">
    </div>
    <div class="scms-card-details">
      <div class="scms-card-field"><span class="scms-card-label">Name</span><span class="scms-card-value">{{PERSON_NAME}}</span></div>
      <div class="scms-card-field"><span class="scms-card-label">Employee ID</span><span class="scms-card-value">{{PERSON_CODE}}</span></div>
      <div class="scms-card-field"><span class="scms-card-label">Department</span><span class="scms-card-value">{{DEPARTMENT}}</span></div>
      <div class="scms-card-field"><span class="scms-card-label">Role</span><span class="scms-card-value">{{ROLE}}</span></div>
      <div class="scms-card-field"><span class="scms-card-label">Email</span><span class="scms-card-value">{{EMAIL}}</span></div>
    </div>
  </div>
  <div class="scms-card-foot">
    <div class="scms-card-number">{{CARD_NUMBER}}</div>
    <div class="scms-card-qr">{{QR_PAYLOAD}}</div>
    <div class="scms-card-valid">Valid until {{EXPIRY_DATE}}</div>
  </div>
</div>',
TRUE, TRUE
FROM schools s
WHERE NOT EXISTS (
  SELECT 1 FROM card_templates ct WHERE ct.school_id = s.id AND ct.card_type = 'staff'
);

INSERT INTO card_templates (school_id, name, card_type, layout, is_default, is_active)
SELECT s.id, 'Student ID Card', 'student',
'<div class="scms-card-print scms-card-student">
  <div class="scms-card-band"></div>
  <div class="scms-card-body">
    <div class="scms-card-school">{{SCHOOL_NAME}}</div>
    <div class="scms-card-type">Student Identification Card</div>
    <div class="scms-card-photo-wrap">
      <img class="scms-card-photo" src="{{PHOTO_URL}}" alt="Student photo">
    </div>
    <div class="scms-card-details">
      <div class="scms-card-field"><span class="scms-card-label">Name</span><span class="scms-card-value">{{PERSON_NAME}}</span></div>
      <div class="scms-card-field"><span class="scms-card-label">Student ID</span><span class="scms-card-value">{{PERSON_CODE}}</span></div>
      <div class="scms-card-field"><span class="scms-card-label">Email</span><span class="scms-card-value">{{EMAIL}}</span></div>
      <div class="scms-card-field"><span class="scms-card-label">Card Number</span><span class="scms-card-value">{{CARD_NUMBER}}</span></div>
    </div>
  </div>
  <div class="scms-card-foot">
    <div class="scms-card-number">{{CARD_NUMBER}}</div>
    <div class="scms-card-qr">{{QR_PAYLOAD}}</div>
    <div class="scms-card-valid">Academic Year {{ACADEMIC_YEAR}}</div>
  </div>
</div>',
TRUE, TRUE
FROM schools s
WHERE NOT EXISTS (
  SELECT 1 FROM card_templates ct WHERE ct.school_id = s.id AND ct.card_type = 'student'
);
