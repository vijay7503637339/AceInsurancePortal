-- Add an Open / Closed lifecycle status to endorsements.
-- Safe after importing schema.sql or running migration 009:
-- the column is added only if it does not already exist.
SET @endorsement_status_exists = (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'endorsements'
    AND COLUMN_NAME = 'status'
);
SET @endorsement_status_sql = IF(
  @endorsement_status_exists = 0,
  "ALTER TABLE endorsements ADD COLUMN status ENUM('open','closed') NOT NULL DEFAULT 'open' AFTER summary",
  "SELECT 'endorsements.status already exists' AS migration_status"
);
PREPARE endorsement_status_stmt FROM @endorsement_status_sql;
EXECUTE endorsement_status_stmt;
DEALLOCATE PREPARE endorsement_status_stmt;
