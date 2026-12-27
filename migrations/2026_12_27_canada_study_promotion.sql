INSERT INTO fee_packages (code, title, currency, total_amount, total_expected)
SELECT 'p75promo', '7.3A Study in Canada – Promotional Fee Structure', 'CAD', 450.00, 450.00
WHERE NOT EXISTS (SELECT 1 FROM fee_packages WHERE code = 'p75promo');

INSERT INTO fee_items (package_id, name, amount, currency)
SELECT p.id, 'Registration and Application Fees', 450.00, 'CAD'
FROM fee_packages p
WHERE p.code = 'p75promo'
  AND NOT EXISTS (SELECT 1 FROM fee_items i WHERE i.package_id = p.id AND i.name = 'Registration and Application Fees');
