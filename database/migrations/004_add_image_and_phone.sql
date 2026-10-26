-- Migration: Add image_path and telephone_number columns to users table
-- Step 1: Add columns (nullable initially for safe migration)
ALTER TABLE users
  ADD COLUMN image_path VARCHAR(500) NULL AFTER last_name,
  ADD COLUMN telephone_number VARCHAR(10) NULL AFTER image_path;

-- Step 2: Backfill existing rows with defaults
UPDATE users
SET image_path = NULL,
    telephone_number = NULL
WHERE image_path IS NULL AND telephone_number IS NULL;

-- Step 3: (Optional) Enforce NOT NULL if required by business logic
-- Uncomment if image and phone are mandatory:
-- ALTER TABLE users
--   MODIFY image_path VARCHAR(500) NOT NULL DEFAULT '',
--   MODIFY telephone_number VARCHAR(10) NOT NULL DEFAULT '';
