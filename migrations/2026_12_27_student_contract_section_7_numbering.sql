-- Update section numbers by stable package code. All fees and existing package IDs are retained.
UPDATE fee_packages AS p
JOIN (
    SELECT 'p70' AS code, 1 AS section_no
    UNION ALL SELECT 'p74', 2
    UNION ALL SELECT 'p75', 3
    UNION ALL SELECT 'p75promo', 4
    UNION ALL SELECT 'p76', 5
    UNION ALL SELECT 'p77loa', 6
    UNION ALL SELECT 'p77loalawyer', 7
    UNION ALL SELECT 'p714', 8
    UNION ALL SELECT 'p719', 9
    UNION ALL SELECT 'p720', 10
    UNION ALL SELECT 'p710', 11
    UNION ALL SELECT 'p710b', 12
    UNION ALL SELECT 'p710promo', 13
    UNION ALL SELECT 'p7tcf1', 14
    UNION ALL SELECT 'p7tcf2', 14
    UNION ALL SELECT 'p716', 15
    UNION ALL SELECT 'p717', 16
    UNION ALL SELECT 'p71', 17
    UNION ALL SELECT 'p72', 18
    UNION ALL SELECT 'p711', 19
    UNION ALL SELECT 'p73', 20
    UNION ALL SELECT 'p712', 21
    UNION ALL SELECT 'p718', 22
    UNION ALL SELECT 'p77', 23
    UNION ALL SELECT 'p721', 24
    UNION ALL SELECT 'p78', 25
    UNION ALL SELECT 'p713', 26
    UNION ALL SELECT 'p79', 27
    UNION ALL SELECT 'p715', 28
) AS numbering ON numbering.code = p.code
SET p.title = REGEXP_REPLACE(
    p.title,
    '^7[.][0-9]+[A-Z]?[[:space:]]+',
    CONCAT('7.', numbering.section_no, ' ')
)
WHERE p.title REGEXP '^7[.][0-9]+[A-Z]?[[:space:]]+';
