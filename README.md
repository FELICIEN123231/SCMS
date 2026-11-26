# School Card Management System (SCMS)

A multi-tenant **School & ID Card Management System** built with **PHP 8+**, **MySQL (PDO)**, **HTML5**, **CSS3**, and **JavaScript**.

## Features

- **Multi-Tenant School Management**: Manage multiple schools, school branding, logos, and academic years.
- **Role-Based Access Control (RBAC)**: Super Admin, School Admin, Registrar, Teacher, and Staff roles with granular permissions.
- **Staff Directory & Self-Registration Pipeline**: Staff onboarding, document uploads, application tracking (`track_application.php`), review workflow, and bulk CSV import/update.
- **Students, Classes & Bulk Promotion**: Student records, class/section registry (`classes.php`), class transfers, and academic-year bulk promotion/graduation (`promote_students.php`).
- **ID Card Templates, Batch Generation & QR Verification**: Customizable card templates, batch card generation, and public/authenticated QR verification (`verify.php`, `api/verify_card.php`).
- **XLSX Exports & Print Reports**: Native `.xlsx` exports with bold headings and auto-fitted columns (`includes/excel_export.php`), plus printable personnel/student/user reports.
- **Authentication Security**: `password_hash()` / `password_verify()`, CSRF token protection, progressive login rate-limiting/lockout, and TOTP MFA support.

---

## Project Structure

```text
SCMS/
├── api/                    # JSON/SSE API endpoints
├── assets/                 # CSS, JS, and static placeholder images
├── config/                 # Database PDO connection & migration runner
├── database/migrations/    # Ordered SQL schema migrations (001 - 039)
├── includes/               # Shared helpers (auth security, card services, XLSX export, topbar)
├── uploads/                # Runtime upload directories (contents excluded from Git)
├── session/                # Local PHP session directory (contents excluded from Git)
├── .env.example            # Environment variable template (copy to .env)
├── .gitignore              # Git exclusion rules for secrets, uploads, and temp files
├── auth.php                # Session, RBAC, CSRF, and audit logging core
├── dashboard.php           # Main authenticated dashboard
├── index.php / home.php    # Public landing page
└── login.php               # Authentication entry point
```

---

## Local Setup (XAMPP / Apache + MySQL)

1. **Clone the repository** into your web root (e.g., `htdocs/SCMS`):
   ```bash
   git clone https://github.com/FELICIEN123231/SCMS.git
   cd SCMS
   ```
2. **Create the MySQL database**:
   ```sql
   CREATE DATABASE scms CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```
3. **Configure environment variables**:
   - Copy `.env.example` to `.env` (ideally one directory above the web root, or in the project root for local XAMPP):
     ```ini
     SCMS_DB_HOST=127.0.0.1
     SCMS_DB_NAME=scms
     SCMS_DB_USER=your_app_db_user
     SCMS_DB_PASSWORD=your_strong_password
     SCMS_MIGRATION_DB_USER=your_migration_db_user
     SCMS_MIGRATION_DB_PASSWORD=your_strong_migration_password
     SCMS_APP_ENV=development
     ```
4. **Run database migrations**:
   - Schema migrations in `database/migrations/` (`001` through `039`) run automatically on the first request via `scms_run_migrations()` in `config/database.php` (tracked in the `schema_migrations` table).
5. **Default seeded admin**:
   - Migration `002_seed_admin.sql` creates an initial `admin` (`admin@example.org`) record if no admin exists. **Change or disable this account's password immediately after first login.**

---

## Deploying to Production (Hostinger)

1. **Create a MySQL Database & User in Hostinger hPanel**:
   - Note your Hostinger database name (e.g., `u123456789_scms`), username, password, and host (`localhost` or `127.0.0.1`).
2. **Upload Application Files**:
   - Deploy the repository into `public_html/` (or a subdomain folder) via Hostinger Git deployment, SFTP, or SSH.
   - Ensure `uploads/` and its subdirectories exist and are writable by PHP (`755` for directories, `644` for files).
3. **Place `.env` Outside `public_html` (Recommended)**:
   - Create `/home/<your_hostinger_user>/.env` (one directory **above** `public_html/`) with your production `SCMS_DB_HOST`, `SCMS_DB_NAME`, `SCMS_DB_USER`, `SCMS_DB_PASSWORD`, `SCMS_MIGRATION_DB_USER`, and `SCMS_MIGRATION_DB_PASSWORD`.
   - `config/database.php` automatically checks `dirname(__DIR__, 2) . '/.env'` first so credentials are never inside the public web root.
4. **Configure Apache Rewrite Rules (`.htaccess`)**:
   - Create `public_html/.htaccess` with rewrite rules for `/v/<code>` and `/verify/<code>` (without putting database passwords inside `.htaccess`), and ensure `display_errors = Off` in Hostinger PHP Configuration.
5. **Verify HTTPS & Permissions**:
   - Enable Force HTTPS in Hostinger hPanel.
   - Confirm `config/.htaccess` and `uploads/.htaccess` are present to block direct script execution in `uploads/` and direct access to `config/`.

---

## Security Checklist

- Never commit `.env`, `.htaccess`, database dumps, or `uploads/` user files to Git.
- Rotate any credentials that were previously stored in local `.htaccess` or test environments before going live.
- Use **PHP 8.1+** with `pdo_mysql`, `mbstring`, and `openssl` extensions enabled.
- Restrict `check_db.php` and CLI maintenance scripts (`remove_staff_id_cards.php`) or remove them from production servers.
