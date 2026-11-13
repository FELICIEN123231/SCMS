CREATE TABLE IF NOT EXISTS card_generation_batches (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  school_id BIGINT UNSIGNED NOT NULL,
  generated_by BIGINT UNSIGNED NULL,
  idempotency_key CHAR(36) NOT NULL,
  request_hash CHAR(64) NOT NULL,
  card_type ENUM('staff', 'student') NOT NULL,
  template_id BIGINT UNSIGNED NULL,
  issue_date DATE NULL,
  expiry_date DATE NULL,
  card_count INT UNSIGNED NOT NULL DEFAULT 0,
  skipped_count INT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY card_generation_batches_school_key_unique (school_id, idempotency_key),
  KEY card_generation_batches_school_created_index (school_id, created_at),
  CONSTRAINT fk_card_generation_batches_school FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE,
  CONSTRAINT fk_card_generation_batches_generator FOREIGN KEY (generated_by) REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT fk_card_generation_batches_template FOREIGN KEY (template_id) REFERENCES card_templates (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE id_cards
  ADD COLUMN IF NOT EXISTS generation_batch_id BIGINT UNSIGNED NULL AFTER generated_by,
  ADD KEY id_cards_generation_batch_index (generation_batch_id),
  ADD CONSTRAINT fk_id_cards_generation_batch
    FOREIGN KEY (generation_batch_id) REFERENCES card_generation_batches (id) ON DELETE SET NULL;

CREATE TABLE IF NOT EXISTS card_number_sequences (
  school_id BIGINT UNSIGNED NOT NULL,
  card_type ENUM('staff', 'student') NOT NULL,
  next_number BIGINT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (school_id, card_type),
  CONSTRAINT fk_card_number_sequences_school FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO card_number_sequences (school_id, card_type, next_number)
SELECT school_id, card_type,
       COALESCE(MAX(CAST(SUBSTRING_INDEX(card_number, '-', -1) AS UNSIGNED)), 0) + 1
FROM id_cards
GROUP BY school_id, card_type
ON DUPLICATE KEY UPDATE next_number = GREATEST(next_number, VALUES(next_number));
