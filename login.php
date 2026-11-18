<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

if (scms_current_user() !== null) {
    header('Location: dashboard.php');
    exit;
}

$error = '';
$identifier = isset($_COOKIE['scms_remembered_identifier'])
    && is_string($_COOKIE['scms_remembered_identifier'])
    && strlen($_COOKIE['scms_remembered_identifier']) <= 254
        ? trim($_COOKIE['scms_remembered_identifier'])
        : '';
$configurationError = false;
$rememberIdentifier = true;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedIdentifier = $_POST['identifier'] ?? '';
    $identifier = is_string($postedIdentifier) ? trim($postedIdentifier) : '';
    $rememberIdentifier = isset($_POST['remember_identifier'])
        && is_string($_POST['remember_identifier'])
        && $_POST['remember_identifier'] === '1';
    $password = $_POST['password'] ?? '';

    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'Your session expired. Please refresh the page and try again.';
    } elseif ($identifier === '' || !is_string($password) || $password === '') {
        $error = 'Enter your username or email address and password.';
    } elseif (strlen($identifier) > 254 || strlen($password) > 4096) {
        $error = 'The username, email, or password is too long.';
    } else {
        try {
            $database = scms_database();
            $statement = $database->prepare(
                'SELECT u.id, u.username, u.email, u.first_name, u.last_name, u.password_hash, u.role_id, u.school_id, r.name as role_name
                 FROM users u
                 JOIN roles r ON r.id = u.role_id
                 JOIN schools s ON s.id = u.school_id
                 WHERE (u.username = :username OR u.email = :email)
                 AND u.status = \'active\'
                 AND s.status = \'active\'
                 LIMIT 1'
            );
            $statement->execute([
                'username' => $identifier,
                'email' => $identifier,
            ]);
            $user = $statement->fetch();

            if ($user !== false && password_verify($password, $user['password_hash'])) {
                if (!in_array($user['role_name'], ['school_admin', 'registrar', 'staff', 'super_admin'], true)) {
                    throw new RuntimeException('The account has an unsupported role.');
                }

                if (!session_regenerate_id(true)) {
                    throw new RuntimeException('Unable to renew the authenticated session.');
                }

                try {
                    $loginUpdate = $database->prepare(
                        'UPDATE users SET last_login_at = NOW(), last_login_ip = :ip WHERE id = :id'
                    );
                    $loginUpdate->execute([
                        'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
                        'id' => (int) $user['id'],
                    ]);
                } catch (Throwable $loginEx) {
                    error_log('Notice: Could not record last login: ' . $loginEx->getMessage());
                }

                scms_audit_log('user.login', 'user', (int) $user['id'], [
                    'username' => $user['username'],
                    'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
                ], (int) $user['school_id']);

                unset($_SESSION['csrf_token']);
                $_SESSION['user_id'] = (int) $user['id'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['email'] = $user['email'];
                $_SESSION['first_name'] = $user['first_name'];
                $_SESSION['last_name'] = $user['last_name'];
                $_SESSION['role_id'] = (int) $user['role_id'];
                $_SESSION['school_id'] = (int) $user['school_id'];
                $_SESSION['role'] = $user['role_name'];
                $_SESSION['authenticated_at'] = time();

                $cookieOptions = [
                    'expires' => $rememberIdentifier ? time() + (30 * 24 * 60 * 60) : time() - 3600,
                    'path' => '/',
                    'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                    'httponly' => true,
                    'samesite' => 'Lax',
                ];
                setcookie('scms_remembered_identifier', $rememberIdentifier ? $identifier : '', $cookieOptions);

                header('Location: dashboard.php');
                exit;
            }

            $error = 'The username/email or password is incorrect.';
        } catch (PDOException $exception) {
            error_log('Login database error: ' . $exception->getMessage());
            $configurationError = true;
            $error = 'Sign-in is temporarily unavailable. Please try again later.';
        } catch (RuntimeException $exception) {
            error_log('SCMS login setup error: ' . $exception->getMessage());
            $configurationError = true;
            $error = 'Sign-in is not ready yet. Please contact the system administrator.';
        }
    }
}

$csrfToken = scms_csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#216fbe">
  <meta name="description" content="Sign in to the School Staff and Student ID Card Management System.">
  <title>Sign in | SCMS</title>
  <link rel="stylesheet" href="assets/css/normalize.css">
  <link rel="stylesheet" href="styles.css">
  <link rel="stylesheet" href="login.css?v=<?= (int) filemtime(__DIR__ . '/login.css') ?>">
  <script src="assets/js/feature-detect.js"></script>
  <script src="login.js" defer></script>
</head>
<body class="auth-page login-page">
  <a class="skip-link" href="#main-content">Skip to sign in</a>
  <main class="auth-screen" id="main-content">
    <section class="auth-showcase" aria-labelledby="showcase-heading">
      <a class="auth-brand" href="home.php" aria-label="SCMS home">
        <span class="auth-brand-mark" aria-hidden="true">
          <svg viewBox="0 0 52 48" fill="none"><path d="M3 12 26 1l23 11-23 12L3 12Z" fill="currentColor"/><path d="M10 18v13l16 9 16-9V18L26 27 10 18Z" fill="currentColor"/><path d="M5 14v13" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/><circle cx="5" cy="30" r="2.5" fill="currentColor"/></svg>
        </span>
        <span><strong>SCMS</strong><small>School Staff &amp; Student ID Card System</small></span>
      </a>

      <div class="showcase-copy">
        <h1 id="showcase-heading">Smart Identification<br>for a Safer School</h1>
        <p>Manage student and staff records, generate secure<br class="showcase-break"> ID cards, and verify identities using QR codes.</p>

        <ul class="showcase-features">
          <li>
            <span class="showcase-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="currentColor"><circle cx="12" cy="7" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2H4Z"/></svg></span>
            <span><strong>Students</strong><small>Register and manage student profiles<br>with ease.</small></span>
          </li>
          <li>
            <span class="showcase-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="currentColor"><circle cx="9" cy="7" r="4"/><circle cx="18" cy="9" r="3"/><path d="M1 21v-2a8 8 0 0 1 16 0v2H1Zm15-8a6 6 0 0 1 7 6v2h-4v-2a10 10 0 0 0-3-6Z"/></svg></span>
            <span><strong>Staff</strong><small>Manage teachers and employees<br>efficiently.</small></span>
          </li>
          <li>
            <span class="showcase-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="currentColor"><rect x="2" y="4" width="20" height="16" rx="2"/><circle cx="8" cy="10" r="2.5" fill="#2373c3"/><path d="M4 17c.4-2.1 1.7-3.2 4-3.2s3.6 1.1 4 3.2H4Zm9-7h6v1.6h-6zm0 3.5h6v1.6h-6z" fill="#2373c3"/></svg></span>
            <span><strong>ID Cards</strong><small>Create and print identification cards<br>with QR codes.</small></span>
          </li>
          <li>
            <span class="showcase-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 2 21 6v6c0 5-3.5 8.7-9 10-5.5-1.3-9-5-9-10V6l9-4Z"/><path d="m12 6 1.6 3.7 4 .3-3 2.6 1 3.9-3.6-2-3.6 2 1-3.9-3-2.6 4-.3L12 6Z" fill="#2373c3"/></svg></span>
            <span><strong>QR Verification</strong><small>Quickly verify card authenticity<br>and validity.</small></span>
          </li>
        </ul>
      </div>

      <p class="showcase-tagline">Better Management <i>·</i> Safer Schools <i>·</i> Brighter Future<span aria-hidden="true"></span></p>
    </section>

    <section class="auth-panel" aria-labelledby="login-heading">
      <div class="login-card">
        <header class="login-card-heading">
          <div class="login-brand-row">
            <a class="login-brand" href="home.php" aria-label="SCMS home">
              <span class="login-brand-mark" aria-hidden="true">
                <svg viewBox="0 0 52 48" fill="none"><path d="M3 12 26 1l23 11-23 12L3 12Z" fill="currentColor"/><path d="M10 18v13l16 9 16-9V18L26 27 10 18Z" fill="currentColor"/><path d="M5 14v13" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/><circle cx="5" cy="30" r="2.5" fill="currentColor"/></svg>
              </span>
              <span><strong>SCMS</strong><small>School Staff &amp; Student ID Card System</small></span>
            </a>
            <span class="login-status-tag">Protected access</span>
          </div>

          <div class="login-heading-block">
            <p class="login-kicker">Welcome back</p>
            <h2 id="login-heading">Sign in</h2>
          </div>

          <p class="login-subheading">Use your school credentials to access your dashboard.</p>
        </header>

        <?php if ($error !== ''): ?>
          <div class="form-alert<?= $configurationError ? ' form-alert-info' : '' ?>" role="alert">
            <span class="alert-symbol" aria-hidden="true"><?= $configurationError ? 'i' : '!' ?></span>
            <span><?= scms_escape($error) ?></span>
          </div>
        <?php endif; ?>

        <form class="login-form" action="login.php" method="post">
          <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">

          <div class="input-wrap">
            <label class="sr-only" for="identifier">Username or email address</label>
            <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="8" r="3.5" stroke="currentColor" stroke-width="1.8"/><path d="M5 20v-1.5a5.5 5.5 0 0 1 5.5-5.5h3a5.5 5.5 0 0 1 5.5 5.5V20H5Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>
            <input id="identifier" name="identifier" type="text" value="<?= scms_escape($identifier) ?>" placeholder="Username or Email Address" autocomplete="username" maxlength="254" required autofocus>
          </div>

          <div class="input-wrap password-wrap">
            <label class="sr-only" for="password">Password</label>
            <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="5" y="10" width="14" height="11" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M8 10V7a4 4 0 1 1 8 0v3m-4 4v3" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
            <input id="password" name="password" type="password" placeholder="Password" autocomplete="current-password" maxlength="4096" required>
            <button class="password-toggle" type="button" aria-label="Show password" aria-pressed="false" aria-controls="password">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3 21 21M10.6 10.6a2 2 0 0 0 2.8 2.8"/><path d="M9.9 5.2A10.7 10.7 0 0 1 12 5c5.5 0 9 7 9 7a16 16 0 0 1-3.1 4.1M6.2 6.2C3.9 7.8 3 12 3 12s3.5 7 9 7c1 0 1.9-.2 2.8-.6"/></svg>
            </button>
          </div>

          <div class="login-options">
            <label class="remember-option"><input type="checkbox" name="remember_identifier" value="1"<?= $rememberIdentifier ? ' checked' : '' ?>><span>Remember me</span></label>
            <a class="forgot-link" href="forgot-password.php">Forgot password?</a>
          </div>

          <button class="sign-in-button" type="submit">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 17l5-5-5-5m5 5H3"/><path d="M12 3h6a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-6"/></svg>
            Sign In
          </button>
        </form>

        <div class="login-divider"><span>OR</span></div>
        <a class="verify-button" href="verify.php">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3 4.5 6v5c0 4.6 3.2 8.4 7.5 9.5 4.3-1.1 7.5-4.9 7.5-9.5V6L12 3Z"/><path d="m9.5 12.2 1.7 1.8 3.5-4"/></svg>
          Verify ID Card
        </a>
        <p class="register-prompt">New school staff member? <a href="register_staff.php">Self-register for staff onboarding</a></p>
        <p class="register-prompt" style="margin-top: 0.25rem; font-size: 0.8rem;">Don’t have an account? <a href="home.php#contact">Contact administration</a></p>
      </div>
    </section>
  </main>
</body>
</html>
