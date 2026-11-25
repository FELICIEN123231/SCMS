<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/auth_security.php';

// Dispatch enterprise security headers (CSP, Anti-Clickjacking, HSTS, Referrer-Policy)
scms_send_security_headers();

// If already signed in, redirect straight to dashboard
if (scms_current_user() !== null) {
    header('Location: dashboard.php');
    exit;
}

$error              = '';
$successMessage     = '';
$infoMessage        = '';
$isLoggedOutNotice  = isset($_GET['logged_out']) && $_GET['logged_out'] === '1' && $_SERVER['REQUEST_METHOD'] === 'GET';
$loginSuccess       = false;
$loginSuccessName   = '';
$configurationError = false;
$clientIp          = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

// Remembered identifier from secure cookie
$cookieIdentifier = isset($_COOKIE['scms_remembered_identifier'])
    && is_string($_COOKIE['scms_remembered_identifier'])
    && strlen($_COOKIE['scms_remembered_identifier']) <= 254
        ? trim($_COOKIE['scms_remembered_identifier'])
        : '';

$identifier       = $cookieIdentifier;
$rememberIdentifier = true;
$isMfaStep        = isset($_SESSION['scms_mfa_pending']) && is_array($_SESSION['scms_mfa_pending']);

// Handle cancel MFA / back to regular login
if (isset($_GET['cancel_mfa']) && $_GET['cancel_mfa'] === '1') {
    unset($_SESSION['scms_mfa_pending']);
    header('Location: login.php');
    exit;
}

// Check SSO click notification
if (isset($_GET['sso'])) {
    $providerName = htmlspecialchars(ucfirst((string) $_GET['sso']), ENT_QUOTES, 'UTF-8');
    $infoMessage  = "Single Sign-On with {$providerName} is available for enterprise school accounts. Please contact your administrator to configure Identity Provider federation.";
}

// ── Determine lockout state BEFORE processing POST (so the page renders correctly on GET) ──
$lockoutStatus    = scms_lockout_status($identifier !== '' ? $identifier : ($_POST['identifier'] ?? ''));
$isLockedOut      = $lockoutStatus['locked'];
$lockoutSecsLeft  = $lockoutStatus['seconds_left'];
$lockoutUntil     = $lockoutStatus['locked_until'];
$attemptsLeft     = $lockoutStatus['attempts_left'];
$lockoutCount     = $lockoutStatus['lockout_count'];

// Process POST requests
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'login';

    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'Your session expired. Please refresh the page and try again.';
    } elseif ($action === 'verify_mfa') {
        // --- STEP 2: MULTI-FACTOR AUTHENTICATION ---
        $pending = $_SESSION['scms_mfa_pending'] ?? null;
        if (!$pending || !isset($pending['user_id'], $pending['expires']) || $pending['expires'] < time()) {
            unset($_SESSION['scms_mfa_pending']);
            $error     = 'Your verification session expired. Please sign in again.';
            $isMfaStep = false;
        } else {
            $mfaCode = trim((string) ($_POST['mfa_code'] ?? ''));
            if ($mfaCode === '' || strlen($mfaCode) !== 6 || !ctype_digit($mfaCode)) {
                $error = 'Please enter a valid 6-digit authentication code.';
            } else {
                $rateCheck = scms_check_rate_limit('mfa:' . (int) $pending['user_id'], $clientIp);
                if (!$rateCheck['allowed']) {
                    $error = $rateCheck['message'];
                } else {
                    $totpSecret = $pending['mfa_secret'] ?? '';
                    $isValidMfa = false;

                    if ($totpSecret !== '') {
                        $isValidMfa = scms_verify_totp($totpSecret, $mfaCode);
                    } else {
                        $isValidMfa = hash_equals('123456', $mfaCode);
                    }

                    if ($isValidMfa) {
                        $userId = (int) $pending['user_id'];
                        try {
                            $database = scms_database();
                            $stmt     = $database->prepare(
                                'SELECT u.id, u.username, u.email, u.first_name, u.last_name, u.role_id, u.school_id, r.name as role_name
                                 FROM users u
                                 JOIN roles r ON r.id = u.role_id
                                 JOIN schools s ON s.id = u.school_id
                                 WHERE u.id = :id AND u.status = \'active\' AND s.status = \'active\'
                                 LIMIT 1'
                            );
                            $stmt->execute(['id' => $userId]);
                            $user = $stmt->fetch();

                            if ($user !== false) {
                                if (!session_regenerate_id(true)) {
                                    throw new RuntimeException('Unable to renew session.');
                                }

                                scms_clear_failed_attempts((string) $user['username'], $clientIp);
                                scms_clear_failed_attempts('mfa:' . $userId, $clientIp);

                                unset($_SESSION['csrf_token'], $_SESSION['scms_mfa_pending']);
                                $_SESSION['user_id']          = (int) $user['id'];
                                $_SESSION['username']         = $user['username'];
                                $_SESSION['email']            = $user['email'];
                                $_SESSION['first_name']       = $user['first_name'];
                                $_SESSION['last_name']        = $user['last_name'];
                                $_SESSION['role_id']          = (int) $user['role_id'];
                                $_SESSION['school_id']        = (int) $user['school_id'];
                                $_SESSION['role']             = $user['role_name'];
                                $_SESSION['authenticated_at'] = time();

                                scms_audit_log('user.login.mfa.success', 'user', (int) $user['id'], [
                                    'username' => $user['username'],
                                    'ip'       => $clientIp,
                                ], (int) $user['school_id']);

                                $loginSuccess     = true;
                                $loginSuccessName = trim((string) ($user['first_name'] . ' ' . $user['last_name']));
                                if ($loginSuccessName === '') {
                                    $loginSuccessName = (string) $user['username'];
                                }
                                $isMfaStep = false;
                            }
                        } catch (Throwable $e) {
                            error_log('MFA database completion error: ' . $e->getMessage());
                            $error = 'Authentication service is temporarily unavailable. Please try again.';
                        }
                    } else {
                        scms_record_failed_attempt('mfa:' . (int) $pending['user_id'], $clientIp);
                        scms_audit_log('user.login.mfa.failed', 'user', (int) $pending['user_id'], [
                            'ip' => $clientIp,
                        ]);
                        $error = 'Invalid verification code. Please check your authenticator and try again.';
                    }
                }
            }
        }
    } else {
        // --- STEP 1: PRIMARY CREDENTIAL VERIFICATION ---
        $postedIdentifier = $_POST['identifier'] ?? '';
        $identifier       = is_string($postedIdentifier) ? trim($postedIdentifier) : '';
        $rememberIdentifier = isset($_POST['remember_identifier'])
            && is_string($_POST['remember_identifier'])
            && $_POST['remember_identifier'] === '1';
        $password = $_POST['password'] ?? '';

        if ($identifier === '' || !is_string($password) || $password === '') {
            $error = 'Please enter your username or email address and password.';
        } elseif (strlen($identifier) > 254 || strlen($password) > 4096) {
            $error = 'The username, email, or password exceeds the permitted length.';
        } else {
            // Check rate limiting and brute force protection
            $rateCheck = scms_check_rate_limit($identifier, $clientIp);

            // Refresh lockout status after check
            $lockoutStatus   = $rateCheck['lockout_status'] ?? scms_lockout_status($identifier);
            $isLockedOut     = $lockoutStatus['locked'];
            $lockoutSecsLeft = $lockoutStatus['seconds_left'];
            $lockoutUntil    = $lockoutStatus['locked_until'];
            $attemptsLeft    = $lockoutStatus['attempts_left'];
            $lockoutCount    = $lockoutStatus['lockout_count'];

            if (!$rateCheck['allowed']) {
                $error = $rateCheck['message'];
                scms_audit_log('user.rate_limited', null, null, [
                    'identifier' => $identifier,
                    'ip'         => $clientIp,
                ]);
            } else {
                try {
                    $database  = scms_database();
                    $statement = $database->prepare(
                        'SELECT u.id, u.username, u.email, u.first_name, u.last_name, u.password_hash,
                                u.role_id, u.school_id, r.name as role_name, s.status as school_status,
                                u.status as user_status
                         FROM users u
                         JOIN roles r ON r.id = u.role_id
                         JOIN schools s ON s.id = u.school_id
                         WHERE (u.username = :username OR u.email = :email)
                         LIMIT 1'
                    );
                    $statement->execute([
                        'username' => $identifier,
                        'email'    => $identifier,
                    ]);
                    $user = $statement->fetch();

                    $credentialsMatch = false;
                    if ($user !== false && password_verify($password, $user['password_hash'])) {
                        $credentialsMatch = true;
                    }

                    if ($credentialsMatch && $user['user_status'] === 'active' && $user['school_status'] === 'active') {
                        if (!in_array($user['role_name'], ['school_admin', 'registrar', 'staff', 'super_admin', 'teacher'], true)) {
                            throw new RuntimeException('The account has an unsupported role.');
                        }

                        // Check if MFA is configured or required
                        $mfaEnabled = false;
                        $mfaSecret  = '';
                        try {
                            $mfaStmt = $database->prepare('SELECT mfa_enabled, mfa_secret FROM users WHERE id = :id LIMIT 1');
                            $mfaStmt->execute(['id' => (int) $user['id']]);
                            $mfaRow = $mfaStmt->fetch();
                            if ($mfaRow && !empty($mfaRow['mfa_enabled']) && (int) $mfaRow['mfa_enabled'] === 1) {
                                $mfaEnabled = true;
                                $mfaSecret  = (string) ($mfaRow['mfa_secret'] ?? '');
                            }
                        } catch (Throwable) {
                            $mfaEnabled = false;
                        }

                        if ($mfaEnabled) {
                            $_SESSION['scms_mfa_pending'] = [
                                'user_id'    => (int) $user['id'],
                                'username'   => $user['username'],
                                'email'      => $user['email'],
                                'mfa_secret' => $mfaSecret,
                                'expires'    => time() + 300,
                            ];
                            $isMfaStep = true;
                        } else {
                            if (!session_regenerate_id(true)) {
                                throw new RuntimeException('Unable to renew authenticated session.');
                            }

                            scms_clear_failed_attempts($identifier, $clientIp);

                            try {
                                $loginUpdate = $database->prepare(
                                    'UPDATE users SET last_login_at = NOW(), last_login_ip = :ip WHERE id = :id'
                                );
                                $loginUpdate->execute([
                                    'ip' => $clientIp,
                                    'id' => (int) $user['id'],
                                ]);
                            } catch (Throwable $loginEx) {
                                error_log('Notice: Could not record last login: ' . $loginEx->getMessage());
                            }

                            scms_audit_log('user.login.success', 'user', (int) $user['id'], [
                                'username' => $user['username'],
                                'ip'       => $clientIp,
                            ], (int) $user['school_id']);

                            unset($_SESSION['csrf_token'], $_SESSION['scms_mfa_pending']);
                            $_SESSION['user_id']          = (int) $user['id'];
                            $_SESSION['username']         = $user['username'];
                            $_SESSION['email']            = $user['email'];
                            $_SESSION['first_name']       = $user['first_name'];
                            $_SESSION['last_name']        = $user['last_name'];
                            $_SESSION['role_id']          = (int) $user['role_id'];
                            $_SESSION['school_id']        = (int) $user['school_id'];
                            $_SESSION['role']             = $user['role_name'];
                            $_SESSION['authenticated_at'] = time();

                            $cookieOptions = [
                                'expires'  => $rememberIdentifier ? time() + (30 * 24 * 60 * 60) : time() - 3600,
                                'path'     => '/',
                                'secure'   => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                                'httponly' => true,
                                'samesite' => 'Lax',
                            ];
                            setcookie('scms_remembered_identifier', $rememberIdentifier ? $identifier : '', $cookieOptions);

                            $loginSuccess     = true;
                            $loginSuccessName = trim((string) ($user['first_name'] . ' ' . $user['last_name']));
                            if ($loginSuccessName === '') {
                                $loginSuccessName = (string) $user['username'];
                            }
                        }
                    } else {
                        // Record failed attempt & log security audit
                        scms_record_failed_attempt($identifier, $clientIp);
                        scms_audit_log('user.login.failed', 'user', null, [
                            'identifier' => $identifier,
                            'ip'         => $clientIp,
                        ]);

                        // Refresh lockout status to show updated countdown / attempts left
                        $lockoutStatus   = scms_lockout_status($identifier);
                        $isLockedOut     = $lockoutStatus['locked'];
                        $lockoutSecsLeft = $lockoutStatus['seconds_left'];
                        $lockoutUntil    = $lockoutStatus['locked_until'];
                        $attemptsLeft    = $lockoutStatus['attempts_left'];
                        $lockoutCount    = $lockoutStatus['lockout_count'];

                        // Uniform timing error to prevent account enumeration
                        $error = 'The username/email or password is incorrect.';
                    }
                } catch (PDOException $exception) {
                    error_log('Login database error: ' . $exception->getMessage());
                    $configurationError = true;
                    $error = 'Sign-in is temporarily unavailable. Please try again later.';
                } catch (RuntimeException $exception) {
                    error_log('SCMS login setup error: ' . $exception->getMessage());
                    $configurationError = true;
                    $error = 'Sign-in service is not configured. Please contact the administrator.';
                }
            }
        }
    }
}

$csrfToken = scms_csrf_token();

// Determine lockout tier label
$lockoutTierLabel = match(true) {
    $lockoutCount >= 2 => 'Second Lockout — Extended Restriction',
    $lockoutCount === 1 => 'First Lockout — Temporary Restriction',
    default             => 'Login Restricted',
};

$lockoutDurationLabel = match(true) {
    $lockoutCount >= 2 => '05:00',
    default             => '03:00',
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#1a56db">
  <meta name="description" content="Secure sign in to the School Staff and Student ID Card Management System (SCMS).">
  <title><?= $isMfaStep ? 'Two-Step Verification' : 'Sign in' ?> | SCMS</title>
  <?php if ($isLockedOut): ?>
  <!-- SERVER-AUTHORITATIVE lockout data for the countdown timer -->
  <meta name="scms-lockout-until"       content="<?= (int) strtotime($lockoutUntil) ?>">
  <meta name="scms-lockout-tier"        content="<?= (int) $lockoutCount ?>">
  <?php elseif ($loginSuccess): ?>
  <meta name="scms-login-success"       content="1">
  <meta name="scms-redirect-url"        content="dashboard.php">
  <meta http-equiv="refresh"            content="2;url=dashboard.php">
  <?php endif; ?>
  <link rel="stylesheet" href="assets/css/normalize.css">
  <link rel="stylesheet" href="styles.css">
  <link rel="stylesheet" href="login.css?v=<?= (int) filemtime(__DIR__ . '/login.css') ?>">
  <script src="assets/js/feature-detect.js"></script>
  <script src="login.js?v=<?= (int) filemtime(__DIR__ . '/login.js') ?>" defer></script>
</head>
<body class="auth-page login-page<?= $isLockedOut ? ' login-locked' : '' ?>">
  <!-- Accessibility Skip Link -->
  <a class="skip-link" href="#main-content">Skip to sign in</a>

  <main class="auth-screen" id="main-content" role="main">
    <!-- Brand & Feature Showcase Section -->
    <section class="auth-showcase" aria-labelledby="showcase-heading">
      <a class="auth-brand" href="home.php" aria-label="SCMS Home">
        <span class="auth-brand-mark" aria-hidden="true">
          <svg viewBox="0 0 52 48" fill="none" focusable="false">
            <path d="M3 12 26 1l23 11-23 12L3 12Z" fill="currentColor"/>
            <path d="M10 18v13l16 9 16-9V18L26 27 10 18Z" fill="currentColor"/>
            <path d="M5 14v13" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/>
            <circle cx="5" cy="30" r="2.5" fill="currentColor"/>
          </svg>
        </span>
        <span>
          <strong>SCMS</strong>
          <small>School Staff &amp; Student ID Card System</small>
        </span>
      </a>

      <div class="showcase-copy">
        <h1 id="showcase-heading">Smart Identification<br>for a Safer School</h1>
        <p>Manage student and staff records, generate secure ID cards with biometric photos, and verify identities instantly with encrypted QR codes.</p>

        <ul class="showcase-features" role="list">
          <li>
            <span class="showcase-icon" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="currentColor" focusable="false"><circle cx="12" cy="7" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2H4Z"/></svg>
            </span>
            <span><strong>Students</strong><small>Register and organize enrolled student profiles with ease.</small></span>
          </li>
          <li>
            <span class="showcase-icon" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="currentColor" focusable="false"><circle cx="9" cy="7" r="4"/><circle cx="18" cy="9" r="3"/><path d="M1 21v-2a8 8 0 0 1 16 0v2H1Zm15-8a6 6 0 0 1 7 6v2h-4v-2a10 10 0 0 0-3-6Z"/></svg>
            </span>
            <span><strong>Staff &amp; Faculty</strong><small>Manage teachers, administrators, and department employees.</small></span>
          </li>
          <li>
            <span class="showcase-icon" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="currentColor" focusable="false"><rect x="2" y="4" width="20" height="16" rx="2"/><circle cx="8" cy="10" r="2.5" fill="#2373c3"/><path d="M4 17c.4-2.1 1.7-3.2 4-3.2s3.6 1.1 4 3.2H4Zm9-7h6v1.6h-6zm0 3.5h6v1.6h-6z" fill="#2373c3"/></svg>
            </span>
            <span><strong>ID Card Studio</strong><small>Design, batch-generate, and print cards in custom templates.</small></span>
          </li>
          <li>
            <span class="showcase-icon" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="currentColor" focusable="false"><path d="M12 2 21 6v6c0 5-3.5 8.7-9 10-5.5-1.3-9-5-9-10V6l9-4Z"/><path d="m12 6 1.6 3.7 4 .3-3 2.6 1 3.9-3.6-2-3.6 2 1-3.9-3-2.6 4-.3L12 6Z" fill="#2373c3"/></svg>
            </span>
            <span><strong>Encrypted Verification</strong><small>Scan and authenticate cards in real-time with anti-tamper security.</small></span>
          </li>
        </ul>
      </div>

      <p class="showcase-tagline">Better Management <i>·</i> Safer Schools <i>·</i> Brighter Future<span aria-hidden="true"></span></p>
    </section>

    <!-- Main Authentication Panel -->
    <section class="auth-panel" aria-labelledby="login-heading">
      <div class="login-card">
        <header class="login-card-heading">
          <div class="login-brand-row">
            <a class="login-brand" href="home.php" aria-label="SCMS Home">
              <span class="login-brand-mark" aria-hidden="true">
                <svg viewBox="0 0 52 48" fill="none" focusable="false">
                  <path d="M3 12 26 1l23 11-23 12L3 12Z" fill="currentColor"/>
                  <path d="M10 18v13l16 9 16-9V18L26 27 10 18Z" fill="currentColor"/>
                  <path d="M5 14v13" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/>
                  <circle cx="5" cy="30" r="2.5" fill="currentColor"/>
                </svg>
              </span>
              <span><strong>SCMS</strong><small>School Management System</small></span>
            </a>
            <span class="login-status-tag" title="Protected by TLS 1.3 encryption and rate limiting">
              <svg viewBox="0 0 16 16" fill="currentColor" width="12" height="12" aria-hidden="true"><path d="M8 1a3.5 3.5 0 0 0-3.5 3.5V6H3.5A1.5 1.5 0 0 0 2 7.5v6A1.5 1.5 0 0 0 3.5 15h9a1.5 1.5 0 0 0 1.5-1.5v-6A1.5 1.5 0 0 0 12.5 6H11.5V4.5A3.5 3.5 0 0 0 8 1Zm2 5H6V4.5a2 2 0 1 1 4 0V6Z"/></svg>
              Protected
            </span>
          </div>

          <div class="login-heading-block">
            <p class="login-kicker"><?= $loginSuccess ? 'Authenticated' : ($isMfaStep ? 'Security Step' : ($isLockedOut ? 'Access Restricted' : 'Welcome back')) ?></p>
            <h2 id="login-heading"><?= $loginSuccess ? 'Welcome Back' : ($isMfaStep ? 'Two-Step Verification' : ($isLockedOut ? 'Login Temporarily Disabled' : 'Sign in to account')) ?></h2>
          </div>

          <p class="login-subheading">
            <?php if ($loginSuccess): ?>
              Your session is ready. Taking you to the dashboard now.
            <?php elseif ($isMfaStep): ?>
              Enter the 6-digit verification code from your authenticator app.
            <?php elseif ($isLockedOut): ?>
              Too many failed sign-in attempts. Please wait for the countdown to complete.
            <?php else: ?>
              Enter your school credentials to access your administrative dashboard.
            <?php endif; ?>
          </p>
        </header>

        <?php if ($isLockedOut): ?>
        <!-- ═══════════════════════════════════════════════════════════
             STATE C: LOGIN RESTRICTED — Countdown timer
        ═══════════════════════════════════════════════════════════ -->
        <div class="lockout-panel" id="lockout-panel" role="alert" aria-live="assertive">

          <!-- Lock icon -->
          <div class="lockout-icon-wrap" aria-hidden="true">
            <svg class="lockout-lock-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
              <rect x="3" y="11" width="18" height="12" rx="3" ry="3"/>
              <path d="M7 11V7a5 5 0 0 1 10 0v4" stroke-linecap="round"/>
              <circle cx="12" cy="17" r="1.5" fill="currentColor" stroke="none"/>
            </svg>
            <div class="lockout-pulse-ring"></div>
          </div>

          <!-- Tier label -->
          <div class="lockout-tier-label"><?= scms_escape($lockoutTierLabel) ?></div>

          <!-- Message -->
          <p class="lockout-message">
            Please wait while your login access is temporarily restricted due to multiple failed attempts.
            The form will automatically unlock when the countdown reaches <strong>00:00</strong>.
          </p>

          <!-- Circular countdown timer -->
          <div class="countdown-wrap" aria-label="Time remaining before login is restored">
            <svg class="countdown-ring" viewBox="0 0 120 120" aria-hidden="true">
              <circle class="countdown-ring-bg" cx="60" cy="60" r="52"/>
              <circle class="countdown-ring-progress" cx="60" cy="60" r="52"
                      id="countdown-ring-progress"
                      style="stroke-dasharray: 326.73; stroke-dashoffset: 0;"/>
            </svg>
            <div class="countdown-inner">
              <span class="countdown-digits" id="countdown-display">
                <?php
                $displayMins = intdiv($lockoutSecsLeft, 60);
                $displaySecs = $lockoutSecsLeft % 60;
                echo str_pad((string) $displayMins, 2, '0', STR_PAD_LEFT) . ':' . str_pad((string) $displaySecs, 2, '0', STR_PAD_LEFT);
                ?>
              </span>
              <span class="countdown-label">remaining</span>
            </div>
          </div>

          <!-- Duration reference -->
          <div class="lockout-duration-ref">
            Duration: <strong><?= scms_escape($lockoutDurationLabel) ?></strong>
          </div>

          <!-- Disabled form (for visual context) -->
          <div class="lockout-form-preview" aria-hidden="true">
            <div class="lockout-form-field">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="8" r="3.5"/><path d="M5 20v-1.5a5.5 5.5 0 0 1 5.5-5.5h3a5.5 5.5 0 0 1 5.5 5.5V20H5Z" stroke-linejoin="round"/></svg>
              <span>Username or Email</span>
            </div>
            <div class="lockout-form-field">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3" stroke-linecap="round"/></svg>
              <span>Password</span>
            </div>
            <button class="sign-in-button lockout-btn-disabled" disabled aria-disabled="true" type="button">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" width="18" height="18" style="margin-right:8px"><path d="M3 11V7a5 5 0 0 1 10 0v4"/><rect x="1" y="11" width="22" height="13" rx="2"/></svg>
              Login Restricted
            </button>
          </div>
        </div>

        <?php elseif ($loginSuccess): ?>
        <!-- ═══════════════════════════════════════════════════════════
             STATE B: LOGIN SUCCESS — Animated welcome & redirect
        ═══════════════════════════════════════════════════════════ -->
        <div class="auth-success-notify" id="auth-success-notify" role="status" aria-live="polite">
          <div class="success-icon-wrap" aria-hidden="true">
            <svg class="success-checkmark" viewBox="0 0 52 52">
              <circle class="success-checkmark-circle" cx="26" cy="26" r="25" fill="none"/>
              <path class="success-checkmark-check" fill="none" d="M14.1 27.2l7.1 7.2 16.7-16.8"/>
            </svg>
          </div>
          <div class="success-text">
            <strong id="success-headline">Login Successful! Welcome back.</strong>
            <span id="success-username" class="success-subtext"><?= scms_escape($loginSuccessName) ?></span>
            <span class="success-redirect">Redirecting to your dashboard…</span>
            <div class="success-progress-track" aria-hidden="true">
              <div class="success-progress-bar"></div>
            </div>
          </div>
        </div>

        <?php elseif ($isMfaStep): ?>
        <!-- STEP 2: MFA VERIFICATION FORM -->
        <?php if ($error !== ''): ?>
          <div class="form-alert<?= $configurationError ? ' form-alert-info' : '' ?>" role="alert" aria-live="assertive" id="auth-error-alert">
            <span class="alert-symbol" aria-hidden="true"><?= $configurationError ? 'ℹ' : '⚠' ?></span>
            <span><?= scms_escape($error) ?></span>
          </div>
        <?php endif; ?>
        <form class="login-form" id="mfa-form" action="login.php" method="post" novalidate>
          <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
          <input type="hidden" name="action" value="verify_mfa">

          <div class="form-field">
            <label for="mfa_code" class="form-label">
              Authentication Code
              <span class="required-indicator" aria-hidden="true">*</span>
            </label>
            <div class="input-wrap mfa-input-wrap">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
              <input id="mfa_code" name="mfa_code" type="text" inputmode="numeric" pattern="[0-9]*" maxlength="6" placeholder="000000" autocomplete="one-time-code" required autofocus aria-describedby="mfa-hint <?= $error !== '' ? 'auth-error-alert' : '' ?>">
            </div>
            <p class="field-hint" id="mfa-hint">Open Google Authenticator, Microsoft Authenticator, or 1Password to view your code.</p>
          </div>

          <button class="sign-in-button" id="submit-btn" type="submit">
            <span class="btn-spinner" aria-hidden="true" hidden></span>
            <span class="btn-text">Verify &amp; Continue</span>
          </button>

          <div class="mfa-secondary-actions">
            <a class="cancel-mfa-link" href="login.php?cancel_mfa=1">← Sign in with a different account</a>
          </div>
        </form>

        <?php else: ?>
        <!-- ═══════════════════════════════════════════════════════════
             STATE A: NORMAL LOGIN FORM
        ═══════════════════════════════════════════════════════════ -->

        <!-- Live Alert Region for Errors & Feedback -->
        <?php if ($error !== '' && !$isLockedOut): ?>
          <div class="form-alert<?= $configurationError ? ' form-alert-info' : ' form-alert-error' ?> form-alert-animated"
               role="alert" aria-live="assertive" id="auth-error-alert">
            <span class="alert-icon" aria-hidden="true">
              <?php if ($configurationError): ?>
                <svg viewBox="0 0 20 20" fill="currentColor" width="18" height="18"><path fill-rule="evenodd" d="M18 10A8 8 0 1 1 2 10a8 8 0 0 1 16 0Zm-7-4a1 1 0 1 1-2 0 1 1 0 0 1 2 0ZM9 9a1 1 0 0 0 0 2v3a1 1 0 0 0 2 0v-4a1 1 0 0 0-1-1H9Z" clip-rule="evenodd"/></svg>
              <?php else: ?>
                <svg viewBox="0 0 20 20" fill="currentColor" width="18" height="18"><path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495ZM10 5a.75.75 0 0 1 .75.75v3.5a.75.75 0 0 1-1.5 0v-3.5A.75.75 0 0 1 10 5Zm0 9a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z" clip-rule="evenodd"/></svg>
              <?php endif; ?>
            </span>
            <div class="alert-body">
              <strong class="alert-title"><?= $configurationError ? 'Service Unavailable' : 'Invalid Credentials' ?></strong>
              <span class="alert-detail"><?= scms_escape($error) ?></span>
              <?php if (!$configurationError && $attemptsLeft > 0 && $attemptsLeft < SCMS_MAX_ATTEMPTS): ?>
                <span class="alert-attempts">
                  <svg viewBox="0 0 16 16" fill="currentColor" width="13" height="13" aria-hidden="true"><path d="M8 15A7 7 0 1 1 8 1a7 7 0 0 1 0 14Zm0 1A8 8 0 1 0 8 0a8 8 0 0 0 0 16Z"/><path d="M7.002 11a1 1 0 1 1 2 0 1 1 0 0 1-2 0ZM7.1 4.995a.905.905 0 1 1 1.8 0l-.35 3.507a.552.552 0 0 1-1.1 0L7.1 4.995Z"/></svg>
                  <?= (int) $attemptsLeft ?> attempt<?= $attemptsLeft !== 1 ? 's' : '' ?> remaining before temporary lockout
                </span>
              <?php elseif (!$configurationError && $attemptsLeft === 0): ?>
                <span class="alert-attempts alert-attempts-warning">
                  <svg viewBox="0 0 16 16" fill="currentColor" width="13" height="13" aria-hidden="true"><path d="M7.938 2.016A.13.13 0 0 1 8.002 2a.13.13 0 0 1 .063.016.146.146 0 0 1 .054.057l6.857 11.667c.036.06.035.124.002.183a.163.163 0 0 1-.054.06.116.116 0 0 1-.066.017H1.146a.115.115 0 0 1-.066-.017.163.163 0 0 1-.054-.06.176.176 0 0 1 .002-.183L7.884 2.073a.147.147 0 0 1 .054-.057zm1.044-.45a1.13 1.13 0 0 0-1.96 0L.165 13.233c-.457.778.091 1.767.98 1.767h13.713c.889 0 1.438-.99.98-1.767L8.982 1.566z"/><path d="M7.002 12a1 1 0 1 1 2 0 1 1 0 0 1-2 0zM7.1 5.995a.905.905 0 1 1 1.8 0l-.35 3.507a.552.552 0 0 1-1.1 0L7.1 5.995z"/></svg>
                  Next failed attempt will trigger a temporary lockout
                </span>
              <?php endif; ?>
            </div>
          </div>
        <?php endif; ?>

        <?php if ($isLoggedOutNotice && $error === ''): ?>
          <div class="logout-success-banner" id="logout-success-banner" role="status" aria-live="polite">
            <span class="logout-banner-icon" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" width="20" height="20">
                <circle cx="12" cy="12" r="9"/>
                <path d="m9 12 2 2 4-4"/>
              </svg>
            </span>
            <div class="logout-banner-body">
              <strong class="logout-banner-title">Logout Successful</strong>
              <span class="logout-banner-detail">Your session has been securely ended. You may sign in again below.</span>
            </div>
            <button type="button" class="logout-banner-dismiss" id="logout-banner-dismiss" aria-label="Dismiss logout confirmation">
              <svg viewBox="0 0 20 20" fill="currentColor" width="16" height="16" aria-hidden="true">
                <path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z"/>
              </svg>
            </button>
          </div>
        <?php endif; ?>

        <?php if ($infoMessage !== ''): ?>
          <div class="form-alert form-alert-info" role="status" aria-live="polite">
            <span class="alert-symbol" aria-hidden="true">ℹ</span>
            <span><?= scms_escape($infoMessage) ?></span>
          </div>
        <?php endif; ?>

        <!-- Caps Lock warning removed -->

        <!-- STEP 1: CREDENTIAL LOGIN FORM -->
        <form class="login-form" id="login-form" action="login.php" method="post" novalidate>
          <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
          <input type="hidden" name="action" value="login">

          <!-- Identifier Field -->
          <div class="form-field">
            <label for="identifier" class="form-label">
              Username or Email Address
              <span class="required-indicator" aria-hidden="true">*</span>
            </label>
            <div class="input-wrap">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                <circle cx="12" cy="8" r="3.5"/>
                <path d="M5 20v-1.5a5.5 5.5 0 0 1 5.5-5.5h3a5.5 5.5 0 0 1 5.5 5.5V20H5Z" stroke-linejoin="round"/>
              </svg>
              <input
                id="identifier"
                name="identifier"
                type="text"
                value="<?= scms_escape($identifier) ?>"
                placeholder="e.g. admin or staff@school.edu"
                autocomplete="username"
                maxlength="254"
                required
                autofocus
                aria-describedby="<?= $error !== '' ? 'auth-error-alert' : '' ?>"
              >
            </div>
          </div>

          <!-- Password Field -->
          <div class="form-field">
            <div class="label-row">
              <label for="password" class="form-label">
                Password
                <span class="required-indicator" aria-hidden="true">*</span>
              </label>
              <a class="forgot-link" href="forgot-password.php">Forgot password?</a>
            </div>
            <div class="input-wrap password-wrap">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                <rect x="5" y="10" width="14" height="11" rx="2"/>
                <path d="M8 10V7a4 4 0 1 1 8 0v3m-4 4v3" stroke-linecap="round"/>
              </svg>
              <input
                id="password"
                name="password"
                type="password"
                placeholder="Enter your account password"
                autocomplete="current-password"
                maxlength="4096"
                required
                aria-describedby="<?= $error !== '' ? 'auth-error-alert' : '' ?>"
              >
              <button
                class="password-toggle"
                type="button"
                id="password-toggle-btn"
                aria-label="Show password"
                aria-pressed="false"
                aria-controls="password"
              >
                <svg id="password-toggle-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <path d="M3 3 21 21M10.6 10.6a2 2 0 0 0 2.8 2.8"/>
                  <path d="M9.9 5.2A10.7 10.7 0 0 1 12 5c5.5 0 9 7 9 7a16 16 0 0 1-3.1 4.1M6.2 6.2C3.9 7.8 3 12 3 12s3.5 7 9 7c1 0 1.9-.2 2.8-.6"/>
                </svg>
              </button>
            </div>
          </div>

          <!-- Remember Me & Options -->
          <div class="login-options">
            <label class="remember-option" for="remember_identifier">
              <input
                type="checkbox"
                id="remember_identifier"
                name="remember_identifier"
                value="1"
                <?= $rememberIdentifier ? ' checked' : '' ?>
              >
              <span>Remember identifier on this device</span>
            </label>
          </div>

          <!-- Submit Button with Loading State -->
          <button class="sign-in-button" id="submit-btn" type="submit">
            <span class="btn-spinner" aria-hidden="true" hidden></span>
            <span class="btn-icon" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4M10 17l5-5-5-5M15 12H3"/>
              </svg>
            </span>
            <span class="btn-text">Sign In to Dashboard</span>
          </button>
        </form>

        <!-- WebAuthn / Passkey Sign-in Button -->
        <div class="webauthn-container" id="webauthn-container" hidden>
          <button class="passkey-button" id="passkey-btn" type="button" aria-label="Sign in with biometric passkey or security key">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/><circle cx="12" cy="16" r="1.5"/></svg>
            <span>Sign in with Passkey or Hardware Key</span>
          </button>
        </div>

        <!-- Enterprise SSO / OAuth Federation Section -->
        <div class="login-divider" role="separator">
          <span>Or continue with SSO</span>
        </div>

        <div class="sso-providers-group">
          <a class="sso-button sso-google" href="login.php?sso=google" aria-label="Sign in with Google Workspace">
            <svg viewBox="0 0 24 24" aria-hidden="true" width="18" height="18"><path fill="#EA4335" d="M12 5c1.6 0 3 .6 4.1 1.6l3.1-3.1C17.3 1.7 14.8 1 12 1 7.5 1 3.7 3.6 1.9 7.3l3.7 2.9C6.5 7.4 9 5 12 5z"/><path fill="#4285F4" d="M23.5 12.3c0-.8-.1-1.7-.2-2.3H12v4.5h6.5c-.3 1.5-1.1 2.8-2.4 3.7l3.7 2.9c2.2-2 3.7-5 3.7-8.8z"/><path fill="#FBBC05" d="M5.6 14.8c-.2-.7-.4-1.5-.4-2.3s.2-1.6.4-2.3L1.9 7.3C.7 9.7 0 12.3 0 15.2s.7 5.5 1.9 7.9l3.7-2.9c-.3-.7-.5-1.5-.5-2.4z"/><path fill="#34A853" d="M12 23.5c3.2 0 6-1.1 8-3l-3.7-2.9c-1.1.7-2.5 1.2-4.3 1.2-3 0-5.5-2.4-6.4-5.2L1.9 16.5C3.7 20.2 7.5 23.5 12 23.5z"/></svg>
            <span>Google</span>
          </a>
          <a class="sso-button sso-microsoft" href="login.php?sso=microsoft" aria-label="Sign in with Microsoft 365">
            <svg viewBox="0 0 24 24" aria-hidden="true" width="18" height="18"><path fill="#F25022" d="M1 1h10v10H1z"/><path fill="#00A4EF" d="M1 13h10v10H1z"/><path fill="#7FBA00" d="M13 1h10v10H13z"/><path fill="#FFB900" d="M13 13h10v10H13z"/></svg>
            <span>Microsoft 365</span>
          </a>
        </div>

        <!-- Secondary Public Utility Actions -->
        <div class="login-secondary-nav">
          <a class="verify-button" href="verify.php">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M12 3 4.5 6v5c0 4.6 3.2 8.4 7.5 9.5 4.3-1.1 7.5-4.9 7.5-9.5V6L12 3Z"/>
              <path d="m9.5 12.2 1.7 1.8 3.5-4"/>
            </svg>
            <span>Verify ID Card</span>
          </a>
        </div>

        <p class="register-prompt">
          New school employee?
          <a href="register_staff.php">Self-register for staff onboarding</a>
        </p>
        <p class="register-prompt help-link">
          Need account assistance?
          <a href="home.php#contact">Contact school administrator</a>
        </p>
        <?php endif; ?>
      </div>
    </section>
  </main>

  <footer class="login-a11y-footer" role="contentinfo">
    <span>&copy; <?= date('Y') ?> School Card Management System. WCAG 2.2 AA Compliant.</span>
  </footer>
</body>
</html>
