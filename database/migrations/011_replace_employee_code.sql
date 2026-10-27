ALTER TABLE staff_members
  DROP COLUMN employee_code,
  ADD COLUMN image VARCHAR(255) NULL AFTER last_name,
  ADD COLUMN sdms_code VARCHAR(50) NULL AFTER image;
