-- phpMyAdmin: select the application database, then import this file.
-- Changes only the plastics policy condition and the On the way display order.
-- Does not depend on status ID 84 or policy ID 189. Safe to run again.
-- Existing orders are recalculated by opening Plastics - Check Stock in the
-- application and saving it with its existing allowed order statuses selected.

SET NAMES utf8mb4;
START TRANSACTION;

-- Check the policy and its single condition before applying either change.
SELECT COUNT(*), MIN(id), COALESCE(SUM(
    result_order_status_code = 'PLASTICS_IN_STOCK'
    AND priority = 5 AND active = 1 AND stop_on_match = 1
), 0)
INTO @plastics_policy_count, @plastics_policy_id, @plastics_policy_valid
FROM status_workflow_rules
WHERE name = 'Plastics - Check Stock';

SELECT COUNT(*), MIN(id), COALESCE(SUM(
    department = 'P' AND condition_type = 'status' AND operator = 'IN'
    AND REPLACE(REPLACE(UPPER(TRIM(status_code)), '|', ','), ' ', '')
        IN ('CHECK_STOCK', 'CHECK_STOCK,ON_THE_WAY', 'ON_THE_WAY,CHECK_STOCK')
), 0)
INTO @plastics_condition_count, @plastics_condition_id, @plastics_condition_valid
FROM status_workflow_rule_conditions
WHERE rule_id = @plastics_policy_id;

SELECT
    COALESCE(SUM(code = 'CHECK_STOCK' AND active = 1 AND sort_order = 5), 0),
    COALESCE(SUM(code = 'ON_THE_WAY' AND active = 1), 0),
    COALESCE(SUM(active = 1 AND sort_order <= 6
        AND code NOT IN ('CHECK_STOCK', 'ON_THE_WAY', 'READY')), 0)
INTO @plastics_check_count, @plastics_way_count, @plastics_order_conflicts
FROM status_definitions
WHERE scope = 'item' AND department = 'P';

-- If the configuration differs from the reviewed setup, skip BOTH updates.
SET @plastics_can_apply = (
    @plastics_policy_count = 1 AND @plastics_policy_valid = 1
    AND @plastics_condition_count = 1 AND @plastics_condition_valid = 1
    AND @plastics_check_count = 1 AND @plastics_way_count = 1
    AND @plastics_order_conflicts = 0
);

UPDATE status_workflow_rule_conditions
SET status_code = 'CHECK_STOCK,ON_THE_WAY'
WHERE id = @plastics_condition_id AND @plastics_can_apply = 1;

UPDATE status_definitions
SET sort_order = 6
WHERE scope = 'item' AND department = 'P' AND code = 'ON_THE_WAY'
  AND active = 1 AND @plastics_can_apply = 1;

COMMIT;

SELECT CASE WHEN @plastics_can_apply = 1
    THEN 'OK - policy obsahuje oba statusy; On the way ma poradie 6.'
    ELSE 'STOP - nastavenie sa lisi od ocakavaneho; skript nic nezmenil.'
END AS vysledok;

SELECT r.id AS policy_id, r.name, r.priority, r.active, r.stop_on_match,
       r.result_order_status_code, c.department, c.operator, c.status_code
FROM status_workflow_rules r
LEFT JOIN status_workflow_rule_conditions c ON c.rule_id = r.id
WHERE r.name = 'Plastics - Check Stock';

SELECT id, code, label, sort_order AS poradie
FROM status_definitions
WHERE scope = 'item' AND department = 'P'
  AND code IN ('CHECK_STOCK', 'ON_THE_WAY')
ORDER BY sort_order, id;
