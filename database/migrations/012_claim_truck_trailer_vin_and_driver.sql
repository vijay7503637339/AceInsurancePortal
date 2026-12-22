-- Add truck/trailer VIN and driver name to Claim Master.
-- Safe to run once after pulling the Claims module update; each column is
-- added only when it does not already exist.

SET @truck_trailer_vin_exists = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'claims'
    AND COLUMN_NAME = 'truck_trailer_vin'
);
SET @truck_trailer_vin_sql = IF(
  @truck_trailer_vin_exists = 0,
  'ALTER TABLE claims ADD COLUMN truck_trailer_vin VARCHAR(50) NULL AFTER claim_side',
  'SELECT ''claims.truck_trailer_vin already exists'' AS migration_status'
);
PREPARE truck_trailer_vin_stmt FROM @truck_trailer_vin_sql;
EXECUTE truck_trailer_vin_stmt;
DEALLOCATE PREPARE truck_trailer_vin_stmt;

SET @driver_name_exists = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'claims'
    AND COLUMN_NAME = 'driver_name'
);
SET @driver_name_sql = IF(
  @driver_name_exists = 0,
  'ALTER TABLE claims ADD COLUMN driver_name VARCHAR(180) NULL AFTER truck_trailer_vin',
  'SELECT ''claims.driver_name already exists'' AS migration_status'
);
PREPARE driver_name_stmt FROM @driver_name_sql;
EXECUTE driver_name_stmt;
DEALLOCATE PREPARE driver_name_stmt;
