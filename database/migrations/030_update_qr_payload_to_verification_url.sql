-- Migration 030: Update legacy JSON qr_payloads in id_cards to verification URL format
UPDATE id_cards
SET qr_payload = CONCAT('verify.php?code=', COALESCE(NULLIF(person_code, ''), card_number))
WHERE qr_payload LIKE '{%' OR qr_payload IS NULL OR qr_payload = '';
