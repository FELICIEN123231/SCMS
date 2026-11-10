ALTER TABLE card_templates
  ADD COLUMN IF NOT EXISTS created_by BIGINT UNSIGNED NULL,
  ADD KEY card_templates_created_by_index (created_by),
  ADD CONSTRAINT card_templates_creator_fk FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL;
