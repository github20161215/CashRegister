UPDATE tbl_cashiers SET password_hash='$2y$10$2Fr9PvOdnQ3g5eQvnXc1DuMHoFAUkwi0Y6WVRgsmeS0yTHsHi572G' WHERE employee_no='GX0001';
UPDATE tbl_cashiers SET password_hash='$2y$10$2Fr9PvOdnQ3g5eQvnXc1DuMHoFAUkwi0Y6WVRgsmeS0yTHsHi572G' WHERE employee_no='GX1027';
SELECT id, employee_no, name, role, password_hash FROM tbl_cashiers WHERE employee_no IN ('GX0001','GX1027');
