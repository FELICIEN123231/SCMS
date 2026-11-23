-- Migration: 036_dashboard_filtering_indexes.sql
-- Description: Composite and covering indexes for academic year date ranges,
--              card issuance trends, and multi-tenant drilldowns.

-- 1. Covering index for card issuance trends (school_id + card_type + created_at)
CREATE INDEX IF NOT EXISTS idx_id_cards_school_type_created ON id_cards (school_id, card_type, created_at);

-- 2. Covering index for global card issuance trends (card_type + created_at)
CREATE INDEX IF NOT EXISTS idx_id_cards_type_created ON id_cards (card_type, created_at);

-- 3. Composite indexes for status + date range lookups
CREATE INDEX IF NOT EXISTS idx_students_school_status_created ON students (school_id, status, created_at);
CREATE INDEX IF NOT EXISTS idx_staff_school_status_created ON staff_members (school_id, status, created_at);
