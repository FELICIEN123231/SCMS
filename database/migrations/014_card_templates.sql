CREATE TABLE IF NOT EXISTS card_templates (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  school_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  card_type ENUM('student', 'staff') NOT NULL,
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
SELECT s.id, 'Student ID Card', 'student',
'<article class="scms-card-print scms-card-student scms-card-id1"
  style="--scms-school-primary:{{SCHOOL_PRIMARY_COLOR}};--scms-school-secondary:{{SCHOOL_SECONDARY_COLOR}}"
  aria-label="Student identity card for {{PERSON_NAME}}">
  <header class="scms-card-id1-banner">
    <div class="scms-card-id1-brand">
      <div class="scms-card-id1-logo" aria-hidden="true">
        <span>{{SCHOOL_CODE}}</span>
        <img src="{{SCHOOL_LOGO_URL}}" alt="">
      </div>
      <div class="scms-card-id1-title">
        <div class="scms-card-school">{{SCHOOL_NAME}}</div>
        <div class="scms-card-type">Knowledge Today, Success Tomorrow</div>
      </div>
    </div>
  </header>
  <main class="scms-card-id1-main">
    <h2 class="scms-card-id1-card-label">Student Identity Card</h2>
    <figure class="scms-card-photo-wrap">
      <img class="scms-card-photo" src="{{PHOTO_URL}}" alt="Portrait of {{PERSON_NAME}}">
    </figure>
    <dl class="scms-card-details">
      <div class="scms-card-field"><dt class="scms-card-label">Full Name</dt><dd class="scms-card-value">{{PERSON_NAME}}</dd></div>
      <div class="scms-card-field"><dt class="scms-card-label">Student ID</dt><dd class="scms-card-value">{{PERSON_CODE}}</dd></div>
      <div class="scms-card-field"><dt class="scms-card-label">Class</dt><dd class="scms-card-value">{{ROLE}}</dd></div>
      <div class="scms-card-field"><dt class="scms-card-label">Department</dt><dd class="scms-card-value">{{DEPARTMENT}}</dd></div>
      <div class="scms-card-field"><dt class="scms-card-label">Academic Year</dt><dd class="scms-card-value">{{ACADEMIC_YEAR}}</dd></div>
    </dl>
    <aside class="scms-card-id1-verify" aria-label="Card verification">
      <div class="scms-card-qr">{{QR_PAYLOAD}}</div>
      <span>Verify This Card</span>
    </aside>
  </main>
  <footer class="scms-card-id1-footer">
    <div class="scms-card-id1-dates">
      <div class="scms-card-date"><span>Issue Date</span><strong>{{ISSUE_DATE_DISPLAY}}</strong></div>
      <div class="scms-card-date"><span>Expiry Date</span><strong>{{EXPIRY_DATE_DISPLAY}}</strong></div>
    </div>
    <div class="scms-card-id1-motto">Be Inspired. Achieve More.</div>
  </footer>
</article>',
TRUE, TRUE
FROM schools s
WHERE NOT EXISTS (
  SELECT 1 FROM card_templates ct WHERE ct.school_id = s.id AND ct.card_type = 'student'
);