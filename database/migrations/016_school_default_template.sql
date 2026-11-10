-- Migration: add default_card_template_id to schools (idempotent)
ALTER TABLE schools ADD COLUMN IF NOT EXISTS default_card_template_id INT NULL;
