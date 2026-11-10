ALTER TABLE schools
  ADD COLUMN IF NOT EXISTS logo_version BIGINT UNSIGNED NOT NULL DEFAULT 1;

UPDATE card_templates
SET layout = REPLACE(
  layout,
  '<div class="scms-card-band"></div>',
  '<div class="scms-card-band"></div><img class="scms-card-logo" src="{{SCHOOL_LOGO_URL}}" alt="School logo">'
)
WHERE layout IS NOT NULL
  AND layout NOT LIKE '%{{SCHOOL_LOGO_URL}}%'
  AND layout LIKE '%<div class="scms-card-band"></div>%';
