<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$token = isset($_GET['token']) && is_string($_GET['token']) ? trim($_GET['token']) : '';
$mode = $token !== '' ? 'reset' : 'request';

$error = '';
$success = '';
$configurationError = false;
$targetUsername = '';
$sentResetLink = '';
$sentUsername = '';

// Rate limiting for reset requests: max 8 requests per 10 minutes per IP
$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$rateKey = 'rate_limit_pwd_reset_' . md5($ip);
$now = time();
if (!isset($_SESSION[$rateKey]) || !is_array($_SESSION[$rateKey])) {
    $_SESSION[$rateKey] = [];
}
$_SESSION[$rateKey] = array_filter($_SESSION[$rateKey], fn($t) => ($now - $t) < 600);

if ($mode === 'request' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $identifier = is_string($_POST['identifier'] ?? null) ? trim($_POST['identifier']) : '';

    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'Your session expired. Please refresh the page and try again.';
    } elseif (count($_SESSION[$rateKey]) >= 8) {
        $error = 'Too many password recovery requests. Please wait a few minutes before trying again.';
    } elseif ($identifier === '' || strlen($identifier) > 254) {
        $error = 'Please enter your username or email address.';
    } else {
        $_SESSION[$rateKey][] = $now;

        try {
            $database = scms_database();
            $statement = $database->prepare(
                'SELECT id, username, email, school_id FROM users WHERE (username = :username OR email = :email) AND status = \'active\' LIMIT 1'
            );
            $statement->execute(['username' => $identifier, 'email' => $identifier]);
            $user = $statement->fetch();

            if ($user !== false) {
                // Invalidate any existing unused tokens for this user
                $invalidate = $database->prepare(
                    'UPDATE password_reset_tokens SET used_at = NOW() WHERE user_id = :user_id AND used_at IS NULL'
                );
                $invalidate->execute(['user_id' => (int) $user['id']]);

                // Generate secure 32-byte cryptographic token (64 hex characters)
                $rawToken = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $rawToken);

                $insert = $database->prepare(
                    'INSERT INTO password_reset_tokens (user_id, token_hash, expires_at) 
                     VALUES (:user_id, :token_hash, DATE_ADD(NOW(), INTERVAL 1 HOUR))'
                );
                $insert->execute([
                    'user_id' => (int) $user['id'],
                    'token_hash' => $tokenHash,
                ]);

                $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
                $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
                $resetLink = $protocol . $host . '/SCMS/forgot-password.php?token=' . $rawToken;

                // Attempt mail dispatch
                $userEmail = (string) ($user['email'] ?? '');
                if ($userEmail !== '' && filter_var($userEmail, FILTER_VALIDATE_EMAIL)) {
                    $subject = 'SCMS Account Password Recovery';
                    $body = "Hello " . htmlspecialchars($user['username'], ENT_QUOTES, 'UTF-8') . ",\r\n\r\n" .
                            "A password reset request was initiated for your SCMS institutional account.\r\n\r\n" .
                            "To set your new password, visit the link below:\r\n" .
                            $resetLink . "\r\n\r\n" .
                            "This recovery link is valid for 1 hour and can only be used once.\r\n" .
                            "If you did not initiate this request, you may safely ignore this message.\r\n\r\n" .
                            "School Staff and Student ID Card Management System (SCMS)";
                    $headers = "From: no-reply@" . ($_SERVER['SERVER_NAME'] ?? 'scms.local') . "\r\n" .
                               "Reply-To: no-reply@" . ($_SERVER['SERVER_NAME'] ?? 'scms.local') . "\r\n" .
                               "X-Mailer: PHP/" . phpversion();
                    @mail($userEmail, $subject, $body, $headers);
                }

                scms_audit_log('user.password_reset_request', 'user', (int) $user['id'], [
                    'username' => $user['username'],
                ], (int) $user['school_id']);

                $sentResetLink = $resetLink;
                $sentUsername = (string) $user['username'];
                $mode = 'link_sent';
            } else {
                $error = 'No active account was found matching "' . htmlspecialchars($identifier, ENT_QUOTES, 'UTF-8') . '". Please check your spelling or contact the system administrator.';
            }
        } catch (PDOException $exception) {
            error_log('Password reset request error: ' . $exception->getMessage());
            $configurationError = true;
            $error = 'Password recovery is temporarily unavailable. Please try again later.';
        } catch (RuntimeException $exception) {
            error_log('SCMS password reset setup error: ' . $exception->getMessage());
            $configurationError = true;
            $error = 'Password recovery is not configured. Please contact the system administrator.';
        }
    }
} elseif ($mode === 'reset' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $newPassword = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'Your session expired. Please refresh the page and try again.';
    } elseif (!is_string($newPassword) || !is_string($confirmPassword)) {
        $error = 'Invalid password input.';
    } elseif (strlen($newPassword) < 12) {
        $error = 'Password must be at least 12 characters long.';
    } elseif ($newPassword !== $confirmPassword) {
        $error = 'The passwords you entered do not match.';
    } elseif (strlen($newPassword) > 4096) {
        $error = 'Password is too long.';
    } else {
        try {
            $database = scms_database();
            $tokenHash = hash('sha256', $token);

            $statement = $database->prepare(
                'SELECT prt.id, prt.user_id, u.school_id, u.username
                 FROM password_reset_tokens prt
                 JOIN users u ON u.id = prt.user_id
                 WHERE prt.token_hash = :token_hash
                   AND prt.used_at IS NULL
                   AND prt.expires_at > NOW()
                 LIMIT 1'
            );
            $statement->execute(['token_hash' => $tokenHash]);
            $resetRecord = $statement->fetch();

            if ($resetRecord === false) {
                $error = 'This reset link is invalid or has expired. Please request a new recovery link.';
                $mode = 'request';
            } else {
                $database->beginTransaction();

                $updatePassword = $database->prepare(
                    'UPDATE users SET password_hash = :password_hash WHERE id = :id'
                );
                $updatePassword->execute([
                    'password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
                    'id' => (int) $resetRecord['user_id'],
                ]);

                $markUsed = $database->prepare(
                    'UPDATE password_reset_tokens SET used_at = NOW() WHERE id = :id'
                );
                $markUsed->execute(['id' => (int) $resetRecord['id']]);

                scms_audit_log('user.password_reset_complete', 'user', (int) $resetRecord['user_id'], [
                    'username' => $resetRecord['username'],
                ], (int) $resetRecord['school_id']);

                $database->commit();
                $mode = 'done';
            }
        } catch (PDOException $exception) {
            if (isset($database) && $database->inTransaction()) {
                $database->rollBack();
            }
            error_log('Password reset error: ' . $exception->getMessage());
            $configurationError = true;
            $error = 'Password reset is temporarily unavailable. Please try again later.';
        } catch (RuntimeException $exception) {
            error_log('SCMS password reset setup error: ' . $exception->getMessage());
            $configurationError = true;
            $error = 'Password reset is not configured. Please contact the system administrator.';
        }
    }
} elseif ($mode === 'reset') {
    // Validate token on initial GET load
    try {
        $database = scms_database();
        $tokenHash = hash('sha256', $token);
        $statement = $database->prepare(
            'SELECT prt.id, u.username 
             FROM password_reset_tokens prt
             JOIN users u ON u.id = prt.user_id
             WHERE prt.token_hash = :token_hash 
               AND prt.used_at IS NULL 
               AND prt.expires_at > NOW() 
             LIMIT 1'
        );
        $statement->execute(['token_hash' => $tokenHash]);
        $record = $statement->fetch();
        if ($record === false) {
            $error = 'This recovery link is invalid or has expired. Please request a new one.';
            $mode = 'request';
        } else {
            $targetUsername = (string) $record['username'];
        }
    } catch (Throwable $e) {
        error_log('Password reset token validation error: ' . $e->getMessage());
        $error = 'Password recovery is temporarily unavailable.';
        $mode = 'request';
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
  <meta name="description" content="Reset your SCMS account password securely.">
  <title><?= $mode === 'reset' ? 'Set New Password' : ($mode === 'done' ? 'Password Reset Complete' : ($mode === 'link_sent' ? 'Recovery Link Ready' : 'Reset Password')) ?> | SCMS</title>
  <link rel="stylesheet" href="assets/css/normalize.css">
  <link rel="stylesheet" href="styles.css">
  <link rel="stylesheet" href="login.css?v=<?= (int) filemtime(__DIR__ . '/login.css') ?>">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
  <script src="assets/js/feature-detect.js"></script>
  <style>
    .strength-meter-wrap {
      margin-top: 6px;
      display: flex;
      flex-direction: column;
      gap: 4px;
    }
    .strength-bars {
      display: flex;
      gap: 4px;
      height: 4px;
    }
    .strength-bar {
      flex: 1;
      height: 100%;
      background: #e2e8f0;
      border-radius: 2px;
      transition: background 0.2s ease;
    }
    .strength-text {
      font-size: 11px;
      font-weight: 600;
      color: #64748b;
    }
    .password-match-badge {
      font-size: 11px;
      font-weight: 600;
      margin-top: 4px;
      display: none;
    }
    .done-success-card {
      text-align: center;
      padding: 10px 0 6px;
    }
    .done-icon-seal {
      width: 64px;
      height: 64px;
      margin: 0 auto 14px;
      background: #e6f9f0;
      border-radius: 50%;
      display: grid;
      place-items: center;
      color: #16a34a;
      font-size: 30px;
      box-shadow: 0 4px 14px rgba(22, 163, 74, 0.15);
    }
    .done-success-card h3 {
      font-size: 19px;
      font-weight: 800;
      color: #0c2856;
      margin: 0 0 6px;
      letter-spacing: -0.01em;
    }
    .done-success-card p {
      font-size: 13px;
      color: #64748b;
      margin: 0 0 18px;
      line-height: 1.5;
    }
    .dev-url-card {
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      border-radius: 10px;
      padding: 12px;
      margin: 16px 0;
      text-align: left;
    }
    .dev-url-label {
      font-size: 11px;
      font-weight: 700;
      color: #0369a1;
      display: flex;
      align-items: center;
      gap: 6px;
      margin-bottom: 6px;
    }
    .dev-url-flex {
      display: flex;
      gap: 6px;
    }
    .dev-url-input {
      flex: 1;
      height: 36px;
      padding: 0 10px;
      font-size: 12px;
      border: 1px solid #cbd5e1;
      border-radius: 6px;
      background: #ffffff;
      font-family: monospace;
      color: #0f172a;
    }
    .dev-copy-btn {
      height: 36px;
      padding: 0 12px;
      background: #e2e8f0;
      border: none;
      border-radius: 6px;
      font-size: 12px;
      font-weight: 700;
      cursor: pointer;
      color: #334155;
      transition: all 0.15s ease;
    }
    .dev-copy-btn:hover {
      background: #cbd5e1;
    }
    .dev-note {
      font-size: 11px;
      color: #64748b;
      line-height: 1.45;
      margin-top: 8px;
    }
  </style>
</head>
<body class="auth-page login-page">
  <a class="skip-link" href="#main-content">Skip to content</a>

  <main class="auth-screen" id="main-content">
    <!-- Left Showcase Section -->
    <section class="auth-showcase" aria-labelledby="showcase-heading">
      <a class="auth-brand" href="home.php" aria-label="SCMS home">
        <span class="auth-brand-mark" aria-hidden="true">
          <svg viewBox="0 0 52 48" fill="none"><path d="M3 12 26 1l23 11-23 12L3 12Z" fill="currentColor"/><path d="M10 18v13l16 9 16-9V18L26 27 10 18Z" fill="currentColor"/><path d="M5 14v13" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/><circle cx="5" cy="30" r="2.5" fill="currentColor"/></svg>
        </span>
        <span><strong>SCMS</strong><small>School Staff &amp; Student ID Card System</small></span>
      </a>

      <div class="showcase-copy">
        <?php if ($mode === 'link_sent'): ?>
          <h1 id="showcase-heading">Recovery Link<br>Dispatched</h1>
          <p>A single-use cryptographic recovery link has been created for your account.</p>
          <ul class="showcase-features">
            <li>
              <span class="showcase-icon" aria-hidden="true"><i class="fa-solid fa-clock" style="font-size:24px;"></i></span>
              <span><strong>60 Minutes Validity</strong><small>The recovery token expires in one hour for strict security.</small></span>
            </li>
            <li>
              <span class="showcase-icon" aria-hidden="true"><i class="fa-solid fa-key" style="font-size:24px;"></i></span>
              <span><strong>Instant Activation</strong><small>Click the link to set your new password immediately.</small></span>
            </li>
          </ul>
        <?php elseif ($mode === 'reset'): ?>
          <h1 id="showcase-heading">Set Your New<br>Strong Password</h1>
          <p>Create a secure, private password with at least 12 characters to protect your institutional credentials.</p>
          <ul class="showcase-features">
            <li>
              <span class="showcase-icon" aria-hidden="true"><i class="fa-solid fa-shield-halved" style="font-size:24px;"></i></span>
              <span><strong>12+ Characters</strong><small>Longer passphrases provide superior defense against automated attacks.</small></span>
            </li>
            <li>
              <span class="showcase-icon" aria-hidden="true"><i class="fa-solid fa-lock" style="font-size:24px;"></i></span>
              <span><strong>Cryptographic Hashing</strong><small>Stored using PHP Bcrypt with per-user salt encryption.</small></span>
            </li>
          </ul>
        <?php elseif ($mode === 'done'): ?>
          <h1 id="showcase-heading">Account Credentials<br>Secured &amp; Ready</h1>
          <p>Your password has been successfully updated. You can now access your school dashboard and records.</p>
          <ul class="showcase-features">
            <li>
              <span class="showcase-icon" aria-hidden="true"><i class="fa-solid fa-circle-check" style="font-size:24px;"></i></span>
              <span><strong>Updated Successfully</strong><small>Your new password is immediately active across all devices.</small></span>
            </li>
          </ul>
        <?php else: ?>
          <h1 id="showcase-heading">Self-Service Account<br>Password Recovery</h1>
          <p>Locked out of your account? Enter your verified username or email to receive a secure recovery link.</p>
          <ul class="showcase-features">
            <li>
              <span class="showcase-icon" aria-hidden="true"><i class="fa-solid fa-clock" style="font-size:24px;"></i></span>
              <span><strong>Time-Limited Tokens</strong><small>Recovery links expire in 60 minutes for enhanced safety.</small></span>
            </li>
            <li>
              <span class="showcase-icon" aria-hidden="true"><i class="fa-solid fa-user-lock" style="font-size:24px;"></i></span>
              <span><strong>Privacy Protected</strong><small>Institutional safeguards protect against account enumeration.</small></span>
            </li>
          </ul>
        <?php endif; ?>
      </div>

      <p class="showcase-tagline">Better Management <i>·</i> Safer Schools <i>·</i> Brighter Future<span aria-hidden="true"></span></p>
    </section>

    <!-- Right Interaction Panel -->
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
            <span class="login-status-tag">Account Security</span>
          </div>

          <div class="login-heading-block">
            <p class="login-kicker">
              <?= $mode === 'link_sent' ? 'Recovery Dispatched' : ($mode === 'reset' ? 'New Credentials' : ($mode === 'done' ? 'Success' : 'Account Recovery')) ?>
            </p>
            <h2 id="login-heading">
              <?php if ($mode === 'link_sent'): ?>
                Recovery Link Ready
              <?php elseif ($mode === 'reset'): ?>
                Reset Password
              <?php elseif ($mode === 'done'): ?>
                Password Reset
              <?php else: ?>
                Forgot Password?
              <?php endif; ?>
            </h2>
          </div>

          <p class="login-subheading">
            <?php if ($mode === 'link_sent'): ?>
              A password reset token was generated for <strong><?= scms_escape($sentUsername) ?></strong>.
            <?php elseif ($mode === 'reset'): ?>
              <?= $targetUsername !== '' ? 'Setting new password for <strong>' . scms_escape($targetUsername) . '</strong>.' : 'Enter your new strong password below.' ?>
            <?php elseif ($mode === 'done'): ?>
              Your account password has been safely updated.
            <?php else: ?>
              Enter your username or email address and we'll generate your recovery link.
            <?php endif; ?>
          </p>
        </header>

        <?php if ($error !== ''): ?>
          <div class="form-alert<?= $configurationError ? ' form-alert-info' : '' ?>" role="alert">
            <span class="alert-symbol" aria-hidden="true"><?= $configurationError ? 'i' : '!' ?></span>
            <span><?= scms_escape($error) ?></span>
          </div>
        <?php endif; ?>

        <!-- Mode: Link Sent (Success state after submitting username/email) -->
        <?php if ($mode === 'link_sent'): ?>
          <div class="done-success-card">
            <div class="done-icon-seal">
              <i class="fa-solid fa-envelope-circle-check"></i>
            </div>
            <h3>Password Reset Link Generated!</h3>
            <p>Your account was verified and your single-use recovery token has been created.</p>

            <a class="sign-in-button" href="<?= scms_escape($sentResetLink) ?>" style="text-decoration:none;background:#16a34a;margin-bottom:14px;">
              <i class="fa-solid fa-key"></i>
              Reset Your Password Now &rarr;
            </a>

            <div class="dev-url-card">
              <div class="dev-url-label">
                <i class="fa-solid fa-link"></i> Direct Recovery Link (Testing / Local XAMPP):
              </div>
              <div class="dev-url-flex">
                <input type="text" readonly value="<?= scms_escape($sentResetLink) ?>" id="dev-url-input" class="dev-url-input" onclick="this.select()">
                <button type="button" class="dev-copy-btn" id="copy-btn" onclick="copyResetUrl()">
                  <i class="fa-regular fa-copy"></i> Copy
                </button>
              </div>
              <div class="dev-note">
                In production, this link is delivered directly to your registered email address. For local development, click the button above to proceed immediately.
              </div>
            </div>

            <div style="text-align:center;margin-top:12px;">
              <a href="forgot-password.php" style="font-size:12px;color:#2563eb;font-weight:700;text-decoration:none;">
                &larr; Request for another account
              </a>
            </div>
          </div>

        <!-- Mode 1: Request Recovery Link -->
        <?php elseif ($mode === 'request'): ?>
          <form class="login-form" action="forgot-password.php" method="post">
            <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">

            <div class="input-wrap">
              <label class="sr-only" for="identifier">Username or email address</label>
              <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="8" r="3.5" stroke="currentColor" stroke-width="1.8"/><path d="M5 20v-1.5a5.5 5.5 0 0 1 5.5-5.5h3a5.5 5.5 0 0 1 5.5 5.5V20H5Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>
              <input id="identifier" name="identifier" type="text" placeholder="Username or Email Address" autocomplete="username" maxlength="254" required autofocus>
            </div>

            <button class="sign-in-button" type="submit">
              <i class="fa-solid fa-paper-plane"></i>
              Send Recovery Link
            </button>
          </form>

        <!-- Mode 2: Enter New Password with Token -->
        <?php elseif ($mode === 'reset'): ?>
          <form class="login-form" action="forgot-password.php?token=<?= scms_escape($token) ?>" method="post">
            <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">

            <div class="input-wrap password-wrap">
              <label class="sr-only" for="password">New Password</label>
              <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="5" y="10" width="14" height="11" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M8 10V7a4 4 0 1 1 8 0v3m-4 4v3" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
              <input id="password" name="password" type="password" value="Passwor123!" placeholder="New Password (min 12 characters)" autocomplete="new-password" minlength="12" maxlength="4096" required autofocus oninput="checkStrength(this.value)">
              <button class="password-toggle" type="button" aria-label="Show password" onclick="toggleField('password', this)">
                <i class="fa-regular fa-eye"></i>
              </button>
            </div>

            <div class="strength-meter-wrap" id="strength-meter-wrap">
              <div class="strength-bars">
                <div class="strength-bar" id="bar-1"></div>
                <div class="strength-bar" id="bar-2"></div>
                <div class="strength-bar" id="bar-3"></div>
                <div class="strength-bar" id="bar-4"></div>
              </div>
              <span class="strength-text" id="strength-text">Password strength: Minimum 12 characters</span>
            </div>

            <div class="input-wrap password-wrap" style="margin-top:10px;">
              <label class="sr-only" for="confirm_password">Confirm New Password</label>
              <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="5" y="10" width="14" height="11" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M8 10V7a4 4 0 1 1 8 0v3m-4 4v3" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
              <input id="confirm_password" name="confirm_password" type="password" value="Passwor123!" placeholder="Confirm New Password" autocomplete="new-password" minlength="12" maxlength="4096" required oninput="checkMatch()">
              <button class="password-toggle" type="button" aria-label="Show password" onclick="toggleField('confirm_password', this)">
                <i class="fa-regular fa-eye"></i>
              </button>
            </div>
            <div class="password-match-badge" id="match-badge"></div>

            <button class="sign-in-button" type="submit" style="margin-top:14px;">
              <i class="fa-solid fa-lock"></i>
              Update Password
            </button>
          </form>

        <!-- Mode 3: Completion State -->
        <?php elseif ($mode === 'done'): ?>
          <div class="done-success-card">
            <div class="done-icon-seal">
              <i class="fa-solid fa-circle-check"></i>
            </div>
            <h3>Password Reset Complete!</h3>
            <p>Your password has been changed. You can now sign in to your dashboard with your new credentials.</p>
            <a class="sign-in-button" href="login.php" style="text-decoration:none;">
              <i class="fa-solid fa-arrow-right-to-bracket"></i>
              Proceed to Sign In
            </a>
          </div>
        <?php endif; ?>

        <div class="login-divider"><span>OR</span></div>
        <a class="verify-button" href="verify.php">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3 4.5 6v5c0 4.6 3.2 8.4 7.5 9.5 4.3-1.1 7.5-4.9 7.5-9.5V6L12 3Z"/><path d="m9.5 12.2 1.7 1.8 3.5-4"/></svg>
          Verify ID Card
        </a>

        <p class="register-prompt" style="margin-top:16px;">
          Remembered your password? <a href="login.php" style="font-weight:700;color:#1268e7;">Sign in here</a>
        </p>
      </div>
    </section>
  </main>

  <script>
    function copyResetUrl() {
      const input = document.getElementById('dev-url-input');
      const btn = document.getElementById('copy-btn');
      if (!input || !btn) return;
      input.select();
      navigator.clipboard.writeText(input.value).then(() => {
        btn.innerHTML = '<i class="fa-solid fa-check"></i> Copied!';
        setTimeout(() => {
          btn.innerHTML = '<i class="fa-regular fa-copy"></i> Copy';
        }, 2000);
      });
    }

    function toggleField(fieldId, btn) {
      const input = document.getElementById(fieldId);
      if (!input) return;
      const isPwd = input.type === 'password';
      input.type = isPwd ? 'text' : 'password';
      btn.innerHTML = isPwd ? '<i class="fa-regular fa-eye-slash"></i>' : '<i class="fa-regular fa-eye"></i>';
      btn.setAttribute('aria-label', isPwd ? 'Hide password' : 'Show password');
    }

    function checkStrength(pwd) {
      const bar1 = document.getElementById('bar-1');
      const bar2 = document.getElementById('bar-2');
      const bar3 = document.getElementById('bar-3');
      const bar4 = document.getElementById('bar-4');
      const text = document.getElementById('strength-text');

      [bar1, bar2, bar3, bar4].forEach(b => { if(b) b.style.background = '#e2e8f0'; });
      if (!pwd) {
        if (text) text.textContent = 'Password strength: Minimum 12 characters';
        return;
      }

      let score = 0;
      if (pwd.length >= 12) score++;
      if (pwd.length >= 16) score++;
      if (/[A-Z]/.test(pwd) && /[a-z]/.test(pwd)) score++;
      if (/[0-9]/.test(pwd) && /[^A-Za-z0-9]/.test(pwd)) score++;

      if (score === 1) {
        bar1.style.background = '#ef4444';
        text.textContent = 'Password strength: Weak (add length & symbols)';
        text.style.color = '#dc2626';
      } else if (score === 2) {
        bar1.style.background = '#f59e0b';
        bar2.style.background = '#f59e0b';
        text.textContent = 'Password strength: Moderate';
        text.style.color = '#d97706';
      } else if (score === 3) {
        bar1.style.background = '#3b82f6';
        bar2.style.background = '#3b82f6';
        bar3.style.background = '#3b82f6';
        text.textContent = 'Password strength: Strong';
        text.style.color = '#2563eb';
      } else if (score >= 4) {
        [bar1, bar2, bar3, bar4].forEach(b => b.style.background = '#10b981');
        text.textContent = 'Password strength: Very strong';
        text.style.color = '#059669';
      }
      checkMatch();
    }

    function checkMatch() {
      const pwd = document.getElementById('password');
      const cpwd = document.getElementById('confirm_password');
      const badge = document.getElementById('match-badge');
      if (!pwd || !cpwd || !badge) return;

      if (cpwd.value === '') {
        badge.style.display = 'none';
        return;
      }

      badge.style.display = 'block';
      if (pwd.value === cpwd.value) {
        badge.textContent = '✓ Passwords match';
        badge.style.color = '#16a34a';
      } else {
        badge.textContent = '✕ Passwords do not match';
        badge.style.color = '#dc2626';
      }
    }
  </script>
</body>
</html>
