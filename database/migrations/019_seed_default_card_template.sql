UPDATE schools s
SET s.default_card_template_id = (
  SELECT ct.id
  FROM card_templates ct
  WHERE ct.school_id = s.id
    AND ct.is_active = 1
  ORDER BY ct.is_default DESC, ct.card_type, ct.id
  LIMIT 1
)
WHERE s.default_card_template_id IS NULL
  AND EXISTS (
    SELECT 1
    FROM card_templates ct
    WHERE ct.school_id = s.id
      AND ct.is_active = 1
  );
