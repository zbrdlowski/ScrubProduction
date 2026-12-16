-- Correct the four December 2026 absences confirmed as TOIL.
-- Run in the application's database. Safe to run again.
-- Match each request by ID, employee, date range, original type and status.
-- Existing approvals, notes and dates remain intact.

START TRANSACTION;

UPDATE holiday_requests
SET request_type = 'toil'
WHERE request_type = 'other'
  AND status = 'approved'
  AND (
    (id = 222 AND employee_id = 41 AND start_date = '2026-12-07' AND end_date = '2026-12-07')
    OR (id = 223 AND employee_id = 41 AND start_date = '2026-12-08' AND end_date = '2026-12-08')
    OR (id = 224 AND employee_id = 41 AND start_date = '2026-12-11' AND end_date = '2026-12-11')
    OR (id = 228 AND employee_id = 44 AND start_date = '2026-12-10' AND end_date = '2026-12-10')
  );

SELECT ROW_COUNT() AS corrected_requests;

COMMIT;

SELECT id, employee_id, request_type, status, start_date, end_date
FROM holiday_requests
WHERE id IN (222, 223, 224, 228)
ORDER BY id;
