-- Migration 013: make policy numbers coverage-specific.
-- Existing parent policy_number/effective_date/expiration_date columns remain as legacy fields.
-- Existing Automobile Liability values are copied into its coverage_data object only when
-- Automobile Liability is selected and the coverage-specific values are currently blank.
-- The legacy parent values are intentionally not cleared, so old references remain recoverable.

ALTER TABLE policies
    MODIFY COLUMN policy_number VARCHAR(100) NULL;

UPDATE policies
SET coverage_data = JSON_SET(
    COALESCE(coverage_data, JSON_OBJECT()),
    '$.automobile_liability',
    JSON_SET(
        COALESCE(JSON_EXTRACT(coverage_data, '$.automobile_liability'), JSON_OBJECT()),
        '$.policy_number',
        COALESCE(
            NULLIF(JSON_UNQUOTE(JSON_EXTRACT(coverage_data, '$.automobile_liability.policy_number')), ''),
            NULLIF(policy_number, '')
        ),
        '$.effective_date',
        COALESCE(
            NULLIF(JSON_UNQUOTE(JSON_EXTRACT(coverage_data, '$.automobile_liability.effective_date')), ''),
            NULLIF(CAST(effective_date AS CHAR), '')
        ),
        '$.expiration_date',
        COALESCE(
            NULLIF(JSON_UNQUOTE(JSON_EXTRACT(coverage_data, '$.automobile_liability.expiration_date')), ''),
            NULLIF(CAST(expiration_date AS CHAR), '')
        )
    )
)
WHERE JSON_SEARCH(coverage_data, 'one', 'automobile_liability', NULL, '$.insurance_types') IS NOT NULL
  AND (
      NULLIF(policy_number, '') IS NOT NULL
      OR effective_date IS NOT NULL
      OR expiration_date IS NOT NULL
  );

-- policy_number remains UNIQUE for legacy non-NULL values. MySQL permits multiple NULL values
-- in a UNIQUE index, so new parent policy records do not need a global policy number.
