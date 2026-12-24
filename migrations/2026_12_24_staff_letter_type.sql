SET @col_exists := (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'staff_warning_letters'
    AND COLUMN_NAME = 'letter_type'
);
SET @sql := IF(
  @col_exists = 0,
  'ALTER TABLE staff_warning_letters ADD COLUMN letter_type VARCHAR(120) NOT NULL DEFAULT ''Warning letter'' AFTER subject',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
