-- Migration: 031_add_user_theme_preferences.sql
-- Description: Add theme_mode (light/dark) and theme_accent (indigo/emerald/purple/amber/blue/rose) to users table

ALTER TABLE users
ADD COLUMN theme_mode VARCHAR(20) NOT NULL DEFAULT 'light',
ADD COLUMN theme_accent VARCHAR(30) NOT NULL DEFAULT 'blue';
