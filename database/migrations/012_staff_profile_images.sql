ALTER TABLE staff_members
  ADD COLUMN profile_image_path VARCHAR(500) NOT NULL
    DEFAULT 'assets/images/staff-placeholder.svg'
    AFTER last_name;

UPDATE staff_members AS staff
LEFT JOIN users AS linked_user ON linked_user.id = staff.user_id
SET staff.profile_image_path = COALESCE(
  NULLIF(TRIM(linked_user.image_path), ''),
  'assets/images/staff-placeholder.svg'
);
