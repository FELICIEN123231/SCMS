-- Validate phone numbers on writes without rewriting legacy values. Empty and
-- NULL values remain valid because all application phone fields are optional.
-- Invalid historical values remain readable and must be corrected when edited.

DROP TRIGGER IF EXISTS staff_phone_insert_10_digits;
CREATE TRIGGER staff_phone_insert_10_digits
BEFORE INSERT ON staff_members
FOR EACH ROW
BEGIN
  IF NEW.phone IS NOT NULL AND NEW.phone <> '' AND NEW.phone NOT REGEXP '^[0-9]{10}$' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Phone number must contain exactly 10 digits.';
  END IF;
END;

DROP TRIGGER IF EXISTS staff_phone_update_10_digits;
CREATE TRIGGER staff_phone_update_10_digits
BEFORE UPDATE ON staff_members
FOR EACH ROW
BEGIN
  IF NOT (NEW.phone <=> OLD.phone)
     AND NEW.phone IS NOT NULL AND NEW.phone <> '' AND NEW.phone NOT REGEXP '^[0-9]{10}$' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Phone number must contain exactly 10 digits.';
  END IF;
END;

DROP TRIGGER IF EXISTS students_phone_insert_10_digits;
CREATE TRIGGER students_phone_insert_10_digits
BEFORE INSERT ON students
FOR EACH ROW
BEGIN
  IF (NEW.phone IS NOT NULL AND NEW.phone <> '' AND NEW.phone NOT REGEXP '^[0-9]{10}$')
     OR (NEW.guardian_phone IS NOT NULL AND NEW.guardian_phone <> '' AND NEW.guardian_phone NOT REGEXP '^[0-9]{10}$') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Phone numbers must contain exactly 10 digits.';
  END IF;
END;

DROP TRIGGER IF EXISTS students_phone_update_10_digits;
CREATE TRIGGER students_phone_update_10_digits
BEFORE UPDATE ON students
FOR EACH ROW
BEGIN
  IF (NOT (NEW.phone <=> OLD.phone)
      AND NEW.phone IS NOT NULL AND NEW.phone <> '' AND NEW.phone NOT REGEXP '^[0-9]{10}$')
     OR (NOT (NEW.guardian_phone <=> OLD.guardian_phone)
         AND NEW.guardian_phone IS NOT NULL AND NEW.guardian_phone <> '' AND NEW.guardian_phone NOT REGEXP '^[0-9]{10}$') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Phone numbers must contain exactly 10 digits.';
  END IF;
END;

DROP TRIGGER IF EXISTS schools_phone_insert_10_digits;
CREATE TRIGGER schools_phone_insert_10_digits
BEFORE INSERT ON schools
FOR EACH ROW
BEGIN
  IF NEW.phone IS NOT NULL AND NEW.phone <> '' AND NEW.phone NOT REGEXP '^[0-9]{10}$' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Phone number must contain exactly 10 digits.';
  END IF;
END;

DROP TRIGGER IF EXISTS schools_phone_update_10_digits;
CREATE TRIGGER schools_phone_update_10_digits
BEFORE UPDATE ON schools
FOR EACH ROW
BEGIN
  IF NOT (NEW.phone <=> OLD.phone)
     AND NEW.phone IS NOT NULL AND NEW.phone <> '' AND NEW.phone NOT REGEXP '^[0-9]{10}$' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Phone number must contain exactly 10 digits.';
  END IF;
END;

DROP TRIGGER IF EXISTS users_phone_insert_10_digits;
CREATE TRIGGER users_phone_insert_10_digits
BEFORE INSERT ON users
FOR EACH ROW
BEGIN
  IF NEW.telephone_number IS NOT NULL AND NEW.telephone_number <> ''
     AND NEW.telephone_number NOT REGEXP '^[0-9]{10}$' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Phone number must contain exactly 10 digits.';
  END IF;
END;

DROP TRIGGER IF EXISTS users_phone_update_10_digits;
CREATE TRIGGER users_phone_update_10_digits
BEFORE UPDATE ON users
FOR EACH ROW
BEGIN
  IF NOT (NEW.telephone_number <=> OLD.telephone_number)
     AND NEW.telephone_number IS NOT NULL AND NEW.telephone_number <> ''
     AND NEW.telephone_number NOT REGEXP '^[0-9]{10}$' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Phone number must contain exactly 10 digits.';
  END IF;
END;
