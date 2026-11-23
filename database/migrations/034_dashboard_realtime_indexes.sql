-- Migration: 034_dashboard_realtime_indexes.sql
-- Description: Composite indexes for tenant-scoped metrics, aggregations, and real-time invalidation checks.

-- 1. Staff Members: composite index for school_id + status, created_at, updated_at
CREATE INDEX IF NOT EXISTS staff_school_status_idx ON staff_members (school_id, status);
CREATE INDEX IF NOT EXISTS staff_school_created_idx ON staff_members (school_id, created_at);
CREATE INDEX IF NOT EXISTS staff_school_updated_idx ON staff_members (school_id, updated_at);

-- 2. Students: composite index for school_id + created_at, updated_at
CREATE INDEX IF NOT EXISTS students_school_created_idx ON students (school_id, created_at);
CREATE INDEX IF NOT EXISTS students_school_updated_idx ON students (school_id, updated_at);

-- 3. ID Cards: composite index for school_id + status + expiry_date, created_at, updated_at
CREATE INDEX IF NOT EXISTS id_cards_school_status_expiry_idx ON id_cards (school_id, status, expiry_date);
CREATE INDEX IF NOT EXISTS id_cards_school_created_idx ON id_cards (school_id, created_at);
CREATE INDEX IF NOT EXISTS id_cards_school_updated_idx ON id_cards (school_id, updated_at);

-- 4. Staff Registrations: composite index for school_id + status + created_at, updated_at
CREATE INDEX IF NOT EXISTS staff_reg_school_status_created_idx ON staff_registrations (school_id, status, created_at);
CREATE INDEX IF NOT EXISTS staff_reg_school_updated_idx ON staff_registrations (school_id, updated_at);
