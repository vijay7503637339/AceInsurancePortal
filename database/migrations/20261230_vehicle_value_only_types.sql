-- Allow non-owned trailer and trailer-interchange records to omit VIN.
-- The VIN column remains unique for ordinary vehicles; MySQL permits multiple NULL values in a unique index.
ALTER TABLE vehicles MODIFY COLUMN vin VARCHAR(50) NULL;
