-- REVERT (2026-12-16) of plastics_on_the_way_like_check_stock.sql.
-- phpMyAdmin: select the application database, then import this file.
-- Restores CHECK_STOCK as the only condition status in Plastics - Check Stock
-- and restores the original ON_THE_WAY sort_order of 120.
-- Does not change Plastics - In Progress, policy scopes, or order/item records.
-- Finds rows by name/code, not by numeric IDs. Safe to run again.
-- After OK, save Plastics - Check Stock in the application with its existing
-- allowed order statuses selected to recalculate existing orders.

SET NAMES utf8mb4;
START TRANSACTION;

SELECT COUNT(*), MIN(id), COALESCE(SUM(
    result_order_status_code = 'PLASTICS_IN_STOCK'
    AND priority = 5 AND active = 1 AND stop_on_match = 1
), 0)
INTO @plastics_revert_policy_count, @plastics_revert_policy_id,
     @plastics_revert_policy_valid
FROM status_workflow_rules
WHERE name = 'Plastics - Check Stock';

SELECT COUNT(*), MIN(id), COALESCE(SUM(
    department = 'P' AND condition_type = 'status' AND operator = 'IN'
    AND REPLACE(REPLACE(UPPER(TRIM(status_code)), '|', ','), ' ', '')
        IN ('CHECK_STOCK', 'CHECK_STOCK,ON_THE_WAY', 'ON_THE_WAY,CHECK_STOCK')
), 0)
INTO @plastics_revert_condition_count, @plastics_revert_condition_id,
     @plastics_revert_condition_valid
FROM status_workflow_rule_conditions
WHERE rule_id = @plastics_revert_policy_id;

SELECT
    COALESCE(SUM(code = 'CHECK_STOCK' AND active = 1 AND sort_order = 5), 0),
    COALESCE(SUM(code = 'ON_THE_WAY' AND active = 1), 0),
    COALESCE(SUM(code = 'ON_THE_WAY' AND active = 1 AND sort_order IN (6, 120)), 0)
INTO @plastics_revert_check_count, @plastics_revert_way_count,
     @plastics_revert_way_order_valid
FROM status_definitions
WHERE scope = 'item' AND department = 'P';

-- Skip BOTH updates if later changes differ from the original/reviewed setup.
SET @plastics_revert_can_apply = (
    @plastics_revert_policy_count = 1 AND @plastics_revert_policy_valid = 1
    AND @plastics_revert_condition_count = 1 AND @plastics_revert_condition_valid = 1
    AND @plastics_revert_check_count = 1 AND @plastics_revert_way_count = 1
    AND @plastics_revert_way_order_valid = 1
);

UPDATE status_workflow_rule_conditions
SET status_code = 'CHECK_STOCK'
WHERE id = @plastics_revert_condition_id AND @plastics_revert_can_apply = 1;

UPDATE status_definitions
SET sort_order = 120
WHERE scope = 'item' AND department = 'P' AND code = 'ON_THE_WAY'
  AND active = 1 AND sort_order = 6 AND @plastics_revert_can_apply = 1;

COMMIT;

SELECT CASE WHEN @plastics_revert_can_apply = 1
    THEN 'OK - revert hotovy: policy obsahuje iba CHECK_STOCK; On the way ma poradie 120.'
    ELSE 'STOP - nastavenie sa lisi od ocakavaneho; skript nic nezmenil.'
END AS vysledok;

SELECT r.id AS policy_id, r.name, r.priority, r.active, r.stop_on_match,
       r.result_order_status_code, c.department, c.operator, c.status_code
FROM status_workflow_rules r
LEFT JOIN status_workflow_rule_conditions c ON c.rule_id = r.id
WHERE r.name IN ('Plastics - Check Stock', 'Plastics - In Progress')
ORDER BY r.priority, r.id, c.sort_order, c.id;

SELECT id, code, label, sort_order AS poradie
FROM status_definitions
WHERE scope = 'item' AND department = 'P'
  AND code IN ('CHECK_STOCK', 'ON_THE_WAY')
ORDER BY sort_order, id;
