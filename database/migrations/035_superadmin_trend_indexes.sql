-- Migration: 035_superadmin_trend_indexes.sql
-- Description: Standalone single-column indexes on timestamp columns used by
--              Super Admin platform-level trend queries and SSE fingerprint checks.
--              The leading-column composite indexes in migration 034 benefit
--              tenant-scoped (school_id-filtered) queries; these indexes cover the
--              unscoped MAX()/GROUP BY aggregations that the Super Admin dashboard runs.

-- students: unscoped trend grouping and SSE fingerprint MAX(updated_at)
CREATE INDEX IF NOT EXISTS idx_students_created_at  ON students (created_at);
CREATE INDEX IF NOT EXISTS idx_students_updated_at  ON students (updated_at);

-- staff_members: unscoped trend grouping and SSE fingerprint MAX(updated_at)
CREATE INDEX IF NOT EXISTS idx_staff_created_at     ON staff_members (created_at);
CREATE INDEX IF NOT EXISTS idx_staff_updated_at     ON staff_members (updated_at);

-- id_cards: unscoped 6-month card trend grouping and SSE fingerprint MAX(updated_at)
CREATE INDEX IF NOT EXISTS idx_id_cards_created_at  ON id_cards (created_at);
CREATE INDEX IF NOT EXISTS idx_id_cards_updated_at  ON id_cards (updated_at);

-- staff_registrations: SSE fingerprint MAX(updated_at) used for all tenants
CREATE INDEX IF NOT EXISTS idx_staff_reg_updated_at ON staff_registrations (updated_at);

-- users: SSE fingerprint MAX(created_at) for platform-wide user tracking
CREATE INDEX IF NOT EXISTS idx_users_created_at     ON users (created_at);
