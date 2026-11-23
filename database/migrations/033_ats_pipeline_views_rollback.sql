-- =============================================================================
-- Rollback: Migration 033 — ATS Pipeline Views
-- =============================================================================

DROP VIEW IF EXISTS staff_registration_aged_queue;
DROP VIEW IF EXISTS staff_registration_pipeline_stats;

DROP INDEX IF EXISTS idx_sr_school_status ON staff_registrations;
DROP INDEX IF EXISTS idx_sr_created_at    ON staff_registrations;
DROP INDEX IF EXISTS idx_sr_token         ON staff_registrations;
