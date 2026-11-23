<?php
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';

// Session start (config/database.php may already start it)
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// Clear any legacy session rate-limit lockout
unset($_SESSION['track_attempts']);

$trackResult = null;
$trackError  = null;
$lookupToken = '';

if (isset($_GET['token'])) {
    $rawToken = trim((string)$_GET['token']);
    $lookupToken = $rawToken;

    if ($rawToken === '') {
        $trackError = 'Please enter a valid tracking reference, SDMS code, or email.';
    } else {
        try {
            $db = scms_database();
            $row = null;

            // 1. By formatted reference code: REG-YYYY-XXXXX or REG-XXXXX -> extract ID
            if (preg_match('/^REG[- ]?(?:\d{4}[- ])?(\d+)$/i', $rawToken, $m)) {
                $stmt = $db->prepare('SELECT * FROM staff_registrations WHERE id = :refId LIMIT 1');
                $stmt->execute(['refId' => (int)$m[1]]);
                $res = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($res) { $row = $res; }
            }

            // 2. Direct small numeric ID (1-7 digits)
            if (!$row && ctype_digit($rawToken) && strlen($rawToken) <= 7) {
                $stmt = $db->prepare('SELECT * FROM staff_registrations WHERE id = :numId LIMIT 1');
                $stmt->execute(['numId' => (int)$rawToken]);
                $res = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($res) { $row = $res; }
            }

            // 3. Exact registration token (e.g., 64-char hex or custom token string)
            if (!$row) {
                $stmt = $db->prepare('SELECT * FROM staff_registrations WHERE registration_token = :exactToken LIMIT 1');
                $stmt->execute(['exactToken' => $rawToken]);
                $res = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($res) { $row = $res; }
            }

            // 4. Token with 'REG-' stripped if user entered with prefix
            $stripped = preg_replace('/^REG[- ]?/i', '', $rawToken);
            if (!$row && $stripped !== '' && $stripped !== $rawToken) {
                $stmt = $db->prepare('SELECT * FROM staff_registrations WHERE registration_token = :strippedToken LIMIT 1');
                $stmt->execute(['strippedToken' => $stripped]);
                $res = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($res) { $row = $res; }
            }

            // 5. SDMS Code (e.g., 10-12 digits)
            if (!$row) {
                $stmt = $db->prepare('SELECT * FROM staff_registrations WHERE sdms_code = :sdmsCode LIMIT 1');
                $stmt->execute(['sdmsCode' => $rawToken]);
                $res = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($res) { $row = $res; }
            }
            if (!$row && $stripped !== '' && $stripped !== $rawToken) {
                $stmt = $db->prepare('SELECT * FROM staff_registrations WHERE sdms_code = :strippedSdms LIMIT 1');
                $stmt->execute(['strippedSdms' => $stripped]);
                $res = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($res) { $row = $res; }
            }

            // 6. Registered Email address
            if (!$row && str_contains($rawToken, '@')) {
                $stmt = $db->prepare('SELECT * FROM staff_registrations WHERE LOWER(email) = LOWER(:emailAddr) ORDER BY id DESC LIMIT 1');
                $stmt->execute(['emailAddr' => $rawToken]);
                $res = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($res) { $row = $res; }
            }

            // 7. Phone number
            if (!$row && preg_match('/^[\d\s\-\+\(\)]{7,20}$/', $rawToken)) {
                $stmt = $db->prepare('SELECT * FROM staff_registrations WHERE phone = :phoneNum ORDER BY id DESC LIMIT 1');
                $stmt->execute(['phoneNum' => $rawToken]);
                $res = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($res) { $row = $res; }
            }

            // 8. Partial token LIKE match (6+ characters)
            if (!$row && strlen($rawToken) >= 6) {
                $stmt = $db->prepare('SELECT * FROM staff_registrations WHERE registration_token LIKE :likeTok OR sdms_code LIKE :likeSdms ORDER BY id DESC LIMIT 1');
                $likeParam = '%' . $rawToken . '%';
                $stmt->execute([
                    'likeTok'  => $likeParam,
                    'likeSdms' => $likeParam,
                ]);
                $res = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($res) { $row = $res; }
            }

            if ($row) {
                $trackResult = $row;
            } else {
                $trackError = 'No application found with reference "' . htmlspecialchars($rawToken, ENT_QUOTES, 'UTF-8') . '". Please verify your tracking code, SDMS code, or email.';
            }
        } catch (Throwable $e) {
            error_log('Track application error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            $trackError = 'A system error occurred while retrieving application records. Please try again.';
        }
    }
}

// Privacy masking helper
function maskName(string $name): string {
    if (mb_strlen($name) <= 1) return $name;
    return mb_substr($name, 0, 1) . str_repeat('*', min(mb_strlen($name) - 1, 4));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Track Application | SCMS</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
  <link rel="stylesheet" href="assets/css/theme.css">
  <link rel="stylesheet" href="assets/css/staff_register.css">
  <link rel="stylesheet" href="assets/css/whatsapp-widget.css">
  <script src="assets/js/whatsapp-widget.js" defer></script>
</head>
<body class="register-page">

<!-- ===== TOP NAV ===== -->
<nav class="sr-topbar">
  <a href="register_staff.php" class="sr-brand">
    <span class="sr-brand-icon">
      <svg viewBox="0 0 52 48" fill="none" aria-hidden="true">
        <path d="M3 12 26 1l23 11-23 12L3 12Z" fill="currentColor"/>
        <path d="M10 18v13l16 9 16-9V18L26 27 10 18Z" fill="currentColor"/>
        <path d="M5 14v13" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/>
        <circle cx="5" cy="30" r="2.5" fill="currentColor"/>
      </svg>
    </span>
    <span>SCMS Staff Portal</span>
  </a>
  <div class="sr-topbar-links">
    <a href="register_staff.php">Register</a>
    <a href="track_application.php" class="active">Track Application</a>
  </div>
</nav>

<!-- ===== HERO ===== -->
<header class="sr-hero">
  <div class="sr-hero-inner">
    <div class="sr-hero-badge">
      <i class="fas fa-search-location"></i>
    </div>
    <h1>Track Your Application</h1>
    <p>Enter your tracking token or reference code to view the current status of your staff registration application.</p>
  </div>
</header>

<!-- ===== MAIN ===== -->
<main class="sr-main">
  <div class="sr-track-wrap">

    <!-- Search form card -->
    <section class="sr-card sr-track-search-card">
      <form method="GET" action="track_application.php" class="sr-track-form">
        <label for="token" class="sr-label">Tracking Reference, SDMS Code, or Email</label>
        <div class="sr-track-input-group">
          <i class="fas fa-search sr-track-input-icon"></i>
          <input
            type="text"
            id="token"
            name="token"
            class="sr-input sr-track-input"
            value="<?= htmlspecialchars($lookupToken, ENT_QUOTES, 'UTF-8') ?>"
            placeholder="e.g. REG-2026-00001, SDMS Code, or Email"
            maxlength="80"
            autocomplete="off"
            spellcheck="false"
            required
          >
          <button type="submit" class="sr-btn sr-btn-primary sr-track-btn">
            <i class="fas fa-search"></i> Track
          </button>
        </div>
        <p class="sr-hint">Enter your reference code (e.g. REG-2026-00001), 10–12 digit SDMS code, or registered email.</p>
      </form>
    </section>

    <!-- Error state -->
    <?php if ($trackError !== null): ?>
    <div class="sr-alert sr-alert-danger sr-track-alert">
      <i class="fas fa-exclamation-circle"></i>
      <span><?= htmlspecialchars($trackError, ENT_QUOTES, 'UTF-8') ?></span>
    </div>
    <?php endif; ?>

    <!-- Result card -->
    <?php if ($trackResult !== null): ?>
    <?php
      $status      = $trackResult['status'];
      $maskedFirst = maskName((string)($trackResult['first_name'] ?? ''));
      $maskedLast  = maskName((string)($trackResult['last_name']  ?? ''));
      $submittedDate = new DateTimeImmutable((string)$trackResult['created_at']);
      $reviewedDate  = !empty($trackResult['reviewed_at'])
                       ? new DateTimeImmutable((string)$trackResult['reviewed_at'])
                       : null;

      $statusConfig = [
        'pending'         => ['icon' => 'fa-clock',               'color' => 'amber',  'label' => 'Pending Review',   'desc' => 'Your application has been received and is awaiting review by our administrative team.'],
        'action_required' => ['icon' => 'fa-exclamation-triangle', 'color' => 'orange', 'label' => 'Action Required',  'desc' => 'Our team has reviewed your application and requires additional information or corrections.'],
        'approved'        => ['icon' => 'fa-check-circle',         'color' => 'green',  'label' => 'Approved',         'desc' => 'Congratulations! Your staff registration has been approved. Please contact your school administration for next steps.'],
        'rejected'        => ['icon' => 'fa-times-circle',         'color' => 'red',    'label' => 'Not Approved',     'desc' => 'After careful review, we are unable to approve this application at this time.'],
      ];
      $cfg = $statusConfig[$status] ?? $statusConfig['pending'];

      $steps   = ['Submitted', 'Under Verification', 'Admin Review', 'Decision'];
      $stepIdx = match($status) {
        'pending'         => 1,
        'action_required' => 2,
        'approved'        => 3,
        'rejected'        => 3,
        default           => 0,
      };
    ?>
    <section class="sr-card sr-track-result-card sr-result-<?= htmlspecialchars($cfg['color'], ENT_QUOTES, 'UTF-8') ?>">

      <!-- Applicant header -->
      <div class="sr-track-result-header">
        <div class="sr-track-result-avatar" style="overflow:hidden;border:2px solid var(--sr-border,#e2e8f0);background:var(--sr-bg-subtle,#f1f5f9);">
          <img src="<?= htmlspecialchars((string)($trackResult['profile_image_path'] ?: 'assets/images/staff-placeholder.svg'), ENT_QUOTES, 'UTF-8') ?>" 
               alt="Staff Portrait" 
               style="width:100%;height:100%;object-fit:cover;"
               onerror="this.src='assets/images/staff-placeholder.svg'">
        </div>
        <div class="sr-track-result-info">
          <h2><?= htmlspecialchars(trim((string)$trackResult['first_name'] . ' ' . (string)$trackResult['last_name']), ENT_QUOTES, 'UTF-8') ?></h2>
          <span class="sr-track-status-badge sr-badge-<?= htmlspecialchars($cfg['color'], ENT_QUOTES, 'UTF-8') ?>">
            <i class="fas <?= htmlspecialchars($cfg['icon'], ENT_QUOTES, 'UTF-8') ?>"></i>
            <?= htmlspecialchars($cfg['label'], ENT_QUOTES, 'UTF-8') ?>
          </span>
        </div>
      </div>

      <!-- Status description -->
      <p class="sr-track-status-desc"><?= htmlspecialchars($cfg['desc'], ENT_QUOTES, 'UTF-8') ?></p>

      <!-- Progress stepper -->
      <div class="sr-stepper">
        <?php foreach ($steps as $i => $step): ?>
        <div class="sr-step <?= $i < $stepIdx ? 'sr-step-done' : ($i === $stepIdx ? 'sr-step-active' : '') ?> <?= ($status === 'rejected' && $i === $stepIdx) ? 'sr-step-rejected' : '' ?>">
          <div class="sr-step-dot">
            <?php if ($i < $stepIdx): ?>
              <i class="fas fa-check"></i>
            <?php elseif ($status === 'rejected' && $i === $stepIdx): ?>
              <i class="fas fa-times"></i>
            <?php else: ?>
              <span><?= $i + 1 ?></span>
            <?php endif; ?>
          </div>
          <span class="sr-step-label"><?= htmlspecialchars($step, ENT_QUOTES, 'UTF-8') ?></span>
        </div>
        <?php if ($i < count($steps) - 1): ?>
        <div class="sr-step-line <?= $i < $stepIdx ? 'sr-step-line-done' : '' ?>"></div>
        <?php endif; ?>
        <?php endforeach; ?>
      </div>

      <!-- Application details -->
      <div class="sr-track-details">
        <div class="sr-track-detail">
          <span class="sr-track-detail-label"><i class="fas fa-barcode"></i> Tracking Reference</span>
          <?php
            $displayToken = (!empty($trackResult['registration_token']) && str_starts_with((string)$trackResult['registration_token'], 'REG-'))
                ? (string)$trackResult['registration_token']
                : 'REG-' . $submittedDate->format('Y') . '-' . str_pad((string)$trackResult['id'], 5, '0', STR_PAD_LEFT);
          ?>
          <span class="sr-track-detail-value font-monospace" style="color:var(--sr-primary,#2563eb)"><?= htmlspecialchars($displayToken, ENT_QUOTES, 'UTF-8') ?></span>
        </div>
        <div class="sr-track-detail">
          <span class="sr-track-detail-label"><i class="fas fa-hashtag"></i> SDMS Code</span>
          <span class="sr-track-detail-value font-monospace"><?= htmlspecialchars($trackResult['sdms_code'] ?: 'Not provided', ENT_QUOTES, 'UTF-8') ?></span>
        </div>
        <div class="sr-track-detail">
          <span class="sr-track-detail-label"><i class="fas fa-briefcase"></i> Department</span>
          <span class="sr-track-detail-value"><?= htmlspecialchars($trackResult['department'] ?? 'N/A', ENT_QUOTES, 'UTF-8') ?></span>
        </div>
        <div class="sr-track-detail">
          <span class="sr-track-detail-label"><i class="fas fa-user-tag"></i> Role Applied</span>
          <span class="sr-track-detail-value"><?= htmlspecialchars(ucwords(str_replace('_', ' ', $trackResult['role'] ?? 'N/A')), ENT_QUOTES, 'UTF-8') ?></span>
        </div>
        <div class="sr-track-detail">
          <span class="sr-track-detail-label"><i class="fas fa-calendar-alt"></i> Submitted</span>
          <span class="sr-track-detail-value"><?= htmlspecialchars($submittedDate->format('M j, Y'), ENT_QUOTES, 'UTF-8') ?></span>
        </div>
        <?php if ($reviewedDate): ?>
        <div class="sr-track-detail">
          <span class="sr-track-detail-label"><i class="fas fa-calendar-check"></i> Last Updated</span>
          <span class="sr-track-detail-value"><?= htmlspecialchars($reviewedDate->format('M j, Y'), ENT_QUOTES, 'UTF-8') ?></span>
        </div>
        <?php endif; ?>
      </div>

      <!-- Notes / CTA -->
      <?php if ($status === 'action_required' && !empty($trackResult['admin_notes'])): ?>
      <div class="sr-track-notes sr-notes-warning">
        <h3><i class="fas fa-clipboard-list"></i> Information Required</h3>
        <p><?= nl2br(htmlspecialchars((string)$trackResult['admin_notes'], ENT_QUOTES, 'UTF-8')) ?></p>
        <a href="register_staff.php?token=<?= urlencode((string)$trackResult['registration_token']) ?>" class="sr-btn sr-btn-warning sr-track-action-btn">
          <i class="fas fa-edit"></i> Update My Application Now
        </a>
      </div>
      <?php elseif ($status === 'rejected' && !empty($trackResult['admin_notes'])): ?>
      <div class="sr-track-notes sr-notes-danger">
        <h3><i class="fas fa-info-circle"></i> Feedback</h3>
        <p><?= nl2br(htmlspecialchars((string)$trackResult['admin_notes'], ENT_QUOTES, 'UTF-8')) ?></p>
      </div>
      <?php elseif ($status === 'approved'): ?>
      <div class="sr-track-notes sr-notes-success">
        <h3><i class="fas fa-star"></i> Welcome to the team!</h3>
        <p>Your application has been approved. If there is any other enquiry don't hestate to contact CEO and faunder Mr. FELICIEN MBONIMPA.</p>
      </div>
      <?php endif; ?>

    </section>
    <?php endif; ?>

    <!-- Help section -->
    <section class="sr-card sr-track-help-card">
      <h3><i class="fas fa-question-circle"></i> Need Help?</h3>
      <ul>
        <li>Your tracking token was emailed to you upon successful registration submission.</li>
        <li>Tokens are case-sensitive. Copy and paste from your email for best results.</li>
        <li>If you have lost your token, contact your school's HR or administrative office.</li>
      </ul>
      <div class="sr-track-help-links">
        <a href="register_staff.php" class="sr-link"><i class="fas fa-plus-circle"></i> Submit New Application</a>
      </div>
    </section>

  </div><!-- /.sr-track-wrap -->
</main>

<!-- ===== FOOTER ===== -->
<footer class="sr-footer">
  <p>&copy; <?= date('Y') ?> SCMS &mdash; School Card Management System. All rights reserved.</p>
</footer>

<!-- WhatsApp Application Tracking Help Widget -->
<?php
$waAgentName = 'Registrar Support Desk';
$waPromptText = "Questions about your registration status or administrative notes? Connect directly with our registrar desk on WhatsApp.";
$waPrefillMessage = "Hello! I am tracking my SCMS staff registration application and have an enquiry.";
$waAutoDelay = 7000;
require __DIR__ . '/includes/whatsapp_widget.php';
?>
</body>
</html>
