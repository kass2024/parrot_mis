-- Canada’s Express Entry French coaching packages and their payment schedules.
ALTER TABLE IF EXISTS fm_invoices
    ADD COLUMN IF NOT EXISTS program_code VARCHAR(20) NOT NULL DEFAULT 'mobility' AFTER application_id;

INSERT INTO fee_packages (code, title, currency, total_amount, total_expected)
SELECT p.code, p.title, 'CAD', p.total, p.total
FROM (
    SELECT 'p7tcf1' AS code, '7.12A Canada – Express Entry French Coaching – Package 1: Basic French knowledge' AS title, 4500.00 AS total
    UNION ALL
    SELECT 'p7tcf2', '7.12B Canada – Express Entry French Coaching – Package 2: Complete beginners', 6000.00
) AS p
WHERE NOT EXISTS (SELECT 1 FROM fee_packages existing WHERE BINARY existing.code = BINARY p.code);

INSERT INTO fee_items (package_id, name, amount, currency)
SELECT p.id, i.name, CASE p.code WHEN 'p7tcf1' THEN 2250.00 ELSE 3000.00 END, 'CAD'
FROM fee_packages AS p
CROSS JOIN (
    SELECT 1 AS installment, 'First installment – Before starting the coaching' AS name
    UNION ALL
    SELECT 2, 'Second installment – 72 hours before taking the TCF Canada examination'
) AS i
WHERE p.code IN ('p7tcf1', 'p7tcf2')
  AND NOT EXISTS (
      SELECT 1 FROM fee_items existing WHERE existing.package_id = p.id
        AND BINARY CONVERT(existing.name USING utf8mb4) = BINARY CONVERT(i.name USING utf8mb4)
  )
ORDER BY p.id, i.installment;
