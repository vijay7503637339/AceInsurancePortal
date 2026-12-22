# Manual test checklist
- Import database/schema.sql into an empty test database.
- Create first admin with scripts/create_admin.php (CLI only).
- Verify Agency Login accepts admin and staff; Customer Login accepts customers only.
- Create an insured record and confirm DOT number and email.
- Signup with unknown DOT or mismatched email must fail.
- Verify email code expiry and attempt limit, then create a password.
- Ensure customer sees only their insured profile and policies.
- Verify staff can do CRUD but gets HTTP 403 for /agency/audit-logs.php.
- Verify admin can view audit logs with staff CRUD actions.
- Test FK protections for deleting linked records.
- Configure SMTP and HTTPS before production use.

- In Claims Management, add a claim with Truck Trailer VIN and Driver Name; confirm both values save and appear when editing the claim.
- Edit the Truck Trailer VIN and Driver Name; confirm the new values persist and both changes appear in claim change history.
- Search Claims by Truck Trailer VIN and Driver Name.


## Coverage-specific policy numbers

- Add a policy with only Motor Truck Cargo selected, leave Automobile Liability unselected, save successfully without a parent Policy Number.
- Add a policy with only Physical Damage selected and save successfully without a parent Policy Number.
- Add a policy with Automobile Liability selected and enter its own optional Policy Number, Start Date and End Date.
- Add a policy with multiple coverages and confirm each coverage's Policy Number and dates remain independent after save and edit.
- Edit an existing legacy policy and confirm its Automobile Liability number/period is prefilled after migration; save without changing it and confirm no data is lost.
- Confirm Policy List does not display the legacy parent Policy Number column; coverage status badges continue to show selected coverages and status.
- Run Migration 013 against a copy of the production database first; confirm only Automobile Liability rows receive legacy parent number/date values and non-Automobile coverages are unchanged.
- Confirm Customer Coverage Cards, Admin Insured View, expiring-coverage dashboard, certificates, cab cards, finance links and endorsement records use coverage-specific values or a Policy Record ID, not the legacy parent number.
