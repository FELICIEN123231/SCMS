<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#102a43">
  <title>Account help | SCMS</title>
  <link rel="stylesheet" href="styles.css">
  <link rel="stylesheet" href="login.css">
</head>
<body class="auth-page">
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
  <main class="dashboard-main">
    <section class="dashboard-card help-card">
      <span class="login-icon" aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.7"/><path d="M9.6 9a2.5 2.5 0 1 1 4.3 1.8c-1 .9-1.9 1.2-1.9 2.7m0 3h.01" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
      </span>
      <span class="auth-eyebrow"><span></span> Account help</span>
      <h1>Need a password <span>reset?</span></h1>
      <p class="help-description">Self-service password recovery is not configured for this system yet. Please contact your school’s SCMS administrator to reset your password.</p>
      <a class="sign-in-button help-button" href="login.php">Return to sign in <span aria-hidden="true">→</span></a>
    </section>
  </main>
</body>
</html>
