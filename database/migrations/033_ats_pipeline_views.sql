-- =============================================================================
-- Migration 033: ATS Pipeline Views & Enhancements
-- Application Tracking System — pre-aggregated views for dashboard performance
-- =============================================================================

-- Staff Registration Pipeline Stats View
-- Fast per-school aggregated counts for the dashboard widget
CREATE OR REPLACE VIEW staff_registration_pipeline_stats AS
SELECT
    school_id,
    COUNT(*)                                                             AS total,
    COALESCE(SUM(CASE WHEN status = 'pending'          THEN 1 ELSE 0 END), 0) AS pending,
    COALESCE(SUM(CASE WHEN status = 'action_required'  THEN 1 ELSE 0 END), 0) AS action_required,
    COALESCE(SUM(CASE WHEN status = 'approved'         THEN 1 ELSE 0 END), 0) AS approved,
    COALESCE(SUM(CASE WHEN status = 'rejected'         THEN 1 ELSE 0 END), 0) AS rejected,
    COALESCE(
        TIMESTAMPDIFF(HOUR,
            MIN(CASE WHEN status = 'pending' THEN created_at END),
            NOW()
        ), 0
    )                                                                     AS oldest_pending_hours,
    MAX(created_at)                                                       AS latest_submission_at
FROM staff_registrations
GROUP BY school_id;

-- Staff Registration Aged Queue View
-- Ordered list of open applications with how long they have been waiting
CREATE OR REPLACE VIEW staff_registration_aged_queue AS
SELECT
    sr.id,
    sr.registration_token,
    sr.school_id,
    s.name                                                     AS school_name,
    sr.first_name,
    sr.last_name,
    sr.email,
    sr.department,
    sr.role,
    sr.employment_type,
    sr.status,
    sr.admin_notes,
    sr.created_at,
    sr.reviewed_at,
    TIMESTAMPDIFF(HOUR,  sr.created_at, NOW())                AS hours_in_queue,
    TIMESTAMPDIFF(DAY,   sr.created_at, NOW())                AS days_in_queue
FROM staff_registrations sr
LEFT JOIN schools s ON s.id = sr.school_id
WHERE sr.status IN ('pending', 'action_required')
ORDER BY sr.created_at ASC;

-- Ensure indexes exist for query performance
-- (These are advisory — MySQL will skip CREATE INDEX if already exists via IF NOT EXISTS syntax)
CREATE INDEX IF NOT EXISTS idx_sr_school_status
    ON staff_registrations (school_id, status);

CREATE INDEX IF NOT EXISTS idx_sr_created_at
    ON staff_registrations (created_at);

CREATE INDEX IF NOT EXISTS idx_sr_token
    ON staff_registrations (registration_token);
