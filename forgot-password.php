<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$token = isset($_GET['token']) && is_string($_GET['token']) ? trim($_GET['token']) : '';
$mode = $token !== '' ? 'reset' : 'request';

$error = '';
$success = '';
$configurationError = false;

if ($mode === 'request' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $identifier = is_string($_POST['identifier'] ?? null) ? trim($_POST['identifier']) : '';

    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'Your session expired. Please refresh the page and try again.';
    } elseif ($identifier === '' || strlen($identifier) > 254) {
        $error = 'Enter a valid username or email address.';
    } else {
        try {
            $database = scms_database();
            $statement = $database->prepare(
                'SELECT id FROM users WHERE (username = :username OR email = :email) AND status = \'active\' LIMIT 1'
            );
            $statement->execute(['username' => $identifier, 'email' => $identifier]);
            $user = $statement->fetch();

            // Generic response — never reveal whether account exists
            if ($user !== false) {
                // Invalidate any existing unused tokens for this user
                $invalidate = $database->prepare(
                    'UPDATE password_reset_tokens SET used_at = NOW() WHERE user_id = :user_id AND used_at IS NULL'
                );
                $invalidate->execute(['user_id' => (int) $user['id']]);

                // Generate secure token
                $rawToken = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $rawToken);

                $insert = $database->prepare(
                    'INSERT INTO password_reset_tokens (user_id, token_hash, expires_at) VALUES (:user_id, :token_hash, DATE_ADD(NOW(), INTERVAL 1 HOUR))'
                );
                $insert->execute([
                    'user_id' => (int) $user['id'],
                    'token_hash' => $tokenHash,
                ]);

                // In production, send email with reset link.
                // For development, display the link.
                $resetLink = 'http://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/SCMS/forgot-password.php?token=' . $rawToken;
                $success = 'If an account exists with that email or username, a password reset link has been sent. (Dev: ' . $resetLink . ')';
            } else {
                $success = 'If an account exists with that email or username, a password reset link has been sent.';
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
        $error = 'Passwords do not match.';
    } elseif (strlen($newPassword) > 4096) {
        $error = 'Password is too long.';
    } else {
        try {
            $database = scms_database();
            $tokenHash = hash('sha256', $token);

            $statement = $database->prepare(
                'SELECT prt.id, prt.user_id
                 FROM password_reset_tokens prt
                 WHERE prt.token_hash = :token_hash
                   AND prt.used_at IS NULL
                   AND prt.expires_at > NOW()
                 LIMIT 1'
            );
            $statement->execute(['token_hash' => $tokenHash]);
            $resetRecord = $statement->fetch();

            if ($resetRecord === false) {
                $error = 'This reset link is invalid or has expired. Please request a new one.';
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

                $database->commit();
                $success = 'Your password has been reset successfully. You can now sign in with your new password.';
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
    // Validate token on GET
    try {
        $database = scms_database();
        $tokenHash = hash('sha256', $token);
        $statement = $database->prepare(
            'SELECT id FROM password_reset_tokens WHERE token_hash = :token_hash AND used_at IS NULL AND expires_at > NOW() LIMIT 1'
        );
        $statement->execute(['token_hash' => $tokenHash]);
        $valid = $statement->fetch() !== false;
        if (!$valid) {
            $error = 'This reset link is invalid or has expired. Please request a new one.';
            $mode = 'request';
        }
    } catch (PDOException $exception) {
        error_log('Password reset token validation error: ' . $exception->getMessage());
        $configurationError = true;
        $error = 'Password recovery is temporarily unavailable. Please try again later.';
        $mode = 'request';
    } catch (RuntimeException $exception) {
        error_log('SCMS password reset setup error: ' . $exception->getMessage());
        $configurationError = true;
        $error = 'Password recovery is not configured. Please contact the system administrator.';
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
  <meta name="theme-color" content="#102a43">
  <meta name="description" content="Reset your SCMS account password.">
  <title>Account help | SCMS</title>
  <link rel="stylesheet" href="styles.css">
  <link rel="stylesheet" href="login.css">
</head>
<body class="auth-page">
  <a class="skip-link" href="#main-content">Skip to content</a>
  <header class="site-header auth-header">
    <div class="container header-inner">
      <a class="brand" href="home.php" aria-label="SCMS home">
        <span class="brand-mark" aria-hidden="true">
          <svg viewBox="0 0 40 40" fill="none"><path d="M20 4 35 12.5v15L20 36 5 27.5v-15L20 4Z" fill="currentColor" opacity=".15"/><path d="M12 27V14h3.2l4.8 6.2 4.8-6.2H28v13h-3.5v-7.5L20 25l-4.5-5.5V27H12Z" fill="currentColor"/></svg>
        </span>
        <span class="brand-copy"><strong>SCMS</strong><small>School ID management</small></span>
      </a>
      <a class="auth-home-link" href="login.php"><span aria-hidden="true">←</span> Back to sign in</a>
    </div>
  </header>

  <main class="auth-main" id="main-content">
    <div class="auth-layout">
      <section class="auth-intro" aria-labelledby="welcome-heading">
        <span class="auth-eyebrow"><span></span> Account help</span>
        <h1 id="welcome-heading">Need a password <span>reset?</span></h1>
        <p>Request a secure reset link or enter your new password below.</p>
      </section>

      <section class="login-card" aria-labelledby="help-heading">
        <div class="login-card-heading">
          <span class="login-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.7"/><path d="M9.6 9a2.5 2.5 0 1 1 4.3 1.8c-1 .9-1.9 1.2-1.9 2.7m0 3h.01" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
          </span>
          <h2 id="help-heading">
            <?php if ($mode === 'reset'): ?>Reset your password<?php elseif ($mode === 'done'): ?>Password reset complete<?php else: ?>Request a reset link<?php endif; ?>
          </h2>
          <p>
            <?php if ($mode === 'reset'): ?>Enter your new password below.<?php elseif ($mode === 'done'): ?>You can now sign in.<?php else: ?>Enter your username or email to receive a reset link.<?php endif; ?>
          </p>
        </div>

        <?php if ($error !== ''): ?>
          <div class="form-alert<?= $configurationError ? ' form-alert-info' : '' ?>" role="alert">
            <span class="alert-symbol" aria-hidden="true"><?= $configurationError ? 'i' : '!' ?></span>
            <span><?= scms_escape($error) ?></span>
          </div>
        <?php endif; ?>

        <?php if ($success !== ''): ?>
          <div class="form-alert form-alert-info" role="status">
            <span class="alert-symbol" aria-hidden="true">i</span>
            <span><?= scms_escape($success) ?></span>
          </div>
        <?php endif; ?>

        <?php if ($mode === 'request'): ?>
          <form class="login-form" action="forgot-password.php" method="post">
            <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
            <div class="form-field">
              <label for="identifier">Username or email</label>
              <div class="input-wrap">
                <input id="identifier" name="identifier" type="text" placeholder="Enter your username or email" autocomplete="username" maxlength="254" required autofocus>
              </div>
            </div>
            <button class="sign-in-button" type="submit">Send reset link <span aria-hidden="true">→</span></button>
          </form>
        <?php elseif ($mode === 'reset'): ?>
          <form class="login-form" action="forgot-password.php?token=<?= scms_escape($token) ?>" method="post">
            <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
            <div class="form-field">
              <label for="password">New password</label>
              <div class="input-wrap password-wrap">
                <input id="password" name="password" type="password" placeholder="At least 12 characters" autocomplete="new-password" minlength="12" maxlength="4096" required autofocus>
              </div>
            </div>
            <div class="form-field">
              <label for="confirm_password">Confirm password</label>
              <div class="input-wrap password-wrap">
                <input id="confirm_password" name="confirm_password" type="password" placeholder="Repeat your new password" autocomplete="new-password" minlength="12" maxlength="4096" required>
              </div>
            </div>
            <button class="sign-in-button" type="submit">Reset password <span aria-hidden="true">→</span></button>
          </form>
        <?php elseif ($mode === 'done'): ?>
          <a class="sign-in-button help-button" href="login.php">Sign in <span aria-hidden="true">→</span></a>
        <?php endif; ?>

        <div class="login-divider"><span>Authorized access only</span></div>
        <p class="login-support">Remembered your password? <a href="login.php">Sign in</a></p>
      </section>
    </div>
  </main>
  <footer class="auth-footer">
    <span>© <?= date('Y') ?> SCMS</span>
    <span><i></i> School community, connected</span>
  </footer>
</body>
</html>
PHPEOF