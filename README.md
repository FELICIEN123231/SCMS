# School Staff and Student ID Card Management System

SCMS includes a responsive public landing page, a PHP/MySQL sign-in flow, school-scoped student and class management, role-based access control, an instant public QR/code ID verification portal (`verify.php`), self-service password recovery (`forgot-password.php`), and system settings management (`settings.php`). Authentication supports active accounts with the `super_admin`, `school_admin`, `registrar`, `teacher`, and `staff` roles.

## Current features

- Responsive home page with a feature overview and links to sign-in and public verification.
- Username-or-email and password login.
- Password visibility toggle and generic invalid-credential errors.
- Database-backed user lookup and password verification using PHP `password_verify()` and prepared PDO statements.
- CSRF tokens, strict-mode HTTP-only SameSite session cookies, and session ID rotation after successful sign-in.
- Protected dashboard that reads the active user's current details and role from MySQL; the session stores only the authenticated user's ID.
- The dashboard loads student, staff, and ID-card totals, recent records, registration and card issuance trends, card status breakdowns, and platform school counts from the authenticated `api/dashboard_data.php` endpoint. School users see only records from their assigned school and must have the corresponding `students.view`, `staff.view`, or `cards.view` permission; super administrators see platform-wide results. The dashboard refreshes every 30 seconds and when the page becomes visible or focused, while preserving the last successful data if a refresh fails.
- Admin-only user management page for creating accounts and updating profile, role, status, and password directly in MySQL. The last active administrator cannot be disabled or demoted.
- Numbered SQL migrations run automatically, under a MySQL advisory lock, on the first database-backed request in each PHP process.
- School-scoped classes and student records are managed through the Students area. Classes are unique by school, class name, and section; student rows reference the school-specific class registry with a composite foreign key. The Classes page supports class creation, editing, and deletion, enrollment counts, class-specific student rosters, CSV downloads, print-to-PDF, and transfers between classes at the same school. Student creation and editing use registered classes, while CSV import and bulk updates validate and preserve class assignments. Existing `students.*` permissions govern student and class management. `add_students.php`, `edit_students.php`, `import_students.php`, and `bulk_update_students.php` provide the corresponding workflows. Student records can also be selected directly when generating student ID cards.
- Authorized card users can browse school-scoped card templates, preview them with synthetic sample data, and select the school's default template. The student gallery includes a blue-and-gold landscape design whose name, logo, and colors come from the selected school's branding. Its semantic markup and standalone styles are in `assets/templates/student-id-card.html` and `assets/css/student-id-card.css`.
- Users with `cards.view` can open **Generate Cards** from ID Cards. Its class filter is loaded from the selected school's database on page load and when switching to student cards. The school-scoped workflow searches and filters active staff-directory records, user accounts, or students; prepares batches of up to 100; skips people with an active card; renders QR codes in the non-persistent review preview; and saves the confirmed batch transactionally. Generation uses an idempotency key and a locked per-school/type card-number sequence. Users with `cards.print` can export saved cards as individual-card or A4/US Letter print-sheet PDFs, or as 300-DPI PNGs in a ZIP. QR code preview and PDF/PNG rendering use pinned QRCode.js, html2canvas, jsPDF, and JSZip browser assets from jsDelivr; the browser must be able to reach that CDN for preview and export.
- POST-only sign-out with CSRF validation.
- Public ID card verification portal (`verify.php`) supporting live camera QR scanning, image drag-and-drop decoding, and manual card number lookup, backed by the `api/verify_card.php` endpoint.
- Self-service password recovery (`forgot-password.php`) using cryptographically secure, single-use tokens expiring in one hour with audit logging.
- Signed-in user profile management and password changes (`profile.php`).
- School branding, ID card policy configuration, and system health status (`settings.php`).
- User directory export to CSV (`export_users.php`) and login activity tracking.
- Role-based permissions supporting `super_admin`, `school_admin`, `registrar`, `teacher`, and `staff`.

Authentication and dashboard access require MySQL configuration and user accounts.

## Project structure

```text
SCMS/
├── auth.php              # Secure session, CSRF, and authentication helpers
├── config/
│   ├── .htaccess         # Blocks direct web access to configuration files
│   ├── database.php      # Shared PDO connection to MySQL database scms
├── dashboard.php         # Protected signed-in landing page
├── users.php             # Admin-only MySQL account management
├── card_generator.php    # School-scoped card batch preview, save, and export
├── database/
│   ├── .htaccess         # Blocks direct web access to database files
│   ├── migrations/       # Numbered, automatically applied SQL migrations
│   └── schema.sql        # Manual bootstrap schema and initial admin
├── export_users.php          # User registry CSV export endpoint
├── forgot-password.php   # Account help and administrator referral
├── home.php              # Public landing page
├── login.css             # Sign-in and dashboard styling
├── login.js              # Password visibility toggle
├── login.php             # Sign-in form and authentication
├── logout.php            # CSRF-protected sign-out
├── profile.php           # In-app user profile & password update
├── settings.php          # School branding, card policies, and system health
├── verify.php            # Public ID card verification portal with QR scanner
├── includes/
│   └── card_generator_service.php # Batch selection, rendering, and numbering helpers
├── script.js             # Public home page navigation behavior
├── styles.css            # Public home page styles
└── README.md
```

## Requirements

- PHP 8.0 or later with PDO and `pdo_mysql` enabled.
- MySQL or MariaDB.
- Apache with PHP enabled (XAMPP is supported).
- HTTPS for production use. HTTP is acceptable for local development only.

## XAMPP setup

1. Place the project in `C:\xampp\htdocs\SCMS`.
2. Start Apache and MySQL from the XAMPP Control Panel.
3. Import `database/schema.sql` in phpMyAdmin. It creates the `scms` database, the `users` table, and an initial administrator if one does not already exist.
4. Create two MySQL accounts. Restrict the application account to the privileges it needs for account management; keep the migration account separate and use it only for the application's trusted SQL migrations. For example, after creating the database and importing the schema, an administrator can grant:

   ```sql
   GRANT SELECT, INSERT, UPDATE ON scms.users TO 'scms_app'@'127.0.0.1';
   GRANT ALL PRIVILEGES ON scms.* TO 'scms_migrator'@'127.0.0.1';
   ```

   Create those MySQL accounts with strong, unique passwords before applying grants. The migration account needs DDL privileges to create the migration-version table and apply SQL changes; do not use it as the normal application account.

5. Configure the following environment variables for the Apache process, then restart Apache:

   | Variable | Example |
   |---|---|
   | `SCMS_DB_HOST` | `127.0.0.1` (optional; the default) |
   | `SCMS_DB_USER` | `scms_app` |
   | `SCMS_DB_PASSWORD` | The application user's password |
   | `SCMS_MIGRATION_DB_USER` | `scms_migrator` |
   | `SCMS_MIGRATION_DB_PASSWORD` | The migration user's password |

   `config/database.php` provides the shared PDO connection for authentication and protected pages. The database name is fixed to `scms`; the host defaults to `127.0.0.1`. Credentials are read only from environment variables and are not stored in the project. On Windows, configure them as environment variables available to Apache (for example, System variables through **System Properties → Advanced → Environment Variables**) and restart Apache after setting them.

6. On the first database-backed request, pending files in `database/migrations/` are applied once and recorded in `schema_migrations`. The runner serializes migration execution with a MySQL advisory lock. Every new migration file must use a unique name such as `003_add_students.sql`; review and back up the database before adding migrations. Migration SQL runs automatically with the migration account's privileges, including any destructive statements, so only trusted, reviewed files belong in this directory.

Migration `025_ten_digit_phone_numbers.sql` adds write-time database guards for staff, student/guardian, school, and user phone fields. Non-empty values must be exactly 10 ASCII digits; blank and `NULL` remain allowed. Existing records are not rewritten. If an older value does not meet the new rule, correct it through the appropriate management page when that record is next edited.

Migration `026_staff_student_date_validation.sql` rejects future staff hire dates and student birth dates that indicate an age under three on inserts or when those date fields are changed. Existing dates are preserved and can be corrected through staff/student management pages.

Migration `027_card_generation_batches.sql` adds idempotent card-generation batch records, links generated cards to their batch, and initializes per-school card-number sequences from existing card numbers.

7. Open [http://localhost/SCMS/home.php](http://localhost/SCMS/home.php) and choose **Sign in**, or visit [http://localhost/SCMS/login.php](http://localhost/SCMS/login.php). Signed-in administrators can select **Manage users** from the dashboard.

The public home and account-help pages can load without a database. Sign-in and protected dashboard requests require the `scms` database, imported schema, and both sets of configured database credentials because pending migrations run automatically. Credentials are not stored in local project files. No `.env` file is used.

## Authentication and roles

The `users` table stores a unique username and email, a `password_hash`, role, and account status. Only active accounts can sign in. Passwords are generated with PHP's `password_hash()`; the application verifies them with `password_verify()`. Unknown, disabled, and incorrect-password accounts receive the same generic credentials error.

Accepted roles are `admin`, `registrar`, and `staff`. After successful database-backed authentication, the regenerated PHP session stores only the user's ID. The dashboard uses that ID to read the current profile and role from MySQL on each request. User account creation and editing are restricted to administrators; the account-management page validates input, uses prepared statements, and prevents removing the last active administrator.

Self-service password reset and password change screens are not available yet. The **Forgot password?** link directs users to contact their school SCMS administrator. Before production use, replace the initial password by generating a new hash with PHP and updating the admin's `password_hash` in the database.

## Security notes

- Set HTTPS in production; the session cookie's `Secure` flag is enabled when PHP detects an HTTPS request.
- Keep database credentials outside the repository and restrict the database account to the application database.
- Keep migration credentials separate from the application credentials. Any new numbered migration executes automatically on a database-backed request with the migration account's privileges.
- The application does not include account registration, reset emails, comprehensive audit logging, or login rate limiting.
- Do not use this starter authentication flow with real student data until deployment security, account provisioning, backup, and operational controls have been reviewed.

## Card templates

The Card Templates page is a read-only, school-scoped gallery. Users with `cards.view` can browse and filter available designs, preview cards populated with synthetic sample values, and select an active template as the school's default. Template authoring, editing, activation/deactivation, deletion, and prompt-driven generation are disabled. The `ai_generate_template.php` endpoint and its provider/local generation services have been removed, so no AI API key or cURL dependency is needed for templates.

Card templates remain in the database because issuing and exporting ID cards use saved layouts. Existing card records retain their template references, and the card renderer continues to substitute the actual selected person's data at issue/print time. Migrations `018_template_editor_settings.sql` and `020_template_creator.sql` remain in migration history; their optional columns are retained for compatibility and are no longer read by the gallery. Migration `019_seed_default_card_template.sql` assigns a default to schools that do not yet have one. New migration `021_remove_template_authoring_permissions.sql` removes the obsolete `templates.generate` and `templates.manage` permissions and role mappings without dropping saved templates or altering issued cards.

## School logo branding

Each school's current logo is stored as a unique path in `schools.logo_url`; image files are stored under `uploads/school-logos/`. School creation and edit forms accept PNG, JPEG, and WebP files up to 2 MB. `logo_version` is incremented when an existing school's logo changes, and rendered logo URLs include that version to avoid stale browser caches. Migration `022_school_logo_version_and_card_branding.sql` adds the version column and adds the school-logo token to existing standard card templates.

The shared navigation, school-management views, card previews, and card exports resolve the current logo from the database on each request. Student and staff card templates use `{{SCHOOL_LOGO_URL}}`; layouts without that token receive a fallback logo during rendering. The card and template pages add a default template for either card type if a school is missing one. New exports use the current logo, but already printed or downloaded cards are static and must be regenerated and reprinted after a logo change.
