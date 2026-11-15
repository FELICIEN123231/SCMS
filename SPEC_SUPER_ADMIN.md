# SCMS Super Admin Role — Functional Specification

**Document version:** 1.0  
**Applies to:** School Staff and Student ID Card Management System (SCMS)  
**Role:** `super_admin`  
**Status:** Draft

---

## 1. Overview

The **Super Admin** is the highest-privileged role in SCMS. A Super Admin has unrestricted authority to manage all user accounts across every school registered in the system, including viewing, creating, updating, suspending, deleting, and auditing user activity. Unlike school-scoped administrators, the Super Admin is not bound to a single tenant and may act on any user record regardless of `school_id`.

This specification defines the functional capabilities, permissions, business rules, security constraints, and audit requirements for the Super Admin user management module.

---

## 2. Role Definition

| Attribute | Value |
|---|---|
| Role name | `super_admin` |
| Scope | Multi-school / system-wide |
| Can manage own account | Yes (with restrictions) |
| Can manage other Super Admins | Yes |
| Last-active-admin protection | Applies (cannot demote/disable/delete the final active admin) |
| Default permission set | All `admin.*` permissions |

---

## 3. Permissions

The Super Admin is granted the full `admin.*` permission set:

| Permission | Description |
|---|---|
| `admin.users` | Manage user accounts (CRUD) |
| `admin.roles` | Manage roles and role-permission assignments |
| `admin.audit` | View user activity / audit logs |
| `admin.settings` | Manage school settings |
| `admin.backup` | Backup and restore data |

Additional implied capabilities:
- `staff.view`, `staff.create`, `staff.edit`, `staff.delete`
- `students.view`, `students.create`, `students.edit`, `students.delete`
- `cards.*`, `reports.view`, `reports.export`

Permission checks use the existing `scms_has_permission()` helper, which queries `role_permissions` joined to `permissions`.

---

## 4. User Management Capabilities

### 4.1 View User Profiles

**Action:** `user.view`

**Capabilities:**
- List all users across all schools with pagination, search, and filters (role, status, school).
- View a detailed profile modal/drawer for any user: name, username, email, role, status, school, profile picture, created/updated timestamps, last login (if tracked).
- See avatar/profile picture in the user directory table.

**Business rules:**
- Results are not filtered by `school_id` for Super Admin (unlike school admins).
- Deleted users are excluded from active listings unless a "show deleted" filter is explicitly applied.

### 4.2 Create User Accounts

**Action:** `user.create`

**Capabilities:**
- Create a new user account for any school.
- Assign first name, last name, username, email, role, status, and optional profile picture.
- Set an initial password (minimum 12 characters enforced).
- Optional profile image upload (JPG/PNG/WebP, max 5 MB).

**Business rules:**
- Username and email must be unique system-wide.
- Role must exist within the target school's `roles` table.
- Audit log entry `user.create` recorded with `created_by`.

### 4.3 Update Account Details

**Action:** `user.edit`

**Capabilities:**
- Edit any user's first name, last name, username, email, role, status, and profile picture.
- Change a user's password (optional; if left blank, existing hash is preserved).
- Re-assign a user to a different school (Super Admin only).

**Business rules:**
- Username and email uniqueness re-validated on update.
- Role must be valid for the target school.
- Profile image replaces existing image; old file is not auto-deleted (retains history).
- Audit log entry `user.update` recorded with `updated_by`.

### 4.4 Reset Passwords

**Action:** `user.reset_password`

**Capabilities:**
- Initiate a password reset for any user without knowing the current password.
- Generate a secure temporary password or a time-limited reset token.
- Notify the user (email placeholder; actual email delivery is out of scope for this version).
- Force password change on next login (flag).

**Business rules:**
- New password must meet the minimum 12-character strength rule.
- Reset action is audited as `user.password_reset`.
- Super Admin cannot view existing password hashes in plain text.

### 4.5 Modify User Roles / Permissions

**Action:** `user.change_role`

**Capabilities:**
- Change a user's role to any role defined within their school.
- View the effective permissions of a role (permission matrix).
- Create/edit roles and assign permissions via `admin.roles`.

**Business rules:**
- A user can only hold one role at a time (per current schema: `users.role_id`).
- Changing a role immediately changes effective permissions on next request (session stores only `role_id`; dashboard re-reads role from DB).
- The last active administrator cannot be demoted to a non-admin role or disabled.

### 4.6 Suspend / Disable Accounts

**Action:** `user.suspend`

**Capabilities:**
- Set a user's `status` to `disabled` (temporary suspension).
- Re-enable a disabled account by setting `status` back to `active`.
- View suspension history via audit logs.

**Business rules:**
- Disabled accounts cannot sign in (`scms_require_auth` filters on `status = 'active'`).
- The last active administrator cannot be disabled.
- Self-suspension is blocked (a Super Admin cannot disable their own active admin account).

### 4.7 Delete Accounts

**Action:** `user.delete`

**Capabilities:**
- Permanently delete any user account.
- Confirm via modal before deletion.

**Business rules:**
- Cannot delete the currently authenticated Super Admin's own account.
- Cannot delete the last active administrator (guard prevents lockout).
- Deletion is audited as `user.delete` with `deleted_by`.
- Hard delete (row removed); no soft-delete tombstone by default unless `deleted_at` column is added in future.

---

## 5. Audit & Activity Logging

### 5.1 Audit Log Capture

All Super Admin user management actions are recorded via `scms_audit_log()`:

| Action | Entity Type | Metadata |
|---|---|---|
| `user.create` | `user` | `created_by`, target user id |
| `user.update` | `user` | `updated_by`, target user id |
| `user.delete` | `user` | `deleted_by`, target user id |
| `user.password_reset` | `user` | `reset_by`, target user id |
| `user.suspend` / `user.enable` | `user` | `actor_id`, target user id, previous status |

Each record captures: `school_id`, `user_id` (actor), `action`, `entity_type`, `entity_id`, `ip_address`, `user_agent`, `metadata` (JSON), and `created_at`.

### 5.2 View Audit Logs

**Action:** `admin.audit`

**Capabilities:**
- Filter audit logs by actor, target user, action type, date range, and school.
- Export audit log entries (CSV) — future enhancement.

---

## 6. Security Constraints & Guards

| Constraint | Enforcement |
|---|---|
| Last active admin protection | Before any demote/disable/delete of an `admin`-role user with `status = 'active'`, count active admins in the school; block if count ≤ 1. |
| Self-modification block | A Super Admin cannot disable, demote, or delete their own account while holding the active admin role. |
| CSRF protection | All state-changing POST requests require a valid `csrf_token` validated via `hash_equals()`. |
| SQL injection | All queries use prepared PDO statements with bound parameters. |
| Authorization gate | Entry point checks `scms_has_permission('admin.users') && $currentUser['role'] === 'super_admin'`. |
| Tenant scoping | Non-super admins are restricted to their `school_id`; Super Admin bypasses this for user management. |
| Session integrity | Strict session cookies (HttpOnly, SameSite=Lax, Secure over HTTPS), strict mode, no trans-sid. |

---

## 7. UI / UX Requirements

### 7.1 User Directory (`users.php`)
- Responsive data table with pagination, sorting, client-side search, and role/status filter chips.
- Avatar column showing profile pictures (falls back to `user-placeholder.svg`).
- Action column with icons: View (modal), Edit (navigate to `edit_user.php`), Delete (confirmation modal).
- Summary stat cards: total accounts, active, disabled.
- Toast notifications for create/update/delete outcomes.
- "Add user" button navigates to `add_user.php`.

### 7.2 Add User (`add_user.php`)
- Split layout: main form + side column with photo upload and account summary.
- Required fields: first name, last name, username, email, password (≥12 chars).
- Optional: profile picture upload.
- Live summary preview as fields are filled.

### 7.3 Edit User (`edit_user.php`)
- Same split layout as add.
- Pre-populated from current record.
- Password field optional (blank = keep current).
- Role/status dropdowns; last-admin guard enforced server-side.

### 7.4 Modals
- View account details (read-only modal).
- Confirm delete (destructive action modal with typed confirmation).
- Password reset (future: token-based reset UI).

---

## 8. Data Flow

```
Super Admin requests users.php
    ├─ Auth check (scms_require_auth)
    ├─ Permission check (admin.users + super_admin)
    ├─ Fetch users (all schools, no school_id filter)
    └─ Render table + stats

Super Admin submits add_user.php POST
    ├─ CSRF validation
    ├─ Field validation (required, lengths, email format, password ≥12)
    ├─ Image upload validation (MIME, ≤5MB) → uploads/user-profiles/
    ├─ INSERT INTO users (... image_path ...)
    ├─ scms_audit_log('user.create')
    └─ Redirect to users.php with flash success

Super Admin submits edit_user.php POST (?edit=id)
    ├─ CSRF validation
    ├─ Load existing row FOR UPDATE
    ├─ Last-admin guard check
    ├─ UPDATE users (...)
    ├─ Optional password hash update
    ├─ scms_audit_log('user.update')
    └─ Redirect to users.php with flash success

Super Admin submits users.php POST (action=delete)
    ├─ CSRF validation
    ├─ Self-delete block
    ├─ Last-admin guard check
    ├─ DELETE FROM users WHERE id = ?
    ├─ scms_audit_log('user.delete')
    └─ Redirect to users.php with flash success
```

---

## 9. Status of Advanced Capabilities

- [x] Export user directory to CSV (`export_users.php`).
- [x] Login history and last-login tracking columns (`last_login_at`, `last_login_ip` in migration 029).
- [x] Self-service password recovery with expiring tokens (`forgot-password.php`).
- [x] Public ID card verification portal with live QR camera scanner (`verify.php` and `api/verify_card.php`).
- [x] User personal profile and self-service password changes (`profile.php`).
- [x] Comprehensive school & system settings management (`settings.php`).
- [ ] Soft-delete with `deleted_at` column and restore capability (future).
- [ ] Bulk actions (select multiple users → enable/disable/delete) (future).
- [ ] Two-factor authentication enforcement for Super Admin (future).
- [ ] Session impersonation / "login as user" for support (future).

---

## 10. Acceptance Criteria

1. Super Admin can view a paginated, searchable list of all users across all schools.
2. Super Admin can create a user with a profile picture and mandatory ≥12-character password.
3. Super Admin can edit any user's details, role, and status; changes persist and are audited.
4. Super Admin can reset any user's password without knowing the current one.
5. Attempting to disable/demote/delete the last active administrator is blocked with a clear error.
6. A Super Admin cannot disable/demote/delete their own active admin account.
7. All create/update/delete/reset actions are recorded in `audit_logs` with actor, target, IP, and timestamp.
8. Invalid CSRF tokens reject state-changing requests.
9. Profile pictures are validated (JPG/PNG/WebP, ≤5 MB) and stored under `uploads/user-profiles/`.
10. All PHP files pass `php -l` syntax validation and use prepared statements.
