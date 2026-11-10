# School Staff and Student ID Card Management System

SCMS currently includes a responsive public landing page and a basic PHP/MySQL sign-in flow. Authentication supports active accounts with the `admin`, `registrar`, and `staff` roles. The dashboard confirms the signed-in user's role, but student/staff management, card generation, and public ID verification modules are not implemented yet.

## Current features

- Responsive home page with a feature overview and links to sign-in and public verification.
- Username-or-email and password login.
- Password visibility toggle and generic invalid-credential errors.
- Database-backed user lookup and password verification using PHP `password_verify()` and prepared PDO statements.
- CSRF tokens, strict-mode HTTP-only SameSite session cookies, and session ID rotation after successful sign-in.
- Protected dashboard that reads the active user's current details and role from MySQL; the session stores only the authenticated user's ID.
- Admin-only user management page for creating accounts and updating profile, role, status, and password directly in MySQL. The last active administrator cannot be disabled or demoted.
- Numbered SQL migrations run automatically, under a MySQL advisory lock, on the first database-backed request in each PHP process.
- Authorized template users can generate validated staff or student card design previews through the configured AI provider. Generated designs use SCMS-owned HTML/CSS and can be saved by Super Admins.
- POST-only sign-out with CSRF validation.
- Account-help page; self-service password reset is not configured.
- Three accepted account roles: `admin`, `registrar`, and `staff`.

`verify.php` is linked from the public pages but is not included yet. Authentication and dashboard access require MySQL configuration and user accounts.

## Project structure

```text
SCMS/
├── auth.php              # Secure session, CSRF, and authentication helpers
├── config/
│   ├── .htaccess         # Blocks direct web access to configuration files
│   ├── database.php      # Shared PDO connection to MySQL database scms
├── dashboard.php         # Protected signed-in landing page
├── users.php             # Admin-only MySQL account management
├── database/
│   ├── .htaccess         # Blocks direct web access to database files
│   ├── migrations/       # Numbered, automatically applied SQL migrations
│   └── schema.sql        # Manual bootstrap schema and initial admin
├── forgot-password.php   # Account help and administrator referral
├── home.php              # Public landing page
├── login.css             # Sign-in and dashboard styling
├── login.js              # Password visibility toggle
├── login.php             # Sign-in form and authentication
├── logout.php            # CSRF-protected sign-out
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

## AI card template generation

The Card Templates page provides prompt-driven design previews to users with the `templates.generate` permission (Super Admin, School Admin, and Registrar by default). Only users with `templates.manage` can save templates; this is granted to Super Admin by default, matching the existing template-management boundary. Migration `017_template_ai_permissions.sql` adds these permissions and role mappings.

Generation works without a provider key. When `SCMS_AI_API_KEY` is absent, SCMS uses a local prompt-to-theme generator to choose a supported layout variant and palette from prompt keywords, then renders the preview with the same safe SCMS markup. This does not call an external model; the page identifies the result as a local prompt-based preview. Configure an API key only if provider-backed generation is desired. Never place provider credentials in browser code or source control:

| Variable | Purpose |
|---|---|
| `SCMS_AI_API_KEY` | Optional secret bearer token; if omitted, local generation is used |
| `SCMS_AI_API_URL` | Optional OpenAI-compatible Chat Completions endpoint; defaults to `https://api.openai.com/v1/chat/completions` |
| `SCMS_AI_MODEL` | Optional model identifier; defaults to `gpt-4o-mini` |

The endpoint requires PHP cURL. A configured remote endpoint must use HTTPS; HTTP is accepted only for localhost development. When configured, the provider request contains only the user's design prompt, card type, and chosen primary color—not school records or personal data. Users are instructed not to put identifying information in prompts. Generation is CSRF-protected, scoped to the user's authorized school, and limited to five requests per minute per session.

The model must return a small JSON design (one of four layout variants and a validated palette). SCMS rejects unsupported fields, invalid colors, and text/background combinations below 4.5:1 contrast, then builds the layout from fixed markup. Saving repeats validation and rebuilds the layout on the server; model-generated HTML, CSS, scripts, and external image URLs are not accepted. Preview uses synthetic sample data. Provider errors are returned as user-facing messages and technical transport details are written to the PHP error log without recording prompt contents.
