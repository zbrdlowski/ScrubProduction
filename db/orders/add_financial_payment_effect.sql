-- Existing movements keep their historical effect on the order value.
-- New payments explicitly choose whether they change that value.
-- Safe to run again when deploying the PHP/JS changes.
SET @payment_effect_sql = IF(
  EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_financial_adjustments'
      AND COLUMN_NAME = 'affects_order_total'),
  'SELECT 1',
  'ALTER TABLE order_financial_adjustments ADD COLUMN affects_order_total TINYINT(1) NOT NULL DEFAULT 1 AFTER amount'
);
PREPARE payment_effect_stmt FROM @payment_effect_sql;
EXECUTE payment_effect_stmt;
DEALLOCATE PREPARE payment_effect_stmt;
