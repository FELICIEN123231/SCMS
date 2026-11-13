-- Enforce valid date cutoffs on new or changed values. Existing invalid
-- historical dates are preserved and remain editable so they can be corrected.

DROP TRIGGER IF EXISTS staff_hire_date_insert_valid;
CREATE TRIGGER staff_hire_date_insert_valid
BEFORE INSERT ON staff_members
FOR EACH ROW
BEGIN
  IF NEW.hire_date IS NOT NULL AND NEW.hire_date > CURRENT_DATE() THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Hire date cannot be in the future.';
  END IF;
END;

DROP TRIGGER IF EXISTS staff_hire_date_update_valid;
CREATE TRIGGER staff_hire_date_update_valid
BEFORE UPDATE ON staff_members
FOR EACH ROW
BEGIN
  IF NOT (NEW.hire_date <=> OLD.hire_date)
     AND NEW.hire_date IS NOT NULL
     AND NEW.hire_date > CURRENT_DATE() THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Hire date cannot be in the future.';
  END IF;
END;

DROP TRIGGER IF EXISTS students_birth_date_insert_valid;
CREATE TRIGGER students_birth_date_insert_valid
BEFORE INSERT ON students
FOR EACH ROW
BEGIN
  IF NEW.date_of_birth IS NOT NULL
     AND NEW.date_of_birth > DATE_SUB(CURRENT_DATE(), INTERVAL 3 YEAR) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Student must be at least 3 years old.';
  END IF;
END;

DROP TRIGGER IF EXISTS students_birth_date_update_valid;
CREATE TRIGGER students_birth_date_update_valid
BEFORE UPDATE ON students
FOR EACH ROW
BEGIN
  IF NOT (NEW.date_of_birth <=> OLD.date_of_birth)
     AND NEW.date_of_birth IS NOT NULL
     AND NEW.date_of_birth > DATE_SUB(CURRENT_DATE(), INTERVAL 3 YEAR) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Student must be at least 3 years old.';
  END IF;
END;
