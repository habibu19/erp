-- Run once after uploading fixed pages.
-- This inserts OUT stock_activity for approved invoices that are not yet in stock_activity.
-- It allows negative stock balances so debts of simcard/business unit stock are visible.

START TRANSACTION;

INSERT INTO stock_activity
(stock_type, stock_id, business_unit, quantity_added, old_total, new_total, activity_date, created_by, note)
SELECT
    'simcard',
    COALESCE((SELECT id FROM simcard_stock ORDER BY id ASC LIMIT 1), 1),
    'HALOTEL LINE',
    -SUM(CASE WHEN ii.qty IS NULL OR ii.qty <= 0 THEN 1 ELSE ii.qty END),
    0,
    -SUM(CASE WHEN ii.qty IS NULL OR ii.qty <= 0 THEN 1 ELSE ii.qty END),
    CONCAT(i.invoice_date, ' 00:00:00'),
    COALESCE(i.approved_by, i.created_by),
    CONCAT('Invoice ', i.invoice_no, ' approved - simcard deducted')
FROM invoices i
JOIN invoice_items ii ON ii.invoice_id = i.id
WHERE i.invoice_status = 'approved'
  AND NOT EXISTS (
      SELECT 1 FROM stock_activity sa
      WHERE sa.stock_type = 'simcard'
        AND sa.note LIKE CONCAT('%', i.invoice_no, '%')
  )
GROUP BY i.id, i.invoice_no, i.invoice_date, i.approved_by, i.created_by;

INSERT INTO stock_activity
(stock_type, stock_id, business_unit, quantity_added, old_total, new_total, activity_date, created_by, note)
SELECT
    'business_unit',
    COALESCE(bus.id, 1),
    CASE WHEN UPPER(COALESCE(ii.business_unit, i.business_unit, 'LESOTECH')) LIKE '%PERSONAL%' THEN 'Personal' ELSE 'Lesotech' END,
    -SUM(CASE WHEN ii.qty IS NULL OR ii.qty <= 0 THEN 1 ELSE ii.qty END),
    0,
    -SUM(CASE WHEN ii.qty IS NULL OR ii.qty <= 0 THEN 1 ELSE ii.qty END),
    CONCAT(i.invoice_date, ' 00:00:00'),
    COALESCE(i.approved_by, i.created_by),
    CONCAT('Invoice ', i.invoice_no, ' approved - ', CASE WHEN UPPER(COALESCE(ii.business_unit, i.business_unit, 'LESOTECH')) LIKE '%PERSONAL%' THEN 'Personal' ELSE 'Lesotech' END, ' stock deducted')
FROM invoices i
JOIN invoice_items ii ON ii.invoice_id = i.id
LEFT JOIN business_unit_stock bus
  ON UPPER(bus.business_unit) = CASE WHEN UPPER(COALESCE(ii.business_unit, i.business_unit, 'LESOTECH')) LIKE '%PERSONAL%' THEN 'PERSONAL' ELSE 'LESOTECH' END
WHERE i.invoice_status = 'approved'
  AND NOT EXISTS (
      SELECT 1 FROM stock_activity sa
      WHERE sa.stock_type = 'business_unit'
        AND sa.note LIKE CONCAT('%', i.invoice_no, '%')
  )
GROUP BY i.id, i.invoice_no, i.invoice_date, i.approved_by, i.created_by,
         CASE WHEN UPPER(COALESCE(ii.business_unit, i.business_unit, 'LESOTECH')) LIKE '%PERSONAL%' THEN 'Personal' ELSE 'Lesotech' END,
         bus.id;

UPDATE invoices
SET simcard_stock_deducted = 1
WHERE invoice_status = 'approved'
  AND EXISTS (SELECT 1 FROM invoice_items ii WHERE ii.invoice_id = invoices.id);

UPDATE simcard_stock
SET total = (
    SELECT COALESCE(SUM(quantity_added),0)
    FROM stock_activity
    WHERE stock_type = 'simcard'
)
ORDER BY id ASC
LIMIT 1;

UPDATE business_unit_stock bus
SET total = (
    SELECT COALESCE(SUM(sa.quantity_added),0)
    FROM stock_activity sa
    WHERE sa.stock_type = 'business_unit'
      AND UPPER(sa.business_unit) = UPPER(bus.business_unit)
);

COMMIT;
