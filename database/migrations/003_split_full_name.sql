-- Migration: Split full_name into first_name and last_name
-- Step 1: Add new columns (nullable for safe backfill)
ALTER TABLE users
  ADD COLUMN first_name VARCHAR(80) NULL AFTER full_name,
  ADD COLUMN last_name VARCHAR(80) NULL AFTER first_name;

-- Step 2: Backfill from existing full_name data
-- Trim whitespace first, then split on first space
UPDATE users
SET full_name = TRIM(full_name);

-- Handle single-word names by appending placeholder
UPDATE users
SET full_name = CONCAT(full_name, ' (Unknown)')
WHERE full_name NOT LIKE '% %';

-- Split: first word -> first_name, rest -> last_name
UPDATE users
SET
  first_name = TRIM(SUBSTRING_INDEX(full_name, ' ', 1)),
  last_name = TRIM(SUBSTRING(full_name, CHAR_LENGTH(SUBSTRING_INDEX(full_name, ' ', 1)) + 2));

-- Step 3: Enforce NOT NULL
ALTER TABLE users
  MODIFY first_name VARCHAR(80) NOT NULL,
  MODIFY last_name VARCHAR(80) NOT NULL;

-- Step 4: Drop legacy column
ALTER TABLE users DROP COLUMN full_name;
