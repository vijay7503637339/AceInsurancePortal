# Ace Insurance Portal — Phase 1 Foundation

PHP 8.1+ and MySQL foundation for an insurance portal with separate Customer Login and Agency Login (admin/staff share Agency Login).

## Phase 1 includes
- Customer/agency login foundation with password hashing, session hardening, CSRF tokens and role checks.
- DOT-gated customer signup: DOT and email must match the insured record maintained by agency; email verification code is required before password setup.
- Agency CRUD for insured customers, vehicles, policies and drivers.
- Admin-only staff creation and admin-only audit log viewer; staff actions are logged and staff cannot access logs.
- Base `transactions` and `claims` tables pending the detailed client field requirements.
- MySQL schema and cPanel setup guide.

## Install on cPanel
1. Set PHP to 8.1+ with PDO MySQL enabled.
2. Run `composer install --no-dev --optimize-autoloader` (FPDF, FPDI and PHPMailer are required; PHPMailer sends certificate emails through authenticated SMTP).
3. Create database/user in cPanel and import `database/schema.sql` using phpMyAdmin.
4. Copy `config/database.example.php` to `config/database.php` and enter credentials. Copy `config/mail.example.php` to `config/mail.php`. For Google Workspace, configure the mailbox SMTP username and a dedicated Google App Password in this server-only file; never commit `config/mail.php`.
5. Preferred: serve `public/` as the document root and keep `app/`, `config/`, `database/`, `storage/` and `vendor/` outside public HTTP access. For a cPanel subfolder deployment at `public_html/ace`, the root `.htaccess` supports `/ace/login.php` routes and denies direct web access to private project directories; this requires Apache `mod_rewrite` and `AllowOverride`.
6. Create the initial admin using CLI only: `php scripts/create_admin.php \"Portal Admin\" admin@example.com \"A-STRONG-PASSWORD\"`.
7. Configure/verify outbound email in `config/mail.php`. Certificate attachments use PHPMailer over authenticated SMTP. For Google Workspace, use `smtp.gmail.com`, port `587`, `tls` (STARTTLS), and the full mailbox address plus its Google App Password. The configured From address must match the authenticated mailbox. Verify delivery with a test recipient before production. Google may require 2-Step Verification and may restrict App Password availability by account policy.
8. Visit `/login.php`. Both admin and staff use Agency Login; customers use Customer Login.

## Important scope notes
- DOT checks match the locally stored insured/customer record. This is not an external FMCSA verification.
- Transactions and claims fields are starter fields until client confirms the specifications.
- Customer certificates use the supplied ACORD 25 template, MySQL policy/insured data, selected vehicles and customer-entered certificate-holder details, with authenticated preview/download and broker-email attachment delivery. This overlays values onto a static PDF and does not issue or validate coverage. Confirm template licensing and have the issuing agency review all certificate content.
- This foundation needs end-to-end testing with the client hosting, database, and mail settings before production.
- Use HTTPS and backups before handling real insurance/customer data.


## Certificate template
- The supplied ACORD 25 (2014/01) demo template is stored as a base64 source asset at `storage/templates/acord25-template.pdf.b64` and materialized into private storage on first certificate generation.
- Generated PDFs are stored under `storage/private/`, denied by the root `.htaccess`, and streamed only to the logged-in customer session that generated them. Confirm applicable licensing/authorization before commercial use.


## Multiple policy insurers and NAIC numbers
- Policy creation/editing supports Insurer A-F, with one company name and one NAIC number per insurer.
- On a fresh install, `database/schema.sql` includes the fields.
- On an existing database, run `database/migrations/001_policy_insurers_a_to_f.sql` exactly once after pulling the code. It preserves the legacy carrier as Insurer A and attempts to migrate an existing NAIC value from `coverage_data`.
- Certificate PDF overlays each populated insurer and NAIC in the corresponding ACORD Insurer A-F row. Cab Card uses Insurer A and its NAIC/company number.


## Own Company profile
- Only `admin` can open/save `/agency/own-company.php`; staff do not see the sidebar link and direct access is denied.
- Stores company name/address, contact person/phone/email, authorized signatory name and an optional private PNG/JPEG signature image.
- Existing database: run `database/migrations/002_own_company_settings.sql` once in phpMyAdmin. Fresh installs receive this table from `database/schema.sql`.
- Certificate PDFs read producer/contact/signature fields from this profile.
- Policy entry will use a dynamic Add Insurer UI backed by the existing Insurer A-F columns.


## Finance Billing Manage
- Admin and staff can manage Finance Billing entries from the agency sidebar.
- Includes listing, search/status filter, add/edit/delete actions, audit logging, client and optional policy association.
- Dropdown choices match the `04 Finance Billing` workbook sheet: Status, Coverage / Policy Type, Finance Company, Autopay and Payment Method.
- Existing database: run `database/migrations/003_finance_billing.sql` once in phpMyAdmin. Fresh installs receive the table from `database/schema.sql`.


## Claim Master module
- Admin and staff can access Claims Management.
- List-first flow includes search, Status/Coverage/Claim Side filters, Add/Edit/Delete, assigned team member and audit logging.
- Dropdown choices are sourced from the uploaded workbook's `02 CLAIM MASTER` sheet.
- Existing database: run `database/migrations/004_claim_master_fields.sql` once in phpMyAdmin, then run `database/migrations/012_claim_truck_trailer_vin_and_driver.sql` once to add Truck Trailer VIN and Driver Name. Fresh installs receive all claim fields through `database/schema.sql`.
- Loss Date maps to existing `incident_date`; Reported Date maps to `claim_date`; Coverage mirrors to legacy `claim_type`; Accident/Loss Summary mirrors to legacy `description`.


## Endorsement Management
- Admin and staff can process mid-term changes for an insured customer and one of that customer's policies.
- Supports adding/removing drivers, adding/removing vehicles, updating vehicle value, updating policy premium/fee/tax/total, adding/removing coverage and updating supported coverage limits/amounts.
- Removed drivers and vehicles are marked inactive instead of physically deleted so old policy and finance references remain intact.
- Each endorsement stores before/after data, customer/policy, actor and email-delivery status in the endorsements table. An event is also written to the standard Activity Logs.
- A notification email is attempted using the insured record email, with the customer portal email as a fallback. Status is saved as sent, failed or no_email. Configure config/mail.php and verify outbound mail/SMTP before production.
- Existing database: run database/migrations/009_endorsements.sql once in phpMyAdmin after pulling. Fresh installs receive the table from database/schema.sql.


## Separate Google Workspace mailbox for endorsements
- Certificate email delivery uses `config/mail.php` and its `certs@aceinsures.com` SMTP profile.
- Endorsement customer notifications use a separate `config/endorsement-mail.php` file, copied from `config/endorsement-mail.example.php`, with `endorsements@aceinsures.com` SMTP credentials.
- Configure the Endorsement mailbox with `smtp.gmail.com`, port `587`, `tls` (STARTTLS), and its dedicated Google App Password. The configured From address must match the authenticated SMTP username.
- Keep both private configuration files on the server only. They are excluded by `.gitignore`; never commit real App Passwords.


### Coverage-specific policy numbers (Migration 013)

Policy numbers are stored against each selected coverage inside `policies.coverage_data`. The parent `policies.policy_number` column is now legacy-only and nullable; new policy records do not require a parent policy number. Automobile Liability policy number and dates are entered and saved in `coverage_data.automobile_liability`, independently from Commercial General Liability, Physical Damage and Motor Truck Cargo.

For an existing installation, run `database/migrations/013_coverage_specific_policy_numbers.sql` once in phpMyAdmin (select the application database first). The migration makes the legacy parent column nullable and copies legacy parent policy number / period values into Automobile Liability only when that coverage is selected and its own value is blank. It deliberately preserves the old parent-column values for rollback/reference. The UNIQUE index is retained; MySQL allows multiple NULL values in a UNIQUE index.

Fresh installations get the nullable legacy column from `database/schema.sql`.
