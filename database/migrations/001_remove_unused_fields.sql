-- Migration: remove unused fields from staff_registrations
-- This migration drops columns that were removed from the registration form.
-- It is safe to run even if the columns do not exist.

ALTER TABLE staff_registrations
  DROP COLUMN IF EXISTS national_id_number,
  DROP COLUMN IF EXISTS nationality;
