-- Set USD for section 7.13 and its installment catalog without changing the amounts.
UPDATE fee_packages AS p
LEFT JOIN fee_items AS i ON i.package_id = p.id
SET p.currency = 'USD', i.currency = 'USD'
WHERE p.code IN ('p7tcf1', 'p7tcf2');
