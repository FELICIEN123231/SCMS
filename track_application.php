<?php
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';

// Session start (config/database.php may already start it)
if (session_status() === PHP_SESSION_NONE) { session_start(); }

$trackResult = null;
$trackError  = null;
$lookupToken = '';

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['token'])) {
    // Honeypot: silently pretend not found if bot field filled
    if (!empty($_GET['website'] ?? '')) {
        $trackError = 'No application found with that tracking code. Please check and try again.';
    } else {
        // Rate limit check
        $_SESSION['track_attempts'] ??= 0;
        if ($_SESSION['track_attempts'] >= 10) {
            $trackError = 'Too many lookup attempts. Please try again later.';
        } else {
            $_SESSION['track_attempts']++;
            $rawToken = trim(filter_var($_GET['token'] ?? '', FILTER_SANITIZE_SPECIAL_CHARS));
            // Strip REG- prefix if user typed tracking code format
            $lookupToken = preg_replace('/^REG-/i', '', $rawToken);
            try {
                $db   = scms_database();
                $stmt = $db->prepare(
                    'SELECT id, registration_token, first_name, last_name, email, department, role,
                            status, admin_notes, created_at, reviewed_at, school_id
                     FROM staff_registrations
                     WHERE registration_token = :token
                     LIMIT 1'
                );
                $stmt->execute(['token' => $rawToken]); // try full token first
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($row === false || $row === null) {
                    $trackResult = null;
                    $trackError  = 'No application found with that tracking code. Please check and try again.';
                } else {
                    $trackResult = $row;
                }
            } catch (PDOException $e) {
                error_log('Track application error: ' . $e->getMessage());
                $trackError = 'A system error occurred. Please try again later.';
            }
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
        <!-- Honeypot -->
        <input type="text" name="website" style="display:none" tabindex="-1" autocomplete="off">
        <label for="token" class="sr-label">Application Token or Tracking Code</label>
        <div class="sr-track-input-group">
          <i class="fas fa-hashtag sr-track-input-icon"></i>
          <input
            type="text"
            id="token"
            name="token"
            class="sr-input sr-track-input"
            value="<?= htmlspecialchars($lookupToken, ENT_QUOTES, 'UTF-8') ?>"
            placeholder="e.g. REG-2024-ABCDE or full UUID token"
            maxlength="80"
            autocomplete="off"
            spellcheck="false"
          >
          <button type="submit" class="sr-btn sr-btn-primary sr-track-btn">
            <i class="fas fa-search"></i> Track
          </button>
        </div>
        <p class="sr-hint">Your tracking code was sent to your email after registration.</p>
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
        <div class="sr-track-result-avatar sr-avatar-<?= htmlspecialchars($cfg['color'], ENT_QUOTES, 'UTF-8') ?>">
          <i class="fas <?= htmlspecialchars($cfg['icon'], ENT_QUOTES, 'UTF-8') ?>"></i>
        </div>
        <div class="sr-track-result-info">
          <h2><?= htmlspecialchars($maskedFirst . ' ' . $maskedLast, ENT_QUOTES, 'UTF-8') ?></h2>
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
        <p>Your application has been approved. Please contact your school's HR department or check your email for onboarding instructions and your staff credentials.</p>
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
  <p>&copy; <?= date('Y') ?> SCMS &mdash; School Credential Management System. All rights reserved.</p>
</footer>

</body>
</html>
