<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

if (scms_current_user() !== null) {
    header('Location: dashboard.php');
    exit;
}

$error = '';
$identifier = '';
$configurationError = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedIdentifier = $_POST['identifier'] ?? '';
    $identifier = is_string($postedIdentifier) ? trim($postedIdentifier) : '';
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
  <meta name="theme-color" content="#102a43">
  <meta name="description" content="Sign in to the School Staff and Student ID Card Management System.">
  <title> welcome to SCMS </title>
  <link rel="stylesheet" href="assets/css/normalize.css">
  <link rel="stylesheet" href="styles.css">
  <link rel="stylesheet" href="login.css">
  <script src="assets/js/feature-detect.js"></script>
  <script src="login.js" defer></script>
</head>
<body class="auth-page">
  <a class="skip-link" href="#main-content">Skip to sign in</a>
  <header class="site-header auth-header">
    <div class="container header-inner">
      <a class="brand" href="home.php" aria-label="SCMS home">
        <span class="brand-mark" aria-hidden="true">
          <svg viewBox="0 0 40 40" fill="none">
            <path d="M20 4 35 12.5v15L20 36 5 27.5v-15L20 4Z" fill="currentColor" opacity=".15"/>
            <path d="M12 27V14h3.2l4.8 6.2 4.8-6.2H28v13h-3.5v-7.5L20 25l-4.5-5.5V27H12Z" fill="currentColor"/>
          </svg>
        </span>
        <span class="brand-copy"><strong>School Staff & Student
ID Card Management System</strong><small>School ID management</small></span>
      </a>
      <a class="auth-home-link" href="home.php"><span aria-hidden="true">←</span> Back to home</a>
    </div>
  </header>

  <main class="auth-main" id="main-content">
    <div class="auth-layout">
      <section class="auth-intro" aria-labelledby="welcome-heading">
        <span class="auth-eyebrow"><span></span> Your school community, connected</span>
        <h1 id="welcome-heading">Good to see <span>you again.</span></h1>
        <p>Sign in to manage school identities and continue where your work matters.</p>
        <div class="auth-illustration" aria-hidden="true">
          <div class="auth-ring ring-one"></div>
          <div class="auth-ring ring-two"></div>
          <div class="auth-card">
            <div class="auth-card-header">
              <span class="auth-card-logo">M</span>
              <span><strong>SCHOOL ID</strong><small>IDENTITY CARD</small></span>
              <span class="auth-card-dot"></span>
            </div>
            <div class="auth-card-body">
              <span class="auth-card-avatar"></span>
              <span class="auth-card-lines"><i></i><i></i><i></i></span>
            </div>
            <div class="auth-card-footer">SCHOOL COMMUNITY <span>SCMS</span></div>
          </div>
          <span class="auth-float auth-float-top"><i>✓</i> Secure access</span>
          <span class="auth-float auth-float-bottom"><i>▦</i> One school, one identity</span>
        </div>
        <div class="auth-trust"><span aria-hidden="true">✓</span> Your account is protected with secure sign-in.</div>
      </section>

      <section class="login-card" aria-labelledby="login-heading">
        <div class="login-card-heading">
          <span class="login-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none"><path d="M12 3 4.5 6v5c0 4.6 3.2 8.4 7.5 9.5 4.3-1.1 7.5-4.9 7.5-9.5V6L12 3Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M9.5 12.2 11.2 14l3.5-4" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </span>
          <h2 id="login-heading">Sign in to SCMS</h2>
          <p>Enter your account details to access your workspace.</p>
        </div>

        <?php if ($error !== ''): ?>
          <div class="form-alert<?= $configurationError ? ' form-alert-info' : '' ?>" role="alert">
            <span class="alert-symbol" aria-hidden="true"><?= $configurationError ? 'i' : '!' ?></span>
            <span><?= scms_escape($error) ?></span>
          </div>
        <?php endif; ?>

        <form class="login-form" action="login.php" method="post">
          <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">

          <div class="form-field">
            <label for="identifier">Username or email</label>
            <div class="input-wrap">
              <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="8" r="3.5" stroke="currentColor" stroke-width="1.6"/><path d="M5 20v-1.5a5.5 5.5 0 0 1 5.5-5.5h3a5.5 5.5 0 0 1 5.5 5.5V20H5Z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/></svg>
              <input id="identifier" name="identifier" type="text" value="<?= scms_escape($identifier) ?>" placeholder="Enter your username or email" autocomplete="username" maxlength="254" required autofocus>
            </div>
          </div>

          <div class="form-field">
            <div class="label-row">
              <label for="password">Password</label>
              <a class="forgot-link" href="forgot-password.php">Forgot password?</a>
            </div>
            <div class="input-wrap password-wrap">
              <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="5" y="10" width="14" height="11" rx="2" stroke="currentColor" stroke-width="1.6"/><path d="M8 10V7a4 4 0 1 1 8 0v3m-4 4v3" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
              <input id="password" name="password" type="password" placeholder="Enter your password" autocomplete="current-password" maxlength="4096" required>
              <button class="password-toggle" type="button" aria-label="Show password" aria-pressed="false" aria-controls="password">Show</button>
            </div>
          </div>

          <button class="sign-in-button" type="submit">Sign in <span aria-hidden="true">→</span></button>
        </form>

        <div class="login-divider"><span>Authorized access only</span></div>
        <p class="login-support">Having trouble signing in? <a href="forgot-password.php">Get account help</a></p>
        <a class="public-verify-link" href="verify.php"><span aria-hidden="true">▦</span> Public ID verification <span aria-hidden="true">→</span></a>
      </section>
    </div>
  </main>
  <footer class="auth-footer">
    <span>© <?= date('Y') ?> SCMS</span>
    <span><i></i> School community, connected</span>
  </footer>
</body>
</html>
